<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

/**
 * The plumbing the vocabulary race tests share: the second connection is a
 * whole PHP process (concurrent-vocabulary-write.php) that boots the same
 * instance the suite runs against, so the two sides hold two database
 * connections, as two people would. This base starts it, waits for it to
 * boot, and tears it down bounded — terminating only the exact process it
 * started.
 */
abstract class VocabularyRaceTestCase extends IntegrationTestCase {
	/**
	 * How long the parent's parked write waits for the child's answer. The
	 * child finishes within milliseconds on unsynchronised code; on
	 * synchronised code it is held by the parent's lock, and this deadline
	 * frees the parent to commit — which lets the child run and be refused
	 * by the parent's write. The deadline only ever fires on the
	 * synchronised path.
	 */
	protected const PARK_DEADLINE_MS = 2000;
	/** The second process boots a whole Nextcloud; this bounds each wait on it. */
	protected const CHILD_DEADLINE_MS = 30000;

	/** @var resource|null the second connection's process, torn down in tearDown */
	protected $child = null;
	/** @var list<resource> its stdout and stderr pipes */
	protected array $childPipes = [];
	/** @var string|null the directory the two processes exchange marker files in */
	protected ?string $signals = null;

	protected function tearDown(): void {
		$this->closeChild();
		if ($this->signals !== null) {
			array_map('unlink', glob($this->signals . '/*') ?: []);
			rmdir($this->signals);
			$this->signals = null;
		}
		parent::tearDown();
	}

	/**
	 * Starts the second connection on the write it is told to run and waits
	 * for it to boot, so the parent's write can begin with it ready.
	 *
	 * @param list<string> $write the vocabulary, the operation (remove, add
	 *                            or rename), the slug or label it addresses,
	 *                            and the new label for a rename (a dash when
	 *                            the operation takes one argument)
	 * @return string the signals directory the parent reads the child's
	 *                markers from
	 */
	protected function startChild(array $write): string {
		$dir = $this->signals = sys_get_temp_dir() . '/farmacia-race-' . uniqid();
		mkdir($dir, 0700, true);
		$this->child = proc_open(
			['php', __DIR__ . '/concurrent-vocabulary-write.php', ...$write, $dir],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);
		$this->childPipes = $pipes;
		self::assertIsResource($this->child, 'the second connection must start as its own process');
		self::assertTrue(waitForMarker($dir . '/' . MARKER_CHILD_READY, self::CHILD_DEADLINE_MS), 'the second connection must boot the instance');

		return $dir;
	}

	/** Closes the second process: drains and closes its pipes, waits bounded for its exit, and only ever terminates the exact resource this test started. */
	protected function closeChild(): void {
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
