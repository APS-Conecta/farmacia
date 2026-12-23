<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Db\Channel;
use OCA\Farmacia\Db\ChannelMapper;
use OCA\Farmacia\Exception\InvalidMedicationException;
use OCA\Farmacia\Service\MedicationService;
use OCP\Server;

/**
 * The service's write paths against the real database: the camelCase
 * properties must land in the migration's snake_case columns, the child
 * replaces must be transactional with their parent, and the refusals must be
 * refusals. Each refusal test is a reintroduce-the-bug check for its guard.
 */
final class MedicationRoundTripTest extends IntegrationTestCase {
	private MedicationService $service;

	protected function setUp(): void {
		$this->service = Server::get(MedicationService::class);
	}

	public function testCreateStoresTheMedicationAndItsChildren(): void {
		$payload = $this->service->create([
			'codigo' => 'F-100',
			'producto' => 'Paracetamol 500 mg',
			'farmaco' => 'paracetamol',
			'categoryId' => $this->categoryIdBySlug('analgesicos_antipireticos_antiinflamatorios'),
			'ges' => [1, 17],
			'restricciones' => ['Solo receta retenida'],
			'trazador' => true,
		]);
		$this->created[] = (int)$payload['id'];

		self::assertSame('F-100', $payload['codigo']);
		self::assertSame([1, 17], $payload['ges']);
		self::assertSame(['Solo receta retenida'], $payload['restricciones']);
		self::assertSame([], $payload['abastece']);
		self::assertTrue($payload['trazador']);

		$inList = null;
		foreach ($this->service->listAll() as $row) {
			if ($row['id'] === $payload['id']) {
				$inList = $row;
			}
		}
		self::assertNotNull($inList);
		self::assertSame([1, 17], $inList['ges']);
	}

	public function testUpdateReplacesAChildSetWholesale(): void {
		$id = $this->medication('F-101', ['ges' => [1, 17]]);
		$payload = $this->service->update($id, ['ges' => [3]]);
		self::assertSame([3], $payload['ges']);
	}

	public function testAnAbsentChildKeyLeavesThatSetAlone(): void {
		$id = $this->medication('F-102', ['ges' => [1, 17], 'trazador' => true]);
		$payload = $this->service->update($id, ['producto' => 'Otro nombre']);
		self::assertSame('Otro nombre', $payload['producto']);
		self::assertSame([1, 17], $payload['ges']);
		self::assertTrue($payload['trazador']);
	}

	/** The Trazadores page sends the mark alone (#201). */
	public function testTheTrazadorMarkAloneChangesNothingElse(): void {
		$id = $this->medication('F-103', ['farmaco' => 'Sertralina', 'mg' => '50', 'unit' => 'mg', 'ges' => [1, 17], 'restricciones' => ['Solo con receta']]);
		$before = $this->service->read($id);

		foreach ([true, false] as $mark) {
			$after = $this->service->update($id, ['trazador' => $mark]);
			self::assertSame($mark, $after['trazador']);
			$unchanged = ['trazador' => 0, 'updatedAt' => 0, 'updatedBy' => 0];
			self::assertSame(array_diff_key($before, $unchanged), array_diff_key($after, $unchanged));
		}
	}

	/** @return array<string, array{mixed, bool}> */
	public static function flagSpellings(): array {
		return [
			'string false' => ['false', false],
			'string no' => ['no', false],
			'string 0' => ['0', false],
			'empty string' => ['', false],
			'null' => [null, false],
			'bool false' => [false, false],
			'int 0' => [0, false],
			'string true' => ['true', true],
			'string 1' => ['1', true],
			'string Sí' => ['Sí', true],
			'padded TRUE' => [' TRUE ', true],
			'bool true' => [true, true],
			'int 1' => [1, true],
		];
	}

	/** @dataProvider flagSpellings */
	public function testAFlagReadsTheAcceptedSpellings(mixed $given, bool $expected): void {
		$id = $this->medication('F-flag-' . $this->dataName(), ['trazador' => !$expected, 'riesgoColinergicoAm' => !$expected]);
		$payload = $this->service->update($id, ['trazador' => $given, 'riesgoColinergicoAm' => $given]);
		foreach ([$payload, $this->service->read($id)] as $stored) {
			self::assertSame($expected, $stored['trazador']);
			self::assertSame($expected, $stored['riesgoColinergicoAm']);
		}
	}

	/** @return array<string, array{mixed}> */
	public static function flagsOutsideTheSpellings(): array {
		return [
			'maybe' => ['maybe'],
			'string 2' => ['2'],
			'array' => [['1']],
			'Latin-1 Sí' => ["S\xED"],
		];
	}

	/** @dataProvider flagsOutsideTheSpellings */
	public function testAFlagOutsideTheSpellingsIsRefusedAndNothingIsWritten(mixed $given): void {
		$id = $this->medication('F-flag-refused-' . $this->dataName(), ['riesgoColinergicoAm' => true]);
		try {
			$this->service->update($id, ['riesgoColinergicoAm' => $given]);
			self::fail('a flag outside the accepted spellings must be refused');
		} catch (InvalidMedicationException $e) {
			self::assertSame('El riesgo colinérgico AM debe ser sí o no.', $e->getMessage());
		}
		self::assertTrue($this->service->read($id)['riesgoColinergicoAm']);
	}

	/** @return array<string, array{string, mixed, string}> field, the value sent, the refusal sentence naming it */
	public static function nonScalarTextProvider(): array {
		return [
			'codigo, an array' => ['codigo', ['F-200'], 'El código tiene que ser un texto.'],
			'codigo, an object' => ['codigo', (object)['codigo' => 'F-200'], 'El código tiene que ser un texto.'],
			'producto, an array' => ['producto', ['Producto'], 'El producto tiene que ser un texto.'],
		];
	}

	/**
	 * The typed-input refusal the write path owes its writer: a non-scalar
	 * where a text is expected must be refused before any cast, because the
	 * bare `(string)` stored the literal «Array» with a 201 and on an object
	 * it is a fatal.
	 * @dataProvider nonScalarTextProvider
	 */
	public function testANonScalarTextIsRefusedAndNothingIsStored(string $field, mixed $given, string $sentence): void {
		$input = [
			'codigo' => 'F-201',
			'producto' => 'Producto',
			'categoryId' => $this->categoryIdBySlug('otros'),
		];
		$input[$field] = $given;
		try {
			$this->service->create($input);
			self::fail("a {$field} that is not a scalar must be refused");
		} catch (InvalidMedicationException $e) {
			self::assertSame($sentence, $e->getMessage());
		} finally {
			$this->assertRefusedCreateWritesNothing('Array', 'F-201');
		}
	}

	/**
	 * Guard, not the red proof: create() already writes inside a
	 * transaction, so a refusal must leave no row behind.
	 */
	private function assertRefusedCreateWritesNothing(string ...$codigos): void {
		$leaked = array_values(array_filter($this->service->listAll(), static fn ($r): bool => in_array($r['codigo'], $codigos, true)));
		$this->created = array_merge($this->created, array_column($leaked, 'id'));
		self::assertSame([], $leaked, 'a refused create must write nothing');
	}

	/** @return array<string, array{string, string}> field, the refusal sentence naming it */
	public static function optionalTextFieldsProvider(): array {
		return [
			'farmaco' => ['farmaco', 'El fármaco (DCI) tiene que ser un texto.'],
			'mg' => ['mg', 'La concentración tiene que ser un texto.'],
			'presentacion' => ['presentacion', 'La presentación tiene que ser un texto.'],
			'programa' => ['programa', 'El programa tiene que ser un texto.'],
			'indicacion' => ['indicacion', 'La indicación tiene que ser un texto.'],
			'dosificacion' => ['dosificacion', 'La dosificación tiene que ser un texto.'],
			'precauciones' => ['precauciones', 'Las precauciones tiene que ser un texto.'],
			'observaciones' => ['observaciones', 'Las observaciones tiene que ser un texto.'],
			'ajusteRenal' => ['ajusteRenal', 'El ajuste renal tiene que ser un texto.'],
		];
	}

	/** @dataProvider optionalTextFieldsProvider */
	public function testAnArrayForAnOptionalTextIsRefusedAndNothingIsWritten(string $key, string $sentence): void {
		$id = $this->medication('F-text-' . $this->dataName());
		try {
			$this->service->update($id, [$key => ['X']]);
			self::fail("an optional text sent as an array must be refused: {$key}");
		} catch (InvalidMedicationException $e) {
			self::assertSame($sentence, $e->getMessage());
		}
		self::assertNull($this->service->read($id)[$key], 'a refused update must write nothing');
	}

	public function testANullOptionalTextReadsAsAbsentAndAnIntAsItsText(): void {
		// The gate's other edge: null reads as the empty text (absent) and a
		// scalar keeps its cast, so neither answers a refusal.
		$id = $this->medication('F-text-scalar', ['farmaco' => 'paracetamol']);

		$payload = $this->service->update($id, ['farmaco' => null, 'mg' => 500, 'unit' => 'mg']);

		self::assertSame([null, '500'], [$payload['farmaco'], $payload['mg']]);
		self::assertSame([null, '500'], [$this->service->read($id)['farmaco'], $this->service->read($id)['mg']]);
	}

	public function testAnArrayForFdaEmbarazoIsRefusedWithoutAWarning(): void {
		$id = $this->medication('F-fda-array');
		// The gate must run before any cast: the bare one refused the value
		// only after PHP had raised «Array to string conversion».
		$warning = null;
		set_error_handler(static function (int $level, string $message) use (&$warning): bool {
			$warning ??= $message;
			return true;
		}, E_WARNING);
		try {
			$this->service->update($id, ['fdaEmbarazo' => ['A']]);
			self::fail('fdaEmbarazo sent as an array must be refused');
		} catch (InvalidMedicationException $e) {
			self::assertSame('La categoría FDA tiene que ser un texto.', $e->getMessage());
		} finally {
			restore_error_handler();
		}
		self::assertNull($warning, 'the refusal must cost no PHP warning');
		self::assertNull($this->service->read($id)['fdaEmbarazo'], 'a refused update must write nothing');
	}

	public function testASaveThatChangesNothingDoesNotStampUpdatedAt(): void {
		$id = $this->medication('F-103', ['ges' => [1]]);
		$first = $this->service->update($id, ['ges' => [1]]);

		sleep(1);

		$noOp = $this->service->update($id, ['ges' => [1]]);

		self::assertSame($first['updatedAt'], $noOp['updatedAt'], 'a save that changes nothing must not move updated_at');
	}

	public function testARetiredMedicationKeepsItsChildrenOffTheArsenal(): void {
		$id = $this->medication('F-104', ['ges' => [17]]);

		$payload = $this->service->retire($id);

		self::assertTrue($payload['retired']);
		self::assertSame([17], $payload['ges'], 'retirement is not destruction: the children stay attached');

		foreach ($this->service->listAll() as $row) {
			self::assertNotSame($id, $row['id']);
		}
		$retired = $this->service->listRetired();
		self::assertContains($id, array_map(static fn ($r): int => $r['id'], $retired));
		$found = array_values(array_filter($retired, static fn ($r): bool => $r['id'] === $id))[0] ?? null;
		self::assertNotNull($found);
		self::assertSame([17], $found['ges']);
	}

	public function testRestoreBringsTheRecordBack(): void {
		$id = $this->medication('F-105');
		$this->service->retire($id);

		$payload = $this->service->restore($id);

		self::assertFalse($payload['retired']);
		$ids = array_map(static fn ($r): int => $r['id'], $this->service->listAll());
		self::assertContains($id, $ids);
	}

	public function testADuplicateCodigoIsRefusedWithTheCodigoNamed(): void {
		$this->medication('F-106');

		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('El código «F-106» ya existe.');
		$this->service->create([
			'codigo' => 'F-106',
			'producto' => 'Otro producto',
			'categoryId' => $this->categoryIdBySlug('otros'),
		]);
	}

	public function testARetiredRecordRefusesEdits(): void {
		$id = $this->medication('F-107');
		$this->service->retire($id);

		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('El registro está retirado. Restáuralo antes de editarlo.');
		$this->service->update($id, ['producto' => 'Edición invisible']);
	}

	public function testRetiringTwiceIsRefused(): void {
		$id = $this->medication('F-108');
		$this->service->retire($id);

		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('El registro ya estaba retirado.');
		$this->service->retire($id);
	}

	public function testRestoringSomethingLiveIsRefused(): void {
		$id = $this->medication('F-109');

		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('El registro no está retirado.');
		$this->service->restore($id);
	}

	public function testAnUnknownCategoryIsRefused(): void {
		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('La categoría 999999 no existe.');
		$this->service->create([
			'codigo' => 'F-110',
			'producto' => 'Producto',
			'categoryId' => 999999,
		]);
	}

	public function testAnUpdateToAnUnknownCategoryIsRefused(): void {
		$id = $this->medication('F-110-2');

		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('La categoría 999998 no existe.');
		$this->service->update($id, ['categoryId' => 999998]);
	}

	public function testAnInvalidFdaCategoryIsRefused(): void {
		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('La categoría FDA debe ser A, B, C, D o X (o vacía, para sin dato).');
		$this->service->create([
			'codigo' => 'F-111',
			'producto' => 'Producto',
			'categoryId' => $this->categoryIdBySlug('otros'),
			'fdaEmbarazo' => 'Q',
		]);
	}

	public function testAnUnknownChannelIsRefused(): void {
		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('El canal de abastece 999 no existe.');
		$this->service->create([
			'codigo' => 'F-112',
			'producto' => 'Producto',
			'categoryId' => $this->categoryIdBySlug('otros'),
			'abastece' => [999],
		]);
	}

	public function testAnUpdateToAnUnknownChannelIsRefused(): void {
		$id = $this->medication('F-112-2');

		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('El canal de abastece 998 no existe.');
		$this->service->update($id, ['abastece' => [998]]);
	}

	public function testANonNumericCategoryIsRefused(): void {
		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('La categoría tiene que ser un número.');
		$this->service->create([
			'codigo' => 'F-118',
			'producto' => 'Producto',
			'categoryId' => ['7'],
		]);
	}

	public function testANonNumericChannelIdIsRefused(): void {
		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('Cada canal de abastece es un número.');
		$this->service->create([
			'codigo' => 'F-119',
			'producto' => 'Producto',
			'categoryId' => $this->categoryIdBySlug('otros'),
			'abastece' => ['URGENCIAS'],
		]);
	}

	public function testAChannelListPastTheCapIsRefused(): void {
		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('Una lista no puede pasar de 200 canales de abastece.');
		$this->service->create([
			'codigo' => 'F-120',
			'producto' => 'Producto',
			'categoryId' => $this->categoryIdBySlug('otros'),
			'abastece' => range(1, 201),
		]);
	}

	public function testAGesListDedupesRatherThanRefusing(): void {
		$payload = $this->service->create([
			'codigo' => 'F-113',
			'producto' => 'Producto',
			'categoryId' => $this->categoryIdBySlug('otros'),
			'ges' => [1, 1, 2],
		]);
		$this->created[] = (int)$payload['id'];

		self::assertSame([1, 2], $payload['ges']);
	}

	/** @return array<string, array{int|string}> */
	public static function gesBeyondTheColumnProvider(): array {
		return [
			'one past the column' => ['2147483648'],
			'a typed string' => ['3000000000'],
			'an int' => [3000000000],
			'past PHP_INT_MAX' => ['9999999999999999999999999'],
		];
	}

	/** @dataProvider gesBeyondTheColumnProvider */
	public function testAGesNumberBeyondTheColumnIsRefused(int|string $number): void {
		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage(sprintf('El número GES «%s» no es un número de problema GES.', $number));
		try {
			$this->service->create([
				'codigo' => 'F-115',
				'producto' => 'Producto',
				'categoryId' => $this->categoryIdBySlug('otros'),
				'ges' => [$number],
			]);
		} finally {
			$this->assertRefusedCreateWritesNothing('F-115');
		}
	}

	public function testTheLargestGesNumberTheColumnHoldsRoundTrips(): void {
		$payload = $this->service->create([
			'codigo' => 'F-116',
			'producto' => 'Producto',
			'categoryId' => $this->categoryIdBySlug('otros'),
			'ges' => ['2147483647'],
		]);
		$this->created[] = (int)$payload['id'];

		self::assertSame([2147483647], $payload['ges']);
		self::assertSame([2147483647], $this->service->read((int)$payload['id'])['ges']);
	}

	public function testARealChannelAssignmentRoundTrips(): void {
		$channel = new Channel();
		$channel->setSlug('urgencias-test');
		$channel->setLabel('URGENCIAS (prueba)');
		$channel = Server::get(ChannelMapper::class)->insert($channel);
		$this->createdChannels[] = (int)$channel->getId();

		$payload = $this->service->create([
			'codigo' => 'F-114',
			'producto' => 'Producto',
			'categoryId' => $this->categoryIdBySlug('otros'),
			'abastece' => [(int)$channel->getId()],
		]);
		$this->created[] = (int)$payload['id'];

		self::assertSame([(int)$channel->getId()], $payload['abastece']);
	}

	public static function blankListProvider(): array {
		return [['ges', ''], ['ges', null], ['ges', '  '], ['restricciones', ''], ['abastece', '']];
	}
	/** @dataProvider blankListProvider */
	public function testABlankListValueClearsThatList(string $key, ?string $blank): void {
		$id = $this->medication('F-115', ['ges' => [1, 17], 'restricciones' => ['Solo receta retenida']]);
		self::assertSame([[], []], [$this->service->update($id, [$key => $blank])[$key], $this->service->read($id)[$key]]);
	}

	public static function singleValueListProvider(): array {
		return [['ges', '5'], ['ges', 5], ['restricciones', 'Solo receta retenida'], ['abastece', '3']];
	}
	/** @dataProvider singleValueListProvider */
	public function testASingleValueListIsRefusedAndNothingIsWritten(string $key, int|string $single): void {
		$id = $this->medication('F-116', ['ges' => [1, 17]]);
		try {
			$this->service->update($id, ['producto' => 'Cambiado', $key => $single]);
			self::fail("a single «{$key}» value must be refused");
		} catch (InvalidMedicationException $e) {
			self::assertStringContainsString("«{$key}[]=»", $e->getMessage());
		}
		$stored = $this->service->read($id);
		self::assertSame(['Producto de prueba', [1, 17]], [$stored['producto'], $stored['ges']]);
	}

	public function testCreateReadsBlankListsAsEmpty(): void {
		$stored = $this->service->read($this->medication('F-117', ['ges' => '', 'restricciones' => '', 'abastece' => '']));
		self::assertSame([[], [], []], [$stored['ges'], $stored['restricciones'], $stored['abastece']]);
	}

	public function testTheBreastfeedingLevelAndNoteAreStoredAndServedByName(): void {
		$id = $this->medication('BF-001');
		self::assertNull($this->service->read($id)['breastfeedingLevel'], 'a Medicamento starts at «Sin dato»');

		// The level alone, so a save that changes only it is written.
		$this->service->update($id, ['breastfeedingLevelId' => $this->levelId('Precaución')]);
		$this->service->update($id, ['breastfeedingNote' => 'Aviso ficticio']);
		$stored = $this->service->read($id);
		self::assertSame(['Precaución', 'Aviso ficticio'], [$stored['breastfeedingLevel'], $stored['breastfeedingNote']]);

		$this->service->update($id, ['breastfeedingLevelId' => null]);
		self::assertNull($this->service->read($id)['breastfeedingLevel']);

		// A form-encoded id and its blank.
		$this->service->update($id, ['breastfeedingLevelId' => (string)$this->levelId('Evitar')]);
		self::assertSame('Evitar', $this->service->read($id)['breastfeedingLevel']);
		$this->service->update($id, ['breastfeedingLevelId' => '']);
		self::assertNull($this->service->read($id)['breastfeedingLevel']);

		$this->expectExceptionMessage('El nivel de lactancia 999999 no existe.');
		$this->service->update($id, ['breastfeedingLevelId' => 999999]);
	}

	public function testAnUnknownBreastfeedingLevelIsRefused(): void {
		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('El nivel de lactancia 999999 no existe.');

		$this->medication('BF-002', ['breastfeedingLevelId' => 999999]);
	}

	public function testABreastfeedingLevelThatIsNotANumberIsRefused(): void {
		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('El nivel de lactancia tiene que ser un número.');

		$this->medication('BF-003', ['breastfeedingLevelId' => ['1']]);
	}

	public function testTheMigrationAddsTheBreastfeedingColumnsAndEveryRecordStartsWithoutData(): void {
		$id = $this->medication('BF-MIG');

		$this->upgradeColumn('breastfeeding_level_id', '001600Date20261223010000');
		$this->upgradeColumn('breastfeeding_note', '001600Date20261223010000');

		$stored = $this->service->read($id);
		self::assertSame([null, null], [$stored['breastfeedingLevel'], $stored['breastfeedingNote']]);
	}

	public function testTheMigrationAddsThePregnancyNoteColumn(): void {
		$this->upgradeColumn('pregnancy_note', '001600Date20261223000000');

		$id = $this->medication('PN-MIG', ['pregnancyNote' => 'Nota ficticia']);
		self::assertSame('Nota ficticia', $this->service->read($id)['pregnancyNote']);
	}
}
