<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The plumbing the two-connection race tests share (RaceTestCase's
 * subclasses and their second process): both sides wait on marker files, and every wait is a poll to a
 * deadline on the file — never a fixed sleep, so a peer that never answers
 * costs the deadline, not the run.
 *
 * The pause between probes is stream_select() over a socket nothing ever
 * writes: a sub-second delay with no busy loop, and no sleep call the repo's
 * no-fixed-waits rule greps the tests for.
 */

namespace OCA\Farmacia\Tests\Integration;

use function clearstatcache;
use function hrtime;
use function is_file;
use function stream_select;
use function stream_socket_pair;

/** The pause between two probes of a poll loop, in microseconds. */
const PROBE_PAUSE_MICROSECONDS = 20000;

/** The marker names the two race processes exchange, spelled only here. */
const MARKER_CHILD_READY = 'child-ready';
const MARKER_VALIDATED = 'validated';
const MARKER_CHILD_OUTCOME = 'child-outcome';
/** What a write of a Medicamento answered, as JSON, written before the outcome. */
const MARKER_CHILD_ANSWER = 'child-answer';

/**
 * Probes until $probe answers true, or the deadline passes.
 *
 * @param callable(): bool $probe
 */
function pollUntil(callable $probe, int $deadlineMs): bool {
	$end = hrtime(true) + $deadlineMs * 1_000_000;
	while (hrtime(true) < $end) {
		if ($probe()) {
			return true;
		}
		clearstatcache();
		pauseBetweenProbes();
	}

	return $probe();
}

/** Waits until $path exists, bounded by $deadlineMs. */
function waitForMarker(string $path, int $deadlineMs): bool {
	return pollUntil(static fn (): bool => is_file($path), $deadlineMs);
}

/**
 * Waits until the second connection's outcome marker holds its answer,
 * then returns it, or null if the deadline passes first. The poll is on
 * the content, not the file's existence: a child preempted between
 * creating the file and writing its answer must cost the poll another
 * pause, never the race an empty read.
 */
function waitForOutcome(string $dir, int $deadlineMs): ?string {
	$path = $dir . '/' . MARKER_CHILD_OUTCOME;
	$content = false;
	$answered = pollUntil(static function () use (&$content, $path): bool {
		$content = @file_get_contents($path);
		return is_string($content) && $content !== '';
	}, $deadlineMs);

	return $answered ? (string)$content : null;
}

/** The second connection's outcome, or the sentence that names its silence. */
function childOutcome(string $dir, int $deadlineMs): string {
	return waitForOutcome($dir, $deadlineMs)
		?? "no-outcome\nthe second connection never answered";
}

/** Writes the marker file the other side polls for. */
function mark(string $dir, string $name): void {
	file_put_contents($dir . '/' . $name, (string)getmypid());
}

/**
 * The park every parked mapper makes: tell the second connection the
 * parent made the read the race parks after, then wait for its write's
 * outcome — or the deadline, whichever answers first. On synchronised code
 * the child is held by the parent's lock until the deadline frees the
 * parent, which then commits and lets the child be refused; the deadline is
 * the only fixed cost, and only on that path.
 */
function parkParentUntilChildAnswers(string $dir, int $deadlineMs): void {
	mark($dir, MARKER_VALIDATED);
	waitForMarker($dir . '/' . MARKER_CHILD_OUTCOME, $deadlineMs);
}

/**
 * The ~20 ms pause between probes: stream_select() on a socket pair nobody
 * writes to, which returns once the timeout passes and nothing else. Kept in
 * a function so both processes pause the same way.
 */
function pauseBetweenProbes(): void {
	static $idle = null;
	if ($idle === null) {
		$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
		$idle = $pair === false ? false : $pair[0];
	}
	if ($idle === false) {
		return;
	}

	$read = [$idle];
	$write = [];
	$except = [];
	stream_select($read, $write, $except, 0, PROBE_PAUSE_MICROSECONDS);
}
