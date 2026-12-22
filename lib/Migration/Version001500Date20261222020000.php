<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** The unit of a concentración; empty on every record stored before it. */
class Version001500Date20261222020000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('farmacia_medication');
		if ($table->hasColumn('unit')) {
			return null;
		}
		$table->addColumn('unit', Types::STRING, ['notnull' => false, 'length' => 64]);

		return $schema;
	}
}
