<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Db\ImportBatchMapper;
use OCA\Farmacia\Db\ImportRowMapper;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\ImportService;
use OCA\Farmacia\Service\MedicationService;
use OCP\AppFramework\Db\Entity;
use OCP\IDBConnection;
use OCP\Server;

/**
 * An edit of a Medicamento on a second connection while an apply runs. The
 * interleaving is pinned: ParkedImportRowMapper parks the apply after it
 * compared the stored values and before it writes the first Medicamento, until
 * the edit has answered or the park deadline passes.
 */
final class ApplyEditRaceTest extends RaceTestCase {
	/** The edit names the category the row brings, so both writes want that word's lock too. */
	public function testAnEditOfAMedicamentoTheApplyIsWritingIsKept(): void {
		$id = $this->medication('RACE-316-U');

		[$outcome, $applied] = $this->race("RACE-316-U;Nombre de la planilla;Otros\n", 'edit', $id, [
			'producto' => 'Nombre editado',
			'categoryId' => $this->categoryIdBySlug('otros'),
		]);

		self::assertSame("edited\n", $outcome);
		self::assertSame('applied', $applied['batch']['state']);
		self::assertSame('Nombre editado', $this->stored($id)['producto'], 'the edit was answered as saved');
	}

	public function testAnEditOfAMedicamentoTheApplyIsRetiringIsRefused(): void {
		$this->medication('RACE-316-L');
		$id = $this->medication('RACE-316-R');

		[$outcome] = $this->race(
			"RACE-316-L;Nombre de la planilla;Otros\n",
			'edit',
			$id,
			['codigo' => 'RACE-316-R2'],
			static fn (array $doc): array => [
				'retire' => [['id' => $id, 'codigo' => 'RACE-316-R']],
				'shown' => array_column($doc['missing'], 'id'),
			],
		);

		self::assertStringContainsString('El registro está retirado. Restáuralo antes de editarlo.', $outcome);
		self::assertSame(['RACE-316-R', true], [$this->stored($id)['codigo'], $this->stored($id)['retired']]);
	}

	public function testAnEditOfAMedicamentoTheApplyIsRestoringIsKept(): void {
		$id = $this->medication('RACE-316-S');
		Server::get(MedicationService::class)->retire($id);

		[$outcome] = $this->race(
			"RACE-316-S;Nombre de la planilla;Otros\n",
			'restore-edit-retire',
			$id,
			['producto' => 'Nombre editado'],
			static fn (array $doc): array => ['restore' => [['id' => $doc['rows'][0]['id'], 'codigo' => 'RACE-316-S']]],
		);

		self::assertSame("edited\n", $outcome);
		self::assertSame(['Nombre editado', true], [$this->stored($id)['producto'], $this->stored($id)['retired']]);
	}

	/**
	 * Applies the reviewed Planilla on this connection while the second one runs `$operation` on the Medicamento.
	 *
	 * @param array<string, mixed> $input
	 * @param ?callable(array<string, mixed>): array<string, mixed> $ticks the apply's ticked lists, from the review
	 * @return array{string, array<string, mixed>} the second connection's outcome and the applied review
	 */
	private function race(string $rows, string $operation, int $id, array $input, ?callable $ticks = null): array {
		$doc = $this->stage("Código;Producto;Categoría\n" . $rows);
		$dir = $this->startChild(['medication', $operation, (string)$id, (string)json_encode($input)]);
		$apply = new ApplyService(
			Server::get(ImportBatchMapper::class),
			new ParkedImportRowMapper($this->db(), $dir, self::PARK_DEADLINE_MS),
			Server::get(MedicationMapper::class),
			Server::get(MedicationService::class),
			Server::get(ImportService::class),
		);

		$applied = $apply->apply(
			(int)$doc['batch']['id'],
			...($ticks === null ? [] : $ticks($doc)),
			marks: array_column($doc['rows'], 'mark', 'id'),
		);

		return [childOutcome($dir, self::CHILD_DEADLINE_MS), $applied];
	}

	/** @return array<string, mixed> */
	private function stored(int $id): array {
		return Server::get(MedicationService::class)->read($id);
	}
}

/** Parks after a row's own update, which the apply makes between its comparison and the row's Medicamento. */
final class ParkedImportRowMapper extends ImportRowMapper {
	public function __construct(
		IDBConnection $db,
		private readonly string $signals,
		private readonly int $deadlineMs,
	) {
		parent::__construct($db);
	}

	public function update(Entity $entity): Entity {
		$row = parent::update($entity);
		parkParentUntilChildAnswers($this->signals, $this->deadlineMs);

		return $row;
	}
}
