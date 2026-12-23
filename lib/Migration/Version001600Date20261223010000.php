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

/** The breastfeeding levels, and a Medicamento's level and note; empty on every record stored before them. */
class Version001600Date20261223010000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('farmacia_breastfeeding')) {
			$table = $schema->createTable('farmacia_breastfeeding');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 128]);
			// Most risk first.
			$table->addColumn('sort_order', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('colour', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['name'], 'farm_bf_name_idx');
		}

		$table = $schema->getTable('farmacia_medication');
		if (!$table->hasColumn('breastfeeding_level_id')) {
			$table->addColumn('breastfeeding_level_id', Types::BIGINT, ['notnull' => false]);
		}
		if (!$table->hasColumn('breastfeeding_note')) {
			$table->addColumn('breastfeeding_note', Types::TEXT, ['notnull' => false]);
		}

		return $schema;
	}
}
