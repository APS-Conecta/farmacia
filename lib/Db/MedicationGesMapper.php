<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<MedicationGes> */
class MedicationGesMapper extends MedicationChildMapper {
	protected const VALUE_COLUMN = 'number';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'farmacia_medication_ges', MedicationGes::class);
	}

	protected function cast(mixed $raw): int {
		return (int)$raw;
	}

	/** @return list<int> the numbers, in insertion order */
	public function findAllFor(int $medicationId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('number')
			->from($this->getTableName())
			->where($qb->expr()->eq('medication_id', $qb->createNamedParameter($medicationId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');

		$numbers = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$numbers[] = (int)$row['number'];
		}
		$result->closeCursor();

		return $numbers;
	}

	/** @param list<int> $numbers */
	public function replaceFor(int $medicationId, array $numbers): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('medication_id', $qb->createNamedParameter($medicationId, IQueryBuilder::PARAM_INT)))
			->executeStatement();

		foreach ($numbers as $number) {
			$row = new MedicationGes();
			$row->setMedicationId($medicationId);
			$row->setNumber($number);
			$this->insert($row);
		}
	}
}
