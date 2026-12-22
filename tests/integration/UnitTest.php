<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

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
	private function withoutUnit(string $codigo): int {
		$apply = Server::get(ApplyService::class);
		$doc = $this->stage("Código;Producto;Categoría;Mg\n$codigo;Producto de prueba;Otros;500\n");
		$apply->apply((int)$doc['batch']['id']);
		$id = (int)array_column($this->medications->listAll(), 'id', 'codigo')[$codigo];
		$this->created[] = $id;

		return $id;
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

	public function testTheMigrationAddsTheColumn(): void {
		$this->upgradeColumn('unit', '001500Date20261222020000');

		$id = $this->medication('UN-MIG', ['mg' => '5', 'unit' => 'mg']);
		self::assertSame('mg', $this->medications->read($id)['unit']);
	}
}
