<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Db\CategoryMapper;
use OCA\Farmacia\Db\ChannelMapper;
use OCA\Farmacia\Db\MedicationAbasteceMapper;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Service\VocabularyService;
use OCP\AppFramework\Db\Entity;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use Throwable;

/**
 * The name race against the real database: a rename of a word and an add —
 * or a second rename — whose labels fold to the same name, the rename
 * parked between its name check and its write, the other write running on
 * a second connection (a whole second PHP process, so the two sides hold
 * two database connections, as two people would).
 *
 * On code that does not serialise the vocabulary's writers both commit and
 * two words carry the name — the pickers list it twice, and the next
 * planilla import folds that label to the slug of whichever word it
 * resolved to, silently moving every Medicamento under it; on code that
 * does, the second write gets the same name-taken refusal a sequential
 * write gets.
 */
final class VocabularyNameRaceTest extends VocabularyRaceTestCase {
	/** @var array<string, list<string>> the slugs the second connection (or a parked parent write) may have committed, per table, wiped in tearDown */
	private array $raced = [];

	protected function tearDown(): void {
		parent::tearDown();
		foreach ($this->raced as $table => $slugs) {
			$qb = $this->db()->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->in('slug', $qb->createNamedParameter($slugs, IQueryBuilder::PARAM_STR_ARRAY)))
				->executeStatement();
		}
		$this->raced = [];
	}

	public function testAnAddRacingARenameIsRefusedWithTheNameTakenSentence(): void {
		$this->raceForTheSameName('category', 'add');
	}

	public function testASecondRenameRacingARenameIsRefusedWithTheNameTakenSentence(): void {
		$this->raceForTheSameName('category', 'rename');
	}

	public function testTheChannelMirrorRefusesAnAddRacingARename(): void {
		$this->raceForTheSameName('channel', 'add');
	}

	public function testTheChannelMirrorRefusesASecondRenameRacingARename(): void {
		$this->raceForTheSameName('channel', 'rename');
	}

	public function testRacingAddsWithDifferentNamesBothCommit(): void {
		$parentLabel = 'Odontología en carrera ' . uniqid();
		$childLabel = 'Corticoide en carrera ' . uniqid();
		$this->raced['farmacia_category'][] = VocabularyService::slugFor($parentLabel);
		$this->raced['farmacia_category'][] = VocabularyService::slugFor($childLabel);

		$this->startChild(['category', 'add', $childLabel, '-']);
		$dir = $this->signals;

		$parentRefusal = null;
		try {
			$this->serviceWithParkedWrites('category')->addCategory($parentLabel);
		} catch (Throwable $e) {
			$parentRefusal = $e;
		}
		$outcome = $this->childOutcome($dir);
		$this->closeChild();

		self::assertNull($parentRefusal, 'the parked add must commit: ' . $parentRefusal?->getMessage());
		[$kind] = explode("\n", $outcome, 2);
		self::assertSame('added', $kind, "the second connection's add must commit too; it answered: $outcome");
		$labels = array_column(Server::get(VocabularyService::class)->categories(), 'label');
		self::assertContains($parentLabel, $labels, "the parked add's word must answer in the served list");
		self::assertContains($childLabel, $labels, "the second connection's word must answer in the served list");
	}

	public function testRacingRenamesWithDifferentNamesBothCommit(): void {
		$unique = uniqid();
		$this->addCategoryTracked('Dental en carrera ' . $unique);
		$this->addCategoryTracked('Corticoide en carrera ' . $unique);
		$parentLabel = 'Odontología en carrera ' . $unique;
		$childLabel = 'Antibiótico en carrera ' . $unique;

		$this->startChild(['category', 'rename', VocabularyService::slugFor('Corticoide en carrera ' . $unique), $childLabel]);
		$dir = $this->signals;

		$parentRefusal = null;
		try {
			$this->serviceWithParkedWrites('category')->renameCategory(VocabularyService::slugFor('Dental en carrera ' . $unique), $parentLabel);
		} catch (Throwable $e) {
			$parentRefusal = $e;
		}
		$outcome = $this->childOutcome($dir);
		$this->closeChild();

		self::assertNull($parentRefusal, 'the parked rename must commit: ' . $parentRefusal?->getMessage());
		[$kind] = explode("\n", $outcome, 2);
		self::assertSame('renamed', $kind, "the second connection's rename must commit too; it answered: $outcome");
		$labels = array_column(Server::get(VocabularyService::class)->categories(), 'label');
		self::assertContains($parentLabel, $labels, "the parked rename's word must carry its new name in the served list");
		self::assertContains($childLabel, $labels, "the second connection's word must carry its new name in the served list");
	}

	/**
	 * One parked rename on this connection against one write on the second
	 * connection, both folding to the same name: the rename parks after its
	 * name check (the seam the interleaving is forced through), the second
	 * connection's write commits during the park, and the rename's write
	 * then lands — unless the code serialises the vocabulary's writers, in
	 * which case the second connection's write waits on the parked
	 * rename's lock and is refused once the rename has committed.
	 *
	 * @param 'category'|'channel' $vocabulary
	 * @param 'add'|'rename' $childOperation the write the second connection runs
	 */
	private function raceForTheSameName(string $vocabulary, string $childOperation): void {
		$unique = uniqid();
		$sourceLabel = ($vocabulary === 'category' ? 'Dental' : 'Urgencias') . ' en carrera ' . $unique;
		$collidingLabel = 'Odontología en carrera ' . $unique;
		$this->raced[$this->table($vocabulary)][] = VocabularyService::slugFor($collidingLabel);

		$childArgument = $collidingLabel;
		if ($childOperation === 'rename') {
			$childWord = ($vocabulary === 'category' ? 'Corticoide' : 'Correos') . ' en carrera ' . $unique;
			$this->addWordTracked($vocabulary, $childWord);
			$childArgument = VocabularyService::slugFor($childWord);
		}
		$this->addWordTracked($vocabulary, $sourceLabel);

		$this->startChild([$vocabulary, $childOperation, $childArgument, $childOperation === 'rename' ? $collidingLabel : '-']);
		$dir = $this->signals;

		$rename = $vocabulary === 'category' ? 'renameCategory' : 'renameChannel';
		$parentRefusal = null;
		try {
			$this->serviceWithParkedWrites($vocabulary)->{$rename}(VocabularyService::slugFor($sourceLabel), $collidingLabel);
		} catch (Throwable $e) {
			$parentRefusal = $e;
		}
		$outcome = $this->childOutcome($dir);
		$this->closeChild();

		[$kind, $message] = explode("\n", $outcome, 2);
		$refusals = ($parentRefusal !== null ? 1 : 0) + ($kind === 'refused' ? 1 : 0);
		self::assertSame(1, $refusals, 'exactly one of the two writes must be refused — two words with the same name is the misroute the import builds on; the rename: '
			. ($parentRefusal?->getMessage() ?? 'succeeded') . "; the second connection's $childOperation: $outcome");
		self::assertSame('refused', $kind, "the second connection's write must be the refused one; it answered: $outcome");
		self::assertStringContainsString($this->nameTakenSentence($vocabulary), $message, "the refused write must be the name-taken refusal; it answered: $outcome");

		$words = $vocabulary === 'category'
			? Server::get(VocabularyService::class)->categories()
			: Server::get(VocabularyService::class)->abastece();
		$carriers = array_filter($words, static fn (array $word): bool => $word['label'] === $collidingLabel);
		self::assertCount(1, $carriers, 'exactly one word must carry the colliding name after the race — the pickers would list it twice otherwise');
	}

	/**
	 * The parent side of the race: the real VocabularyService on this
	 * process's connection, with the one mapper whose writes park — the
	 * seam the interleaving is forced through.
	 *
	 * @param 'category'|'channel' $vocabulary
	 */
	private function serviceWithParkedWrites(string $vocabulary): VocabularyService {
		$parked = $vocabulary === 'category'
			? new ParkedWriteCategoryMapper($this->db(), $this->signals, self::PARK_DEADLINE_MS)
			: new ParkedWriteChannelMapper($this->db(), $this->signals, self::PARK_DEADLINE_MS);

		return new VocabularyService(
			$vocabulary === 'category' ? $parked : Server::get(CategoryMapper::class),
			$vocabulary === 'category' ? Server::get(ChannelMapper::class) : $parked,
			Server::get(MedicationMapper::class),
			Server::get(MedicationAbasteceMapper::class),
			$this->db(),
		);
	}

	/** The second connection's outcome, or the sentence that names its silence. */
	private function childOutcome(string $dir): string {
		return waitForMarker($dir . '/' . MARKER_CHILD_OUTCOME, self::CHILD_DEADLINE_MS)
			? (string)file_get_contents($dir . '/' . MARKER_CHILD_OUTCOME)
			: "no-outcome\nthe second connection never answered";
	}

	/** @param 'category'|'channel' $vocabulary */
	private function addWordTracked(string $vocabulary, string $label): void {
		if ($vocabulary === 'category') {
			$this->addCategoryTracked($label);
		} else {
			$this->addChannelTracked($label);
		}
	}

	/** @param 'category'|'channel' $vocabulary */
	private function table(string $vocabulary): string {
		return $vocabulary === 'category' ? 'farmacia_category' : 'farmacia_abastece';
	}

	/** @param 'category'|'channel' $vocabulary */
	private function nameTakenSentence(string $vocabulary): string {
		return $vocabulary === 'category' ? 'Ya existe una categoría con ese nombre.' : 'Ya existe un canal con ese nombre.';
	}
}

/**
 * The mapper that pins the interleaving: before the write it was handed
 * lands, it signals the second connection and waits — a poll to a deadline
 * on the child write's outcome file — so the second connection's write
 * commits between the parked write's name check and its own write. Every
 * write through it parks; the race hands it the mapper of the vocabulary
 * under test, and only the parent's one write runs through it. On
 * synchronised code the second connection's write is held by the parked
 * write's lock until the deadline frees the parked write, which then
 * commits and lets the second connection's name check refuse; the deadline
 * is the only fixed cost, and only on that path.
 */
final class ParkedWriteCategoryMapper extends CategoryMapper {
	public function __construct(
		IDBConnection $db,
		private readonly string $signals,
		private readonly int $deadlineMs,
	) {
		parent::__construct($db);
	}

	public function insert(Entity $word): Entity {
		parkParentUntilChildAnswers($this->signals, $this->deadlineMs);

		return parent::insert($word);
	}

	public function update(Entity $word): Entity {
		parkParentUntilChildAnswers($this->signals, $this->deadlineMs);

		return parent::update($word);
	}
}

/** The channel mirror of ParkedWriteCategoryMapper, same park before the write. */
final class ParkedWriteChannelMapper extends ChannelMapper {
	public function __construct(
		IDBConnection $db,
		private readonly string $signals,
		private readonly int $deadlineMs,
	) {
		parent::__construct($db);
	}

	public function insert(Entity $word): Entity {
		parkParentUntilChildAnswers($this->signals, $this->deadlineMs);

		return parent::insert($word);
	}

	public function update(Entity $word): Entity {
		parkParentUntilChildAnswers($this->signals, $this->deadlineMs);

		return parent::update($word);
	}
}
