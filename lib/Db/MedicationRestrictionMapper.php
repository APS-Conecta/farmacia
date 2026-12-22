<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Db;

use OCP\AppFramework\Db\Entity;
use OCP\IDBConnection;

/** @template-extends MedicationChildMapper<MedicationRestriction, string> */
class MedicationRestrictionMapper extends MedicationChildMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'farmacia_medication_restriction', MedicationRestriction::class, 'restriction');
	}

	protected function cast(mixed $raw): string {
		return (string)$raw;
	}

	protected function newChild(int $medicationId, int|string $value): Entity {
		$row = new MedicationRestriction();
		$row->setMedicationId($medicationId);
		$row->setRestriction($value);

		return $row;
	}
}
