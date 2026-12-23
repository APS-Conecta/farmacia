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

/** The Medicamentos a Lote retired, which no line of its Planilla names; empty on every Lote stored before. */
class Version001600Date20261223020000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('farmacia_import');
		if (!$table->hasColumn('retirements')) {
			$table->addColumn('retirements', Types::TEXT, ['notnull' => false]);
		}

		return $schema;
	}
}
