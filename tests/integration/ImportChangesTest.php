<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Exception\InvalidMedicationException;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\ImportService;
use OCA\Farmacia\Service\MedicationChildren;
use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\VocabularyService;
use OCP\Server;

/** The review's before → after of a changing row is what applying it writes. */
final class ImportChangesTest extends IntegrationTestCase {
	public function testTheBeforeAndAfterOfARowIsWhatApplyingItWrites(): void {
		$this->medication('IC-001', ['mg' => '250', 'unit' => 'mg', 'farmaco' => 'Amoxicilina', 'ges' => ['1']]);
		$channel = $this->addChannelTracked('Cecosf de prueba');
		$before = $this->stored('IC-001');

		$doc = $this->stage("Código;Producto;Mg;Trazador;GES;Abastece\nIC-001;  Otro producto  ;500 µg;Sí;2|3;Cecosf de prueba\n");
		$changes = $doc['rows'][0]['changes'];

		self::assertSame($changes, Server::get(ImportService::class)->review($doc['batch']['id'])['rows'][0]['changes']);
		self::assertSame($before, $this->stored('IC-001'), 'reading the review writes nothing');

		$applied = Server::get(ApplyService::class)->apply($doc['batch']['id']);

		self::assertArrayNotHasKey('changes', $applied['rows'][0], 'a lote that is no longer in review compares nothing');
		self::assertSame($this->diff($before, $this->stored('IC-001')), $changes);
		self::assertSame([
			['field' => 'producto', 'before' => 'Producto de prueba', 'after' => 'Otro producto'],
			['field' => 'mg', 'before' => '250', 'after' => '500'],
			['field' => 'unit', 'before' => 'mg', 'after' => 'mcg'],
			['field' => 'trazador', 'before' => false, 'after' => true],
			['field' => 'ges', 'before' => [1], 'after' => [2, 3]],
			['field' => 'abastece', 'before' => [], 'after' => [$channel]],
		], $changes);
	}

	public function testARowGainsItsBeforeAndAfterWithTheDecisionItOwed(): void {
		$this->medication('IC-002');
		$channel = $this->addChannelTracked('Urgencia de prueba');

		$row = $this->stage("Código;Producto;Abastece\nIC-002;Producto de prueba;Otro nombre\n")['rows'][0];
		self::assertArrayNotHasKey('changes', $row, 'a row that owes a decision has nothing to approve yet');

		$decided = Server::get(ImportService::class)->decide($row['id'], ['abastece' => [$channel]]);

		self::assertSame([['field' => 'abastece', 'before' => [], 'after' => [$channel]]], $decided['changes']);
	}

	public function testARowSaysWhenItsRecordCanNoLongerTakeItAndOtherRowsCompareNothing(): void {
		$id = $this->medication('IC-003');
		$doc = $this->stage("Código;Producto;Categoría\nIC-003;Otro producto;Otros\nIC-004;Producto nuevo;Otros\n");
		Server::get(MedicationService::class)->retire($id);

		$rows = Server::get(ImportService::class)->review($doc['batch']['id'])['rows'];

		self::assertArrayHasKey('changes', $rows[0]);
		self::assertNull($rows[0]['changes']);
		self::assertArrayNotHasKey('changes', $rows[1], 'a new row has no before');
	}

	public function testARowWhoseWordWasRemovedAfterTheUploadCannotTakeTheChange(): void {
		$id = $this->medication('IC-005');
		$vocabulary = Server::get(VocabularyService::class);
		$words = [
			['Abastece', 'Canal de prueba', $this->addChannelTracked(...), $vocabulary->removeChannel(...)],
			['Categoría', 'Categoría de prueba', $this->addCategoryTracked(...), $vocabulary->removeCategory(...)],
		];

		foreach ($words as [$column, $label, $add, $remove]) {
			$add($label);
			$doc = $this->stage("Código;Producto;$column\nIC-005;Producto de prueba;$label\n");
			self::assertNotNull($doc['rows'][0]['changes']);

			$remove(VocabularyService::slugFor($label));

			self::assertNull(Server::get(ImportService::class)->review($doc['batch']['id'])['rows'][0]['changes'], $column);
		}

		// The app has no way to remove a nivel de lactancia, so the input names one that never existed.
		$this->expectException(InvalidMedicationException::class);
		Server::get(MedicationService::class)->changes($id, ['breastfeedingLevelId' => PHP_INT_MAX >> 32]);
	}

	/** @return array<string, mixed> the record as the database holds it */
	private function stored(string $codigo): array {
		$medication = Server::get(MedicationMapper::class)->findByCodigo($codigo);

		return $medication->comparable() + Server::get(MedicationChildren::class)->for((int)$medication->getId());
	}

	/** @return list<array{field: string, before: mixed, after: mixed}> */
	private function diff(array $before, array $after): array {
		$changes = [];
		foreach ($before as $field => $value) {
			if ($after[$field] !== $value) {
				$changes[] = ['field' => $field, 'before' => $value, 'after' => $after[$field]];
			}
		}

		return $changes;
	}
}
