<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Service;

use APS\Common\Text;
use OCA\Farmacia\Db\BreastfeedingLevel;
use OCA\Farmacia\Db\BreastfeedingLevelMapper;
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
 * The three vocabularies the app draws its filters and pickers from: the
 * therapeutic categories, the ABASTECE supply channels and the breastfeeding
 * levels. Only editors reach the write methods over the web
 * (Access\EditorsOnly, ADR-0006); removing a word in use is refused.
 *
 * Every write method answers with the whole served list, on territorio's
 * rationale: a single row would make the client splice it in — a second
 * description of the same list that can disagree with it.
 *
 * Categories and channels are one shape (id, slug, label) under one set of
 * slug and label rules, so each rule is stated once: `cleanLabel()` judges what a word may
 * contain, `slugFor()` derives the address, `refuseIfNameTaken()` keeps
 * every label answering to its own word, `refuseIfInUse()` guards
 * removal. Their two public method families differ only in which table a
 * rule runs over.
 */
class VocabularyService {
	/** farmacia_category.label, farmacia_abastece.label and farmacia_breastfeeding.name are VARCHAR(128). */
	private const LABEL_LENGTH = 128;

	private const NAME_TAKEN = 'Ya existe %s con ese nombre.';

	/** A Nivel de lactancia's colours. */
	private const COLOURS = ['red', 'orange', 'green', 'grey'];

	public function __construct(
		private CategoryMapper $categories,
		private ChannelMapper $channels,
		private MedicationMapper $medications,
		private MedicationAbasteceMapper $assignments,
		private IDBConnection $db,
		private BreastfeedingLevelMapper $levels,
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

	/** @return list<array{id: int, name: string, colour: string}> most risk first */
	public function breastfeedingLevels(): array {
		return array_map(static fn ($level) => [
			'id' => (int)$level->getId(),
			'name' => $level->getName(),
			'colour' => $level->getColour(),
		], $this->levels->findAll());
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

	/** A new level goes last, as the one of least risk, in grey. */
	public function addBreastfeedingLevel(string $name): array {
		$clean = $this->cleanLabel($name);
		$this->refusingATakenName('un nivel', fn () => $this->transactionally(function () use ($clean): void {
			$this->lockVocabulary($this->levels);
			$this->refuseIfLevelNameTaken($clean, null);
			$level = new BreastfeedingLevel();
			$level->setName($clean);
			$level->setColour('grey');
			$orders = array_map(static fn ($other) => $other->getSortOrder(), $this->levels->findAll());
			$level->setSortOrder(max([0, ...$orders]) + 1);
			$this->levels->insert($level);
		}));

		return $this->breastfeedingLevels();
	}

	/**
	 * Renames, recolours or moves one level; what is null or 0 stays. A move swaps it with the
	 * neighbour above (-1) or below (1) and does nothing past either end.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException when no level carries that id
	 * @throws InvalidVocabularyException on a name or colour this app does not store
	 */
	public function updateBreastfeedingLevel(int $id, ?string $name = null, ?string $colour = null, int $move = 0): array {
		if ($colour !== null && !in_array($colour, self::COLOURS, true)) {
			throw new InvalidVocabularyException('Elige uno de los cuatro colores: rojo, naranja, verde o gris.');
		}
		$this->refusingATakenName('un nivel', fn () => $this->transactionally(function () use ($id, $name, $colour, $move): void {
			$this->lockVocabulary($this->levels);
			$level = $this->levels->find($id);
			if ($name !== null) {
				$clean = $this->cleanLabel($name);
				$this->refuseIfLevelNameTaken($clean, $id);
				$level->setName($clean);
			}
			if ($colour !== null) {
				$level->setColour($colour);
			}
			$this->levels->update($level);
			if ($move !== 0) {
				$this->moveLevel($id, $move <=> 0);
			}
		}));

		return $this->breastfeedingLevels();
	}

	/**
	 * `removeCategory()` for a level: the row is locked before the count, so a Medicamento save
	 * using it and this remove never both land.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException when no level carries that id
	 * @throws InvalidVocabularyException while any medication, live or retired, has it
	 */
	public function removeBreastfeedingLevel(int $id): array {
		return $this->transactionally(function () use ($id): array {
			$level = $this->lockWord($this->levels, $id);
			$count = $this->medications->countByBreastfeedingLevel($id);
			$this->refuseIfInUse(
				$count,
				$level->getName(),
				$count === 1 ? 'medicamento con este nivel' : 'medicamentos con este nivel',
				'Cámbialo en cada medicamento',
			);
			$this->levels->delete($level);

			return $this->breastfeedingLevels();
		});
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
	 * caller to find anywhere. The word's row is locked (`lockWord()`) before
	 * the count, so a Medicamento save using it and this remove never both land.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException when no category carries that slug
	 * @throws InvalidVocabularyException while any medication, live or retired, is filed under it
	 */
	public function removeCategory(string $slug): array {
		// The slug resolves before the transaction opens, so the lock is the
		// transaction's first statement (REPEATABLE READ would pin an earlier read).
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

	/** The channel mirror of `removeCategory()` — the count runs over the channel
	 * assignments, every one of which is a reference the schema will not catch. */
	public function removeChannel(string $slug): array {
		// The same wrap, mirrored (L2-07).
		$word = $this->channels->findBySlug($slug);
		$id = (int)$word->getId();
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

	/** Locks the word's row until the caller's open transaction ends, then reads it back — a self-assignment, since SQLite rejects `FOR UPDATE`. */
	public function lockWord(CategoryMapper|ChannelMapper|BreastfeedingLevelMapper $mapper, int $id): Category|Channel|BreastfeedingLevel {
		$qb = $this->db->getQueryBuilder();
		$qb->update($mapper->getTableName())
			->set('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();

		return $mapper->find($id);
	}

	/**
	 * Locks every word of the vocabulary until the caller's open
	 * transaction ends — a self-assignment over the whole table, since
	 * SQLite rejects `FOR UPDATE`. Every row, because the colliding write
	 * may be an add (a row that does not exist yet) or a rename of another
	 * word: no single row covers both. Taken as the write's first
	 * statement, it serialises the vocabulary's writers — on a
	 * vocabulary that holds rows, an overlapping add or rename blocks
	 * here until the earlier one has committed, and the name check that
	 * follows the lock sees the word that write committed; two adds
	 * racing on an empty vocabulary lock no rows and never block. For
	 * categories and channels the unique slug index refuses the colliding
	 * pair, so of two writes whose labels fold to the same word exactly
	 * one is refused; a level has no slug and its unique index compares
	 * exact names, so with no level left two racing adds whose names
	 * differ only in case or accents can both land.
	 */
	private function lockVocabulary(CategoryMapper|ChannelMapper|BreastfeedingLevelMapper $mapper): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($mapper->getTableName())
			->set('id', 'id')
			->executeStatement();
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
	 * insert. The write runs behind `lockVocabulary()`, so an overlapping
	 * rename or add commits before the check runs and one of the two is
	 * refused; the unique index still guards slugs, concurrent adds
	 * included, and `refuseIfNameTaken()` refuses the label folds the index
	 * cannot see, with the same sentence. It names the LABEL,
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

		$word = new $class();
		$word->setSlug($slug);
		$word->setLabel($clean);

		$this->refusingATakenName($kind, fn () => $this->transactionally(function () use ($mapper, $clean, $kind, $word): void {
			$this->lockVocabulary($mapper);
			$this->refuseIfNameTaken($mapper, $clean, null, $kind);
			$mapper->insert($word);
		}));
	}

	/** The unique index's refusal, said as the name check says it. */
	private function refusingATakenName(string $kind, callable $write): void {
		try {
			$write();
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
			$this->lockVocabulary($mapper);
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
	 * or the fold of its label, which the slug index cannot see. The word's
	 * own slug answers to itself, exactly as ImportService resolves.
	 *
	 * @param ?string $own the slug of the word being renamed, null for an add
	 */
	private function refuseIfNameTaken(CategoryMapper|ChannelMapper $mapper, string $label, ?string $own, string $kind): void {
		$fold = self::slugFor($label);
		if ($fold === $own) {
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

	/** `refuseIfNameTaken()` for a level, which has no slug: two names that fold alike are one name. */
	private function refuseIfLevelNameTaken(string $name, ?int $own): void {
		foreach ($this->levels->findAll() as $level) {
			if ((int)$level->getId() !== $own && self::slugFor($level->getName()) === self::slugFor($name)) {
				throw new InvalidVocabularyException(sprintf(self::NAME_TAKEN, 'un nivel'));
			}
		}
	}

	/** Swaps the level with its neighbour and renumbers the whole order. */
	private function moveLevel(int $id, int $step): void {
		$levels = array_values($this->levels->findAll());
		$from = array_search($id, array_map(static fn ($level) => (int)$level->getId(), $levels), true);
		$to = $from + $step;
		if (!isset($levels[$to])) {
			return;
		}
		[$levels[$from], $levels[$to]] = [$levels[$to], $levels[$from]];
		foreach ($levels as $position => $level) {
			$level->setSortOrder($position + 1);
			$this->levels->update($level);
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
			. 'Los retirados aparecen al buscarlos en la lista. %s y vuelve a intentarlo.',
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
	 * corrupted where it is exported. All three vocabularies: one rule,
	 * stated once, over the three tables.
	 *
	 * The fold refusal holds for both doors: the import resolves a word
	 * by the fold of its label, so a label with no letter or number would
	 * name no word on the way back — neither the add door nor the rename
	 * door stores one, and both refuse it with one sentence, stated here.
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
		if (self::slugFor($clean) === '') {
			throw new InvalidVocabularyException('El nombre necesita alguna letra o algún número.');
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
