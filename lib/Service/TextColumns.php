<?php

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Farmacia\Service;

use RuntimeException;
use ZipArchive;

/**
 * Formats whole columns of a workbook from aps-common's XlsxWriter as text, so what a person types
 * there stays as typed: «007» keeps its zeros. The writer writes no styles, so this adds them.
 */
final class TextColumns {
	/** @param list<int> $columns 1-based, ascending */
	public static function apply(string $path, array $columns): void {
		$zip = new ZipArchive();
		if (@$zip->open($path) !== true) {
			throw new RuntimeException('The Workbook could not be written.');
		}

		// Style 1 is the built-in «Text» number format, 49; two fills, one of the rest and «Normal» are Excel's minimum.
		$zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
			. '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
			. '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
			. '<borders count="1"><border/></borders>'
			. '<cellStyleXfs count="1"><xf/></cellStyleXfs>'
			. '<cellXfs count="2"><xf xfId="0"/><xf numFmtId="49" xfId="0" applyNumberFormat="1"/></cellXfs>'
			. '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
			. '</styleSheet>');

		$cols = '';
		foreach ($columns as $column) {
			$cols .= sprintf('<col min="%d" max="%d" width="14" style="1" customWidth="1"/>', $column, $column);
		}

		foreach ([
			'[Content_Types].xml' => ['</Types>', '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>'],
			'xl/_rels/workbook.xml.rels' => ['</Relationships>', '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>'],
			'xl/worksheets/sheet1.xml' => ['<sheetData>', "<cols>$cols</cols><sheetData>"],
		] as $part => [$before, $after]) {
			$xml = str_replace($before, $after, (string)$zip->getFromName($part), $count);
			if ($count !== 1) {
				// The writer's shape changed under us: fail rather than ship a template without its format.
				throw new RuntimeException("The Workbook's $part has no $before.");
			}
			$zip->addFromString($part, $xml);
		}

		if (!@$zip->close()) {
			throw new RuntimeException('The Workbook could not be written.');
		}
	}
}
