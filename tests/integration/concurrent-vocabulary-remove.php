#!/usr/bin/env php
<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The second connection of the vocabulary race tests
 * (VocabularyRemoveRaceTest): a whole PHP process, so the removeCategory /
 * removeChannel under test runs on its own database connection while the
 * parent PHPUnit process holds the Medicamento save open between its word
 * read and its write.
 *
 * Boots the same instance the suite runs against, bounds every row-lock wait
 * with a lock timeout (a remove that would wait on the save's row lock for
 * ever is refused instead of hanging the test), waits for the save's word
 * read signal, removes the word, and answers with the outcome file the
 * parent's parked mapper waits on.
 */

require __DIR__ . '/bootstrap.php';

use OCA\Farmacia\Service\VocabularyService;
use OCP\IDBConnection;
use OCP\Server;
use function OCA\Farmacia\Tests\Integration\mark;
use function OCA\Farmacia\Tests\Integration\waitForMarker;
use const OCA\Farmacia\Tests\Integration\MARKER_CHILD_READY;
use const OCA\Farmacia\Tests\Integration\MARKER_REMOVE_OUTCOME;
use const OCA\Farmacia\Tests\Integration\MARKER_VALIDATED;

/**
 * The remove must not wait on a row lock longer than this: the parent's save
 * commits within its own park deadline, so this only ever fires when the
 * serialisation under test is broken — and turns a hung test into a refusal.
 */
const LOCK_TIMEOUT_MS = 10000;
/** The parent's save signals its word read well within this. */
const READ_SIGNAL_DEADLINE_MS = 30000;

[, $vocabulary, $slug, $dir] = $argv;
$remove = $vocabulary === 'category' ? 'removeCategory' : 'removeChannel';

Server::get(IDBConnection::class)->executeStatement('SET lock_timeout = ' . LOCK_TIMEOUT_MS);

mark($dir, MARKER_CHILD_READY);

if (!waitForMarker($dir . '/' . MARKER_VALIDATED, READ_SIGNAL_DEADLINE_MS)) {
	file_put_contents($dir . '/' . MARKER_REMOVE_OUTCOME, "unsynchronized\nthe save never signalled its word read");
	exit(0);
}

try {
	Server::get(VocabularyService::class)->{$remove}($slug);
	file_put_contents($dir . '/' . MARKER_REMOVE_OUTCOME, "removed\n");
} catch (\Throwable $e) {
	file_put_contents($dir . '/' . MARKER_REMOVE_OUTCOME, "refused\n" . get_class($e) . ': ' . $e->getMessage());
}
