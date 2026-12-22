<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Db;

use OCP\IDBConnection;

/** @template-extends MedicationChildMapper<MedicationRestriction, string> */
class MedicationRestrictionMapper extends MedicationChildMapper {
	protected const VALUE_COLUMN = 'restriction';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'farmacia_medication_restriction', MedicationRestriction::class);
	}

	protected function cast(mixed $raw): string {
		return (string)$raw;
	}

	protected function newRow(int $medicationId, int|string $value): MedicationRestriction {
		$row = new MedicationRestriction();
		$row->setMedicationId($medicationId);
		$row->setRestriction($value);

		return $row;
	}

}
