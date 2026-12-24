<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Service;

use DateTime;
use OCA\Farmacia\Db\BreastfeedingLevelMapper;
use OCA\Farmacia\Db\CategoryMapper;
use OCA\Farmacia\Db\ChannelMapper;
use OCA\Farmacia\Db\ImportBatch;
use OCA\Farmacia\Db\ImportBatchMapper;
use OCA\Farmacia\Db\ImportRow;
use OCA\Farmacia\Db\ImportRowMapper;
use OCA\Farmacia\Db\Medication;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Exception\InvalidImportException;
use OCA\Farmacia\Exception\InvalidMedicationException;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Stages a planilla for review — and nothing else.
 *
 * The two-phase doctrine this service exists for: the upload reads,
 * resolves and JUDGES every row, and writes its findings to the staging
 * tables, but the medication tables are untouched until the batch is
 * applied from the review. Territorio's importer, which this mirrors in
 * mechanics, applies the moment its validation passes because its safety
 * net is a revision log; farmacia has no revision machinery, so the staged
 * rows ARE the safety net — the review reads them, the corrections land on
 * them, and the apply will walk exactly them.
 *
 * Judgement is per row, never per file: a bad cell stages the row as
 * invalid with the sentence naming it, an unknown vocabulary value stages
 * it as unresolved-vocabulary with the label in the note, and one bad row
 * never costs the person the other four hundred — territorio's
 * all-or-nothing validation reads nothing on a planilla, where the review
 * screen is precisely the place to sort a mixed file out.
 *
 * The dispositions, decided at stage time — what the apply would do today:
 * create (no stored medication carries the código), update (one does, and
 * the row would change it), unchanged (one does, and the derived row
 * matches it), skipped (one does, and it is RETIRED — applying restores
 * it only where a person ticked the row), duplicate (the planilla repeats a código; the first row owns
 * it and the note names its line), unsupported (the row itself will not
 * parse as a medication). A row that still owes vocabulary keeps its
 * disposition and counts as unsupported (ImportRow::outcome()).
 *
 * Two doors, one service: the browser upload and `occ farmacia:import`
 * both end here, so the two cannot drift (territorio's ImportController
 * doctrine).
 */
class ImportService {
	/** The width of farmacia_import.actor, as Version000100Date20260917000000 sets it. */
	private const ACTOR_MAX = 64;

	/** The planilla's sí/no cells: the payload key, and the column the refusal names. */
	private const FLAG_CELLS = ['trazador' => 'Trazador', 'riesgoColinergicoAm' => 'Riesgo colinérgico AM'];

	public function __construct(
		private CsvReader $csv,
		private CategoryMapper $categories,
		private ChannelMapper $channels,
		private MedicationMapper $medications,
		private MedicationChildren $children,
		private ImportBatchMapper $batches,
		private ImportRowMapper $rows,
		private BreastfeedingLevelMapper $levels,
		private MedicationService $medicationService,
	) {
	}

	/**
	 * Read a planilla and stage it for review: the batch and its rows land
	 * in the staging tables inside one transaction, the medication tables
	 * stay untouched, and the answer is the review document — the same
	 * shape `review()` serves, so the review screen opens a fresh upload
	 * and a reopened batch through one document.
	 *
	 * @return array{batch: array<string, mixed>, rows: list<array<string, mixed>>, missing: list<array<string, mixed>>}
	 * @throws InvalidImportException when the actor is blank, not valid UTF-8, or longer than the lote records, or the file itself cannot be read
	 */
	public function stage(string $contents, string $filename, ?string $actor): array {
		if ($actor !== null && trim($actor) === '') {
			throw new InvalidImportException('El actor no puede quedar en blanco.');
		}

		// The actor is the lote's provenance: an encoding the database would
		// reject is refused, never repaired — the same ruling as the width cap.
		if ($actor !== null && !mb_check_encoding($actor, 'UTF-8')) {
			throw new InvalidImportException('El actor debe ser texto UTF-8 válido.');
		}

		if ($actor !== null && mb_strlen($actor) > self::ACTOR_MAX) {
			throw new InvalidImportException(sprintf('El actor no puede pasar de %d caracteres.', self::ACTOR_MAX));
		}

		$read = $this->csv->read($contents, $filename);
		if ($read === []) {
			throw new InvalidImportException('El archivo no tiene filas debajo del encabezado.');
		}

		$categories = $this->categoryIndex();
		$channels = $this->channelIndex();
		$levels = $this->levelIndex();
		$stored = $this->storedByCodigo();

		$workbook = CsvReader::isWorkbook($filename);
		$counts = array_fill_keys(ImportRow::DISPOSITIONS, 0);
		$firstLine = [];
		$entities = [];

		foreach ($read as $readRow) {
			$line = $readRow['line'];
			$codigo = trim((string)($readRow['cells']['codigo'] ?? ''));

			// A «Mg» cell holding the stored value's own text stays as written: «2.5» is not «2,5».
			if (isset($readRow['mgRaw']) && $readRow['mgRaw'] === ($stored[$codigo]['comparable']['mg'] ?? null)) {
				$readRow['cells']['mg'] = $readRow['mgRaw'];
			}

			$judged = $this->judgeLine(
				$readRow['cells'],
				$firstLine[$codigo] ?? null,
				$stored[$codigo] ?? null,
				$categories,
				$channels,
				$levels,
				$workbook,
			);
			if ($codigo !== '') {
				$firstLine[$codigo] ??= $line;
			}
			$entity = new ImportRow();
			$entity->setLineNumber($line);
			$this->record($entity, $codigo, $judged);
			$counts[$entity->outcome()]++;
			$entities[] = $entity;
		}

		$batch = new ImportBatch();
		$batch->setActor($actor);
		$batch->setStartedAt(new DateTime());
		$batch->setState(ImportBatch::STATE_STAGED);
		// The file name is a label, not provenance: it is scrubbed to valid
		// UTF-8 (PHP 8.2's mb_substr keeps an invalid byte where 8.3 replaces
		// it), then trimmed and cut to the column — never refused.
		$batch->setOriginalFilename(mb_substr(trim(mb_scrub($filename)), 0, 255));
		$batch->setFileHash(hash('sha256', $contents));
		$batch->setCreated($counts[ImportRow::DISPOSITION_CREATE]);
		$batch->setUpdated($counts[ImportRow::DISPOSITION_UPDATE]);
		$batch->setUnchanged($counts[ImportRow::DISPOSITION_UNCHANGED]);
		$batch->setSkipped($counts[ImportRow::DISPOSITION_SKIPPED]);
		$batch->setDuplicates($counts[ImportRow::DISPOSITION_DUPLICATE]);
		$batch->setUnsupported($counts[ImportRow::DISPOSITION_UNSUPPORTED]);

		return $this->batches->transactionally(function () use ($batch, $entities): array {
			$batch = $this->batches->insert($batch);

			foreach ($entities as $entity) {
				$entity->setBatchId((int)$batch->getId());
				$this->rows->insert($entity);
			}

			return [
				'batch' => $batch->toClient(),
				'rows' => array_map(fn (ImportRow $r): array => $this->present($r, $batch), $entities),
				'missing' => $this->missing($entities),
			];
		});
	}

	/**
	 * The review document of one batch: its own state and counters, and its
	 * rows in planilla order. A batch staged before a page reload reopens
	 * through here exactly as the upload answered it.
	 *
	 * @return array{batch: array<string, mixed>, rows: list<array<string, mixed>>, missing: list<array<string, mixed>>}
	 * @throws DoesNotExistException when there is no such batch
	 */
	public function review(int $batchId): array {
		$batch = $this->batches->find($batchId);
		$rows = $this->rows->findAllForBatch($batchId);

		return [
			'batch' => $batch->toClient(),
			'rows' => array_map(fn (ImportRow $r): array => $this->present($r, $batch), $rows),
			'missing' => $batch->getState() === ImportBatch::STATE_STAGED ? $this->missing($rows) : [],
		];
	}

	/**
	 * The active Medicamentos whose código no row of the Planilla carries; a row with a problem
	 * carries its own too.
	 *
	 * @param ImportRow[] $rows
	 * @return list<array{id: int, codigo: string, producto: string, farmaco: ?string, mg: ?string, unit: ?string, presentacion: ?string}>
	 */
	public function missing(array $rows): array {
		$brought = [];
		foreach ($rows as $row) {
			$brought[$row->getCodigo()] = true;
		}

		$missing = [];
		foreach ($this->medications->findAll() as $medication) {
			if (!isset($brought[$medication->getCodigo()])) {
				$missing[] = [
					'id' => (int)$medication->getId(),
					'codigo' => $medication->getCodigo(),
					'producto' => $medication->getProducto(),
					'farmaco' => $medication->getFarmaco(),
					'mg' => $medication->getMg(),
					'unit' => $medication->getUnit(),
					'presentacion' => $medication->getPresentacion(),
				];
			}
		}

		return $missing;
	}

	/**
	 * The recent runs, as the batches list shows them.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function batches(): array {
		return array_map(
			fn (ImportBatch $b): array => $b->toClient() + [
				// The undo's own flag, territorio's recentBatches() shape: the
				// list stops offering Deshacer on a batch a later batch undid.
				'undone' => $this->batches->isUndone((int)$b->getId()),
			],
			$this->batches->findRecent(),
		);
	}

	/**
	 * Replace a staged row's cells and judge it again by the rules of an upload. The rows that
	 * share its old or new código are judged with it, because the first line owns a código.
	 *
	 * @param mixed $input the whole row, as CsvReader::corrected() reads it
	 * @return array{batch: array<string, mixed>, rows: list<array<string, mixed>>} the review document
	 * @throws DoesNotExistException when the row or its batch is gone
	 * @throws InvalidImportException when the Lote is not in review or the input is no row
	 */
	public function correct(int $rowId, mixed $input): array {
		$row = $this->rows->find($rowId);
		$batch = $this->batches->find($row->getBatchId());

		if ($batch->getState() !== ImportBatch::STATE_STAGED) {
			throw new InvalidImportException('El lote ya no está en revisión.');
		}

		$cells = CsvReader::corrected($input);
		$workbook = CsvReader::isWorkbook((string)$batch->getOriginalFilename());
		$codigoOf = static fn (array $payload): string => trim((string)($payload['codigo'] ?? ''));
		$payloadOf = static fn (ImportRow $r): array => json_decode($r->getPayload(), true) ?? [];
		$cells += array_intersect_key($payloadOf($row), ['mgTyped' => 0]);
		$touched = array_filter([$codigoOf($payloadOf($row)), $codigoOf($cells)]);

		$categories = $this->categoryIndex();
		$channels = $this->channelIndex();
		$levels = $this->levelIndex();
		$stored = $this->storedByCodigo();

		$this->batches->transactionally(function () use ($batch, $rowId, $cells, $codigoOf, $payloadOf, $touched, $categories, $channels, $levels, $stored, $workbook): void {
			$firstLine = [];
			foreach ($this->rows->findAllForBatch((int)$batch->getId()) as $sibling) {
				$before = $payloadOf($sibling);
				$corrected = (int)$sibling->getId() === $rowId;
				$payload = $corrected ? $cells : $before;
				$codigo = $codigoOf($payload);
				if ($corrected || in_array($codigo, $touched, true)) {
					$match = $stored[$codigo] ?? null;
					$judged = $this->judgeLine($payload, $firstLine[$codigo] ?? null, $match, $categories, $channels, $levels, $workbook);
					// A row judged against a record whose código changed since stays an update,
					// so the apply refuses it instead of creating a second Medicamento (#56).
					if ($match === null && $codigo === $codigoOf($before) && $judged['disposition'] === ImportRow::DISPOSITION_CREATE
						&& in_array($sibling->getDisposition(), [ImportRow::DISPOSITION_UPDATE, ImportRow::DISPOSITION_UNCHANGED], true)) {
						$judged['disposition'] = ImportRow::DISPOSITION_UPDATE;
					}
					$this->record($sibling, $codigo, $judged);
					$this->rows->update($sibling);
				}
				if ($codigo !== '') {
					$firstLine[$codigo] ??= $sibling->getLineNumber();
				}
			}
		});

		return $this->review((int)$batch->getId());
	}

	/**
	 * One line of a Lote judged: a código an earlier line owns makes it a duplicate.
	 *
	 * @param array<string, mixed> $cells
	 * @param ?int $owner the earlier line with this row's código
	 * @return array{payload: array<string, mixed>, disposition: string, status: string, notes: ?string}
	 */
	private function judgeLine(array $cells, ?int $owner, ?array $stored, array $categories, array $channels, array $levels, bool $workbook): array {
		$codigo = trim((string)($cells['codigo'] ?? ''));
		if ($codigo === '' || $owner === null) {
			return $this->judge($cells, $codigo === '' ? null : $stored, $categories, $channels, $levels, $workbook);
		}

		// The Planilla repeats a código. The FIRST row owns it — the Planilla's first word is the
		// one a person reads first — and the repeat is staged for the review to see, never
		// silently collapsed.
		$note = sprintf('el código «%s» ya apareció en la línea %d', $codigo, $owner);

		return [
			'payload' => ['problems' => ['codigo' => $note]] + $cells,
			'disposition' => ImportRow::DISPOSITION_DUPLICATE,
			'status' => ImportRow::STATUS_STAGED,
			'notes' => $note,
		];
	}

	/** @param array{payload: array<string, mixed>, disposition: string, status: string, notes: ?string} $judged */
	private function record(ImportRow $row, string $codigo, array $judged): void {
		// Column width: a longer código is never a create or an update.
		$row->setCodigo(mb_substr($codigo, 0, MedicationService::CELL_CAPS['codigo'][0]));
		$row->setPayload((string)json_encode($judged['payload'], JSON_UNESCAPED_UNICODE));
		$row->setDisposition($judged['disposition']);
		$row->setStatus($judged['status']);
		$row->setNotes($judged['notes']);
	}

	/**
	 * The row as the review shows it. A row in review that would update its record, or restore it
	 * once ticked, also says what it would change; `changes` is null where the record can no longer take it. `mark` stands for the
	 * stored values it was compared with.
	 *
	 * @return array<string, mixed>
	 */
	private function present(ImportRow $row, ImportBatch $batch): array {
		$client = $row->toClient();
		$restores = $row->getDisposition() === ImportRow::DISPOSITION_SKIPPED;
		if ($batch->getState() !== ImportBatch::STATE_STAGED
			|| (!$restores && $row->getDisposition() !== ImportRow::DISPOSITION_UPDATE)
			|| $row->getStatus() !== ImportRow::STATUS_STAGED) {
			return $client;
		}
		try {
			$stored = $this->medications->findByCodigo($row->getCodigo());
			$client['mark'] = $this->mark($stored);
			// A stored row is never judged again: a retired one can still owe a word, and restoring it is refused.
			$client['changes'] = $restores && ($client['payload']['pending'] ?? []) !== [] ? null : $this->medicationService->changes(
				(int)$stored->getId(),
				$this->derivedInput($client['payload']),
				restoring: $restores,
			);
		} catch (DoesNotExistException|InvalidMedicationException) {
			$client['changes'] = null;
		}

		return $client;
	}

	/** The stored values as one string: apply() compares it with the one the review served. */
	public function mark(Medication $stored): string {
		return hash('sha256', (string)json_encode($this->beforeImage($stored)));
	}

	/** @return array<string, mixed> the stored values an apply overwrites, as the MedicationService input that restores them */
	public function beforeImage(Medication $stored): array {
		return $stored->comparable() + $this->children->for((int)$stored->getId());
	}

	/**
	 * One planilla row's judgement: the payload with its resolution
	 * written in, and what the review should do with the row.
	 *
	 * @param array<string, mixed> $cells the reader's row
	 * @param ?array<string, mixed> $stored the stored medication carrying this código, if any
	 * @param array<string, int> $categories folded slug → category id
	 * @param array<string, int> $channels folded slug → channel id
	 * @param array<string, int> $levels folded slug → breastfeeding level id
	 * @return array{payload: array<string, mixed>, disposition: string, status: string, notes: ?string}
	 */
	private function judge(array $cells, ?array $stored, array $categories, array $channels, array $levels, bool $workbook): array {
		$payload = $cells;
		$problems = [];
		$pending = [];

		$codigo = trim((string)($payload['codigo'] ?? ''));
		if ($codigo === '') {
			$problems['codigo'][] = 'la fila no trae código';
		}

		// A new record needs a producto whether its cell is empty, its column
		// is missing or its line ends before it, and a stored one cannot clear
		// it: both are refused downstream (MedicationService's own sentence) —
		// better said here, where the person still has the planilla open.
		if (array_key_exists('producto', $payload) || ($codigo !== '' && $stored === null)) {
			$producto = trim((string)($payload['producto'] ?? ''));
			if ($producto === '') {
				$problems['producto'][] = 'la fila no trae producto';
			}
		}

		// The sí/no cells, read with the one flag rule every door reads
		// (MedicationService::flag) so «Sí», «SI» and «1» are one answer and a
		// cell the rule cannot spell — a «?» a pharmacist meant as unsure, a
		// «-» as no data — is a sentence, not a guess.
		foreach (array_keys(self::FLAG_CELLS) as $key) {
			if (array_key_exists($key, $payload) && MedicationService::flag($payload[$key]) === null) {
				$problems[$key][] = self::flagCellProblem($key, $payload[$key]);
			}
		}

		if (array_key_exists('fdaEmbarazo', $payload)) {
			$fda = strtoupper(trim((string)$payload['fdaEmbarazo']));
			if ($fda !== '' && !in_array($fda, MedicationService::FDA_CATEGORIES, true)) {
				$problems['fdaEmbarazo'][] = sprintf('la celda FDA embarazo dice «%s»: A, B, C, D, X o vacía, para sin dato', (string)$payload['fdaEmbarazo']);
			}
		}

		if (array_key_exists('ges', $payload)) {
			foreach ($payload['ges'] as $number) {
				if (!MedicationService::isGesNumber($number)) {
					$problems['ges'][] = sprintf('la celda GES trae «%s»: un número de problema GES', (string)$number);
				}
			}
			// The write's own list cap on what it would keep — the deduped
			// count, not the cell's pieces — so the refusal Aplicar would wrap
			// for the whole lote is said here, where the planilla is still open.
			if (count($this->derivedGes($payload['ges'])) > MedicationService::LIST_CAP) {
				$problems['ges'][] = self::listCapProblem('GES', 'números GES');
			}
		}

		if (array_key_exists('restricciones', $payload)
			&& count($this->derivedRestrictions($payload['restricciones'])) > MedicationService::LIST_CAP) {
			$problems['restricciones'][] = self::listCapProblem('Restricciones', 'restricciones');
		}

		try {
			$payload = $this->concentration($payload, $stored);
		} catch (InvalidMedicationException $e) {
			$problems[$e->getMessage() === MedicationService::UNIT_WITHOUT_VALUE ? 'mg' : 'unit'][] = $e->getMessage();
		}

		// The stored value stays as written, and so does one typed beside its unit (mgTyped).
		$mg = trim((string)($cells['mg'] ?? ''));
		if ($workbook && $mg !== trim((string)($stored['comparable']['mg'] ?? '')) && $mg !== ($cells['mgTyped'] ?? null)) {
			$sentence = CsvReader::twoReadings($mg);
			if ($sentence !== null) {
				$problems['mg'][] = $sentence;
			}
		}

		foreach (MedicationService::CELL_CAPS as $key => [$max, $column]) {
			if (array_key_exists($key, $payload) && mb_strlen(trim((string)$payload[$key])) > $max) {
				$problems[$key][] = sprintf('la celda %s pasa de %d caracteres', $column, $max);
			}
		}

		// An empty cell is «sin dato»; a name no level answers to is a problem: a row never owes a level.
		if (array_key_exists('breastfeedingLevel', $payload)) {
			$name = trim((string)$payload['breastfeedingLevel']);
			$payload['breastfeedingLevelId'] = $levels[VocabularyService::slugFor($name)] ?? null;
			if ($name !== '' && $payload['breastfeedingLevelId'] === null) {
				$problems['breastfeedingLevelId'][] = sprintf('el nivel de lactancia «%s» no existe', $name);
			}
		}

		// Vocabulary: the labels fold with the same rule the seed's slugs
		// were pre-folded with (EnsureSeedData's promise), so a label typed
		// — or imported — always finds the row it names.
		$categoryId = null;
		if (array_key_exists('categoria', $payload)) {
			$slug = VocabularyService::slugFor((string)$payload['categoria']);
			$categoryId = $slug === '' ? null : ($categories[$slug] ?? null);
			if ($categoryId === null) {
				// A cell blank after trim carries no Categoría terapéutica, the
				// same as a missing column: one representation for "no category",
				// so the review never names an empty label as a category that
				// does not exist.
				$pending['categoria'] = trim((string)$payload['categoria']) === ''
					? null
					: (string)$payload['categoria'];
			}
		} elseif ($stored === null) {
			// A new record whose row carries no Categoría cannot be created
			// without one: the review says so, and a correction supplies it.
			$pending['categoria'] = null;
		}

		$abasteceIds = [];
		$unknownChannels = [];
		if (array_key_exists('abastece', $payload)) {
			foreach ($payload['abastece'] as $label) {
				$slug = VocabularyService::slugFor((string)$label);
				$match = $slug === '' ? null : ($channels[$slug] ?? null);
				if ($match !== null) {
					$abasteceIds[] = $match;
				} else {
					$unknownChannels[] = (string)$label;
				}
			}
			if ($unknownChannels !== []) {
				$pending['abastece'] = $unknownChannels;
			}
			// The write's own list cap on what it would keep once the owed
			// channels exist: the matched ids plus one channel per distinct unknown slug,
			// each counted once — a repeated label names the channel it already
			// named.
			$kept = count(array_unique($abasteceIds)) + count(array_unique(array_map(
				static fn (string $label): string => VocabularyService::slugFor($label),
				$unknownChannels,
			)));
			if ($kept > MedicationService::LIST_CAP) {
				$problems['abastece'][] = self::listCapProblem('Abastece', 'canales de abastece');
			}
		}

		// The one case a stored restriction cannot round-trip: the planilla's
		// separator inside a free-text value splits into two restrictions on
		// the way back, and applying that would silently rewrite the stored
		// record — so the row is flagged for the person to fix in the app,
		// where the restriction is editable, and import again. Detected by
		// re-splitting the stored values' own join: only a stored separator
		// can make the two lists disagree while their joined text still
		// reads the same.
		if ($stored !== null && array_key_exists('restricciones', $payload)) {
			$incoming = $this->derivedRestrictions($payload['restricciones']);
			if ($incoming !== $this->derivedRestrictions($stored['restricciones'])
				&& $this->derivedRestrictions(CsvGrammar::split(CsvGrammar::join($stored['restricciones']))) === $incoming) {
				$problems['restricciones'][] = 'una restricción guardada contiene «|», el separador de la planilla: corrígela en el medicamento y vuelve a importar';
			}
		}

		$payload['categoryId'] = $categoryId;
		$payload['abasteceIds'] = $abasteceIds;
		$payload['pending'] = $pending;
		// Each field's sentence, for the form that corrects the row.
		$problems = array_map(static fn (array $sentences): string => implode('; ', $sentences), $problems);
		$owed = $this->pendingNotes($pending);
		$payload['problems'] = $problems + $owed;

		if ($problems !== []) {
			return [
				'payload' => $payload,
				'disposition' => ImportRow::DISPOSITION_UNSUPPORTED,
				'status' => ImportRow::STATUS_INVALID,
				'notes' => implode('; ', $problems),
			];
		}

		if ($stored === null) {
			$disposition = ImportRow::DISPOSITION_CREATE;
		} elseif ($stored['retired']) {
			$disposition = ImportRow::DISPOSITION_SKIPPED;
		} elseif ($pending !== []) {
			// Provisional: the row would change the record once it is corrected — the exact
			// disposition is derived then, and the apply only ever walks a resolved row.
			$disposition = ImportRow::DISPOSITION_UPDATE;
		} else {
			$disposition = $this->differs($stored, $this->derivedInput($payload)) ? ImportRow::DISPOSITION_UPDATE : ImportRow::DISPOSITION_UNCHANGED;
		}

		$status = $this->statusFor($pending);

		return [
			'payload' => $payload,
			'disposition' => $disposition,
			'status' => $status,
			'notes' => implode('; ', $owed)
				?: ($disposition === ImportRow::DISPOSITION_SKIPPED ? 'el registro está retirado: la importación solo lo restaura si lo marcas' : null),
		];
	}

	/**
	 * The row's value and unit, written into its payload: the unit written one way, and a unit
	 * inside the «Mg» cell split out into it.
	 *
	 * @param array<string, mixed> $payload
	 * @param ?array<string, mixed> $stored
	 * @return array<string, mixed>
	 * @throws InvalidMedicationException when the row's cells make no concentración
	 */
	private function concentration(array $payload, ?array $stored): array {
		$unit = MedicationService::unit(trim((string)($payload['unit'] ?? '')));
		if (array_key_exists('unit', $payload)) {
			$payload['unit'] = $unit;
		}
		$mg = trim((string)($payload['mg'] ?? ''));
		$storedMg = trim((string)($stored['comparable']['mg'] ?? ''));

		// A cell that repeats the stored value, beside no unit or the stored one, stays as written.
		$kept = $mg === $storedMg && ($unit === '' || $unit === (string)($stored['comparable']['unit'] ?? ''));
		if (array_key_exists('mg', $payload) && !$kept) {
			[$value, $inCell] = MedicationService::splitUnit($mg);
			if ($inCell !== null) {
				if ($unit !== '' && $unit !== $inCell) {
					throw new InvalidMedicationException(sprintf('la celda Mg dice «%s» y la celda Unidad «%s»: deja una sola unidad', $mg, $unit));
				}
				[$payload['mg'], $payload['unit']] = [$value, $inCell];
				$payload['mgTyped'] = $value;
			}
		}

		if (($payload['unit'] ?? '') !== '') {
			$value = trim((string)($payload['mg'] ?? $storedMg));
			if ($value === '') {
				throw new InvalidMedicationException(MedicationService::UNIT_WITHOUT_VALUE);
			}
			// Refused here as the write would refuse it, so it is one problem row and not the whole lote.
			MedicationService::valueBeside($value, $payload['unit']);
		}

		return $payload;
	}

	/**
	 * The refusal sentence a sí/no cell the one flag rule cannot read
	 * earns — stated once for the doors that meet the cell: the row judge
	 * stages it, and the derivation throws it rather than read No.
	 */
	private static function flagCellProblem(string $key, mixed $cell): string {
		return sprintf('la celda %s dice «%s»: escribe Sí o No', self::FLAG_CELLS[$key], (string)$cell);
	}

	/**
	 * The review sentence for a multi-value cell over the write's own list
	 * cap — cap()'s words restated where the person still has the planilla
	 * open, so the review says the same refusal Aplicar would have wrapped
	 * for the whole lote.
	 */
	private static function listCapProblem(string $column, string $what): string {
		return sprintf('la celda %s pasa de %d %s', $column, MedicationService::LIST_CAP, $what);
	}

	/**
	 * The status a judged row derives from: one that still owes a word is left out,
	 * a retired Medicamento's row included, because applying may restore it.
	 *
	 * @param array<string, mixed> $pending
	 */
	private function statusFor(array $pending): string {
		return $pending === [] ? ImportRow::STATUS_STAGED : ImportRow::STATUS_UNRESOLVED_VOCABULARY;
	}

	/**
	 * The sentences that say what the review still owes, by the field that settles each.
	 *
	 * @param array<string, mixed> $pending
	 * @return array<string, string>
	 */
	private function pendingNotes(array $pending): array {
		$notes = [];

		if (array_key_exists('categoria', $pending)) {
			$notes['categoryId'] = $pending['categoria'] !== null
				? sprintf('la categoría «%s» no existe: declárala en la revisión', (string)$pending['categoria'])
				: 'la fila no trae Categoría: declárala en la revisión';
		}

		if (array_key_exists('abastece', $pending)) {
			$labels = array_map(static fn (string $label): string => '«' . $label . '»', $pending['abastece']);
			$notes['abastece'] = count($labels) === 1
				? sprintf('el canal %s no existe: decláralo en «Configuración»', $labels[0])
				: sprintf('los canales %s no existen: decláralos en «Configuración»', implode(' y ', $labels));
		}

		return $notes;
	}

	/** @return array<string, int> folded slug → category id */
	private function categoryIndex(): array {
		$index = [];
		foreach ($this->categories->findAll() as $category) {
			$index[$category->getSlug()] = (int)$category->getId();
		}

		return $index;
	}

	/** @return array<string, int> folded slug → breastfeeding level id */
	private function levelIndex(): array {
		$index = [];
		foreach ($this->levels->findAll() as $level) {
			$index[VocabularyService::slugFor($level->getName())] = (int)$level->getId();
		}

		return $index;
	}

	/** @return array<string, int> folded slug → channel id */
	private function channelIndex(): array {
		$index = [];
		foreach ($this->channels->findAll() as $channel) {
			$index[$channel->getSlug()] = (int)$channel->getId();
		}

		return $index;
	}

	/**
	 * Every stored medication, live and retired, keyed by the código the
	 * planilla matches on — with its comparable fields and its three child
	 * lists beside it. The bulk `IN` reads are the zero-JOIN doctrine
	 * (TaxonomyService::tree's fold, restated): one clinic's vademécum is
	 * hundreds of rows, read once per stage.
	 *
	 * @return array<string, array{retired: bool, comparable: array<string, mixed>, ges: list<int>, restricciones: list<string>, abastece: list<int>}>
	 */
	private function storedByCodigo(): array {
		$all = [...$this->medications->findAll(), ...$this->medications->findRetired()];
		$ids = array_map(static fn ($m): int => (int)$m->getId(), $all);

		$children = $this->children->forIds($ids);

		$byCodigo = [];
		foreach ($all as $medication) {
			$id = (int)$medication->getId();
			$byCodigo[$medication->getCodigo()] = [
				'retired' => (bool)$medication->getRetired(),
				'comparable' => $medication->comparable(),
			] + $children[$id];
		}

		return $byCodigo;
	}

	/**
	 * Whether applying this input would change anything a person can see —
	 * territorio's `differs()`, restated for a record whose comparable set
	 * carries three child lists. Only the keys the planilla carries are
	 * compared: a column the file does not have is a field the apply leaves
	 * alone, and comparing it against the stored value would flip every row
	 * of a narrow planilla into an update that changed nothing.
	 *
	 * @param array<string, mixed> $stored
	 * @param array<string, mixed> $input
	 */
	private function differs(array $stored, array $input): bool {
		$storedSide = $stored['comparable'];
		foreach (['ges', 'restricciones', 'abastece'] as $child) {
			if (array_key_exists($child, $input)) {
				$storedSide[$child] = $stored[$child];
			}
		}

		// Sorted because the two are built in different orders and `!==` on
		// arrays is order-sensitive; strict so a stored '' never reads as null.
		$storedSide = array_intersect_key($storedSide, $input);
		ksort($storedSide);
		ksort($input);

		return $storedSide !== $input;
	}

	/**
	 * The MedicationService input a validated payload derives to — the same
	 * normalizations the service itself applies (trim, blank becomes null,
	 * deduped lists), stated here so the stage's prediction IS the apply's
	 * write: a row judged unchanged must apply as a no-op, or the apply
	 * would stamp updated_at on a record nobody touched. Only the keys the
	 * planilla carries are derived.
	 *
	 * Public because ApplyService is the other half of that contract: the
	 * derivation is stated once, and the phase that writes reads the same
	 * one the phase that judged predicted with.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 * @throws InvalidImportException when a sí/no cell the one flag rule cannot read reaches the derivation
	 */
	public function derivedInput(array $payload): array {
		$input = [];

		if (array_key_exists('codigo', $payload)) {
			$input['codigo'] = trim((string)$payload['codigo']);
		}
		if (array_key_exists('producto', $payload)) {
			$input['producto'] = trim((string)$payload['producto']);
		}

		foreach (['farmaco', 'mg', 'unit', 'presentacion', 'programa', 'indicacion', 'dosificacion', 'precauciones', 'observaciones', 'ajusteRenal', 'pregnancyNote', 'breastfeedingNote'] as $key) {
			if (array_key_exists($key, $payload)) {
				$value = trim((string)$payload[$key]);
				$input[$key] = $value === '' ? null : $value;
			}
		}

		foreach (array_keys(self::FLAG_CELLS) as $key) {
			// A cell the one flag rule cannot read is refused with the
			// sentence the review stages, never read as No: a No would
			// clear a stored Sí the cell did not say.
			if (array_key_exists($key, $payload)) {
				$flag = MedicationService::flag($payload[$key]);
				if ($flag === null) {
					throw new InvalidImportException(self::flagCellProblem($key, $payload[$key]));
				}
				$input[$key] = $flag;
			}
		}
		if (array_key_exists('fdaEmbarazo', $payload)) {
			$input['fdaEmbarazo'] = strtoupper(trim((string)$payload['fdaEmbarazo'])) ?: null;
		}
		if (array_key_exists('breastfeedingLevel', $payload)) {
			$input['breastfeedingLevelId'] = $payload['breastfeedingLevelId'] ?? null;
		}
		if (array_key_exists('ges', $payload)) {
			$input['ges'] = $this->derivedGes($payload['ges']);
		}
		if (array_key_exists('restricciones', $payload)) {
			$input['restricciones'] = $this->derivedRestrictions($payload['restricciones']);
		}
		if (array_key_exists('abastece', $payload)) {
			$input['abastece'] = array_values(array_unique($payload['abasteceIds'] ?? []));
		}
		if (($payload['categoryId'] ?? null) !== null) {
			$input['categoryId'] = (int)$payload['categoryId'];
		}

		return $input;
	}

	/**
	 * The MedicationService::gesList twin — a validated row's numbers, so
	 * the comparison predicts the write.
	 *
	 * @param list<mixed> $values
	 * @return list<int>
	 */
	private function derivedGes(array $values): array {
		$numbers = [];
		foreach ($values as $value) {
			if (MedicationService::isGesNumber($value)) {
				$numbers[] = (int)$value;
			}
		}

		return array_values(array_unique($numbers));
	}

	/**
	 * The MedicationService::restrictionList twin — one line each, drop
	 * empties, dedupe.
	 *
	 * @param list<mixed> $values
	 * @return list<string>
	 */
	private function derivedRestrictions(array $values): array {
		$restrictions = [];
		foreach ($values as $value) {
			$value = MedicationService::oneLine((string)$value);
			if ($value !== '') {
				$restrictions[] = $value;
			}
		}

		return array_values(array_unique($restrictions));
	}
}
