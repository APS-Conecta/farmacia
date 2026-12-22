<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Db;

use OCP\IDBConnection;

/** @template-extends MedicationChildMapper<MedicationGes, int> */
class MedicationGesMapper extends MedicationChildMapper {
	protected const VALUE_COLUMN = 'number';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'farmacia_medication_ges', MedicationGes::class);
	}

	protected function cast(mixed $raw): int {
		return (int)$raw;
	}

	protected function newRow(int $medicationId, int|string $value): MedicationGes {
		$row = new MedicationGes();
		$row->setMedicationId($medicationId);
		$row->setNumber($value);

		return $row;
	}

}
