<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Db\MedicationRestrictionMapper;
use OCA\Farmacia\Exception\InvalidImportException;
use OCA\Farmacia\Exception\InvalidMedicationException;
use OCA\Farmacia\Exception\InvalidVocabularyException;
use OCA\Farmacia\Service\CsvReader;
use OCA\Farmacia\Service\ExportService;
use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\VocabularyService;
use OCP\Server;
use ZipArchive;

/**
 * The round-trip pair's proof: the export re-imported reads unchanged, row
 * for row, against real PostgreSQL — reader, judge and writer in one pass,
 * which is the only place the promise can be tested (a unit can mock the
 * service, and then it is the mock that round-trips).
 *
 * The honest boundaries get their own tests rather than being quietly
 * excluded from the set: a stored restriction carrying the planilla's
 * separator, and a renamed vocabulary word, both resurface in the review as
 * decisions — the designed safety net, not silent data loss — and a retired
 * medication is absent from the export entirely, for the reason the service
 * states. The empty-arsenal test doubles as the leak canary: it fails if
 * any earlier integration test's rows survived its own cleanup.
 */
final class RoundTripTest extends IntegrationTestCase {
	private ExportService $exports;

	protected function setUp(): void {
		$this->exports = Server::get(ExportService::class);
	}

	/** @return iterable<string, array{string, string}> the format asked for and the file's media type */
	public static function formats(): iterable {
		yield 'csv' => ['csv', 'text/csv; charset=utf-8'];
		yield 'xlsx' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
	}

	/** @dataProvider formats */
	public function testTheListReimportedReadsUnchanged(string $format, string $mime): void {
		$channel = $this->channel('Canal de prueba');
		$this->medication('RT-001', [
			'producto' => 'Paracetamol 500 mg comprimidos',
			'farmaco' => 'paracetamol',
			'mg' => '500',
			'unit' => 'mg',
			'ges' => [1, 17],
			'restricciones' => ['Solo receta retenida'],
			'abastece' => [$channel],
			'fdaEmbarazo' => 'B',
			'pregnancyNote' => 'Nota ficticia junto a la letra',
			'breastfeedingLevelId' => $this->levelId('Precaución'),
			'breastfeedingNote' => 'Aviso ficticio',
			'trazador' => true,
		]);
		$this->medication('RT-002', [
			'producto' => 'Enalapril 10 mg comprimidos',
			'ajusteRenal' => 'Reducir dosis en insuficiencia renal',
			'pregnancyNote' => 'Nota ficticia sin letra',
			'breastfeedingNote' => 'Aviso ficticio sin nivel',
		]);
		// A value without its unit, as an import leaves one.
		$this->created[] = (int)Server::get(MedicationService::class)->create([
			'codigo' => 'RT-003',
			'producto' => 'Sin unidad',
			'categoryId' => $this->categoryIdBySlug('otros'),
			'mg' => '500',
		], fromPlanilla: true)['id'];

		// What a spreadsheet would rewrite: zeros, a ratio, a dot decimal and a formula.
		$this->medication('00042', ['mg' => '1:1.000', 'unit' => 'dilución', 'observaciones' => '=1+1']);
		$this->medication('RT-004', ['mg' => '2.5', 'unit' => 'mg']);

		$file = $this->exports->export($format);
		self::assertSame($mime, $file['mime']);
		self::assertMatchesRegularExpression('/^farmacia-\d{4}-\d{2}-\d{2}\.' . $format . '$/', $file['filename']);

		$review = $this->stage($file['body'], $file['filename']);

		self::assertSame(5, $review['batch']['unchanged'], 'every exported row reads unchanged against the list it came from');
		self::assertSame(
			0,
			$review['batch']['created'] + $review['batch']['updated']
				+ $review['batch']['skipped'] + $review['batch']['duplicates'] + $review['batch']['unsupported'],
		);
		foreach ($review['rows'] as $row) {
			self::assertSame('unchanged', $row['disposition']);
			self::assertSame('staged', $row['status']);
			self::assertNull($row['notes']);
		}
		$cells = array_column(array_column($review['rows'], 'payload'), null, 'codigo');
		self::assertSame(['1:1.000', '=1+1'], [$cells['00042']['mg'], $cells['00042']['observaciones']]);
		self::assertSame('2.5', $cells['RT-004']['mg']);
		self::assertSame('Precaución', $cells['RT-001']['breastfeedingLevel']);
		self::assertSame('Aviso ficticio sin nivel', $cells['RT-002']['breastfeedingNote']);
	}

	public function testTheWorkbookHoldsTextCellsAndNoFormula(): void {
		$this->medication('00042', ['mg' => '1:1.000', 'unit' => 'dilución', 'observaciones' => '=1+1']);

		$path = (string)tempnam(sys_get_temp_dir(), 'farmacia');
		file_put_contents($path, $this->exports->export('xlsx')['body']);
		$zip = new \ZipArchive();
		$zip->open($path);
		$sheet = (string)$zip->getFromName('xl/worksheets/sheet1.xml');
		$zip->close();
		unlink($path);

		self::assertStringNotContainsString('<f', $sheet);
		self::assertSame(preg_match_all('/<c /', $sheet), preg_match_all('/<c r="[A-Z]+\d+" t="inlineStr">/', $sheet));
		foreach (['00042', '1:1.000', '=1+1'] as $text) {
			self::assertStringContainsString('>' . $text . '</t>', $sheet);
		}
	}

	public function testARestrictionCarryingTheSeparatorSurfacesForReview(): void {
		// L2-13 made the write door refuse this record, so it can only exist
		// as legacy data — written before the refusal did. Planted through
		// the mapper, which is what a row that predates the guard is: the
		// review-surface detection stays for exactly these.
		$mapper = Server::get(MedicationMapper::class);
		$entity = new \OCA\Farmacia\Db\Medication();
		$entity->setCodigo('RT-S1');
		$entity->setProducto('Restricción legada');
		$entity->setCategoryId($this->categoryIdBySlug('otros'));
		$entity = $mapper->insert($entity);
		$this->created[] = (int)$entity->getId();
		Server::get(MedicationRestrictionMapper::class)->replaceFor(
			(int)$entity->getId(),
			['Solo receta retenida', 'Visita | firma'],
		);

		$review = $this->stage($this->exports->export()['body'], 'export.csv');

		self::assertSame(1, $review['batch']['unsupported']);
		self::assertSame('invalid', $review['rows'][0]['status']);
		self::assertStringContainsString(
			'el separador de la planilla',
			(string)$review['rows'][0]['notes'],
			'the S7 judge anticipated exactly this file; the sentence names the fix, not the person re-typing the restriction',
		);
	}

	public function testARenamedCategorySurfacesAsADecisionNotSilentData(): void {
		// A word this test owns, never a seed row: renaming a seed category
		// would outlive the cleanup and poison every later run — the
		// exactly-16 lesson, one door down.
		$added = Server::get(VocabularyService::class)->addCategory('Renombrable');
		$categoryId = null;
		foreach ($added as $word) {
			if ($word['slug'] === 'renombrable') {
				$categoryId = $word['id'];
				$this->createdCategories[] = $word['id'];
			}
		}
		self::assertNotNull($categoryId, 'the word was created');

		$this->medication('RT-C1', ['producto' => 'Con categoría renombrada', 'categoryId' => $categoryId]);
		Server::get(VocabularyService::class)->renameCategory('renombrable', 'Nuevo nombre');

		$review = $this->stage($this->exports->export()['body'], 'export.csv');

		self::assertSame('unresolved-vocabulary', $review['rows'][0]['status']);
		self::assertStringContainsString(
			'«Nuevo nombre»',
			(string)$review['rows'][0]['notes'],
			'the export writes the label, the import folds it, and the kept slug no longer answers — the review settles it',
		);
	}

	public function testARenameOntoAnotherWordsNameIsRefusedSoTheRoundTripCannotMisroute(): void {
		// The word this test owns takes the seed's name, never the reverse:
		// a renamed seed row would outlive the cleanup.
		$vocabulary = Server::get(VocabularyService::class);
		foreach ($vocabulary->addCategory('Antibióticos orales') as $word) {
			if ($word['slug'] === 'antibioticos_orales') {
				$this->createdCategories[] = $word['id'];
			}
		}

		try {
			$vocabulary->renameCategory('antibioticos_orales', 'Antimicrobianos');
			self::fail('the import would file this word\'s medications under the seed\'s «Antimicrobianos», with nothing to review');
		} catch (InvalidVocabularyException $e) {
			self::assertSame('Ya existe una categoría con ese nombre.', $e->getMessage());
		}

		$list = $vocabulary->categories();
		self::assertSame('Antibióticos orales', array_column($list, 'label', 'slug')['antibioticos_orales']);
		self::assertSame(1, array_count_values(array_column($list, 'label'))['Antimicrobianos'] ?? 0);
	}

	public function testARetiredMedicationIsNotInTheExport(): void {
		$this->medication('RT-L1', ['producto' => 'Vivo']);
		$retired = $this->medication('RT-R1', ['producto' => 'Retirado']);
		Server::get(MedicationService::class)->retire($retired);

		$review = $this->stage($this->exports->export()['body'], 'export.csv');

		self::assertSame(
			['RT-L1'],
			array_map(static fn (array $row): string => $row['codigo'], $review['rows']),
			'the retired record left the arsenal, and the export is the arsenal',
		);
		self::assertSame(1, $review['batch']['unchanged']);
	}

	public function testAnEmptyArsenalExportsAHeadingsOnlyPlanillaTheImportRefuses(): void {
		$file = $this->exports->export();

		self::assertSame(
			[],
			(new CsvReader())->read($file['body']),
			'the export is the heading: the columns are the contract, with or without rows',
		);

		// Nothing to review, so nothing to stage — the S7 refusal, met from
		// the other direction. Also the leak canary: any row here means an
		// earlier test's cleanup failed.
		$this->expectException(InvalidImportException::class);
		$this->expectExceptionMessageMatches('/no tiene filas/');
		$this->stage($file['body']);
	}

	/**
	 * L2-13: the write door used to accept what the round-trip cannot
	 * carry — a stored «|» restriction staged as unsupported at the NEXT
	 * import's review, discovered far from where it was typed. The refusal
	 * is MedicationService::restrictionList's, with cleanLabel's own
	 * sentence for the field it names.
	 */
	public function testARestrictionCarryingTheSeparatorIsRefusedAtWriteTime(): void {
		$this->expectException(InvalidMedicationException::class);
		$this->expectExceptionMessage('no puede contener «|»');

		Server::get(MedicationService::class)->create([
			'codigo' => 'SEP-1',
			'producto' => 'Separador',
			'categoryId' => $this->categoryIdBySlug('analgesicos_antipireticos_antiinflamatorios'),
			'restricciones' => ['receta | retención'],
		]);
	}

	/** A channel through the real vocabulary, registered for cleanup. */
	private function channel(string $label): int {
		foreach (Server::get(VocabularyService::class)->addChannel($label) as $word) {
			if ($word['label'] === $label) {
				$this->createdChannels[] = $word['id'];
				return $word['id'];
			}
		}

		self::fail("the channel \"$label\" was not created");
	}

	public function testAFilledTemplateKeepsTheZerosOfItsCodigo(): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'farmacia');
		try {
			file_put_contents($path, $this->exports->template()['body']);
			$zip = new ZipArchive();
			$zip->open($path);
			// A typed row, as a spreadsheet saves one into a column formatted as text.
			$zip->addFromString('xl/worksheets/sheet1.xml', str_replace(
				'</sheetData>',
				'<row r="2"><c r="A2" s="1" t="inlineStr"><is><t>007</t></is></c>'
					. '<c r="B2" t="inlineStr"><is><t>Producto ficticio</t></is></c></row></sheetData>',
				(string)$zip->getFromName('xl/worksheets/sheet1.xml'),
			));
			$zip->close();

			$review = $this->stage((string)file_get_contents($path), 'farmacia-plantilla.xlsx');
		} finally {
			unlink($path);
		}

		self::assertSame(['007'], array_column($review['rows'], 'codigo'));
	}

	public function testAnUnfilledTemplateSaysItHasNoRows(): void {
		$this->expectException(InvalidImportException::class);
		$this->expectExceptionMessage('El archivo no tiene filas debajo del encabezado.');
		$this->stage($this->exports->template()['body'], 'farmacia-plantilla.xlsx');
	}
}
