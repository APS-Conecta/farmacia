<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Service;

use OCA\Farmacia\Db\BreastfeedingLevel;
use OCA\Farmacia\Db\BreastfeedingLevelMapper;
use OCA\Farmacia\Db\Category;
use OCA\Farmacia\Db\CategoryMapper;
use OCA\Farmacia\Db\Channel;
use OCA\Farmacia\Db\ChannelMapper;
use OCA\Farmacia\Db\ImportBatch;
use OCA\Farmacia\Db\ImportBatchMapper;
use OCA\Farmacia\Db\ImportRow;
use OCA\Farmacia\Db\ImportRowMapper;
use OCA\Farmacia\Db\Medication;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Exception\InvalidImportException;
use OCA\Farmacia\Service\CsvReader;
use OCA\Farmacia\Service\ImportService;
use OCA\Farmacia\Service\MedicationChildren;
use OCA\Farmacia\Service\MedicationService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The staging's judgement: the disposition each planilla row earns, the
 * status the review triages it by, and the decisions that move a row
 * between them. The mappers are mocked because what has to be OBSERVED
 * here is the judgement itself — which rows land as what, and which
 * refusals fire before anything is written (the VocabularyServiceTest
 * split: the integration suite, ImportStagingTest, proves the other half
 * against a real database).
 */
final class ImportServiceTest extends TestCase {
	private CsvReader&MockObject $csv;
	private CategoryMapper&MockObject $categories;
	private ChannelMapper&MockObject $channels;
	private BreastfeedingLevelMapper&MockObject $levels;
	private MedicationMapper&MockObject $medications;
	private MedicationChildren&MockObject $children;
	private ImportBatchMapper&MockObject $batches;
	private ImportRowMapper&MockObject $rows;
	private ImportService $service;

	/** @var list<ImportRow> the rows the mocked mapper swallowed */
	private array $inserted = [];

	protected function setUp(): void {
		$this->csv = $this->createMock(CsvReader::class);
		$this->categories = $this->createMock(CategoryMapper::class);
		$this->channels = $this->createMock(ChannelMapper::class);
		$this->levels = $this->createMock(BreastfeedingLevelMapper::class);
		$this->medications = $this->createMock(MedicationMapper::class);
		$this->children = $this->createMock(MedicationChildren::class);
		$this->batches = $this->createMock(ImportBatchMapper::class);
		$this->rows = $this->createMock(ImportRowMapper::class);
		$this->service = $this->serviceReading($this->csv);

		// The mapper mocks the transaction and the inserts run through: the
		// service's atomicity contract is exercised for real in ImportStagingTest;
		// what these tests read is the judged entities themselves.
		$this->batches->method('transactionally')->willReturnCallback(
			static fn (callable $write) => $write(),
		);
		$this->batches->method('insert')->willReturnCallback(
			function (ImportBatch $batch) {
				$batch->setId(11);
				return $batch;
			},
		);
		$this->rows->method('insert')->willReturnCallback(
			function (ImportRow $row) {
				$row->setId(count($this->inserted) + 1);
				$this->inserted[] = $row;
				return $row;
			},
		);
	}

	/** The seeded categories and the channels a clinic defined, as indexes — with further channels folded in beside the two the default wires, for the cases whose cell needs a vocabulary as long as the list cap itself.
	 *
	 * @param list<Channel> $channels
	 */
	private function wire(array $channels = []): void {
		$this->categories->method('findAll')->willReturn([
			self::category(1, 'analgesicos_antipireticos_antiinflamatorios', 'Analgésicos / antipiréticos / antiinflamatorios'),
			self::category(2, 'salud_mental_incluye_tto_oh', 'Salud mental (incluye tto OH)'),
			self::category(3, 'otros', 'Otros'),
		]);
		$this->channels->method('findAll')->willReturn(array_merge([
			self::channel(7, 'urgencias', 'URGENCIAS'),
			self::channel(8, 'cecosf', 'CECOSF'),
		], $channels));
	}

	private static function category(int $id, string $slug, string $label): Category {
		$word = new Category();
		$word->setId($id);
		$word->setSlug($slug);
		$word->setLabel($label);
		return $word;
	}

	private static function channel(int $id, string $slug, string $label): Channel {
		$word = new Channel();
		$word->setId($id);
		$word->setSlug($slug);
		$word->setLabel($label);
		return $word;
	}

	/** Distinct channels past the two the default wires: a clinic whose vocabulary grew as long as a list cap case needs. */
	private static function moreChannels(int $count): array {
		return array_map(
			static fn (int $i): Channel => self::channel(100 + $i, "canal_$i", "Canal $i"),
			range(1, $count),
		);
	}

	/** A stored medication the planilla will meet, live by default. */
	private static function medication(string $codigo, bool $retired = false): Medication {
		$medication = new Medication();
		$medication->setId(1);
		$medication->setCodigo($codigo);
		$medication->setProducto('Producto de prueba');
		$medication->setCategoryId(3);
		$medication->setTrazador(false);
		$medication->setRetired($retired);
		$medication->setUpdatedAt(new \DateTime('2026-09-18 10:00:00'));
		return $medication;
	}

	/** The stored side of one medication, as storedByCodigo builds it. */
	private function wireStored(Medication $medication, array $ges = [], array $restrictions = [], array $abastece = []): void {
		$this->medications->method('findAll')->willReturn([$medication]);
		$this->medications->method('findRetired')->willReturn($medication->getRetired() ? [$medication] : []);
		$this->children->method('forIds')->willReturn([(int)$medication->getId() => ['ges' => $ges, 'restricciones' => $restrictions, 'abastece' => $abastece]]);
	}

	/** A stored record a fullCells row matches cell for cell: the sí/no cells are the only ones that can move the disposition. */
	private function wireMatchingStored(): Medication {
		$stored = self::medication('F-001');
		$stored->setProducto('Producto de prueba');
		$stored->setFarmaco('paracetamol');
		$stored->setMg('500');
		$stored->setFdaEmbarazo('B');
		$this->wireStored($stored, [17], ['Solo receta retenida'], [7, 8]);
		return $stored;
	}

	/** One planilla row, as the reader hands it over. */
	private static function readRow(int $line, array $cells): array {
		return ['line' => $line, 'cells' => $cells];
	}

	/** A full row's cells for a new medication. */
	private static function fullCells(string $codigo): array {
		return [
			'codigo' => $codigo,
			'producto' => 'Producto de prueba',
			'farmaco' => 'paracetamol',
			'mg' => '500',
			'categoria' => 'Analgésicos / antipiréticos / antiinflamatorios',
			'trazador' => 'No',
			'ges' => ['17'],
			'restricciones' => ['Solo receta retenida'],
			'abastece' => ['URGENCIAS', 'CECOSF'],
			'fdaEmbarazo' => 'B',
		];
	}

	public function testANewCodigoStagesAsACreate(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$this->csv->method('read')->willReturn([self::readRow(2, self::fullCells('F-009'))]);

		$doc = $this->service->stage('csv', 'planilla.csv', 'tester');

		self::assertSame(1, $doc['batch']['created']);
		self::assertSame('staged', $doc['batch']['state']);
		self::assertSame('tester', $doc['batch']['actor']);

		$row = $doc['rows'][0];
		self::assertSame('create', $row['disposition']);
		self::assertSame('staged', $row['status']);
		self::assertNull($row['notes']);
		self::assertSame(1, $row['payload']['categoryId'], 'the seed-folded label resolved');
		self::assertSame([7, 8], $row['payload']['abasteceIds']);
		self::assertSame([], $row['payload']['pending']);
	}

	public function testAChangedStoredMedicationStagesAsAnUpdate(): void {
		$this->wire();
		$this->wireStored(self::medication('F-001'));
		$cells = self::fullCells('F-001');
		$cells['producto'] = 'Otro nombre';
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame(1, $doc['batch']['updated']);
		self::assertSame('update', $doc['rows'][0]['disposition']);
	}

	public function testAMatchingStoredMedicationStagesAsUnchanged(): void {
		$this->wire();
		$stored = $this->wireMatchingStored();

		$cells = self::fullCells('F-001');
		$cells['categoria'] = 'Otros';
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame(1, $doc['batch']['unchanged']);
		self::assertSame('unchanged', $doc['rows'][0]['disposition'], 'the derived row IS the stored one: a re-import of the export changes nothing');
	}

	public function testANarrowPlanillaRowLeavesTheStoredFieldsAlone(): void {
		$this->wire();
		$this->wireStored(self::medication('F-001'), [17], ['Solo receta retenida'], [7, 8]);
		// A planilla carrying only the código: everything else the stored
		// record already says, the apply must leave untouched.
		$this->csv->method('read')->willReturn([self::readRow(2, ['codigo' => 'F-001'])]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame('unchanged', $doc['rows'][0]['disposition'], 'a column the file does not carry is a field the apply does not touch');
	}

	public static function lactationCells(): array {
		return [
			'accents and case' => [['breastfeedingLevel' => 'PRECAUCION'], 'update', ['breastfeedingLevelId' => 5]],
			'the stored level' => [['breastfeedingLevel' => 'evitar', 'breastfeedingNote' => 'Aviso ficticio'], 'unchanged', ['breastfeedingLevelId' => 4, 'breastfeedingNote' => 'Aviso ficticio']],
			'empty cells clear' => [['breastfeedingLevel' => '', 'breastfeedingNote' => ''], 'update', ['breastfeedingLevelId' => null, 'breastfeedingNote' => null]],
			'no columns' => [[], 'unchanged', []],
		];
	}

	/**
	 * @dataProvider lactationCells
	 */
	public function testALactanciaCellIsMatchedByName(array $cells, string $disposition, array $input): void {
		$this->wireLevels();
		$this->csv->method('read')->willReturn([self::readRow(2, ['codigo' => 'F-001'] + $cells)]);

		$row = $this->service->stage('csv', 'planilla.csv', null)['rows'][0];

		self::assertSame($disposition, $row['disposition']);
		self::assertEquals(['codigo' => 'F-001'] + $input, $this->service->derivedInput($row['payload']));
	}

	/** A dash is not an empty cell: it names no level. */
	public function testAnUnknownNivelDeLactanciaStagesInvalidAndNamesIt(): void {
		$this->wireLevels();
		$this->csv->method('read')->willReturn([
			self::readRow(2, ['codigo' => 'F-001', 'breastfeedingLevel' => 'Quizás']),
			self::readRow(3, ['codigo' => 'F-002', 'producto' => 'Otro', 'categoria' => 'Otros', 'breastfeedingLevel' => '-']),
		]);

		$rows = $this->service->stage('csv', 'planilla.csv', null)['rows'];

		self::assertSame(['invalid', 'invalid'], array_column($rows, 'status'));
		self::assertStringContainsString('el nivel de lactancia «Quizás» no existe', (string)$rows[0]['notes']);
		self::assertStringContainsString('el nivel de lactancia «-» no existe', (string)$rows[1]['notes']);
	}

	/** Two levels, and F-001 stored with the first one and a note. */
	private function wireLevels(): void {
		$this->wire();
		$this->levels->method('findAll')->willReturn(array_map(static function (array $word): BreastfeedingLevel {
			$level = new BreastfeedingLevel();
			$level->setId($word[0]);
			$level->setName($word[1]);
			return $level;
		}, [[4, 'Evitar'], [5, 'Precaución']]));
		$stored = self::medication('F-001');
		$stored->setBreastfeedingLevelId(4);
		$stored->setBreastfeedingNote('Aviso ficticio');
		$this->wireStored($stored);
	}

	private function serviceReading(CsvReader $csv): ImportService {
		return new ImportService(
			$csv, $this->categories, $this->channels, $this->medications,
			$this->children, $this->batches, $this->rows, $this->levels, $this->createMock(MedicationService::class),
		);
	}

	public function testALineShorterThanItsHeadingKeepsTheStoredClinicalSafetyFields(): void {
		$this->wire();
		$stored = self::medication('F-001');
		$stored->setRiesgoColinergicoAm(true);
		$stored->setFdaEmbarazo('D');
		$stored->setAjusteRenal('Evitar si TFG < 30');
		$this->wireStored($stored);
		// The real reader: the case is the path from a short line to the judgement.
		$service = $this->serviceReading(new CsvReader());

		$doc = $service->stage(
			"Código;Producto;Riesgo colinérgico AM;FDA embarazo;Ajuste renal\nF-001;Producto de prueba",
			'planilla.csv',
			null,
		);

		self::assertSame('unchanged', $doc['rows'][0]['disposition'], 'a cell the line never reached is not a clear');
	}

	public function testARetiredRecordIsSkippedWhateverTheRowSays(): void {
		$this->wire();
		$this->wireStored(self::medication('F-001', retired: true));
		$cells = self::fullCells('F-001');
		$cells['producto'] = 'Otro nombre';
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame(1, $doc['batch']['skipped']);
		self::assertSame('skipped', $doc['rows'][0]['disposition']);
		self::assertSame('el registro está retirado: la importación no lo toca', $doc['rows'][0]['notes']);
	}

	public function testARepeatedCodigoStagesTheSecondRowAsDuplicateNamingTheFirstLine(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$this->csv->method('read')->willReturn([
			self::readRow(2, self::fullCells('F-009')),
			self::readRow(3, self::fullCells('F-009')),
		]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame('create', $doc['rows'][0]['disposition']);
		self::assertSame('duplicate', $doc['rows'][1]['disposition']);
		self::assertSame('el código «F-009» ya apareció en la línea 2', $doc['rows'][1]['notes']);
		self::assertSame(1, $doc['batch']['created']);
		self::assertSame(1, $doc['batch']['duplicates']);
	}

	public function testABadFdaCellStagesInvalidUnsupportedWithTheSentence(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$cells = self::fullCells('F-009');
		$cells['fdaEmbarazo'] = 'Q';
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame('unsupported', $doc['rows'][0]['disposition']);
		self::assertSame('invalid', $doc['rows'][0]['status']);
		self::assertStringContainsString('la celda FDA embarazo dice «Q»', (string)$doc['rows'][0]['notes']);
		self::assertSame(1, $doc['batch']['unsupported']);
	}

	/** @return array<string, array{string, string}> a cell the one flag rule cannot read, and the sí/no column it sits in */
	public static function misreadFlagCells(): array {
		return [
			'?' => ['?', 'riesgoColinergicoAm'],
			'-' => ['-', 'trazador'],
			'¿?' => ['¿?', 'riesgoColinergicoAm'],
			'Sí.' => ['Sí.', 'trazador'],
			'¿Sí?' => ['¿Sí?', 'riesgoColinergicoAm'],
			'ill-formed UTF-8' => ["S\xED", 'trazador'],
		];
	}

	/**
	 * The clinical-safety worst case: a Trazador or Riesgo colinérgico AM
	 * cell the one flag rule cannot read — a «?» a pharmacist meant as
	 * unsure, a «-» as no data, a yes with punctuation around it — stages the
	 * review's own sentence and never an update, or applying the lote would
	 * store No and clear the stored Sí the cell did not say. The apply's skip
	 * of an unsupported row is pinned by ApplyServiceTest's
	 * testApplyLeavesTheRowsThatNeverLandAlone.
	 * @dataProvider misreadFlagCells
	 */
	public function testAMisreadFlagCellStagesTheSentenceSoTheLoteNeverClearsAStoredSi(string $cell, string $key): void {
		$this->wire();
		// The stored Sí sits exactly in the column the row misreads, so the
		// flag cell is the only thing that can move the disposition.
		$stored = $this->wireMatchingStored();
		$stored->setTrazador($key === 'trazador');
		$stored->setRiesgoColinergicoAm($key === 'riesgoColinergicoAm');
		$cells = self::fullCells('F-001');
		$cells['categoria'] = 'Otros';
		$cells[$key] = $cell;
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		$column = $key === 'trazador' ? 'Trazador' : 'Riesgo colinérgico AM';
		self::assertSame('unsupported', $doc['rows'][0]['disposition'], 'a cell the flag rule cannot read never lands as an update');
		self::assertSame('invalid', $doc['rows'][0]['status']);
		self::assertSame(
			sprintf('la celda %s dice «%s»: escribe Sí o No', $column, $cell),
			(string)$doc['rows'][0]['notes'],
		);
		self::assertSame(1, $doc['batch']['unsupported']);
	}

	/** @return array<string, array{string, string}> a sí/no payload key, and the refusal sentence its unreadable cell earns */
	public static function misreadFlagCellColumns(): array {
		return [
			'trazador' => ['trazador', 'la celda Trazador dice «?»: escribe Sí o No'],
			'riesgoColinergicoAm' => ['riesgoColinergicoAm', 'la celda Riesgo colinérgico AM dice «?»: escribe Sí o No'],
		];
	}

	/**
	 * The derivation's own refusal, not the stage's: a sí/no cell the one
	 * flag rule cannot read throws the sentence the review stages — never
	 * a No that would clear a stored Sí the cell did not say. No shipped
	 * path reaches the throw (judge() stages such a row unsupported before
	 * it derives); this pins the contract for the phases that call the
	 * derivation next.
	 * @dataProvider misreadFlagCellColumns
	 */
	public function testTheDerivationRefusesAMisreadFlagCellWithTheReviewSentence(string $key, string $sentence): void {
		try {
			$this->service->derivedInput([$key => '?']);
			self::fail('a cell the flag rule cannot read must be refused, not read as No');
		} catch (InvalidImportException $e) {
			self::assertSame($sentence, $e->getMessage());
		}
	}

	/** @return array<string, array{string, bool}> a cell a clinic types, and the flag the one rule reads it as */
	public static function planillaFlagSpellings(): array {
		return [
			'Sí' => ['Sí', true],
			'SI' => ['SI', true],
			'padded sí' => [' sí ', true],
			'1' => ['1', true],
			'true' => ['true', true],
			'No' => ['No', false],
			'no' => ['no', false],
			'0' => ['0', false],
			'false' => ['false', false],
			'empty is no' => ['', false],
		];
	}

	/**
	 * The planilla's sí/no cells read the one flag rule the OCS writes read
	 * (MedicationService::flag): a cell a clinic types the way the API
	 * accepts it stages without a word and means the flag it would mean over
	 * OCS — the stored record carries the opposite flag, so the disposition
	 * is an update exactly when the cell reads as the flag.
	 * @dataProvider planillaFlagSpellings
	 */
	public function testAFlagCellMeansTheFlagItReadsThroughTheOneRule(string $cell, bool $flag): void {
		$this->wire();
		$stored = $this->wireMatchingStored();
		$stored->setTrazador(!$flag);
		$cells = self::fullCells('F-001');
		$cells['categoria'] = 'Otros';
		$cells['trazador'] = $cell;
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertNull($doc['rows'][0]['notes']);
		self::assertSame('update', $doc['rows'][0]['disposition'], 'the cell reads as the flag, against the stored opposite');
	}

	public function testAGesCellBeyondTheColumnStagesInvalidAndTheRestStillStage(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$cells = self::fullCells('F-009');
		$cells['ges'] = ['56912345678']; // a pasted phone number
		$this->csv->method('read')->willReturn([
			self::readRow(2, $cells),
			self::readRow(3, self::fullCells('F-010')),
		]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame('invalid', $doc['rows'][0]['status']);
		self::assertSame('unsupported', $doc['rows'][0]['disposition']);
		self::assertStringContainsString('la celda GES trae «56912345678»: un número de problema GES', (string)$doc['rows'][0]['notes']);
		self::assertSame('staged', $doc['rows'][1]['status']);
		self::assertSame('create', $doc['rows'][1]['disposition']);
		self::assertSame(1, $doc['batch']['unsupported']);
		self::assertSame(1, $doc['batch']['created']);
	}

	public function testTheDerivationDropsWhatIsNotAGesNumber(): void {
		$input = $this->service->derivedInput(['ges' => ['0', '7', '2147483647', '2147483648', 'x']]);

		self::assertSame([7, 2147483647], $input['ges']);
	}

	public function testAGesCellOverTheListCapStagesInvalidAndTheRestStillStages(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$cells = self::fullCells('F-009');
		$cells['ges'] = array_map('strval', range(1, 201)); // one number past the cap the write keeps
		$this->csv->method('read')->willReturn([
			self::readRow(2, $cells),
			self::readRow(3, self::fullCells('F-010')),
		]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame(['unsupported', 'invalid'], [$doc['rows'][0]['disposition'], $doc['rows'][0]['status']]);
		self::assertStringContainsString('la celda GES pasa de 200 números GES', (string)$doc['rows'][0]['notes']);
		self::assertSame(['create', 'staged'], [$doc['rows'][1]['disposition'], $doc['rows'][1]['status']]);
		self::assertSame([1, 1], [$doc['batch']['unsupported'], $doc['batch']['created']]);
	}

	public function testARestrictionCellOverTheListCapStagesInvalid(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$cells = self::fullCells('F-009');
		$cells['restricciones'] = array_map(static fn (int $i): string => "Restricción $i", range(1, 201));
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame(['unsupported', 'invalid'], [$doc['rows'][0]['disposition'], $doc['rows'][0]['status']]);
		self::assertStringContainsString('la celda Restricciones pasa de 200 restricciones', (string)$doc['rows'][0]['notes']);
	}

	public function testAnAbasteceCellOverTheListCapStagesInvalid(): void {
		$this->wire(self::moreChannels(199)); // 201 distinct channels: one past the cap
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$cells = self::fullCells('F-009');
		$cells['abastece'] = array_merge(
			['URGENCIAS', 'CECOSF'],
			array_map(static fn (int $i): string => "Canal $i", range(1, 199)),
		);
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame(['unsupported', 'invalid'], [$doc['rows'][0]['disposition'], $doc['rows'][0]['status']]);
		self::assertStringContainsString('la celda Abastece pasa de 200 canales de abastece', (string)$doc['rows'][0]['notes']);
	}

	public function testAnAbasteceCellOverTheCapWithUnknownLabelsStagesInvalidNotPending(): void {
		$this->wire(self::moreChannels(98)); // 100 matched channels
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$cells = self::fullCells('F-009');
		// The kept list is 100 matched ids plus 101 unknown labels: past the cap,
		// so the row stages invalid instead of waiting on its decisions.
		$cells['abastece'] = array_merge(
			['URGENCIAS', 'CECOSF'],
			array_map(static fn (int $i): string => "Canal $i", range(1, 98)),
			array_map(static fn (int $i): string => "Desconocido $i", range(1, 101)),
		);
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame(['unsupported', 'invalid'], [$doc['rows'][0]['disposition'], $doc['rows'][0]['status']]);
		self::assertStringContainsString('la celda Abastece pasa de 200 canales de abastece', (string)$doc['rows'][0]['notes']);
	}

	public function testCellsAtTheListCapStageAsCreate(): void {
		$this->wire(self::moreChannels(198)); // 200 channels in all
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$cells = self::fullCells('F-009');
		$cells['ges'] = array_map('strval', range(1, 200));
		$cells['restricciones'] = array_map(static fn (int $i): string => "Restricción $i", range(1, 200));
		$cells['abastece'] = array_merge(
			['URGENCIAS', 'CECOSF'],
			array_map(static fn (int $i): string => "Canal $i", range(1, 198)),
		);
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame(['create', 'staged'], [$doc['rows'][0]['disposition'], $doc['rows'][0]['status']], 'the cap admits exactly its own count');
		self::assertNull($doc['rows'][0]['notes']);
		self::assertCount(200, $doc['rows'][0]['payload']['abasteceIds']);
	}

	public function testCellsOverTheCapInPiecesThatDedupeUnderItStillStageAsCreate(): void {
		$this->wire(self::moreChannels(197)); // 199 channels in all
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		// Three rows, one per multi-value cell: 250 pieces that are 199 distinct
		// GES numbers, 250 that are 199 distinct restricciones, 205 labels that
		// are 199 distinct channels — the judge counts what the write keeps.
		$ges = self::fullCells('F-009');
		$ges['ges'] = array_merge(array_map('strval', range(1, 199)), array_map('strval', range(1, 51)));
		$restrictions = self::fullCells('F-010');
		$restrictions['restricciones'] = array_merge(
			array_map(static fn (int $i): string => "Restricción $i", range(1, 199)),
			array_map(static fn (int $i): string => "Restricción $i", range(1, 51)),
		);
		$abastece = self::fullCells('F-011');
		$labels = array_merge(
			['URGENCIAS', 'CECOSF'],
			array_map(static fn (int $i): string => "Canal $i", range(1, 197)),
		);
		$abastece['abastece'] = array_merge($labels, array_slice($labels, 0, 6)); // 205 pieces, 199 distinct
		$this->csv->method('read')->willReturn([
			self::readRow(2, $ges),
			self::readRow(3, $restrictions),
			self::readRow(4, $abastece),
		]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame(['create', 'create', 'create'], array_map(
			static fn (array $row): string => $row['disposition'],
			$doc['rows'],
		), 'the judge counts the values the write keeps, not the pieces the cell holds');
		self::assertSame(3, $doc['batch']['created']);
	}

	public function testAnAbasteceCellAtTheCapWithUnknownLabelsStillStagesForDecision(): void {
		$this->wire(self::moreChannels(98)); // 100 matched channels
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$cells = self::fullCells('F-009');
		// 100 matched ids plus 101 labels that fold to 100 distinct slugs
		// (two spellings of one channel): the kept list is exactly the cap.
		$cells['abastece'] = array_merge(
			['URGENCIAS', 'CECOSF'],
			array_map(static fn (int $i): string => "Canal $i", range(1, 98)),
			array_map(static fn (int $i): string => "Desconocido $i", range(1, 100)),
			['DESCONOCIDO 1'],
		);
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame('create', $doc['rows'][0]['disposition']);
		self::assertSame('unresolved-vocabulary', $doc['rows'][0]['status'], 'at the cap the row still owes its decision');
		self::assertStringNotContainsString('pasa de 200', (string)$doc['rows'][0]['notes']);
	}

	public function testAnOverLongCodigoIsStoredCutToTheColumnWidthAndStagesInvalid(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		// Multibyte, so a byte-wise cut fails; the repeat takes the duplicate branch.
		$this->csv->method('read')->willReturn([
			self::readRow(2, self::fullCells(str_repeat('Á', 200))),
			self::readRow(3, self::fullCells(str_repeat('B', 128))),
			self::readRow(4, self::fullCells(str_repeat('Á', 200))),
		]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame(str_repeat('Á', 128), $this->inserted[0]->getCodigo());
		self::assertSame(str_repeat('Á', 200), json_decode($this->inserted[0]->getPayload(), true)['codigo'], 'the full cell stays in the payload');
		self::assertSame(['unsupported', 'invalid'], [$doc['rows'][0]['disposition'], $doc['rows'][0]['status']]);
		self::assertStringContainsString('la celda Código pasa de 128 caracteres', (string)$doc['rows'][0]['notes']);
		self::assertSame(str_repeat('B', 128), $this->inserted[1]->getCodigo(), 'a código at the column width is stored unchanged');
		self::assertSame('create', $doc['rows'][1]['disposition']);
		self::assertSame(str_repeat('Á', 128), $this->inserted[2]->getCodigo());
		self::assertSame('duplicate', $doc['rows'][2]['disposition']);
		self::assertSame([1, 1], [$doc['batch']['unsupported'], $doc['batch']['created']]);
	}

	public function testAnUnknownCategoryAndChannelSurfaceAsReviewDecisions(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$cells = self::fullCells('F-009');
		$cells['categoria'] = 'Cardiovasculres'; // the typo a person makes
		$cells['abastece'] = ['URGENCIAS', 'SECO'];
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		$row = $doc['rows'][0];
		self::assertSame('create', $row['disposition'], 'provisional: what the apply would do once the review decides');
		self::assertSame('unresolved-vocabulary', $row['status']);
		self::assertSame('Cardiovasculres', $row['payload']['pending']['categoria']);
		self::assertSame(['SECO'], $row['payload']['pending']['abastece']);
		self::assertSame([7], $row['payload']['abasteceIds'], 'the known channel still resolved');
		self::assertStringContainsString('la categoría «Cardiovasculres» no existe', (string)$row['notes']);
		self::assertStringContainsString('el canal «SECO» no existe', (string)$row['notes']);
	}

	public function testACreateFromAPlanillaWithoutACategoriaColumnAsksForTheCategory(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$cells = ['codigo' => 'F-009', 'producto' => 'Producto de prueba'];
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		$this->assertAsksForTheCategory($doc['rows'][0]);
	}

	public function testAStoredCodigoWithAnEmptyCategoriaCellAsksForTheCategory(): void {
		$this->wire();
		$this->wireStored(self::medication('F-001'));
		$cells = self::fullCells('F-001');
		$cells['categoria'] = '';
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		$this->assertAsksForTheCategory($doc['rows'][0]);
	}

	public function testANewCodigoWithABlankCategoriaCellAsksForTheCategory(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$cells = self::fullCells('F-009');
		$cells['categoria'] = '   ';
		$this->csv->method('read')->willReturn([self::readRow(2, $cells)]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		$this->assertAsksForTheCategory($doc['rows'][0]);
	}

	public function testANarrowPlanillaStagesANewCodigoInvalidAndStillUpdatesTheStoredOne(): void {
		$this->wire();
		$this->wireStored(self::medication('F-001'));
		$this->csv->method('read')->willReturn([
			self::readRow(2, ['codigo' => 'NEW-1', 'fdaEmbarazo' => 'C']),
			self::readRow(3, ['codigo' => 'F-001', 'fdaEmbarazo' => 'C']),
			self::readRow(4, ['fdaEmbarazo' => 'C']),
		]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		[$new, $stored, $blank] = $doc['rows'];
		self::assertSame(['unsupported', 'invalid'], [$new['disposition'], $new['status']], 'no review decision can supply a producto');
		self::assertStringContainsString('la fila no trae producto', (string)$new['notes']);
		self::assertSame(['update', 'staged'], [$stored['disposition'], $stored['status']]);
		self::assertSame('la fila no trae código', $blank['notes']);
		self::assertSame([0, 1, 2], [$doc['batch']['created'], $doc['batch']['updated'], $doc['batch']['unsupported']]);
	}

	public function testAnUncleanRestrictionSplitIsFlaggedNotJudgedAnUpdate(): void {
		$this->wire();
		// One stored restriction containing the separator — space-padded, the
		// way a person types it: the planilla cell splits into two on the way
		// back, and the re-split of the stored join is what still matches.
		$this->wireStored(self::medication('F-001'), [], ['solo recetas | controlar stock'], []);
		$this->csv->method('read')->willReturn([self::readRow(2, [
			'codigo' => 'F-001',
			'producto' => 'Producto de prueba',
			'restricciones' => ['solo recetas', 'controlar stock'],
		])]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame('unsupported', $doc['rows'][0]['disposition']);
		self::assertSame('invalid', $doc['rows'][0]['status']);
		self::assertStringContainsString('una restricción guardada contiene «|»', (string)$doc['rows'][0]['notes']);
	}

	public function testARestrictionCellWithALineBreakMatchesItsStoredLine(): void {
		$this->wire();
		$this->wireStored(self::medication('F-001'), [], ['solo con receta'], []);
		$this->csv->method('read')->willReturn([self::readRow(2, [
			'codigo' => 'F-001',
			'producto' => 'Producto de prueba',
			'restricciones' => ["solo\ncon receta"],
		])]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame('unchanged', $doc['rows'][0]['disposition']);
	}

	public function testAStoredRestrictionWithALineBreakAndTheSeparatorIsFlagged(): void {
		$this->wire();
		$this->wireStored(self::medication('F-001'), [], ["solo\ncon receta | en box"], []);
		$this->csv->method('read')->willReturn([self::readRow(2, [
			'codigo' => 'F-001',
			'producto' => 'Producto de prueba',
			'restricciones' => ["solo\ncon receta", 'en box'],
		])]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame('unsupported', $doc['rows'][0]['disposition']);
		self::assertSame('invalid', $doc['rows'][0]['status']);
		self::assertStringContainsString('una restricción guardada contiene «|»', (string)$doc['rows'][0]['notes']);
	}

	public function testAStoredRestrictionWithALineBreakAloneStagesAsAnUpdate(): void {
		$this->wire();
		$this->wireStored(self::medication('F-001'), [], ["solo\ncon receta"], []);
		$this->csv->method('read')->willReturn([self::readRow(2, [
			'codigo' => 'F-001',
			'producto' => 'Producto de prueba',
			'restricciones' => ["solo\ncon receta"],
		])]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertSame('update', $doc['rows'][0]['disposition']);
		self::assertSame('staged', $doc['rows'][0]['status']);
		self::assertStringNotContainsString('«|»', (string)$doc['rows'][0]['notes']);
	}

	public function testDecideResolvesTheCategoryAndMovesTheRowToStaged(): void {
		$this->wire();
		// decide() reads ONE record now (L2-08): the código the row carries
		// resolves or it does not — F-009 is unstored, so it does not.
		$this->medications->method('findByCodigo')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('no'));
		$row = $this->undecidedRow(['categoria' => null]);
		$this->rows->method('find')->willReturn($row);
		$this->batches->method('find')->willReturn($this->stagedBatch());
		$this->categories->method('find')->willReturn(self::category(2, 'salud_mental_incluye_tto_oh', 'Salud mental (incluye tto OH)'));

		$updated = $this->service->decide((int)$row->getId(), ['categoryId' => 2]);

		self::assertSame('staged', $updated['status']);
		self::assertSame('create', $updated['disposition']);
		self::assertSame(2, $updated['payload']['categoryId']);
		self::assertSame([], $updated['payload']['pending']);
		self::assertNull($updated['notes'], 'the decision settled the Categoría: the recomposed note mentions none');
	}

	/** @return array<string, array{string}> the dispositions a row judged against a stored record carries */
	public static function judgedAgainstAStoredRecord(): array {
		return ['update' => ['update'], 'unchanged' => ['unchanged']];
	}

	/** @dataProvider judgedAgainstAStoredRecord */
	public function testDecideKeepsARowJudgedAgainstAVanishedRecordAnUpdate(string $prior): void {
		$this->wire();
		// The stored código was edited after the upload: it no longer resolves.
		$this->medications->method('findByCodigo')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('no'));
		$row = $this->undecidedRow(['categoria' => 'Cardiovasculres']);
		$row->setDisposition($prior);
		$this->rows->method('find')->willReturn($row);
		$this->batches->method('find')->willReturn($this->stagedBatch());
		$this->categories->method('find')->willReturn(self::category(2, 'salud_mental_incluye_tto_oh', 'Salud mental (incluye tto OH)'));

		$updated = $this->service->decide((int)$row->getId(), ['categoryId' => 2]);

		self::assertSame('update', $updated['disposition'], 'a create would land a second medication under the old código');
	}

	public function testDecideReDerivesACreateRowAgainstAHandMadeRecord(): void {
		$this->wire();
		// Someone created F-009 by hand after the upload: the row now meets it.
		$stored = new Medication();
		$stored->setCodigo('F-009');
		$stored->setProducto('Otro nombre');
		$stored->setRetired(false);
		$this->medications->method('findByCodigo')->willReturn($stored);
		$row = $this->undecidedRow(['categoria' => null]);
		$this->rows->method('find')->willReturn($row);
		$this->batches->method('find')->willReturn($this->stagedBatch());
		$this->categories->method('find')->willReturn(self::category(2, 'salud_mental_incluye_tto_oh', 'Salud mental (incluye tto OH)'));

		$updated = $this->service->decide((int)$row->getId(), ['categoryId' => 2]);

		self::assertSame('update', $updated['disposition']);
	}

	public function testDecideCanLeaveAChannelUnassigned(): void {
		$this->wire();
		$this->medications->method('findByCodigo')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('no'));
		$row = $this->undecidedRow(['abastece' => ['SECO']]);
		$this->rows->method('find')->willReturn($row);
		$this->batches->method('find')->willReturn($this->stagedBatch());

		$updated = $this->service->decide((int)$row->getId(), ['abastece' => []]);

		self::assertSame('staged', $updated['status'], '«dejar sin canal» is an answer, not a pending');
		self::assertSame([], $updated['payload']['abasteceIds']);
		self::assertSame([], $updated['payload']['pending']);
	}

	public function testDecideOnAnAppliedBatchIsRefused(): void {
		$this->wire();
		$row = $this->undecidedRow(['categoria' => 'Cardiovasculres']);
		$this->rows->method('find')->willReturn($row);
		$batch = new ImportBatch();
		$batch->setId(11);
		$batch->setState(ImportBatch::STATE_APPLIED);
		$this->batches->method('find')->willReturn($batch);

		try {
			$this->service->decide((int)$row->getId(), ['categoryId' => 1]);
			self::fail('a decision on an applied batch must be refused');
		} catch (InvalidImportException $e) {
			self::assertSame('El lote ya no está en revisión.', $e->getMessage());
		}
	}

	public function testDecideOnADuplicateRowIsRefused(): void {
		$this->wire();
		$row = $this->undecidedRow([]);
		$row->setDisposition('duplicate');
		$this->rows->method('find')->willReturn($row);
		$this->batches->method('find')->willReturn($this->stagedBatch());

		try {
			$this->service->decide((int)$row->getId(), ['categoryId' => 1]);
			self::fail('a duplicate row is not waiting for a decision');
		} catch (InvalidImportException $e) {
			self::assertSame('La fila no espera una decisión.', $e->getMessage());
		}
	}

	public function testDecideRefusesAnUnknownCategoryId(): void {
		$this->wire();
		$row = $this->undecidedRow(['categoria' => 'Cardiovasculres']);
		$this->rows->method('find')->willReturn($row);
		$this->batches->method('find')->willReturn($this->stagedBatch());
		$this->categories->method('find')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('no'));

		try {
			$this->service->decide((int)$row->getId(), ['categoryId' => 999]);
			self::fail('an unknown category id must be refused');
		} catch (InvalidImportException $e) {
			self::assertSame('La categoría 999 no existe.', $e->getMessage());
		}
	}

	public function testDecideRefusesInvalidChannelIdType(): void {
		$this->wire();
		$row = $this->undecidedRow(['abastece' => ['SECO']]);
		$this->rows->method('find')->willReturn($row);
		$this->batches->method('find')->willReturn($this->stagedBatch());

		try {
			$this->service->decide((int)$row->getId(), ['abastece' => ['invalid']]);
			self::fail('a non-numeric channel id must be refused');
		} catch (InvalidImportException $e) {
			self::assertSame('Cada canal de abastece es un número.', $e->getMessage());
		}
	}

	public function testTheEmptyPlanillaIsRefused(): void {
		$this->csv->method('read')->willReturn([]);

		try {
			$this->service->stage('Código;Producto\n', 'planilla.csv', null);
			self::fail('a header-only file stages nothing and must be refused');
		} catch (InvalidImportException $e) {
			self::assertSame('El archivo no tiene filas debajo del encabezado.', $e->getMessage());
		}
	}

	public function testAClashingHeadingRefusalStagesNoLote(): void {
		$this->batches->expects(self::never())->method('insert');
		// The real reader: the case is the path from the clashing headings to
		// the refusal, not the reader's own fold.
		$service = $this->serviceReading(new CsvReader());

		try {
			$service->stage("Código;Fármaco;Fármaco (DCI)\nF-001;paracetamol;\n", 'planilla.csv', null);
			self::fail('two headings for one field must be refused before a lote is staged');
		} catch (InvalidImportException $e) {
			self::assertSame('Las columnas «Fármaco» y «Fármaco (DCI)» son el mismo campo; deja solo una.', $e->getMessage());
		}
	}

	public function testAnActorOverSixtyFourCharactersIsRefusedAndNoLoteIsInserted(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$this->csv->method('read')->willReturn([self::readRow(2, self::fullCells('F-009'))]);
		$this->batches->expects(self::never())->method('insert');

		try {
			$this->service->stage('csv', 'planilla.csv', str_repeat('a', 65));
			self::fail('an actor wider than the lote column must be refused');
		} catch (InvalidImportException $e) {
			self::assertSame('El actor no puede pasar de 64 caracteres.', $e->getMessage());
		}
	}

	/** @return array<string, array{string}> the actors that name no person: an empty string and one of spaces */
	public static function blankActors(): array {
		return ['empty' => [''], 'spaces' => ['   ']];
	}

	/** @dataProvider blankActors */
	public function testABlankActorIsRefusedAndNoLoteIsInserted(string $actor): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$this->csv->method('read')->willReturn([self::readRow(2, self::fullCells('F-009'))]);
		$this->batches->expects(self::never())->method('insert');

		try {
			$this->service->stage('csv', 'planilla.csv', $actor);
			self::fail('a blank actor must be refused before a lote is staged');
		} catch (InvalidImportException $e) {
			self::assertSame('El actor no puede quedar en blanco.', $e->getMessage());
		}
	}

	public function testANonUtf8ActorIsRefusedAndNoLoteIsInserted(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$this->csv->method('read')->willReturn([self::readRow(2, self::fullCells('F-009'))]);
		$this->batches->expects(self::never())->method('insert');
		$actor = "Mar\xEDa";
		self::assertFalse(mb_check_encoding($actor, 'UTF-8'), 'the fixture is Latin-1, not valid UTF-8');

		try {
			$this->service->stage('csv', 'planilla.csv', $actor);
			self::fail('an actor that is not valid UTF-8 must be refused before a lote is staged');
		} catch (InvalidImportException $e) {
			self::assertSame('El actor debe ser texto UTF-8 válido.', $e->getMessage());
		}
	}

	public function testASixtyFourCharacterAccentedActorStagesAsGiven(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$this->csv->method('read')->willReturn([self::readRow(2, self::fullCells('F-009'))]);
		$actor = str_repeat('María ', 10) . 'José';
		self::assertSame(64, mb_strlen($actor));
		self::assertSame(75, strlen($actor), 'the accents make it wider in bytes than in characters');

		$doc = $this->service->stage('csv', 'planilla.csv', $actor);

		self::assertSame($actor, $doc['batch']['actor']);
	}

	public function testANullActorStagesALoteWithNoAuthor(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$this->csv->method('read')->willReturn([self::readRow(2, self::fullCells('F-009'))]);

		$doc = $this->service->stage('csv', 'planilla.csv', null);

		self::assertNull($doc['batch']['actor'], 'a null actor records that nobody was behind the run');
	}

	public function testANonUtf8FileNameStagesScrubbed(): void {
		$this->wire();
		$this->medications->method('findAll')->willReturn([]);
		$this->medications->method('findRetired')->willReturn([]);
		$this->csv->method('read')->willReturn([self::readRow(2, self::fullCells('F-009'))]);
		$filename = "planilla_a\xF1o.csv";
		self::assertFalse(mb_check_encoding($filename, 'UTF-8'), 'the fixture is Latin-1, not valid UTF-8');

		$doc = $this->service->stage('csv', $filename, 'occ');

		self::assertSame('occ', $doc['batch']['actor'], 'the command\'s default actor stages exactly as given');
		self::assertSame('planilla_a?o.csv', $doc['batch']['originalFilename'], 'the lote\'s file-name label is scrubbed to valid UTF-8 on every supported PHP version');
	}

	/** A staged batch, as the review reopens it. */
	private function stagedBatch(): ImportBatch {
		$batch = new ImportBatch();
		$batch->setId(11);
		$batch->setState(ImportBatch::STATE_STAGED);
		return $batch;
	}

	/** A row as the staging left it: in a staged batch, awaiting decisions. */
	private function undecidedRow(array $pending): ImportRow {
		$payload = [
			'codigo' => 'F-009',
			'producto' => 'Producto de prueba',
			'categoryId' => null,
			'abasteceIds' => [],
			'pending' => $pending,
		];
		$row = new ImportRow();
		$row->setId(31);
		$row->setBatchId(11);
		$row->setLineNumber(2);
		$row->setCodigo('F-009');
		$row->setPayload((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
		$row->setDisposition('create');
		$row->setStatus($pending === [] ? 'staged' : 'unresolved-vocabulary');
		return $row;
	}

	/** The staged shape of a row that owes its category decision because it carries no Categoría: a missing column and a cell blank after trim stage the same row — unresolved, pending `categoria` null, and the note that says the fila carries none. */
	private function assertAsksForTheCategory(array $row): void {
		self::assertSame('unresolved-vocabulary', $row['status']);
		self::assertArrayHasKey('categoria', $row['payload']['pending']);
		self::assertNull($row['payload']['pending']['categoria']);
		self::assertSame('la fila no trae Categoría: declárala en la revisión', (string)$row['notes']);
	}
}
