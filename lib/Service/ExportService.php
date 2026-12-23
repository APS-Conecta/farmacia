<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Service;

use APS\Common\XlsxWriter;
use DateTime;

/**
 * The whole arsenal as one planilla — the export the import is the other
 * half of. Territorio's export answers a filtered set in four formats;
 * farmacia has one set, as Excel or CSV, so this is the thin one: the live
 * arsenal through the one definition every consumer reads
 * (MedicationService::listAll — the browser's own document), the vocabulary
 * labels the planilla speaks, and the writers' dialects. Nothing is
 * filtered, because a narrowed copy would quietly stop being the
 * vademécum, and there is nothing to confirm or record — no personal data
 * anywhere in the app (the Not-Building line), so territorio's password
 * prompt and export log have no counterpart here.
 *
 * Retired records are deliberately absent: the export is the arsenal, the
 * same set the app shows, so importing it back restores nothing. The retired
 * set stays reachable in the app, which is where recovering it belongs.
 */
class ExportService {
	private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

	public function __construct(
		private MedicationService $medications,
		private VocabularyService $vocabulary,
		private CsvWriter $writer,
	) {
	}

	/**
	 * The arsenal as the {filename, mime, body} trio a download needs —
	 * territorio's export shape.
	 *
	 * @param string $format `xlsx` for an Excel workbook, anything else for CSV
	 * @return array{filename: string, mime: string, body: string}
	 */
	public function export(string $format = 'csv'): array {
		$categoryLabels = $this->labels($this->vocabulary->categories());
		$channelLabels = $this->labels($this->vocabulary->abastece());

		$rows = array_map(
			function (array $row) use ($categoryLabels, $channelLabels): array {
				return $row + [
					// Labels, not ids: the planilla speaks the words the people
					// reading it use, and the import folds a label back the way a
					// hand-typed planilla is folded. A word renamed after this
					// medication was classified under it resurfaces on
					// re-import as a review decision — the label folds to a slug
					// the stored (kept) slug no longer answers to — rather than
					// silently matching: the boundary RoundTripTest pins, and
					// the review is the surface designed to settle it.
					'categoriaLabel' => $categoryLabels[(int)$row['categoryId']] ?? '',
					'abasteceLabels' => array_map(
						static fn (int $id): string => $channelLabels[$id] ?? '',
						$row['abastece'],
					),
				];
			},
			$this->medications->listAll(),
		);

		$workbook = $format === 'xlsx';

		return [
			'filename' => 'farmacia-' . (new DateTime())->format('Y-m-d') . ($workbook ? '.xlsx' : '.csv'),
			'mime' => $workbook ? self::XLSX : 'text/csv; charset=utf-8',
			'body' => $workbook ? $this->workbook($rows) : $this->writer->write($rows),
		];
	}

	/**
	 * The empty Planilla: the export's headings and no rows, with Código and «Mg» formatted as text.
	 *
	 * @return array{filename: string, mime: string, body: string}
	 */
	public function template(): array {
		$headings = $this->writer->rows([])[0];
		$asText = array_keys(array_intersect($headings, ['Código', 'Mg']));

		return [
			'filename' => 'farmacia-plantilla.xlsx',
			'mime' => self::XLSX,
			'body' => $this->workbook([], array_map(static fn (int $index): int => $index + 1, $asText)),
		];
	}

	/**
	 * The CSV's cells as a workbook's bytes. XlsxWriter writes every cell as
	 * text, so nothing runs as a formula and nothing is defused.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @param list<int> $textColumns 1-based, formatted as text down the whole sheet
	 */
	private function workbook(array $rows, array $textColumns = []): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'farmacia');
		try {
			XlsxWriter::write($path, $this->writer->rows($rows));
			if ($textColumns !== []) {
				TextColumns::apply($path, $textColumns);
			}
			return (string)file_get_contents($path);
		} finally {
			unlink($path);
		}
	}

	/**
	 * @param list<array{id: int, slug: string, label: string}> $words
	 * @return array<int, string> id → label
	 */
	private function labels(array $words): array {
		$labels = [];
		foreach ($words as $word) {
			$labels[$word['id']] = $word['label'];
		}

		return $labels;
	}
}
