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

/** The Lote whose apply wrote a Medicamento last, 0 when it was another write; empty until a record's first write after this step. */
class Version001701Date20261225000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('farmacia_medication');
		if ($table->hasColumn('last_batch_id')) {
			return null;
		}
		$table->addColumn('last_batch_id', Types::BIGINT, ['notnull' => false]);

		return $schema;
	}
}
