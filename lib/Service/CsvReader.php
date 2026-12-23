<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Service;

use APS\Common\Csv;
use APS\Common\InvalidXlsxException;
use APS\Common\XlsxReader;
use OCA\Farmacia\Exception\InvalidImportException;

/**
 * Reads the planilla: a CESFAM's Excel workbook (its first sheet), or the CSV
 * its spreadsheet exports. Both give the same rows of cells.
 *
 * The headings are the Spanish ones the people using this app already see —
 * and the ones the app's own export emits, so re-importing it is a file this
 * reader understands by construction (the round-trip pair's import half).
 * A heading matches on its folded slug (VocabularyService::slugFor), so
 * «Código», «codigo» and «CODIGO » are one column, the byte-order mark a
 * spreadsheet writes in front of UTF-8 folds out with the punctuation, and a
 * hand-typed planilla missing its accents still finds its columns. Two
 * headings that fold onto one field are a clash, and the reader refuses
 * the file naming both: column order never picks which cell a field keeps.
 *
 * The reader's rows are CELLS, not judgements: values arrive trimmed and
 * with the multi-value cells split (CsvGrammar), the sí/no and FDA cells
 * stay as typed, and which Categories and Channels exist is the import's
 * business, not the reader's — territorio's rule, kept for the reason it
 * states: the reader would otherwise decide vocabulary it has no say over.
 *
 * A column the file does not carry is a KEY THE ROW DOES NOT HAVE: the
 * import leaves the stored field alone rather than clearing it, exactly as
 * a save from the sidebar does (MedicationService's absent-key rule), so a
 * planilla that refreshes three columns of an existing arsenal does not
 * wipe the other fifteen. The export always carries every column, which is
 * what keeps the round-trip whole.
 *
 * In a CSV, a cell a record ends before is the same absent key: only an empty
 * cell the record carries («;;») clears a field, so a line cut short keeps the
 * stored clinical-safety fields instead of erasing them. The cost: a
 * spreadsheet that drops empty trailing delimiters loses those clears too —
 * the app's export, which writes every column, or the sidebar makes them. A
 * workbook does not store the blank cells that end a row, so there they count
 * as empty and clear their fields.
 *
 * Depends on no OCP class, so it tests in bare PHP.
 */
class CsvReader {
	/**
	 * Folded heading slug → the payload key the rest of the import reads.
	 *
	 * An allow-list rather than "pass everything through": a spreadsheet
	 * always carries columns nobody asked for (a code, a total, a note to
	 * whoever filled it in), and refusing the file for them would make this
	 * unusable on a real planilla — but a heading that slugged onto a key
	 * the apply writes would let a stray column overwrite data, so unknowns
	 * are ignored and only these are read.
	 *
	 * Some fields accept two spellings: the canonical heading the export
	 * emits and the shorter one a hand-typed planilla is likely to carry
	 * («Fármaco» for «Fármaco (DCI)», «Riesgo colinérgico» for «Riesgo
	 * colinérgico AM», «Comentarios» for «Observaciones» — one or the other, never both: a planilla that
	 * carries both is refused (columns()), because column order picking the
	 * winner would stage the later cell's clears as if the file meant them.
	 * The export's canonical set, which the round-trip
	 * turns on: Código, Producto, Fármaco (DCI), Mg, Unidad, Presentación,
	 * Categoría, Trazador, GES, Restricciones, Abastece, Programa,
	 * Indicación, Dosificación, Precauciones, Observaciones, Riesgo
	 * colinérgico AM, FDA embarazo, Embarazo nota,
	 * Lactancia, Lactancia nota, Ajuste renal.
	 */
	private const COLUMNS = [
		'codigo' => 'codigo',
		'producto' => 'producto',
		'farmaco' => 'farmaco',
		'farmaco_dci' => 'farmaco',
		'mg' => 'mg',
		'unidad' => 'unit',
		'presentacion' => 'presentacion',
		'categoria' => 'categoria',
		'categoria_terapeutica' => 'categoria',
		'trazador' => 'trazador',
		'ges' => 'ges',
		'restricciones' => 'restricciones',
		'abastece' => 'abastece',
		'programa' => 'programa',
		'indicacion' => 'indicacion',
		'dosificacion' => 'dosificacion',
		'precauciones' => 'precauciones',
		'observaciones' => 'observaciones',
		'comentarios' => 'observaciones',
		'riesgo_colinergico_am' => 'riesgoColinergicoAm',
		'riesgo_colinergico' => 'riesgoColinergicoAm',
		'fda_embarazo' => 'fdaEmbarazo',
		'embarazo_nota' => 'pregnancyNote',
		'lactancia' => 'breastfeedingLevel',
		'lactancia_nota' => 'breastfeedingNote',
		'ajuste_renal' => 'ajusteRenal',
		'ajuste_renal_erc' => 'ajusteRenal',
	];

	/** The cells that hold several values, joined by the planilla's separator. */
	private const MULTI_VALUE = ['ges', 'restricciones', 'abastece'];

	/** The one column the whole import turns on: rows match on the código. */
	private const MATCH_KEY = 'codigo';

	/**
	 * The planilla as rows of cells. The line is the record's row in the
	 * spreadsheet — the heading is line 1, the first data row line 2 — which
	 * is the number a person finds in the gutter, not the file's physical
	 * line (a quoted cell can hold a line break).
	 *
	 * A file named `.xlsx` is read as a workbook, any other as CSV.
	 *
	 * @return list<array{line: int, cells: array<string, mixed>, mgRaw?: string}> `mgRaw` is a workbook's «Mg» cell
	 *                                                                             as stored, where it reads otherwise
	 * @throws InvalidImportException when the file cannot be read at all, or two of its headings are one field
	 */
	public function read(string $contents, string $filename = ''): array {
		$workbook = self::isWorkbook($filename);
		$parsed = $workbook ? self::workbook($contents) : self::parsed(self::utf8($contents));
		$columns = self::columns(array_shift($parsed) ?? []);

		if ($columns === []) {
			throw new InvalidImportException('El archivo está vacío.');
		}
		if (!in_array(self::MATCH_KEY, $columns, true)) {
			throw new InvalidImportException(
				'La primera fila debe ser el encabezado y no tiene una columna «Código». '
				. 'Las columnas que se leen son: Código, Producto, Fármaco (DCI), Mg, '
				. 'Unidad, Presentación, Categoría, Trazador, GES, Restricciones, Abastece, '
				. 'Programa, Indicación, Dosificación, Precauciones, Observaciones, '
				. 'Riesgo colinérgico AM, FDA embarazo, Embarazo nota, Lactancia, Lactancia nota y Ajuste renal. Las demás se ignoran.',
			);
		}

		$rows = [];
		foreach ($parsed as $index => $cells) {
			$row = self::row($columns, $cells, $index + 2, $workbook);
			if ($row !== null) {
				if ($workbook && isset($row['cells']['mg'])) {
					$raw = $row['cells']['mg'];
					$row['cells']['mg'] = self::asShown($raw);
					if ($row['cells']['mg'] !== $raw) {
						$row['mgRaw'] = $raw;
					}
				}
				$rows[] = $row;
			}
		}

		return $rows;
	}

	public static function isWorkbook(string $filename): bool {
		return str_ends_with(strtolower($filename), '.xlsx');
	}

	/**
	 * The refusal of a workbook's «Mg» value that may be a decimal number or thousands (Excel
	 * stores 3,125 as «3.125»), or null when it reads one way.
	 */
	public static function twoReadings(string $mg): ?string {
		return preg_match('/^\d{1,3}\.\d{3}$/', $mg) === 1
			? sprintf('«%s» puede ser %s o %s: escribe cuál es', $mg, str_replace('.', ',', $mg), str_replace('.', '', $mg))
			: null;
	}

	/**
	 * The first sheet as `parsed()` gives a CSV, except that a row ends at its last stored cell:
	 * `row()` reads the columns past it as empty, and no row is padded to the heading's width.
	 *
	 * @return list<list<?string>>
	 * @throws InvalidImportException
	 */
	private static function workbook(string $contents): array {
		$path = (string)tempnam(sys_get_temp_dir(), 'farmacia');
		try {
			file_put_contents($path, $contents);
			return XlsxReader::rows($path);
		} catch (InvalidXlsxException $e) {
			throw new InvalidImportException($e->getMessage());
		} finally {
			unlink($path);
		}
	}

	/**
	 * A «Mg» number as es-CL Excel shows it: a workbook stores 0,5 as «0.5», sometimes with 17
	 * digits. Text with thousands («1.000») is left as typed.
	 *
	 * shortcut: XlsxReader does not say whether a cell is a number, so a text cell «2.5» also
	 * reads «2,5» (unless it is the stored value's text, ImportService::stage), and a number with a non-zero integer part and three decimals (1.125) keeps its
	 * dot, as text with thousands does, so the import asks
	 * which it is (twoReadings); when aps-common's reader tells the cell type, decide by it.
	 */
	private static function asShown(string $cell): string {
		$number = (float)$cell;
		$stored = $cell === (string)$number || $cell === sprintf('%.17G', $number)
			|| (is_numeric($cell) && stripos($cell, 'e') !== false);
		if (!$stored || preg_match('/^[1-9]\d{0,2}(\.\d{3})+$/', $cell) === 1) {
			return $cell;
		}

		$plain = (string)$number;
		if (str_contains($plain, 'E')) {
			$plain = rtrim(rtrim(sprintf('%.14F', $number), '0'), '.');
		}

		return str_replace('.', ',', $plain);
	}

	/** @return list<string> the payload keys a Planilla's columns fill */
	public static function keys(): array {
		return array_values(array_unique(self::COLUMNS));
	}

	/**
	 * A row of the review as its correction sends it, in the shape `read()` gives one: the keys a
	 * column fills, trimmed, the multi-value ones as lists. Other keys are left out.
	 *
	 * @return array<string, mixed>
	 * @throws InvalidImportException when it is not a row of cells with a código
	 */
	public static function corrected(mixed $input): array {
		$refusal = new InvalidImportException('La corrección no trae las celdas de la fila.');
		$cells = [];
		foreach (is_array($input) ? array_intersect_key($input, array_flip(self::keys())) : [] as $key => $value) {
			$multi = in_array($key, self::MULTI_VALUE, true);
			$values = $multi ? $value : [$value];
			if (!is_array($values) || array_filter($values, 'is_string') !== $values) {
				throw $refusal;
			}
			$values = array_map('trim', $values);
			$cells[$key] = $multi ? array_values(array_filter($values, 'strlen')) : $values[0];
		}
		if (!array_key_exists('codigo', $cells)) {
			throw $refusal;
		}

		return $cells;
	}

	/**
	 * The file as UTF-8 — the shared rule (aps-common's Csv::utf8; the
	 * "copied for the same file" note in the old docblock is now structural:
	 * there is one file). No BOM strip, for the reason Csv::utf8 states.
	 */
	private static function utf8(string $csv): string {
		return Csv::utf8($csv);
	}

	/**
	 * Every record of the file, parsed — the RFC 4180 stream dialect is
	 * aps-common's Csv::rows. Blank records stay in the numbering ([null]
	 * rows) — the record a spreadsheet leaves blank still occupies a row a
	 * person can see — and are dropped as rows by `row()`.
	 *
	 * @return list<list<?string>>
	 */
	private static function parsed(string $csv): array {
		return Csv::rows($csv);
	}

	/**
	 * Column index → the payload key, for the columns this reader knows.
	 *
	 * Two headings that fold onto one payload key are a clash the file
	 * states itself, not a tie to break by column order: whichever column
	 * lost would hand the field to the later one's cell — an empty «Fármaco
	 * (DCI)» beside a filled «Fármaco» would read as a clear the planilla
	 * never meant. The reader refuses the file naming both headings as the
	 * file spells them, before any row is read or staged.
	 *
	 * @param list<?string> $headings
	 * @return array<int, string>
	 * @throws InvalidImportException when two headings fold onto one payload key
	 */
	private static function columns(array $headings): array {
		$columns = [];
		$spelled = [];
		foreach ($headings as $index => $heading) {
			$known = self::COLUMNS[VocabularyService::slugFor((string)$heading)] ?? null;
			if ($known !== null) {
				if (isset($spelled[$known])) {
					throw new InvalidImportException(sprintf(
						'Las columnas «%s» y «%s» son el mismo campo; deja solo una.',
						$spelled[$known],
						(string)$heading,
					));
				}
				$spelled[$known] = (string)$heading;
				$columns[$index] = $known;
			}
		}

		return $columns;
	}

	/**
	 * One record as a row of cells, or null where the record holds nothing
	 * this reader can see — the blank line a spreadsheet leaves at the end,
	 * and any other residue. A row that HAS cells but no código is kept: the
	 * import stages it for review with the sentence saying what it lacks,
	 * because refusing the file for it would cost the person every other
	 * row.
	 *
	 * The values are the CELLS, unjudged: trimmed, the export's formula
	 * apostrophe taken back off (CsvGrammar::unquote), the multi-value cells
	 * split — and nothing else. Sí/no stays «Sí», the FDA letter stays as
	 * typed, and the vocabulary cells keep their labels, which is what the
	 * review shows the person. A column the record ends before is left out of a CSV row and is
	 * empty in a workbook row.
	 *
	 * @param array<int, string> $columns
	 * @param list<?string> $cells
	 * @return ?array{line: int, cells: array<string, mixed>}
	 */
	private static function row(array $columns, array $cells, int $line, bool $workbook): ?array {
		$values = [];
		$empty = true;
		foreach ($columns as $index => $key) {
			if (!$workbook && !array_key_exists($index, $cells)) {
				continue;
			}
			$cell = CsvGrammar::unquote(trim((string)($cells[$index] ?? '')));
			if ($cell !== '') {
				$empty = false;
			}
			$values[$key] = in_array($key, self::MULTI_VALUE, true)
				? CsvGrammar::split($cell)
				: $cell;
		}

		return $empty ? null : ['line' => $line, 'cells' => $values];
	}
}
