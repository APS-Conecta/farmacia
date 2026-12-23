<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Db;

use OCA\Farmacia\Db\ImportRow;
use PHPUnit\Framework\TestCase;

/** The stored and wire spellings of a staged row's dispositions and statuses. */
class ImportRowTest extends TestCase {
	public function testDeclaresTheSpellingsAndDefaultsToThem(): void {
		self::assertSame(['create', 'update', 'unchanged', 'skipped', 'duplicate', 'unsupported', 'restore'], ImportRow::DISPOSITIONS);
		self::assertSame('unresolved-vocabulary', ImportRow::STATUS_UNRESOLVED_VOCABULARY);

		$row = new ImportRow();
		self::assertSame(ImportRow::DISPOSITION_CREATE, $row->getDisposition());
		self::assertSame(ImportRow::STATUS_STAGED, $row->getStatus());
	}
}
