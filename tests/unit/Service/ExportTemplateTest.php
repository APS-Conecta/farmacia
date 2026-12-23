<?php

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Farmacia\Tests\Unit\Service;

use APS\Common\XlsxReader;
use OCA\Farmacia\Service\CsvWriter;
use OCA\Farmacia\Service\ExportService;
use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\TextColumns;
use OCA\Farmacia\Service\VocabularyService;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/** The empty Planilla (farmacia#222): the export's headings, no rows, Código and «Mg» as text. */
final class ExportTemplateTest extends TestCase {
	public function testTheTemplateIsTheExportsHeadingsWithTwoTextColumns(): void {
		$exports = new ExportService(
			$this->createStub(MedicationService::class),
			$this->createStub(VocabularyService::class),
			new CsvWriter(),
		);
		$file = $exports->template();

		self::assertSame('farmacia-plantilla.xlsx', $file['filename']);
		self::assertSame($exports->export('xlsx')['mime'], $file['mime']);

		$path = (string)tempnam(sys_get_temp_dir(), 'farmacia');
		file_put_contents($path, $file['body']);
		try {
			$headings = (new CsvWriter())->rows([])[0];
			self::assertSame([$headings], XlsxReader::rows($path));

			$zip = new ZipArchive();
			$zip->open($path);
			$styles = simplexml_load_string((string)$zip->getFromName('xl/styles.xml'));
			$sheet = simplexml_load_string((string)$zip->getFromName('xl/worksheets/sheet1.xml'));
			$types = (string)$zip->getFromName('[Content_Types].xml');
			$rels = (string)$zip->getFromName('xl/_rels/workbook.xml.rels');
			$zip->close();
		} finally {
			unlink($path);
		}

		self::assertStringContainsString('PartName="/xl/styles.xml"', $types);
		self::assertStringContainsString('Target="styles.xml"', $rels);
		$asText = [];
		foreach ($sheet->cols->col as $col) {
			// 49 is Excel's built-in «Text» number format.
			self::assertSame('49', (string)$styles->cellXfs->xf[(int)$col['style']]['numFmtId']);
			foreach (range((int)$col['min'], (int)$col['max']) as $column) {
				$asText[] = $headings[$column - 1];
			}
		}
		self::assertSame(['Código', 'Mg'], $asText);
	}

	public function testAWorkbookOfAnotherShapeIsRefusedRatherThanLeftUnformatted(): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'farmacia');
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::OVERWRITE);
		$zip->addFromString('[Content_Types].xml', '<Types/>');
		$zip->close();

		$this->expectExceptionMessage("The Workbook's [Content_Types].xml has no </Types>.");
		try {
			TextColumns::apply($path, [1]);
		} finally {
			unlink($path);
		}
	}

	public function testAWorkbookThatCannotBeOpenedIsRefused(): void {
		$this->expectExceptionMessage('The Workbook could not be written.');
		TextColumns::apply(sys_get_temp_dir() . '/farmacia-no-such-dir/x.xlsx', [1]);
	}
}
