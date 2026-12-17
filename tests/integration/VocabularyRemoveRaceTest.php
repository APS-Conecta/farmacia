<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Db\Category;
use OCA\Farmacia\Db\CategoryMapper;
use OCA\Farmacia\Db\Channel;
use OCA\Farmacia\Db\ChannelMapper;
use OCA\Farmacia\Db\MedicationAbasteceMapper;
use OCA\Farmacia\Db\MedicationGesMapper;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Db\MedicationRestrictionMapper;
use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\VocabularyService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use OCP\Server;
use Throwable;

/**
 * The race the in-use guard exists for, against the real database: a
 * Medicamento save reading a vocabulary word while a remove of that same
 * word runs on a second connection (a whole second PHP process, so the two
 * sides hold two database connections, as two people would).
 *
 * The interleaving is pinned, not timed: the save's word read happens in a
 * mapper that parks the save after reading the word, until the remove has
 * answered (or the park deadline passes), so the remove's count and delete
 * land between the save's read and its write — the order that orphans a row.
 * On code that does not serialise the two writes both succeed and the
 * Medicamento references a word that no longer exists; on code that does,
 * one write is refused and no reference dangles.
 */
final class VocabularyRemoveRaceTest extends IntegrationTestCase {
	/**
	 * How long the save's parked read waits for the remove's answer. The
	 * remove finishes within milliseconds on unsynchronised code; on
	 * synchronised code it is held by the save's row lock, and this deadline
	 * frees the save to commit — which lets the remove run its count and be
	 * refused by it. The deadline only ever fires on the synchronised path.
	 */
	private const PARK_DEADLINE_MS = 2000;
	/** The second process boots a whole Nextcloud; this bounds each wait on it. */
	private const CHILD_DEADLINE_MS = 30000;

	/** @var resource|null the second connection's process, torn down in tearDown */
	private $child = null;
	/** @var list<resource> its stdout and stderr pipes */
	private array $childPipes = [];
	/** @var string|null the directory the two processes exchange marker files in */
	private ?string $signals = null;

	protected function tearDown(): void {
		$this->closeChild();
		if ($this->signals !== null) {
			array_map('unlink', glob($this->signals . '/*') ?: []);
			rmdir($this->signals);
			$this->signals = null;
		}
		parent::tearDown();
	}

	public function testAConcurrentRemoveOfTheCategoryASaveJustReadLeavesNoDanglingReference(): void {
		$wordId = $this->addCategoryTracked('Categoría en carrera');

		$this->race('category', 'categoria_en_carrera', $wordId, [
			'codigo' => 'RACE-70-C-' . uniqid(),
			'producto' => 'Producto de prueba',
			'categoryId' => $wordId,
		]);
	}

	public function testAConcurrentRemoveOfTheChannelASaveJustAssignedLeavesNoDanglingReference(): void {
		$wordId = $this->addChannelTracked('Canal en carrera');

		$this->race('channel', 'canal_en_carrera', $wordId, [
			'codigo' => 'RACE-70-X-' . uniqid(),
			'producto' => 'Producto de prueba',
			'categoryId' => $this->categoryIdBySlug('otros'),
			'abastece' => [$wordId],
		]);
	}

	/**
	 * Runs one Medicamento save and one remove of the same word on two
	 * connections, the save parked between its word read and its write, then
	 * asserts the two outcomes the guard exists to give: exactly one of the
	 * two writes refused, and no Medicamento referencing a word that no
	 * longer exists.
	 *
	 * @param array<string, mixed> $input
	 */
	private function race(string $vocabulary, string $slug, int $wordId, array $input): void {
		$dir = $this->signals = sys_get_temp_dir() . '/farmacia-race-' . uniqid();
		mkdir($dir, 0700, true);

		$this->child = proc_open(
			['php', __DIR__ . '/concurrent-vocabulary-remove.php', $vocabulary, $slug, $dir],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);
		$this->childPipes = $pipes;
		self::assertIsResource($this->child, 'the second connection must start as its own process');
		self::assertTrue(waitForMarker($dir . '/child-ready', self::CHILD_DEADLINE_MS), 'the second connection must boot the instance');

		$save = $this->saveOnTheParentConnection($vocabulary, $dir);
		$saveRefusal = null;
		try {
			$this->created[] = (int)$save->create($input)['id'];
		} catch (Throwable $e) {
			$saveRefusal = $e;
		}

		$outcome = waitForMarker($dir . '/remove-outcome', self::CHILD_DEADLINE_MS)
			? (string)file_get_contents($dir . '/remove-outcome')
			: "no-outcome\nthe second connection never answered";
		$this->closeChild();

		// The Medicamento the save wrote must still resolve through the word
		// it was filed under: a reference to a word that no longer exists is
		// exactly the dangling reference the in-use guard exists to prevent.
		if ($saveRefusal === null) {
			$stored = Server::get(MedicationService::class)->read((int)$this->created[array_key_last($this->created)]);
			$referenced = $vocabulary === 'category'
				? [$stored['categoryId']]
				: $stored['abastece'];
			foreach ($referenced as $wordIdStored) {
				try {
					$this->wordMapper($vocabulary)->find((int)$wordIdStored);
				} catch (DoesNotExistException) {
					self::fail("the Medicamento references a $vocabulary that no longer exists — the dangling reference the in-use guard exists to prevent");
				}
			}
		}

		[$kind, $message] = explode("\n", $outcome, 2);
		$refusals = ($saveRefusal !== null ? 1 : 0) + ($kind === 'refused' ? 1 : 0);
		self::assertSame(1, $refusals, 'exactly one of the two writes must be refused; save: '
			. ($saveRefusal?->getMessage() ?? 'succeeded') . "; remove: $outcome");
		self::assertSame('refused', $kind, "the remove must be the refused write; it answered: $outcome");
		self::assertStringContainsString('No se puede quitar', $message, "the refused write must be the remove's in-use refusal; it answered: $outcome");
	}

	/**
	 * The save side of the race: the real MedicationService on this
	 * process's connection, with the one mapper whose word read is parked —
	 * the seam the interleaving is forced through.
	 */
	private function saveOnTheParentConnection(string $vocabulary, string $dir): MedicationService {
		$parked = $vocabulary === 'category'
			? new ParkedCategoryMapper($this->db(), $dir, self::PARK_DEADLINE_MS)
			: new ParkedChannelMapper($this->db(), $dir, self::PARK_DEADLINE_MS);

		return new MedicationService(
			Server::get(MedicationMapper::class),
			Server::get(MedicationGesMapper::class),
			Server::get(MedicationRestrictionMapper::class),
			Server::get(MedicationAbasteceMapper::class),
			$vocabulary === 'category' ? $parked : Server::get(CategoryMapper::class),
			$vocabulary === 'category' ? Server::get(ChannelMapper::class) : $parked,
			Server::get(VocabularyService::class),
		);
	}

	/** @return CategoryMapper|ChannelMapper the mapper of the vocabulary under race */
	private function wordMapper(string $vocabulary): CategoryMapper|ChannelMapper {
		return $vocabulary === 'category'
			? Server::get(CategoryMapper::class)
			: Server::get(ChannelMapper::class);
	}

	/** Closes the second process: drains and closes its pipes, waits bounded for its exit, and only ever terminates the exact resource this test started. */
	private function closeChild(): void {
		if (!is_resource($this->child)) {
			return;
		}
		foreach ($this->childPipes as $pipe) {
			fclose($pipe);
		}
		$this->childPipes = [];

		$end = hrtime(true) + self::CHILD_DEADLINE_MS * 1_000_000;
		while (proc_get_status($this->child)['running'] && hrtime(true) < $end) {
			pauseBetweenProbes();
		}
		if (proc_get_status($this->child)['running']) {
			proc_terminate($this->child);
		}
		proc_close($this->child);
		$this->child = null;
	}
}

/**
 * The mapper that pins the interleaving: after the real read answers the
 * word, it signals the second connection and waits — a poll to a deadline on
 * the remove's outcome file — so the remove's count and delete land between
 * the save's word read and its write. Every word read through it parks; the
 * race tests hand it the one mapper whose only word read is the race word. On
 * synchronised code the remove is held by the save's row lock until the
 * deadline frees the save, which then commits and lets the remove be refused
 * by its count; the deadline is the only fixed cost, and only on that path.
 */
final class ParkedCategoryMapper extends CategoryMapper {
	public function __construct(
		IDBConnection $db,
		private readonly string $signals,
		private readonly int $deadlineMs,
	) {
		parent::__construct($db);
	}

	public function find(int $id): Category {
		$word = parent::find($id);
		mark($this->signals, 'validated');
		waitForMarker($this->signals . '/remove-outcome', $this->deadlineMs);

		return $word;
	}
}

/** The channel mirror of ParkedCategoryMapper, same park after the read. */
final class ParkedChannelMapper extends ChannelMapper {
	public function __construct(
		IDBConnection $db,
		private readonly string $signals,
		private readonly int $deadlineMs,
	) {
		parent::__construct($db);
	}

	public function find(int $id): Channel {
		$word = parent::find($id);
		mark($this->signals, 'validated');
		waitForMarker($this->signals . '/remove-outcome', $this->deadlineMs);

		return $word;
	}
}
