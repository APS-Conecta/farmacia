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

/** The note beside the Categoría FDA; empty on every record stored before it. */
class Version001600Date20261223000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('farmacia_medication');
		if ($table->hasColumn('pregnancy_note')) {
			return null;
		}
		$table->addColumn('pregnancy_note', Types::TEXT, ['notnull' => false]);

		return $schema;
	}
}
