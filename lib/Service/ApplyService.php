<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Service;

use DateTime;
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
 * The second phase of the two-phase import: landing a reviewed batch, and
 * taking it back out again.
 *
 * Staging (ImportService) is where nothing is written; this service is where
 * the medication tables finally move. Every row lands through
 * MedicationService — the one write path — because the stage's prediction
 * was derived against it (ImportService::derivedInput's own contract): a
 * row judged unchanged must apply as a no-op: a write on a record the
 * batch does not change would replace its last_batch_id, and the undo of
 * an earlier batch would skip it.
 *
 * One transaction over the whole walk, where territorio commits each row
 * alone: there, the shared RevisionLog cursor had to see every write
 * serialised; farmacia has no cursor, so a batch that fails at row 300
 * rolls back to the review the person approved — all of it, not 299 rows
 * of it. The MedicationService create and update calls inside each open
 * their own transaction (MedicationMapper::transactionally); on the pinned
 * stack (Nextcloud 34, DBAL 3 with savepoints off) a nested begin/commit is
 * a no-op and a nested rollback marks the connection rollback-only, so the
 * outer rollBack() still wins — verified in the container against the same
 * Nextcloud 34 the suite pins (OC\DB\ConnectionAdapter over DBAL 3's
 * Connection:beginTransaction/commit/rollBack), the way the OCS header was.
 * PINNED, not just observed: `ApplyRollbackTest` stages a real batch whose
 * Nth row provably fails at apply time and asserts zero rows landed and
 * the batch is still staged (L2-11) — the container observation above is
 * now the test's failure message, which is where an invariant belongs.
 *
 * Apply also retires the Medicamentos a person ticked among those the Planilla
 * does not bring; the Lote records them, having no row for them. It restores the
 * retired ones whose row a person ticked, with the Planilla's values; the row
 * records it.
 *
 * The revert is the inverse walk over the same rows (territorio's
 * RevertService, minus its RevisionLog): what the apply created is retired
 * — never deleted, so the search offers it back — what it updated is
 * overlaid with the before-image captured at apply time (and retired again
 * where the apply restored it), and what it retired is restored. Nothing is
 * undone blindly: a medication touched since the apply (its last write is
 * not the batch's: a hand edit, or a later batch's own apply) is left
 * exactly as it is and counted, because silently discarding someone's
 * work is the failure a revert exists to prevent. The revert is itself a
 * batch (reverts_id), so the undo is recorded where every run is; undoing
 * an undo is refused with the honest alternative — import the planilla
 * again.
 */
class ApplyService {
	private const BAD_RETIREMENTS = 'La lista de medicamentos por retirar no es válida.';
	private const BAD_RESTORATIONS = 'La lista de medicamentos por restaurar no es válida.';

	public function __construct(
		private ImportBatchMapper $batches,
		private ImportRowMapper $rows,
		private MedicationMapper $medications,
		private MedicationService $medicationService,
		private ImportService $import,
	) {
	}

	/**
	 * Land a reviewed batch: every create and update row writes through
	 * MedicationService inside one transaction, each update row carries its
	 * before-image from now on, and the batch closes as applied with its
	 * counters re-tallied from the rows as they were walked — the stage-time
	 * plan is stale the moment a correction re-judged a row.
	 *
	 * A row with a problem, unknown vocabulary included, is left out and does
	 * not stop the others: one bad row costing the person the other four
	 * hundred is what the staged review exists to prevent. It is stored as
	 * unsupported, so the counters and the revert take it for what it was.
	 *
	 * @param mixed $retire the ticked Medicamentos, as `[{id, codigo}]` with the código the review showed
	 * @param mixed $shown the ids of every Medicamento the review listed as missing
	 * @param mixed $restore the ticked rows of retired Medicamentos, as `[{id, codigo}]` with the row's id and código
	 * @param mixed $marks row id → the `mark` the review served with each changing or retired row; null from occ
	 * @return array{batch: array<string, mixed>, rows: list<array<string, mixed>>} the review document, re-served: the batch applied, its rows with their before-images
	 * @throws DoesNotExistException when there is no such batch
	 * @throws InvalidImportException when the batch is not staged, there is nothing to apply, or the world moved under a row or a ticked entry
	 */
	public function apply(int $batchId, mixed $retire = [], mixed $shown = [], mixed $restore = [], mixed $marks = null): array {
		$batch = $this->batches->find($batchId);

		if ($batch->getState() !== ImportBatch::STATE_STAGED) {
			throw new InvalidImportException('El lote ya no está en revisión.');
		}

		$rows = $this->rows->findAllForBatch($batchId);

		$landing = array_filter(
			$rows,
			static fn (ImportRow $row): bool => in_array($row->outcome(), [ImportRow::DISPOSITION_CREATE, ImportRow::DISPOSITION_UPDATE], true),
		);
		$ticked = $this->ticked($retire, self::BAD_RETIREMENTS);
		$restoring = $this->ticked($restore, self::BAD_RESTORATIONS);
		if (!is_array($shown) || !array_is_list($shown) || array_filter($shown, 'is_int') !== $shown) {
			throw new InvalidImportException(self::BAD_RETIREMENTS);
		}
		if ($landing === [] && $ticked === [] && $restoring === []) {
			throw new InvalidImportException('No hay nada que aplicar: ninguna fila crea ni cambia un medicamento.');
		}

		return $this->batches->transactionally(function () use ($batch, $rows, $batchId, $ticked, $shown, $restoring, $marks): array {
			// All of them, since missing() reads the whole list: an edit waits until the apply commits.
			$this->medications->lock();
			// Read before the rows are written, against the lists as they are.
			$moved = [];
			$retiring = $this->retiring($rows, $ticked, $shown, $moved);
			$this->markRestored($rows, $restoring, $moved);
			// occ reads and applies in one run, so it has no marks to compare.
			foreach ($marks === null ? [] : $rows as $row) {
				// RESTORE is a ticked retired row, as markRestored() left it.
				if (!in_array($row->outcome(), [ImportRow::DISPOSITION_UPDATE, ImportRow::DISPOSITION_RESTORE], true)) {
					continue;
				}
				$stored = $this->resolve($row);
				$mark = $marks[(int)$row->getId()] ?? null;
				if ($mark !== $this->import->mark($stored)) {
					// No mark at all is a page loaded before the review served them.
					$moved[] = sprintf($mark === null ? '«%s» llegó sin lo que revisaste: recarga la página' : '«%s» se editó', $stored->getProducto());
				}
			}
			if ($moved !== []) {
				throw new InvalidImportException(sprintf(
					'No se aplicó nada, porque la lista cambió desde la revisión: %s. Revisa el lote y vuelve a aplicar.',
					implode('; ', $moved),
				));
			}
			$counts = array_fill_keys(ImportRow::DISPOSITIONS, 0);

			foreach ($rows as $row) {
				$restores = $row->getDisposition() === ImportRow::DISPOSITION_RESTORE;
				if ($row->outcome() !== $row->getDisposition()) {
					$row->setDisposition($row->outcome());
					$this->rows->update($row);
				}
				$counts[$row->getDisposition()]++;

				if ($row->getDisposition() === ImportRow::DISPOSITION_CREATE) {
					// No before-image: there is nothing stored to go back to —
					// the row's inverse is the retirement the revert makes.
					$this->write($row, fn (): array
						=> $this->medicationService->create($this->import->derivedInput($this->payloadOf($row)), fromPlanilla: true));
				} elseif ($restores || $row->getDisposition() === ImportRow::DISPOSITION_UPDATE) {
					$stored = $this->resolve($row);
					// Read inside the transaction: a colleague's save in between lands in the image, not under it.
					$row->setBeforeValues((string)json_encode($this->import->beforeImage($stored), JSON_UNESCAPED_UNICODE));
					if ($restores) {
						$row->setNotes('restaurado con los valores de la planilla');
					}
					$this->rows->update($row);
					$this->write($row, function () use ($row, $stored, $restores): ?array {
						$id = (int)$stored->getId();
						$input = $this->import->derivedInput($this->payloadOf($row));
						if ($restores) {
							$this->medicationService->restore($id);
						} elseif ($this->medicationService->changes($id, $input) === []) {
							return null;
						}

						return $this->medicationService->update($id, $input, fromPlanilla: true);
					});
				}
			}

			foreach ($retiring as $medication) {
				$this->medicationService->retire($medication['id']);
				$this->medications->nameLastBatch($medication['id'], $batchId);
			}
			if ($retiring !== []) {
				$batch->setRetirements((string)json_encode($retiring, JSON_UNESCAPED_UNICODE));
			}

			$batch->setCreated($counts[ImportRow::DISPOSITION_CREATE]);
			$batch->setUpdated($counts[ImportRow::DISPOSITION_UPDATE] + $counts[ImportRow::DISPOSITION_RESTORE]);
			$batch->setUnchanged($counts[ImportRow::DISPOSITION_UNCHANGED]);
			$batch->setSkipped($counts[ImportRow::DISPOSITION_SKIPPED]);
			$batch->setDuplicates($counts[ImportRow::DISPOSITION_DUPLICATE]);
			$batch->setUnsupported($counts[ImportRow::DISPOSITION_UNSUPPORTED]);
			$batch->setState(ImportBatch::STATE_APPLIED);
			$batch->setAppliedAt(new DateTime());
			$this->batches->update($batch);

			return $this->import->review($batchId);
		});
	}

	/**
	 * Close a staged batch without landing anything. The rows stay — they are
	 * the record of what was refused — but every door that could still move
	 * them is shut: correct() and apply() both read the state and refuse a
	 * batch that is no longer in review.
	 *
	 * @return array{batch: array<string, mixed>, rows: list<array<string, mixed>>}
	 * @throws DoesNotExistException when there is no such batch
	 * @throws InvalidImportException when the batch is not staged
	 */
	public function discard(int $batchId): array {
		$batch = $this->batches->find($batchId);

		if ($batch->getState() !== ImportBatch::STATE_STAGED) {
			throw new InvalidImportException('El lote ya no está en revisión.');
		}

		$batch->setState(ImportBatch::STATE_DISCARDED);
		$this->batches->update($batch);

		return $this->import->review($batchId);
	}

	/**
	 * Take an applied batch back out. The answer is the revert's own batch —
	 * recorded, with its counters — because the undo is itself part of the
	 * provenance the batches list shows.
	 *
	 * @return array<string, mixed> the revert batch, as the list shows it
	 * @throws DoesNotExistException when there is no such batch
	 * @throws InvalidImportException when the batch is not applied, is itself a revert, or is already undone
	 */
	public function revert(int $batchId, ?string $actor): array {
		$original = $this->batches->find($batchId);

		if ($original->getState() !== ImportBatch::STATE_APPLIED) {
			throw new InvalidImportException('Solo se puede deshacer un lote aplicado.');
		}
		// A revert batch carries no rows of its own, so undoing it would walk
		// nothing; the planilla — still wherever the person keeps it — is the
		// honest way back.
		if ($original->getRevertsId() !== null) {
			throw new InvalidImportException('Un deshacer no se puede deshacer: importa la planilla de nuevo.');
		}
		if ($this->batches->isUndone($batchId)) {
			throw new InvalidImportException('Ese lote ya está deshecho.');
		}

		return $this->batches->transactionally(function () use ($original, $actor): array {
			// Before any word, as an edit does: an edit of a row still to undo waits until the undo commits.
			$this->medications->lock();
			$revert = new ImportBatch();
			$revert->setActor($actor);
			$revert->setStartedAt(new DateTime());
			// Born applied: there is nothing to review in an undo, so there
			// is no review to skip.
			$revert->setState(ImportBatch::STATE_APPLIED);
			$revert->setAppliedAt(new DateTime());
			// The provenance of what it undoes: the same file, named by the
			// run it belongs to.
			$revert->setOriginalFilename($original->getOriginalFilename());
			$revert->setFileHash($original->getFileHash());
			$revert->setRevertsId((int)$original->getId());
			$revert = $this->batches->insert($revert);

			$updated = 0;
			$skipped = 0;

			foreach ($this->rows->findAllForBatch((int)$original->getId()) as $row) {
				if (!in_array($row->getDisposition(), [ImportRow::DISPOSITION_CREATE, ImportRow::DISPOSITION_UPDATE, ImportRow::DISPOSITION_RESTORE], true)) {
					// Nothing to take back: unchanged, skipped, duplicate and
					// unsupported rows never landed.
					continue;
				}

				try {
					$undone = $this->undoRow($original, $row);
				} catch (DoesNotExistException|InvalidMedicationException) {
					// One record this revert cannot put back — a category or
					// channel removed since the apply, say. Left as it is and
					// counted, rather than aborting: a half-undone batch is
					// worse than one that says what it could not reach.
					$undone = false;
				}

				$undone ? $updated++ : $skipped++;
			}

			foreach ($original->retired() as $retired) {
				try {
					$restored = $this->restoreRetired($original, $retired['id']);
				} catch (DoesNotExistException|InvalidMedicationException) {
					$restored = false;
				}

				$restored ? $updated++ : $skipped++;
			}

			$revert->setUpdated($updated);
			$revert->setSkipped($skipped);
			$this->batches->update($revert);

			return $revert->toClient();
		});
	}

	/**
	 * One row's inverse, guarded: false where the record is no longer this
	 * batch's to touch.
	 *
	 * @throws DoesNotExistException when the código no longer resolves
	 * @throws InvalidMedicationException when the service refuses the inverse
	 */
	private function undoRow(ImportBatch $original, ImportRow $row): bool {
		$medication = $this->medications->findByCodigo($row->getCodigo());

		if ($this->touchedSince($original, $medication)) {
			return false;
		}

		if ($row->getDisposition() === ImportRow::DISPOSITION_CREATE) {
			// The inverse of a create is retirement, never deletion: the
			// record keeps its data and the search offers it back. A
			// medication retired by hand trips the guard above.
			$this->medicationService->retire((int)$medication->getId());

			return true;
		}

		// The inverse of an update is the before-image, whole: every field
		// and all three child lists, so the overlay is a restore rather than
		// a merge. A category or channel the apply moved off was guarded by
		// the vocabulary's in-use count while it was referenced, but may be
		// gone since — the service's refusal is the catch above.
		$this->medicationService->update(
			(int)$medication->getId(),
			json_decode((string)$row->getBeforeValues(), true) ?? [],
			fromPlanilla: true,
		);
		if ($row->getDisposition() === ImportRow::DISPOSITION_RESTORE) {
			$this->medicationService->retire((int)$medication->getId());
		}

		return true;
	}

	/**
	 * The touched-since guard: a hand edit or a later batch's apply wrote the Medicamento after this
	 * batch's apply, so this revert is not the last word on it. Every write path sets last_batch_id
	 * (MedicationMapper): it does not depend on the clock, as updated_at and its whole seconds do.
	 */
	private function touchedSince(ImportBatch $original, Medication $medication): bool {
		// Not written since the upgrade that added last_batch_id: only the stamps can tell.
		return $medication->getLastBatchId() === null
			? $medication->getUpdatedAt() > $original->getAppliedAt()
			: $medication->getLastBatchId() !== (int)$original->getId();
	}

	/** False where the retired Medicamento was touched since the apply. */
	private function restoreRetired(ImportBatch $original, int $id): bool {
		if ($this->touchedSince($original, $this->medications->find($id))) {
			return false;
		}
		$this->medicationService->restore($id);

		return true;
	}

	/**
	 * The ticked entries as the browser sends them, one per id.
	 *
	 * @return array<int, string> id → the código the review showed
	 * @throws InvalidImportException when the input is no such list
	 */
	private function ticked(mixed $list, string $refusal): array {
		$ticked = [];
		foreach (is_array($list) ? $list : [null] as $entry) {
			if (!is_array($entry) || !is_int($entry['id'] ?? null) || !is_string($entry['codigo'] ?? null)) {
				throw new InvalidImportException($refusal);
			}
			$ticked[$entry['id']] = $entry['codigo'];
		}

		return $ticked;
	}

	/**
	 * The ticked Medicamentos, still as the person saw them: each active, under the same código,
	 * and missing from the Planilla; and none listed as missing that the review did not show.
	 *
	 * @param ImportRow[] $rows
	 * @param array<int, string> $ticked
	 * @param list<int> $shown
	 * @param list<string> $moved gains a sentence for each one that is not
	 * @return list<array<string, mixed>> ImportService::missing()'s entries for them
	 * @throws InvalidImportException when a ticked id names no Medicamento
	 */
	private function retiring(array $rows, array $ticked, array $shown, array &$moved): array {
		if ($ticked === []) {
			return [];
		}

		$missing = array_column($this->import->missing($rows), null, 'id');
		$retiring = [];
		foreach ($ticked as $id => $codigo) {
			try {
				$medication = $this->medications->find($id);
			} catch (DoesNotExistException $e) {
				throw new InvalidImportException(self::BAD_RETIREMENTS, 0, $e);
			}

			if ($medication->getRetired()) {
				$moved[] = sprintf('«%s» ya está retirado', $medication->getProducto());
			} elseif ($medication->getCodigo() !== $codigo) {
				$moved[] = sprintf('«%s» cambió de código, de %s a %s', $medication->getProducto(), $codigo, $medication->getCodigo());
			} elseif (!isset($missing[$id])) {
				$moved[] = sprintf('«%s» ahora viene en la planilla', $medication->getProducto());
			} else {
				$retiring[] = $missing[$id];
			}
		}

		foreach (array_diff_key($missing, array_flip($shown)) as $appeared) {
			$moved[] = sprintf('«%s» ahora no viene en la planilla', $appeared['producto']);
		}

		return $retiring;
	}

	/**
	 * The ticked rows, each still a retired Medicamento's row under the código the person saw:
	 * from here on the walk restores it.
	 *
	 * @param ImportRow[] $rows
	 * @param array<int, string> $ticked row id → código
	 * @param list<string> $moved gains a sentence for each one that is not
	 * @throws InvalidImportException when a ticked id is no row of the Lote
	 */
	private function markRestored(array $rows, array $ticked, array &$moved): void {
		$byId = [];
		foreach ($rows as $row) {
			$byId[(int)$row->getId()] = $row;
		}

		foreach ($ticked as $id => $codigo) {
			$row = $byId[$id] ?? throw new InvalidImportException(self::BAD_RESTORATIONS);
			$name = $this->payloadOf($row)['producto'] ?? $codigo;

			if ($row->outcome() !== ImportRow::DISPOSITION_SKIPPED || $row->getCodigo() !== $codigo) {
				$moved[] = sprintf('«%s» cambió en la planilla', $name);
				continue;
			}
			if ($row->owesWord()) {
				$moved[] = sprintf('«%s» tiene una categoría o un canal sin declarar, importa la planilla de nuevo', $name);
				continue;
			}

			$medication = $this->resolve($row);
			if (!$medication->getRetired()) {
				$moved[] = sprintf('«%s» ya no está retirado', $medication->getProducto());
			} else {
				// The walk stores it with the row's before-image.
				$row->setDisposition(ImportRow::DISPOSITION_RESTORE);
			}
		}
	}

	/**
	 * One row's write, the Medicamento marked as this Lote's when there was
	 * one, with its refusal re-said naming the row it belongs to: a 422 that says only
	 * «El registro está retirado.» does not say which of four hundred rows
	 * it means.
	 *
	 * @param callable(): ?array<string, mixed> $action answers with the written Medicamento, null when it wrote nothing
	 */
	private function write(ImportRow $row, callable $action): void {
		try {
			$written = $action();
			if ($written !== null) {
				$this->medications->nameLastBatch((int)$written['id'], $row->getBatchId());
			}
		} catch (InvalidMedicationException $e) {
			throw new InvalidImportException(sprintf(
				'La línea %d no se pudo aplicar: %s',
				$row->getLineNumber(),
				$e->getMessage(),
			), 0, $e);
		}
	}

	/**
	 * The stored medication an update row is about to overwrite. A refusal,
	 * not a skip: the batch is one transaction, so a código that stopped
	 * resolving costs the whole apply nothing — the honest answer to a
	 * world that moved under the review.
	 *
	 * @throws InvalidImportException when the código no longer resolves
	 */
	private function resolve(ImportRow $row): Medication {
		try {
			return $this->medications->findByCodigo($row->getCodigo());
		} catch (DoesNotExistException $e) {
			throw new InvalidImportException(sprintf(
				'La línea %d actualizaría el código «%s», que ya no está en la lista: importa la planilla de nuevo.',
				$row->getLineNumber(),
				$row->getCodigo(),
			), 0, $e);
		}
	}

	/** @return array<string, mixed> */
	private function payloadOf(ImportRow $row): array {
		return json_decode((string)$row->getPayload(), true) ?? [];
	}
}
