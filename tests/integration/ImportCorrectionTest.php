<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Exception\InvalidImportException;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\CsvReader;
use OCA\Farmacia\Service\ImportService;
use OCA\Farmacia\Service\MedicationService;
use OCP\Server;

/** A row of a Lote under review, corrected and judged again as an upload judges it (#214). */
final class ImportCorrectionTest extends IntegrationTestCase {
	public function testEveryColumnOfAPlanillaCanBeCorrected(): void {
		$row = $this->stage("Código;Producto\nCOR-000;Algo\n")['rows'][0];
		$cells = array_map(static fn (): string => '', array_flip(CsvReader::keys()));
		$cells = array_merge($cells, ['codigo' => 'COR-000', 'producto' => 'Algo', 'categoria' => 'Otros', 'ges' => [], 'restricciones' => [], 'abastece' => []]);

		$corrected = $this->correct($row, $cells);

		foreach (CsvReader::keys() as $key) {
			self::assertArrayHasKey($key, $corrected['payload'], $key);
		}
	}

	public function testARowWithProblemsSaysWhichAndOnceCorrectedMovesToItsGroupWritingNothing(): void {
		$medications = Server::get(MedicationService::class);
		$before = count($medications->listAll());
		$row = $this->stage("Código;Producto;Categoría;Mg;Trazador;GES;Abastece;Lactancia\n"
			. "COR-001;Producto nuevo;Categoría inexistente;500;quizás;siete;CANAL INEXISTENTE;Nunca\n")['rows'][0];

		self::assertSame(
			['abastece', 'breastfeedingLevelId', 'categoryId', 'ges', 'trazador'],
			self::sorted(array_keys($row['payload']['problems'])),
		);

		$half = $this->correct($row, ['categoria' => 'Otros', 'abastece' => [], 'breastfeedingLevel' => '', 'trazador' => 'Sí']);
		self::assertSame(['ges'], array_keys($half['payload']['problems']), 'a row that still has a problem says which');
		self::assertStringContainsString('siete', $half['payload']['problems']['ges']);
		self::assertSame(['unsupported', 'invalid'], [$half['disposition'], $half['status']]);

		foreach ([['mg', ['mg' => '', 'unit' => 'mg']], ['unit', ['unit' => 'U']], ['codigo', ['codigo' => ' ']]] as [$field, $cells]) {
			self::assertArrayHasKey($field, $this->correct($half, ['ges' => ['7']] + $cells)['payload']['problems']);
		}

		$whole = $this->correct($half, ['codigo' => 'COR-001', 'ges' => ['7', ' '], 'mg' => '500', 'unit' => 'µg']);
		self::assertSame(['create', 'staged', null, []], [$whole['disposition'], $whole['status'], $whole['notes'], $whole['payload']['problems']]);
		self::assertSame(['500', 'mcg', ['7']], [$whole['payload']['mg'], $whole['payload']['unit'], $whole['payload']['ges']]);
		self::assertSame($before, count($medications->listAll()), 'nothing is written until the lote is applied');
	}

	public function testAValueThatReadsTwoWaysStaysAProblemUntilTheFormSaysWhich(): void {
		$path = $this->workbook("Código;Producto;Categoría;Mg;Unidad\n"
			. "COR-030;Ambiguo;Categoría inexistente;3.125;mg\n"
			. "COR-031;Escrito;Categoría inexistente;3.125 mg;\n"
			. "COR-032;Número;Otros;5;mg\n");
		try {
			$doc = $this->stage((string)file_get_contents($path), 'corregir.xlsx');
		} finally {
			unlink($path);
		}
		[$ambiguous, $typed, $number] = $doc['rows'];

		$still = $this->correct($ambiguous, ['categoria' => 'Otros']);
		self::assertSame(['mg'], array_keys($still['payload']['problems']));
		$said = $this->correct($still, ['mg' => '3,125']);
		self::assertSame(['create', []], [$said['disposition'], $said['payload']['problems']]);

		// The unit typed with the value already said which, once the cell is split.
		self::assertSame([], $this->correct($typed, ['categoria' => 'Otros'])['payload']['problems']);
		self::assertSame(['mg'], array_keys($this->correct($number, ['mg' => '1.000'])['payload']['problems']));

		Server::get(ApplyService::class)->apply((int)$doc['batch']['id']);
		$this->registerByCodigo('COR-030', 'COR-031');
		self::assertSame('3,125', Server::get(MedicationMapper::class)->findByCodigo('COR-030')->getMg());
	}

	public function testChangingTheCodigoJudgesTheRowsAgainAgainstEachOtherAndTheStoredRecords(): void {
		$this->medication('COR-STORED');
		$retired = $this->medication('COR-RETIRED');
		Server::get(MedicationService::class)->retire($retired);
		$doc = $this->stage("Código;Producto;Categoría\n"
			. "COR-010;Primero;Otros\n"
			. "COR-010;Segundo;Otros\n");
		[$first, $second] = $doc['rows'];
		self::assertSame('duplicate', $second['disposition']);
		self::assertArrayHasKey('codigo', $second['payload']['problems']);

		$moved = $this->correct($first, ['codigo' => 'COR-STORED']);
		self::assertSame('update', $moved['disposition']);
		self::assertSame('producto', $moved['changes'][0]['field']);
		$freed = Server::get(ImportService::class)->review($doc['batch']['id'])['rows'][1];
		self::assertSame(['create', 'staged', null], [$freed['disposition'], $freed['status'], $freed['notes']], 'the second row owns the código now');

		$taken = $this->correct($moved, ['codigo' => 'COR-010'], 3);
		self::assertSame('duplicate', $taken['disposition'], 'the first line owns a repeated código');

		self::assertSame('skipped', $this->correct($taken, ['codigo' => 'COR-RETIRED'])['disposition']);
	}

	public function testOnlyARowOfALoteInReviewTakesACorrectionAndOnlyAsCells(): void {
		$doc = $this->stage("Código;Producto;Categoría\nCOR-020;Algo;Otros\n");
		$import = Server::get(ImportService::class);
		$id = $doc['rows'][0]['id'];

		foreach ([null, 'COR-020', [], ['codigo' => ['COR-020']], ['codigo' => 'COR-020', 'ges' => '7'], ['codigo' => 'COR-020', 'ges' => [7]]] as $cells) {
			try {
				$import->correct($id, $cells);
				self::fail('refused: ' . json_encode($cells));
			} catch (InvalidImportException $e) {
				self::assertSame('La corrección no trae las celdas de la fila.', $e->getMessage());
			}
		}

		Server::get(ApplyService::class)->discard($doc['batch']['id']);
		$this->expectExceptionMessage('El lote ya no está en revisión.');
		$import->correct($id, $doc['rows'][0]['payload']);
	}

	private static function sorted(array $keys): array {
		sort($keys);

		return $keys;
	}
}
