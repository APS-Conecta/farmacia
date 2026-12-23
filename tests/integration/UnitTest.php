<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Exception\InvalidMedicationException;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\MedicationService;
use OCP\Server;

/** A concentración is a value and a unit: the rule every door holds, and the import that may bring no unit. */
final class UnitTest extends IntegrationTestCase {
	private MedicationService $medications;

	protected function setUp(): void {
		$this->medications = Server::get(MedicationService::class);
	}

	/** A record with a value and no unit, as the Planilla and every record before the column have it. */
	private function withoutUnit(string $codigo, string $mg = '500'): int {
		// Through the service's import door: the staging would split a unit out of the value.
		$id = (int)$this->medications->create([
			'codigo' => $codigo,
			'producto' => 'Producto de prueba',
			'categoryId' => $this->categoryIdBySlug('otros'),
			'mg' => $mg,
		], fromPlanilla: true)['id'];
		$this->created[] = $id;

		return $id;
	}

	/** Stage and apply one Planilla, registering what it creates. */
	private function import(string $planilla): void {
		$doc = $this->stage($planilla);
		Server::get(ApplyService::class)->apply((int)$doc['batch']['id']);
		foreach ($doc['rows'] as $row) {
			$this->created[] = (int)$this->stored($row['codigo'])['id'];
		}
	}

	/** @return array<string, mixed> */
	private function stored(string $codigo): array {
		return array_column($this->medications->listAll(), null, 'codigo')[$codigo];
	}

	private function assertRefused(string $sentence, callable $write): void {
		try {
			$write();
			self::fail("expected the refusal «{$sentence}»");
		} catch (InvalidMedicationException $e) {
			self::assertSame($sentence, $e->getMessage());
		}
	}

	public function testAValueAndAUnitGoTogether(): void {
		$this->assertRefused('Falta la unidad de la concentración.', fn () => $this->medication('UN-1', ['mg' => '500']));
		$this->assertRefused('Falta la concentración: escríbela o borra la unidad.', fn () => $this->medication('UN-2', ['unit' => 'mg']));

		$none = $this->medications->read($this->medication('UN-3', ['mg' => '', 'unit' => '']));
		self::assertSame([null, null], [$none['mg'], $none['unit']]);

		$id = $this->medication('UN-4', ['mg' => '875/125', 'unit' => 'mg']);
		self::assertSame(['875/125', 'mg'], [$this->medications->read($id)['mg'], $this->medications->read($id)['unit']]);
		$this->assertRefused('Falta la unidad de la concentración.', fn () => $this->medications->update($id, ['unit' => '']));
		$this->assertRefused('Falta la concentración: escríbela o borra la unidad.', fn () => $this->medications->update($id, ['mg' => '']));
		self::assertSame('mg', $this->medications->read($id)['unit']);

		// A changed value takes its unit with it; the same value sent back does not.
		$this->assertRefused('Falta la unidad de la concentración.', fn () => $this->medications->update($id, ['mg' => '0.5']));
		self::assertSame(['875/125', 'mg'], [$this->medications->read($id)['mg'], $this->medications->read($id)['unit']]);
		$this->medications->update($id, ['mg' => '875/125', 'observaciones' => 'Nota']);
		self::assertSame(['875/125', 'mg'], [$this->medications->read($id)['mg'], $this->medications->read($id)['unit']]);
	}

	/** @return array<string, array{string, string}> typed, stored */
	public static function spellings(): array {
		return [
			'micro sign' => ['µg', 'mcg'],
			'greek mu per dose' => ['μg/dosis', 'mcg/dosis'],
			'cc' => ['cc', 'mL'],
			'per cc' => ['mg/CC', 'mg/mL'],
			'a unit of the editor\'s own' => ['mg/parche', 'mg/parche'],
			'at the column width' => [str_repeat('a', 64), str_repeat('a', 64)],
		];
	}

	/** @dataProvider spellings */
	public function testAUnitIsStoredOneWay(string $typed, string $stored): void {
		$id = $this->medication('UN-S', ['mg' => '1', 'unit' => $typed]);

		self::assertSame($stored, $this->medications->read($id)['unit']);
	}

	public function testALoneUAndAnOverlongUnitAreRefused(): void {
		foreach (['U', ' u '] as $lone) {
			$this->assertRefused('Escribe «UI»: una «U» sola se puede leer como un cero.', fn () => $this->medication('UN-U', ['mg' => '1', 'unit' => $lone]));
		}
		$this->assertRefused('La unidad no puede pasar de 64 caracteres.', fn () => $this->medication('UN-L', ['mg' => '1', 'unit' => str_repeat('a', 65)]));
	}

	public function testARecordWithoutItsUnitStillTakesTheOtherWrites(): void {
		$id = $this->withoutUnit('UN-OLD');
		self::assertSame(['500', null], [$this->medications->read($id)['mg'], $this->medications->read($id)['unit']]);

		self::assertSame('Nota', $this->medications->update($id, ['observaciones' => 'Nota'])['observaciones']);
		self::assertTrue($this->medications->update($id, ['trazador' => '1'])['trazador']);
		self::assertTrue($this->medications->retire($id)['retired']);
		self::assertFalse($this->medications->restore($id)['retired']);
		$this->assertRefused('Falta la unidad de la concentración.', fn () => $this->medications->update($id, ['mg' => '500', 'observaciones' => 'Otra']));
	}

	public function testAUnitAloneChangesNothingElse(): void {
		$id = $this->withoutUnit('UN-ONLY');
		$before = $this->medications->read($id);
		$this->assertRefused('La unidad no puede pasar de 64 caracteres.', fn () => $this->medications->update($id, ['unit' => str_repeat('a', 65)]));
		$this->assertRefused('Escribe «UI»: una «U» sola se puede leer como un cero.', fn () => $this->medications->update($id, ['unit' => 'U']));

		$after = $this->medications->update($id, ['unit' => 'mg']);

		self::assertSame('mg', $after['unit']);
		$changes = array_flip(['unit', 'updatedAt', 'updatedBy']);
		self::assertSame(array_diff_key($before, $changes), array_diff_key($after, $changes));
	}

	/** @return array<string, array{array<string, string>}> what «Falta la unidad», the form and OCS send */
	public static function writesOfTheUnitAlreadyCarried(): array {
		return [
			'the unit alone' => [['unit' => 'mg']],
			'value and unit' => [['mg' => '500 mg', 'unit' => 'mg']],
		];
	}

	/** @dataProvider writesOfTheUnitAlreadyCarried */
	public function testAUnitTheValueAlreadyCarriesIsStoredOnce(array $input): void {
		$id = $this->withoutUnit('UN-ONCE', '500 mg');

		$after = $this->medications->update($id, $input);

		self::assertSame(['500', 'mg'], [$after['mg'], $after['unit']]);
	}

	public function testACreateThatRepeatsTheUnitStoresItOnce(): void {
		$after = $this->medications->read($this->medication('UN-NEW', ['mg' => '100 µg', 'unit' => 'mcg']));

		self::assertSame(['100', 'mcg'], [$after['mg'], $after['unit']]);
	}

	/** @dataProvider writesOfTheUnitAlreadyCarried */
	public function testAnotherUnitThanTheValueCarriesIsRefused(array $input): void {
		$id = $this->withoutUnit('UN-TWO', '500 mg');

		$this->assertRefused('La concentración «500 mg» ya trae la unidad «mg» y no se le puede poner «mcg».', fn () => $this->medications->update($id, ['unit' => 'mcg'] + $input));

		self::assertSame(['500 mg', null], [$this->medications->read($id)['mg'], $this->medications->read($id)['unit']]);
	}

	public function testAValueWithoutAKnownUnitTakesTheUnitAsGiven(): void {
		$id = $this->withoutUnit('UN-RATIO', '10 mg/2 mL');

		$after = $this->medications->update($id, ['unit' => 'mg']);

		self::assertSame(['10 mg/2 mL', 'mg'], [$after['mg'], $after['unit']]);
	}

	public function testAPlanillaUnitOverAValueThatCarriesItAndItsUndo(): void {
		$this->withoutUnit('UN-COL', '500 mg');
		$apply = Server::get(ApplyService::class);
		$doc = $this->stage("Código;Unidad\nUN-COL;mg\n");

		$apply->apply((int)$doc['batch']['id']);
		$stored = $this->stored('UN-COL');
		self::assertSame(['500', 'mg'], [$stored['mg'], $stored['unit']]);

		$this->createdBatches[] = (int)$apply->revert((int)$doc['batch']['id'], 'test')['id'];
		$stored = $this->stored('UN-COL');
		self::assertSame(['500 mg', null], [$stored['mg'], $stored['unit']]);
	}

	public function testAPlanillaUnitOtherThanTheValuesIsAProblemRow(): void {
		$this->withoutUnit('UN-COL', '500 mg');

		$row = $this->stage("Código;Unidad\nUN-COL;mcg\n")['rows'][0];

		self::assertSame(['unsupported', 'invalid', 'La concentración «500 mg» ya trae la unidad «mg» y no se le puede poner «mcg».'], [$row['disposition'], $row['status'], $row['notes']]);
	}

	/** A record that was given a second unit before the rule: its row is a problem row, not a refused Lote. */
	public function testARowRepeatingTwoStoredUnitsIsAProblemRow(): void {
		$mapper = Server::get(MedicationMapper::class);
		$medication = $mapper->find($this->withoutUnit('UN-DOUBLE', '500 mg'));
		$medication->setUnit('mcg');
		$mapper->update($medication);

		$row = $this->stage("Código;Mg;Unidad;Programa\nUN-DOUBLE;500 mg;mcg;Cardiovascular\n")['rows'][0];

		self::assertSame(['invalid', 'La concentración «500 mg» ya trae la unidad «mg» y no se le puede poner «mcg».'], [$row['status'], $row['notes']]);
	}

	public function testUndoingALoteRestoresARecordThatHadNoUnit(): void {
		$id = $this->withoutUnit('UN-UNDO');
		$apply = Server::get(ApplyService::class);
		// A second apart: the undo's touched-since guard reads a column of whole seconds.
		sleep(1);
		$doc = $this->stage("Código;Mg\nUN-UNDO;250\n");
		$apply->apply((int)$doc['batch']['id']);
		self::assertSame('250', $this->medications->read($id)['mg']);

		$revert = $apply->revert((int)$doc['batch']['id'], 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame(1, $revert['updated']);
		self::assertSame(['500', null], [$this->medications->read($id)['mg'], $this->medications->read($id)['unit']]);
	}

	/** @return array<string, array{string, string, ?string}> the cell, the value and the unit stored */
	public static function cellsCarryingTheirUnit(): array {
		return [
			'mg' => ['500 mg', '500', 'mg'],
			'micro sign' => ['100 µg', '100', 'mcg'],
			'no space' => ['500mg', '500', 'mg'],
			'per volume, per cc' => ['250 mg/5 cc', '250', 'mg/5 mL'],
			'percent' => ['0,9 %', '0,9', '%'],
			'no unit to take' => ['500', '500', null],
			// Never a guess: neither cell ends in a unit the vocabulary knows.
			'unknown unit' => ['10 mg/2 mL', '10 mg/2 mL', null],
			'a ratio' => ['1:1.000', '1:1.000', null],
		];
	}

	/** @dataProvider cellsCarryingTheirUnit */
	public function testTheImportSplitsAKnownUnitOutOfTheMgCell(string $cell, string $mg, ?string $unit): void {
		$this->import("Código;Producto;Categoría;Mg\nUN-SPLIT;Producto de prueba;Otros;$cell\n");

		$stored = $this->stored('UN-SPLIT');
		self::assertSame([$mg, $unit], [$stored['mg'], $stored['unit']]);
	}

	/** @return array<string, array{string, string, string}> headings, cells, the sentence */
	public static function problemRows(): array {
		$lone = 'Escribe «UI»: una «U» sola se puede leer como un cero.';

		return [
			'a lone U beside the value' => ['Mg;Unidad', '100;U', $lone],
			'a lone U inside Mg' => ['Mg', '100 U', $lone],
			'a unit without a value' => ['Mg;Unidad', ';mg', 'Falta la concentración: escríbela o borra la unidad.'],
			'two units' => ['Mg;Unidad', '500 mg;mcg', 'la celda Mg dice «500 mg» y la celda Unidad «mcg»: deja una sola unidad'],
			'an overlong unit' => ['Mg;Unidad', '1;' . str_repeat('a', 65), 'la celda Unidad pasa de 64 caracteres'],
		];
	}

	/** @dataProvider problemRows */
	public function testAUnitTheImportCannotReadIsAProblemRow(string $headings, string $cells, string $sentence): void {
		$row = $this->stage("Código;Producto;Categoría;$headings\nUN-BAD;Producto de prueba;Otros;$cells\n")['rows'][0];

		self::assertSame(['unsupported', 'invalid', $sentence], [$row['disposition'], $row['status'], $row['notes']]);
	}

	/** @return array<string, array{string, string, string, ?string, ?string}> headings, cells, disposition, value and unit after the Lote */
	public static function planillasOverAStoredUnit(): array {
		return [
			'no Unidad column, same value' => ['Mg', '500', 'unchanged', '500', 'mg'],
			'no Unidad column, same value and unit in Mg' => ['Mg', '500 mg', 'unchanged', '500', 'mg'],
			'no Mg nor Unidad column' => ['Programa', 'Cardiovascular', 'update', '500', 'mg'],
			'the same unit in both cells' => ['Mg;Unidad', '500 mg;mg', 'unchanged', '500', 'mg'],
			'only the unit changes' => ['Unidad', 'g', 'update', '500', 'g'],
			'a unit written another way' => ['Unidad', 'µg', 'update', '500', 'mcg'],
			'a unit at the column width' => ['Unidad', str_repeat('a', 64), 'update', '500', str_repeat('a', 64)],
			'another unit inside Mg' => ['Mg', '500 mcg', 'update', '500', 'mcg'],
			'another value, no unit' => ['Mg', '250', 'update', '250', null],
			'emptied Mg' => ['Mg', '', 'update', null, null],
			'emptied Unidad' => ['Mg;Unidad', '500;', 'update', '500', null],
		];
	}

	/** @dataProvider planillasOverAStoredUnit */
	public function testAPlanillaOverAStoredUnitAndItsUndo(string $headings, string $cells, string $disposition, ?string $mg, ?string $unit): void {
		$this->medication('UN-OVER', ['mg' => '500', 'unit' => 'mg']);
		$apply = Server::get(ApplyService::class);
		// The second row gives the lote something to apply when the first one changes nothing.
		$none = str_repeat(';', substr_count($headings, ';') + 1);
		$doc = $this->stage("Código;Producto;Categoría;$headings\nUN-OVER;Producto de prueba;Otros;$cells\nUN-NEW;Producto nuevo;Otros$none\n");
		self::assertSame($disposition, $doc['rows'][0]['disposition']);

		$apply->apply((int)$doc['batch']['id']);
		$this->created[] = (int)Server::get(MedicationMapper::class)->findByCodigo('UN-NEW')->getId();
		$stored = $this->stored('UN-OVER');
		self::assertSame([$mg, $unit], [$stored['mg'], $stored['unit']]);

		$this->createdBatches[] = (int)$apply->revert((int)$doc['batch']['id'], 'test')['id'];
		$stored = $this->stored('UN-OVER');
		self::assertSame(['500', 'mg'], [$stored['mg'], $stored['unit']]);
	}

	/** A record written before the split may carry the unit inside its value: its own export leaves it alone. */
	public function testAStoredValueCarryingItsUnitReadsUnchanged(): void {
		$this->withoutUnit('UN-KEPT', '500 mg');

		$row = $this->stage("Código;Mg;Unidad\nUN-KEPT;500 mg;\n")['rows'][0];

		self::assertSame('unchanged', $row['disposition']);
	}

	public function testAStoredValueCarryingItsUnitIsSplitWhenTheRowNamesThatUnit(): void {
		$this->withoutUnit('UN-KEPT', '500 mg');
		$doc = $this->stage("Código;Mg;Unidad\nUN-KEPT;500 mg;mg\n");

		Server::get(ApplyService::class)->apply((int)$doc['batch']['id']);

		$stored = $this->stored('UN-KEPT');
		self::assertSame(['500', 'mg'], [$stored['mg'], $stored['unit']]);
	}

	public function testAStoredValueCarryingItsUnitRefusesAnotherUnit(): void {
		$this->withoutUnit('UN-KEPT', '500 mg');

		$row = $this->stage("Código;Mg;Unidad\nUN-KEPT;500 mg;mcg\n")['rows'][0];

		self::assertSame(['unsupported', 'invalid', 'la celda Mg dice «500 mg» y la celda Unidad «mcg»: deja una sola unidad'], [$row['disposition'], $row['status'], $row['notes']]);
	}

	public function testAValueEditedDuringTheReviewLosesItsUnit(): void {
		$id = $this->medication('UN-EDIT', ['mg' => '500', 'unit' => 'mg']);
		$doc = $this->stage("Código;Mg;Programa\nUN-EDIT;500;Cardiovascular\n");
		$this->medications->update($id, ['mg' => '250', 'unit' => 'mcg']);

		Server::get(ApplyService::class)->apply((int)$doc['batch']['id']);

		$stored = $this->stored('UN-EDIT');
		self::assertSame(['500', null], [$stored['mg'], $stored['unit']]);
	}

	public function testTheMigrationAddsTheColumn(): void {
		$this->upgradeColumn('unit', '001500Date20261222020000');

		$id = $this->medication('UN-MIG', ['mg' => '5', 'unit' => 'mg']);
		self::assertSame('mg', $this->medications->read($id)['unit']);
	}
}
