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

/** The account that last changed a Medicamento; empty for earlier rows and for what occ writes. */
class Version001500Date20261222000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('farmacia_medication');
		if ($table->hasColumn('updated_by')) {
			return null;
		}
		$table->addColumn('updated_by', Types::STRING, ['notnull' => false, 'length' => 64]);

		return $schema;
	}
}
