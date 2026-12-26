#!/usr/bin/env php
<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The second connection of the race tests (RaceTestCase's subclasses): a
 * whole PHP process, so the write under test runs on its own database connection
 * while the parent PHPUnit process holds the other write open between its
 * read and its write.
 *
 * Boots the same instance the suite runs against, bounds every row-lock
 * wait with a lock timeout (a write that would wait on the parent's lock
 * for ever is refused instead of hanging the test), waits for the parent's
 * read signal, writes what it is told to, and answers with the outcome
 * file the parent's parked mapper waits on.
 */

require __DIR__ . '/bootstrap.php';

use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\VocabularyService;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use function OCA\Farmacia\Tests\Integration\mark;
use function OCA\Farmacia\Tests\Integration\waitForMarker;
use const OCA\Farmacia\Tests\Integration\MARKER_CHILD_ANSWER;
use const OCA\Farmacia\Tests\Integration\MARKER_CHILD_OUTCOME;
use const OCA\Farmacia\Tests\Integration\MARKER_CHILD_READY;
use const OCA\Farmacia\Tests\Integration\MARKER_VALIDATED;

/**
 * The write must not wait on a row lock longer than this: the parent's
 * write commits within its own park deadline, so this only ever fires when
 * the serialisation under test is broken — and turns a hung test into a
 * refusal.
 */
const LOCK_TIMEOUT_MS = 10000;
/** The parent's write signals its read well within this. */
const READ_SIGNAL_DEADLINE_MS = 30000;

/**
 * argv: the vocabulary (category, channel or level), the operation (remove, add
 * or rename), the slug, label or level id the operation addresses, the new label
 * for a rename (a dash for the operations that take one argument), and
 * the signals directory the parent made. For a Medicamento: medication, the
 * operation (edit, restore-edit-retire, retire, restore or set-unavailable), its id, and the edit's input as JSON,
 * whose `as` is the uid of the account that is signed in, none when it is missing.
 */
[, $vocabulary, $operation, $argument, $newLabel, $dir] = $argv;
[$method, $done] = match ([$vocabulary, $operation]) {
	['category', 'remove'] => ['removeCategory', 'removed'],
	['channel', 'remove'] => ['removeChannel', 'removed'],
	['level', 'remove'] => ['removeBreastfeedingLevel', 'removed'],
	['category', 'add'] => ['addCategory', 'added'],
	['channel', 'add'] => ['addChannel', 'added'],
	['category', 'rename'] => ['renameCategory', 'renamed'],
	['channel', 'rename'] => ['renameChannel', 'renamed'],
	['medication', 'edit'], ['medication', 'restore-edit-retire'] => ['update', 'edited'],
	['medication', 'retire'], ['medication', 'restore'] => [$operation, 'written'],
	['medication', 'set-unavailable'] => ['setUnavailable', 'written'],
};
$arguments = $operation === 'rename' ? [$argument, $newLabel] : [$argument];
if ($vocabulary === 'level') {
	$arguments = [(int)$argument];
}
$write = static fn () => Server::get(VocabularyService::class)->{$method}(...$arguments);
if ($vocabulary === 'medication') {
	$write = static function () use ($method, $operation, $argument, $newLabel, $dir): void {
		$medications = Server::get(MedicationService::class);
		$input = json_decode($newLabel, true);
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($input['as'] ?? ''));
		if ($operation === 'restore-edit-retire') {
			$medications->restore((int)$argument);
		}
		$answer = $medications->{$method}((int)$argument, ...match ($method) {
			'update' => [$input, false, $input['openedAt'] ?? null],
			'setUnavailable' => [true],
			default => [],
		});
		file_put_contents($dir . '/' . MARKER_CHILD_ANSWER, json_encode($answer));
		if ($operation === 'restore-edit-retire') {
			$medications->retire((int)$argument);
		}
	};
}

$db = Server::get(IDBConnection::class);
if ($db->getDatabaseProvider() === IDBConnection::PLATFORM_POSTGRES) {
	$db->executeStatement('SET lock_timeout = ' . LOCK_TIMEOUT_MS);
}

mark($dir, MARKER_CHILD_READY);

if (!waitForMarker($dir . '/' . MARKER_VALIDATED, READ_SIGNAL_DEADLINE_MS)) {
	file_put_contents($dir . '/' . MARKER_CHILD_OUTCOME, "unsynchronized\nthe parent never signalled its read");
	exit(0);
}

try {
	$write();
	file_put_contents($dir . '/' . MARKER_CHILD_OUTCOME, "$done\n");
} catch (\Throwable $e) {
	file_put_contents($dir . '/' . MARKER_CHILD_OUTCOME, "refused\n" . get_class($e) . ': ' . $e->getMessage());
}
