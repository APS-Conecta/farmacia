<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Service;

use APS\Common\Csv;
use APS\Common\XlsxWriter;
use OCA\Farmacia\Exception\InvalidImportException;
use OCA\Farmacia\Service\CsvReader;
use OCA\Farmacia\Service\MedicationService;
use PHPUnit\Framework\TestCase;

/**
 * Reading the planilla. The file this is for is the one a CESFAM's
 * spreadsheet saves: Spanish headings, `;` between the cells (the comma is
 * the decimal separator in es-CL), a byte-order mark in front of the UTF-8,
 * and the multi-value cells joined with the planilla's separator. The
 * committed fixture under tests/fixtures carries the realistic shape; the
 * mechanics are pinned against small inline files, territorio's own
 * CsvReaderTest's way.
 *
 * The rows are CELLS: which vocabulary exists is the import's business, so
 * «Sí» stays «Sí» and the labels stay their labels — what is pinned here is
 * where every cell landed, not what the import will make of it.
 */
final class CsvReaderTest extends TestCase {
	private CsvReader $reader;

	/** The committed fixture — the realistic planilla. */
	private const FIXTURE = __DIR__ . '/../../fixtures/planilla.csv';

	protected function setUp(): void {
		$this->reader = new CsvReader();
	}

	public function testTheFixtureParsesIntoRowsOfCells(): void {
		$rows = $this->reader->read((string)file_get_contents(self::FIXTURE));

		self::assertCount(5, $rows);
		$first = $rows[0];
		self::assertSame(2, $first['line'], 'the heading is line 1: the line the review names is the row the spreadsheet itself shows');
		self::assertSame('F-001', $first['cells']['codigo']);
		self::assertSame('Paracetamol 500 mg comprimidos', $first['cells']['producto']);
		self::assertSame('Analgésicos / antipiréticos / antiinflamatorios', $first['cells']['categoria'], 'the category cell keeps its label: which categories exist is the import\'s business');
		self::assertSame('No', $first['cells']['trazador']);
		self::assertSame(['17'], $first['cells']['ges'], 'the multi-value cells arrive split');
		self::assertSame(['Solo receta retenida'], $first['cells']['restricciones']);
		self::assertSame(['URGENCIAS', 'CECOSF'], $first['cells']['abastece']);
		self::assertSame('B', $first['cells']['fdaEmbarazo']);
		self::assertSame('', $first['cells']['programa'], 'an empty cell is an empty string in a carried column, not a missing key');
	}

	public function testTheQuotedCellWithADelimiterInsideStaysOneCell(): void {
		$rows = $this->reader->read((string)file_get_contents(self::FIXTURE));

		self::assertSame('1 comprimido cada 8 horas; según indicación', $rows[2]['cells']['dosificacion']);
	}

	public function testAHeadingTypedWithoutItsAccentStillMatches(): void {
		$rows = $this->reader->read("Codigo;Producto\nF-001;Paracetamol\n");

		self::assertSame('F-001', $rows[0]['cells']['codigo']);
	}

	public function testAByteOrderMarkIsNotPartOfTheFirstHeading(): void {
		$plain = $this->reader->read("Código;Producto\nF-001;Paracetamol\n");
		$marked = $this->reader->read("\u{FEFF}Código;Producto\nF-001;Paracetamol\n");

		self::assertSame($plain, $marked);
	}

	public function testTheShortAndFullSpellingsOfAHeadingAreOneColumn(): void {
		$rows = $this->reader->read(
			"Código;Fármaco;Riesgo colinérgico;Ajuste renal;Categoría terapéutica\n"
			. "F-001;paracetamol;No;Evitar si TFG < 30;Cardiovasculares\n",
		);

		self::assertSame('paracetamol', $rows[0]['cells']['farmaco']);
		self::assertSame('No', $rows[0]['cells']['riesgoColinergicoAm']);
		self::assertSame('Evitar si TFG < 30', $rows[0]['cells']['ajusteRenal']);
		self::assertSame('Cardiovasculares', $rows[0]['cells']['categoria']);
	}

	public function testALoneAjusteRenalERCHeadingStillReadsTheField(): void {
		$rows = $this->reader->read("Código;Ajuste renal ERC\nF-001;Evitar si TFG < 30\n");

		self::assertSame('Evitar si TFG < 30', $rows[0]['cells']['ajusteRenal']);
	}

	public function testTwoHeadingsForOneFieldAreRefusedNamingBoth(): void {
		$this->expectException(InvalidImportException::class);
		$this->expectExceptionMessage('Las columnas «Fármaco» y «Fármaco (DCI)» son el mismo campo; deja solo una.');

		$this->reader->read("Código;Producto;Fármaco;Fármaco (DCI)\nF-001;X;paracetamol;\n");
	}

	/** @dataProvider clashingHeadingPairs */
	public function testAClashingHeadingPairIsRefusedWhicheverColumnComesFirst(string $first, string $second): void {
		$this->expectException(InvalidImportException::class);
		$this->expectExceptionMessage('son el mismo campo; deja solo una.');

		$this->reader->read("Código;$first;$second\nF-001;X;paracetamol;\n");
	}

	/** @return array<string, array{string, string}> the first and second spelling as the planilla writes them */
	public static function clashingHeadingPairs(): array {
		return [
			'farmaco' => ['Fármaco', 'Fármaco (DCI)'],
			'farmaco reversed' => ['Fármaco (DCI)', 'Fármaco'],
			'riesgo colinergico' => ['Riesgo colinérgico', 'Riesgo colinérgico AM'],
			'riesgo colinergico reversed' => ['Riesgo colinérgico AM', 'Riesgo colinérgico'],
			'ajuste renal' => ['Ajuste renal', 'Ajuste renal ERC'],
			'ajuste renal reversed' => ['Ajuste renal ERC', 'Ajuste renal'],
			'categoria' => ['Categoría', 'Categoría terapéutica'],
			'categoria reversed' => ['Categoría terapéutica', 'Categoría'],
			'verbatim repeat' => ['Fármaco', 'Fármaco'],
		];
	}

	public function testTheClashIsRefusedWhateverTheClashingCellsHold(): void {
		foreach (['', 'paracetamol', 'ibuprofeno'] as $later) {
			try {
				$this->reader->read("Código;Fármaco;Fármaco (DCI)\nF-001;paracetamol;$later\n");
				self::fail("a clash must be refused whatever its later cell holds: «$later»");
			} catch (InvalidImportException $e) {
				self::assertStringContainsString('son el mismo campo', $e->getMessage());
			}
		}
	}

	public function testAnUnknownColumnIsIgnoredRatherThanRefused(): void {
		$rows = $this->reader->read("Código;Sitio web\nF-001;https://ejemplo.cl\n");

		self::assertCount(1, $rows);
		self::assertSame('F-001', $rows[0]['cells']['codigo']);
		self::assertArrayNotHasKey('sitio_web', $rows[0]['cells'], 'the allow-list, not a pass-through: a stray column cannot reach a key the apply writes');
	}

	public function testACommaDelimitedTwinReadsToTheSameRows(): void {
		$commas = $this->reader->read("Código,Producto\nF-001,Paracetamol\n");
		$semicolons = $this->reader->read("Código;Producto\nF-001;Paracetamol\n");

		self::assertSame($commas, $semicolons);
	}

	public function testALineBreakInsideAQuotedCellDoesNotEndTheRow(): void {
		$rows = $this->reader->read("Código;Dosificación\nF-001;\"1 cada 8 horas.\nCon alimentos.\"\n");

		self::assertCount(1, $rows);
		self::assertSame("1 cada 8 horas.\nCon alimentos.", $rows[0]['cells']['dosificacion']);
	}

	public function testAFileThatIsNotValidUtf8IsReadAsWindows1252(): void {
		$utf8 = "Código;Producto\nF-001;Paracetamol Ñuñoa\n";
		$latin = (string)mb_convert_encoding($utf8, 'Windows-1252', 'UTF-8');

		self::assertFalse(mb_check_encoding($latin, 'UTF-8'), 'the fixture is not the case being tested');
		self::assertSame('Paracetamol Ñuñoa', $this->reader->read($latin)[0]['cells']['producto']);
	}

	public function testTheFormulaApostropheIsStrippedOnlyFromDefusedCells(): void {
		$rows = $this->reader->read("Código;Producto\nF-001;'=HYPERLINK(...)\nF-002;'Colmena\n");

		self::assertSame('=HYPERLINK(...)', $rows[0]['cells']['producto'], 'the export\'s defusing comes back off');
		self::assertSame("'Colmena", $rows[1]['cells']['producto'], 'a cell that genuinely begins with the apostrophe is not the writer\'s to touch');
	}

	public function testAStraySeparatorPieceIsDroppedNotKept(): void {
		$rows = $this->reader->read("Código;GES\nF-001;1||2;\n");

		self::assertSame(['1', '2'], $rows[0]['cells']['ges']);
	}

	public function testABlankRecordIsNotARowButKeepsItsLineNumber(): void {
		$rows = $this->reader->read("Código;Producto\nF-001;Paracetamol\n\n\nF-002;Ibuprofeno\n");

		self::assertCount(2, $rows);
		self::assertSame(5, $rows[1]['line'], 'a blank record still occupies the row the spreadsheet shows');
	}

	public function testOnlyACellTheRecordCarriesCanClearItsField(): void {
		$heading = strtok((string)file_get_contents(self::FIXTURE), "\n");
		$short = 'F-001;Paracetamol;paracetamol;500;Comprimido;Analgésicos;No;;;;;;;;sin observaciones';
		$full = 'F-002;Enalapril;enalapril;10;Comprimido;Cardiovasculares;No;;;;;;;;;;;';

		$rows = $this->reader->read($heading . "\n" . $short . "\n" . $full . "\n");

		self::assertSame('sin observaciones', $rows[0]['cells']['observaciones']);
		foreach (['riesgoColinergicoAm', 'fdaEmbarazo', 'ajusteRenal'] as $key) {
			self::assertArrayNotHasKey($key, $rows[0]['cells'], 'a cell the line ends before is a key the row does not have, not a clear');
			self::assertSame('', $rows[1]['cells'][$key], 'an empty cell the line carries is still a clear');
		}
	}

	public function testAFileWithoutACodigoColumnIsRefusedNamingTheColumns(): void {
		$this->expectException(InvalidImportException::class);
		$this->expectExceptionMessageMatches('/Código/');

		$this->reader->read("Producto;Mg\nParacetamol;500\n");
	}

	public function testComentariosReadsAsObservaciones(): void {
		$rows = $this->reader->read("Código;Comentarios\nF-001;Tomar con comida\n");

		self::assertSame('Tomar con comida', $rows[0]['cells']['observaciones']);
	}

	public function testComentariosBesideObservacionesIsRefused(): void {
		$this->expectException(InvalidImportException::class);
		$this->expectExceptionMessage('Las columnas «Observaciones» y «Comentarios» son el mismo campo; deja solo una.');

		$this->reader->read("Código;Observaciones;Comentarios\nF-001;a;b\n");
	}

	public function testAnEmptyFileIsRefused(): void {
		$this->expectException(InvalidImportException::class);

		$this->reader->read('');
	}

	public function testAWorkbookReadsAsTheSamePlanillaAsItsCsvLineNumbersIncluded(): void {
		$csv = "Código;Producto;Mg;Observaciones\n007;Uno;1:1.000;nota\n;;;\n008;Dos;;\n";

		$rows = $this->reader->read(self::workbook(Csv::rows($csv)), 'Planilla.XLSX');

		self::assertSame($this->reader->read($csv), $rows);
		self::assertSame('0.5', $this->reader->read("Código;Mg\nF-1;0.5\n")[0]['cells']['mg'], 'a CSV cell stays as typed');
		self::assertSame([2, 4], array_column($rows, 'line'));
		self::assertSame('007', $rows[0]['cells']['codigo'], 'a código typed as text keeps its zeros');
		self::assertSame(['', ''], [$rows[1]['cells']['mg'], $rows[1]['cells']['observaciones']], 'the blank cells a workbook does not store clear, as «;;» does');
	}

	public function testRowsThatLeaveBlankAFarHeadingDoNotPadTheSheet(): void {
		$head = '';
		foreach (['A1' => 'Código', 'B1' => 'Observaciones', 'XFD1' => 'x'] as $reference => $heading) {
			$head .= "<c r=\"$reference\" t=\"inlineStr\"><is><t>$heading</t></is></c>";
		}
		$sheet = "<row r=\"1\">$head</row>";
		for ($row = 2; $row <= 501; $row++) {
			$sheet .= "<row r=\"$row\"><c r=\"A$row\"><v>$row</v></c></row>";
		}
		$file = self::sheetOf($sheet);
		memory_reset_peak_usage();
		$before = memory_get_usage();

		$rows = $this->reader->read($file, 'planilla.xlsx');

		self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $before);
		self::assertCount(500, $rows);
		self::assertSame('', $rows[499]['cells']['observaciones']);
	}

	/** @return iterable<string, array{string, string}> the cell's XML and what a person reads */
	public static function storedCells(): iterable {
		yield 'whole number' => ['<v>500</v>', '500'];
		yield 'decimal' => ['<v>0.5</v>', '0,5'];
		yield 'decimal under one thousandth' => ['<v>0.125</v>', '0,125'];
		yield 'the 17 digits Excel stores' => ['<v>2.2000000000000002</v>', '2,2'];
		yield 'text with thousands' => ['<is><t>1.000</t></is>', '1.000'];
		yield 'text with two thousands' => ['<is><t>1.000.000</t></is>', '1.000.000'];
		yield 'text ratio' => ['<is><t>1:1.000</t></is>', '1:1.000'];
		yield 'text with three decimals' => ['<is><t>1.125</t></is>', '1.125'];
		yield 'three decimals under one' => ['<v>0.025</v>', '0,025'];
		yield 'two decimals' => ['<v>6.25</v>', '6,25'];
		yield 'one decimal' => ['<v>12.5</v>', '12,5'];
		yield 'four digits' => ['<v>1000</v>', '1000'];
		yield 'three decimals the import asks about' => ['<v>3.125</v>', '3.125'];
		yield 'exponent form' => ['<v>2.5000000000000001E-2</v>', '0,025'];
		yield 'exponent form of 17 digits' => ['<v>7.4999999999999997E-2</v>', '0,075'];
		yield 'short exponent form' => ['<v>1E-3</v>', '0,001'];
		yield 'small enough that PHP prints an exponent' => ['<v>1.0000000000000001E-5</v>', '0,00001'];
	}

	/** @dataProvider storedCells */
	public function testAMgCellReadsAsAPersonSeesIt(string $stored, string $shown): void {
		$type = str_starts_with($stored, '<is>') ? ' t="inlineStr"' : '';

		$rows = $this->reader->read(self::sheetOf('<row r="1"><c r="A1" t="inlineStr"><is><t>Código</t></is></c><c r="B1" t="inlineStr"><is><t>Mg</t></is></c></row>'
			. "<row r=\"2\"><c r=\"A2\"><v>12</v></c><c r=\"B2\"$type>$stored</c></row>"), 'planilla.xlsx');

		self::assertSame(['codigo' => '12', 'mg' => $shown], $rows[0]['cells']);
	}

	/** @return iterable<string, array{string, bool}> a «Mg» value and whether it may be a decimal or thousands */
	public static function dottedValues(): iterable {
		yield 'one digit before the dot' => ['3.125', true];
		yield 'three digits before the dot' => ['125.000', true];
		yield 'four digits before the dot' => ['1234.567', false];
		yield 'two after the dot' => ['3.12', false];
		yield 'four after the dot' => ['3.1250', false];
		yield 'two dots' => ['1.000.000', false];
		yield 'ratio' => ['1:1.000', false];
		yield 'pair' => ['875/125', false];
		yield 'beside its unit' => ['3.125 mg', false];
		yield 'comma' => ['3,125', false];
	}

	/** @dataProvider dottedValues */
	public function testOnlyADotBeforeExactlyThreeDigitsReadsTwoWays(string $mg, bool $twoWays): void {
		self::assertSame($twoWays, CsvReader::twoReadings($mg) !== null);
	}

	public function testASiNoCellStoredAsABooleanReadsAsItsFlag(): void {
		$rows = $this->reader->read(self::sheetOf('<row r="1"><c r="A1" t="inlineStr"><is><t>Código</t></is></c><c r="B1" t="inlineStr"><is><t>Trazador</t></is></c></row>'
			. '<row r="2"><c r="A2"><v>12</v></c><c r="B2" t="b"><v>1</v></c></row>'), 'planilla.xlsx');

		self::assertTrue(MedicationService::flag($rows[0]['cells']['trazador']));
	}

	/** @return iterable<string, array{string, string}> */
	public static function refusedWorkbooks(): iterable {
		$notOne = 'El archivo no es una planilla Excel (.xlsx).';
		yield 'a CSV renamed' => ["Código;Producto\nF-001;Paracetamol\n", $notOne];
		yield 'cut short' => [substr(self::workbook([['Código']]), 0, 200), $notOne];
		yield 'a zip that is no workbook' => [self::zip(['hola.txt' => 'hola']), $notOne];
		yield 'inflating past 20 MB' => [self::zip(['xl/a.xml' => str_repeat(' ', 20 * 1024 * 1024 + 1)]), 'La planilla es demasiado grande para leerla (más de 20 MB descomprimida).'];
	}

	/** @dataProvider refusedWorkbooks */
	public function testAFileThatCannotBeReadAsAWorkbookIsRefusedWithASentence(string $contents, string $sentence): void {
		$this->expectException(InvalidImportException::class);
		$this->expectExceptionMessage($sentence);

		$this->reader->read($contents, 'planilla.xlsx');
	}

	/** @param list<list<?string>> $rows */
	private static function workbook(array $rows): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'farmacia');
		XlsxWriter::write($path, $rows);

		return self::contentsOf($path);
	}

	/** A workbook whose sheet is given as XML, for the cell types XlsxWriter does not write. */
	private static function sheetOf(string $rows): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'farmacia');
		XlsxWriter::write($path, []);
		$zip = new \ZipArchive();
		$zip->open($path);
		$zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $rows . '</sheetData></worksheet>');
		$zip->close();

		return self::contentsOf($path);
	}

	/** @param array<string, string> $parts */
	private static function zip(array $parts): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'farmacia');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		foreach ($parts as $name => $part) {
			$zip->addFromString($name, $part);
		}
		$zip->close();

		return self::contentsOf($path);
	}

	private static function contentsOf(string $path): string {
		$contents = (string)file_get_contents($path);
		unlink($path);

		return $contents;
	}
}
