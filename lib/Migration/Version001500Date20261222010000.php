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

/** When a Medicamento was marked «Sin disponibilidad»; empty while it is available. */
class Version001500Date20261222010000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('farmacia_medication');
		if ($table->hasColumn('unavailable_since')) {
			return null;
		}
		$table->addColumn('unavailable_since', Types::DATETIME, ['notnull' => false]);

		return $schema;
	}
}
