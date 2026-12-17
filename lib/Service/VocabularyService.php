<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Service;

use APS\Common\Text;
use OCA\Farmacia\Db\Category;
use OCA\Farmacia\Db\CategoryMapper;
use OCA\Farmacia\Db\Channel;
use OCA\Farmacia\Db\ChannelMapper;
use OCA\Farmacia\Db\MedicationAbasteceMapper;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Exception\InvalidVocabularyException;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Throwable;

/**
 * The two vocabularies the app draws its filters and pickers from: the
 * therapeutic categories and the ABASTECE supply channels. Editable by the
 * whole team, like every other write in the app — the safety net is the
 * in-use guard, not permissions.
 *
 * Every write method answers with the whole served list, on territorio's
 * rationale: a single row would make the client splice it in — a second
 * description of the same list that can disagree with it.
 *
 * The two vocabularies are one shape (id, slug, label) under one set of
 * rules, so each rule is stated once: `cleanLabel()` judges what a word may
 * contain, `slugFor()` derives the address, `refuseIfNameTaken()` keeps
 * every label answering to its own word, `refuseIfInUse()` guards
 * removal. The two public method families differ only in which table a
 * rule runs over.
 */
class VocabularyService {
	/** farmacia_category.label and farmacia_abastece.label are VARCHAR(128). */
	private const LABEL_LENGTH = 128;

	private const NAME_TAKEN = 'Ya existe %s con ese nombre.';

	public function __construct(
		private CategoryMapper $categories,
		private ChannelMapper $channels,
		private MedicationMapper $medications,
		private MedicationAbasteceMapper $assignments,
		private IDBConnection $db,
	) {
	}

	/** @return list<array{id: int, slug: string, label: string}> */
	public function categories(): array {
		return array_map(static fn ($c) => [
			'id' => (int)$c->getId(),
			'slug' => $c->getSlug(),
			'label' => $c->getLabel(),
		], $this->categories->findAll());
	}

	/** @return list<array{id: int, slug: string, label: string}> */
	public function abastece(): array {
		return array_map(static fn ($c) => [
			'id' => (int)$c->getId(),
			'slug' => $c->getSlug(),
			'label' => $c->getLabel(),
		], $this->channels->findAll());
	}

	public function addCategory(string $label): array {
		$this->addWord($this->categories, Category::class, $label, 'una categoría');

		return $this->categories();
	}

	public function addChannel(string $label): array {
		$this->addWord($this->channels, Channel::class, $label, 'un canal');

		return $this->abastece();
	}

	/**
	 * Renames. The slug is what survives — territorio's findBySlug
	 * rationale, still true here: the label moves and the id differs per
	 * install, so a client that wants to address one word has exactly one
	 * stable name for it. Nothing here regenerates the slug, and a new
	 * label is refused when its fold answers to another word
	 * (`refuseIfNameTaken()`).
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException when no category carries that slug
	 * @throws InvalidVocabularyException when the label is not one this app stores, or is another word's name
	 */
	public function renameCategory(string $slug, string $label): array {
		$this->renameWord($this->categories, $slug, $label, 'una categoría');

		return $this->categories();
	}

	/** The channel mirror of `renameCategory()`, same shape and same rules. */
	public function renameChannel(string $slug, string $label): array {
		$this->renameWord($this->channels, $slug, $label, 'un canal');

		return $this->abastece();
	}

	/**
	 * Removes a category nothing uses: refused while any medication is
	 * classified under it, retired medications included (territorio#ADR-0016's orphan
	 * argument — see `refuseIfInUse()`). Nothing is reclassified or
	 * destroyed on the person's behalf, and there is no `?force` for a
	 * caller to find anywhere.
	 *
	 * The word's row is locked (`lockWord()`) before the count, and a
	 * Medicamento save that is about to reference the word takes the same
	 * lock inside its own write transaction (MedicationService::recheckWords),
	 * so the two writes never both land: the remove that loses the lock sees
	 * the save's Medicamento in the count and is refused below; the save that
	 * loses it reads the word gone and is refused with «La categoría %d no
	 * existe.». The transaction around the lock, count and delete is what
	 * makes them land together — it takes no lock and blocks nothing.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException when no category carries that slug
	 * @throws InvalidVocabularyException while any medication, live or retired, is filed under it
	 */
	public function removeCategory(string $slug): array {
		// The slug resolves before the transaction opens, so the row lock is
		// the transaction's first statement: a read ahead of it would fix the
		// snapshot the count later re-reads on databases with transaction-wide
		// snapshots (MySQL's REPEATABLE READ) and hide the very Medicamento the
		// lock waited for; reading after it counts current committed rows.
		$word = $this->categories->findBySlug($slug);
		$id = (int)$word->getId();

		return $this->transactionally(function () use ($id): array {
			$word = $this->lockWord($this->categories, $id);
			$count = $this->medications->countByCategory($id);
			$this->refuseIfInUse(
				$count,
				$word->getLabel(),
				$count === 1 ? 'medicamento clasificado ahí' : 'medicamentos clasificados ahí',
				'Reclasifícalos',
			);
			$this->categories->delete($word);

			return $this->categories();
		});
	}

	/** The channel mirror of `removeCategory()` — the word's row is locked
	 * before the count, and the count runs over the channel assignments,
	 * every one of which is a reference the schema will not catch. */
	public function removeChannel(string $slug): array {
		$word = $this->channels->findBySlug($slug);
		$id = (int)$word->getId();

		// The same wrap, mirrored: lock the row, then count.
		return $this->transactionally(function () use ($id): array {
			$word = $this->lockWord($this->channels, $id);
			$count = $this->assignments->countByChannel($id);
			$this->refuseIfInUse(
				$count,
				$word->getLabel(),
				$count === 1 ? 'medicamento que proviene de este canal' : 'medicamentos que provienen de este canal',
				'Quítalo de cada medicamento',
			);
			$this->channels->delete($word);

			return $this->abastece();
		});
	}

	/**
	 * The one serialisation point between a vocabulary remove and a
	 * Medicamento save: writes the word's own row inside the caller's OPEN
	 * write transaction, which takes that row's write lock and holds it to
	 * the transaction's end, then reads the word back. `FOR UPDATE` / `FOR
	 * SHARE` would say this in one word on PostgreSQL and MySQL but does not
	 * exist in SQLite, so the lock is a self-assignment the row matches —
	 * `SET id = <id> WHERE id = <id>` — which every database this app runs
	 * on treats as a write of the row it matched, and which no value changes.
	 * The remove calls this before it counts, the save (MedicationService,
	 * `recheckWords()`) before it writes; outside an open transaction the
	 * statement autocommits and the lock is gone the moment it returns.
	 *
	 * @param CategoryMapper|ChannelMapper $mapper
	 * @throws \OCP\AppFramework\Db\DoesNotExistException when no word carries that id
	 */
	public function lockWord(CategoryMapper|ChannelMapper $mapper, int $id): Category|Channel {
		$qb = $this->db->getQueryBuilder();
		$qb->update($mapper->getTableName())
			->set('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();

		return $mapper->find($id);
	}

	/**
	 * A copy of MedicationMapper's public transactionally(): the M1-promotion
	 * candidate, noted here so the canon wave finds it.
	 *
	 * @param callable(): T $work
	 * @return T
	 */
	private function transactionally(callable $work): mixed {
		$this->db->beginTransaction();
		try {
			$written = $work();
			$this->db->commit();

			return $written;
		} catch (Throwable $e) {
			$this->db->rollBack();

			throw $e;
		}
	}

	/**
	 * The one add, for either vocabulary: judge the label, derive the slug,
	 * insert. The unique index guards slugs, concurrent adds included, and
	 * `refuseIfNameTaken()` refuses the label folds the index cannot see,
	 * with the same sentence. It names the LABEL,
	 * because the slug is derived and the person never typed it: «Comité de
	 * Vivienda» colliding with «comité de vivienda» is two people typing
	 * what should be one word, and the message has to say it that way.
	 *
	 * @param CategoryMapper|ChannelMapper $mapper
	 * @param class-string<Category|Channel> $class
	 */
	private function addWord(CategoryMapper|ChannelMapper $mapper, string $class, string $label, string $kind): void {
		$clean = $this->cleanLabel($label);
		$slug = self::slugFor($clean);
		if ($slug === '') {
			throw new InvalidVocabularyException('El nombre necesita alguna letra o algún número.');
		}

		$word = new $class();
		$word->setSlug($slug);
		$word->setLabel($clean);

		try {
			// No lock, no race closed: the slug index guards concurrent adds; nothing guards concurrent renames.
			$this->transactionally(function () use ($mapper, $clean, $kind, $word): void {
				$this->refuseIfNameTaken($mapper, $clean, null, $kind);
				$mapper->insert($word);
			});
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			throw new InvalidVocabularyException(sprintf(self::NAME_TAKEN, $kind));
		}
	}

	/** The one rename, for either vocabulary: `addWord()`'s mirror, the slug kept. */
	private function renameWord(CategoryMapper|ChannelMapper $mapper, string $slug, string $label, string $kind): void {
		$this->transactionally(function () use ($mapper, $slug, $label, $kind): void {
			$word = $mapper->findBySlug($slug);
			$clean = $this->cleanLabel($label);
			$this->refuseIfNameTaken($mapper, $clean, $slug, $kind);
			$word->setLabel($clean);
			$mapper->update($word);
		});
	}

	/**
	 * The planilla finds a word again by the fold of its label, so a label
	 * is refused when its fold answers to another word: that word's slug,
	 * or the fold of its label, which the slug index cannot see. '' answers
	 * to no word, and the word's own slug answers to itself, exactly as
	 * ImportService resolves.
	 *
	 * @param ?string $own the slug of the word being renamed, null for an add
	 */
	private function refuseIfNameTaken(CategoryMapper|ChannelMapper $mapper, string $label, ?string $own, string $kind): void {
		$fold = self::slugFor($label);
		if ($fold === '' || $fold === $own) {
			return;
		}
		foreach ($mapper->findAll() as $word) {
			if ($word->getSlug() === $own) {
				continue;
			}
			if ($fold === $word->getSlug() || $fold === self::slugFor($word->getLabel())) {
				throw new InvalidVocabularyException(sprintf(self::NAME_TAKEN, $kind));
			}
		}
	}

	/**
	 * The removal guard, territorio#ADR-0016's shape: called before any deletion, never
	 * after, and the count is the caller's — what would be orphaned, not
	 * what somebody is looking at.
	 *
	 * @param string $what how the counted things are named, already singular or plural
	 * @param string $tail the next step, already conjugated («Reclasifícalos…»)
	 */
	private function refuseIfInUse(int $count, string $label, string $what, string $tail): void {
		if ($count === 0) {
			return;
		}

		throw new InvalidVocabularyException(sprintf(
			'No se puede quitar «%s»: hay %d %s, incluidos los retirados. '
			. 'Para verlos, pulsa «Ver retirados» en la lista. %s y vuelve a intentarlo.',
			$label,
			$count,
			$what,
			$tail,
		));
	}

	/**
	 * What a person typed, or a refusal that says what to fix.
	 *
	 * The `|` refusal is the planilla round-trip's other half: the export
	 * joins a medication's GES numbers and channels with the separator, so
	 * a vocabulary label carrying it would come back from a spreadsheet as
	 * two values — the word is refused where it is typed rather than
	 * corrupted where it is exported. Both vocabularies: one rule, stated
	 * once, over both tables.
	 */
	private function cleanLabel(string $label): string {
		$clean = trim($label);
		if ($clean === '') {
			throw new InvalidVocabularyException('El nombre no puede quedar vacío.');
		}
		if (mb_strlen($clean) > self::LABEL_LENGTH) {
			throw new InvalidVocabularyException(sprintf('El nombre no puede pasar de %d caracteres.', self::LABEL_LENGTH));
		}
		if (str_contains($clean, '|')) {
			throw new InvalidVocabularyException('El nombre no puede contener «|»: es el separador con el que la planilla une varios valores en una celda.');
		}

		return $clean;
	}

	/**
	 * The identifier a label makes — the shared rule, stated once in
	 * aps-common's Text (L0-03/L2-04). Kept as a static forward so every call
	 * site (the planilla headings, the admin write doors, the tests) keeps
	 * working unchanged.
	 */
	public static function slugFor(string $label): string {
		return Text::slugFor($label);
	}
}
