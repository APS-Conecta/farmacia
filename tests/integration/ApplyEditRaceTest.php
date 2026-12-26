<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Db\ImportBatchMapper;
use OCA\Farmacia\Db\ImportRowMapper;
use OCA\Farmacia\Db\Medication;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\ImportService;
use OCA\Farmacia\Service\MedicationService;
use OCP\AppFramework\Db\Entity;
use OCP\IDBConnection;
use OCP\IUserSession;
use OCP\Server;

/**
 * An edit of a Medicamento on a second connection while an apply or its undo
 * runs. The interleaving is pinned: ParkedImportRowMapper parks the apply after
 * it compared the stored values and before it writes the first Medicamento, and
 * ParkedMedicationMapper parks the undo between two rows, until the edit has
 * answered or the park deadline passes.
 */
final class ApplyEditRaceTest extends RaceTestCase {
	/** @return array<string, array{bool}> whether the edit's connection has an account signed in */
	public static function editorProvider(): array {
		return ['a person' => [true], 'no one signed in, as under occ' => [false]];
	}

	/**
	 * The edit names the category the row brings, so both writes want that word's lock too. It lands
	 * right after the apply, often in the same second, and the undo of that Lote leaves it alone (#325).
	 * The Medicamento's last change before the apply is the editor's own, and the apply is another person's (#331).
	 *
	 * @dataProvider editorProvider
	 */
	public function testAnEditOfAMedicamentoTheApplyIsWritingIsKept(bool $signedIn): void {
		$editor = $signedIn ? $this->signInNamed() : null;
		$id = $this->medication('RACE-316-U');
		$this->signInNamed();

		[$outcome, $applied] = $this->race("RACE-316-U;Nombre de la planilla;Otros\n", 'edit', $id, [
			'producto' => 'Nombre editado',
			'categoryId' => $this->categoryIdBySlug('otros'),
			'as' => $editor?->getUID(),
		]);

		self::assertSame("edited\n", $outcome);
		self::assertSame('applied', $applied['batch']['state']);
		self::assertSame('Nombre editado', $this->stored($id)['producto'], 'the edit was answered as saved');
		self::assertSame($editor?->getDisplayName(), $this->stored($id)['updatedBy'], 'the edit wrote last');

		$batchId = (int)$applied['batch']['id'];
		$this->stampAsApplied($id, $batchId);
		$revert = Server::get(ApplyService::class)->revert($batchId, 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame('Nombre editado', $this->stored($id)['producto'], 'the undo leaves the edit alone');
		self::assertSame([0, 1], [$revert['updated'], $revert['skipped']]);
	}

	/** The edit sends the producto it read before the apply, which changes it, and no `openedAt`, as a script does (#337). */
	public function testAnEditThatWaitedForTheApplyStoresWhatItAnswers(): void {
		$id = $this->medication('RACE-337-U', ['categoryId' => $this->categoryIdBySlug('analgesicos_antipireticos_antiinflamatorios')]);

		[$outcome] = $this->race("RACE-337-U;Nombre de la planilla;Otros\n", 'edit', $id, [
			'producto' => 'Producto de prueba',
			'dosificacion' => 'Cada 8 horas',
		]);

		self::assertSame("edited\n", $outcome);
		$answer = $this->answer();
		self::assertSame($this->stored($id), $answer);
		self::assertSame(['Producto de prueba', 'Cada 8 horas'], [$answer['producto'], $answer['dosificacion']]);
		self::assertSame($this->categoryIdBySlug('otros'), $answer['categoryId'], 'what the apply wrote and the edit does not send');
	}

	/** @return array<string, array{string, bool, bool, bool}> the operation, whether the Medicamento is retired before it, and retired and «Sin disponibilidad» after it */
	public static function answerProvider(): array {
		return [
			'retire' => ['retire', false, true, false],
			'restore' => ['restore', true, false, false],
			'Sin disponibilidad' => ['set-unavailable', false, false, true],
		];
	}

	/**
	 * What each writes is its own field alone, beside what the apply wrote (#351).
	 *
	 * @dataProvider answerProvider
	 */
	public function testAChangeThatWaitedForTheApplyAnswersTheStoredRecord(string $operation, bool $retiredBefore, bool $retired, bool $unavailable): void {
		$id = $this->medication('RACE-351', ['categoryId' => $this->categoryIdBySlug('analgesicos_antipireticos_antiinflamatorios')]);
		if ($retiredBefore) {
			Server::get(MedicationService::class)->retire($id);
		}

		[$outcome] = $this->race("RACE-351;Nombre de la planilla;Otros\n", $operation, $id, [], static fn (array $doc): array => $retiredBefore
			? ['restore' => [['id' => $doc['rows'][0]['id'], 'codigo' => 'RACE-351']]]
			: []);

		self::assertSame("written\n", $outcome);
		$stored = $this->stored($id);
		self::assertSame(
			['Nombre de la planilla', $this->categoryIdBySlug('otros'), $retired, $unavailable],
			[$stored['producto'], $stored['categoryId'], $stored['retired'], $stored['unavailableSince'] !== null],
		);
		self::assertSame($stored, $this->answer());
	}

	/** The form was opened before the apply, whose change lands while «Guardar» waits for it (#324). */
	public function testASaveOfAFormOpenedBeforeTheApplyThatIsWritingIsRefused(): void {
		$id = $this->medication('RACE-324-U');
		$this->stampUpdatedAt($id, new \DateTime('-1 minute'));

		[$outcome] = $this->race("RACE-324-U;Nombre de la planilla;Otros\n", 'edit', $id, [
			'producto' => 'Producto de prueba',
			'dosificacion' => 'Escrita en el formulario',
			'openedAt' => $this->stored($id)['updatedAt'],
		]);

		self::assertStringContainsString('Este medicamento cambió después de que abriste el formulario', $outcome);
		self::assertSame('Nombre de la planilla', $this->stored($id)['producto']);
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

	/** The edit names the category of the row already undone, whose lock the undo holds. */
	public function testAnEditOfAMedicamentoTheUndoHasYetToWriteIsKept(): void {
		$undone = $this->medication('RACE-316-A');
		$id = $this->medication('RACE-316-B');
		$doc = $this->stage("Código;Producto;Categoría\nRACE-316-A;Nombre de la planilla;Otros\nRACE-316-B;Nombre de la planilla;Otros\n");
		$batchId = (int)$doc['batch']['id'];
		Server::get(ApplyService::class)->apply($batchId);
		self::assertSame('Nombre de la planilla', $this->stored($id)['producto']);
		$dir = $this->startChild(['medication', 'edit', (string)$id, (string)json_encode([
			'producto' => 'Nombre editado',
			'categoryId' => $this->categoryIdBySlug('otros'),
		])]);

		$revert = $this->applyService(
			Server::get(ImportRowMapper::class),
			new ParkedMedicationMapper($this->db(), Server::get(IUserSession::class), 'RACE-316-B', $dir, self::PARK_DEADLINE_MS),
		)->revert($batchId, 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame("edited\n", childOutcome($dir, self::CHILD_DEADLINE_MS));
		self::assertSame('Nombre editado', $this->stored($id)['producto'], 'the edit was answered as saved');
		self::assertSame('Producto de prueba', $this->stored($undone)['producto']);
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
		$apply = $this->applyService(
			new ParkedImportRowMapper($this->db(), $dir, self::PARK_DEADLINE_MS),
			Server::get(MedicationMapper::class),
		);

		$applied = $apply->apply(
			(int)$doc['batch']['id'],
			...($ticks === null ? [] : $ticks($doc)),
			marks: array_column($doc['rows'], 'mark', 'id'),
		);

		return [childOutcome($dir, self::CHILD_DEADLINE_MS), $applied];
	}

	/** The service under test, with the mapper that parks it. */
	private function applyService(ImportRowMapper $rows, MedicationMapper $medications): ApplyService {
		return new ApplyService(
			Server::get(ImportBatchMapper::class),
			$rows,
			$medications,
			Server::get(MedicationService::class),
			Server::get(ImportService::class),
		);
	}

	/** @return array<string, mixed> what the second connection's write answered */
	private function answer(): array {
		return json_decode((string)file_get_contents($this->signals . '/' . MARKER_CHILD_ANSWER), true);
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

/** Parks after the undo reads the Medicamento of `$parked`, which it does between the row before and that row's write. */
final class ParkedMedicationMapper extends MedicationMapper {
	public function __construct(
		IDBConnection $db,
		IUserSession $session,
		private readonly string $parked,
		private readonly string $signals,
		private readonly int $deadlineMs,
	) {
		parent::__construct($db, $session);
	}

	public function findByCodigo(string $codigo): Medication {
		$medication = parent::findByCodigo($codigo);
		if ($codigo === $this->parked) {
			parkParentUntilChildAnswers($this->signals, $this->deadlineMs);
		}

		return $medication;
	}
}
