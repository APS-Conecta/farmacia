<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Db;

use OCP\AppFramework\Db\Entity;
use OCP\IDBConnection;

/** @template-extends MedicationChildMapper<MedicationGes, int> */
class MedicationGesMapper extends MedicationChildMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'farmacia_medication_ges', MedicationGes::class, 'number');
	}

	protected function cast(mixed $raw): int {
		return (int)$raw;
	}

	protected function newChild(int $medicationId, int|string $value): Entity {
		$row = new MedicationGes();
		$row->setMedicationId($medicationId);
		$row->setNumber($value);

		return $row;
	}
}
