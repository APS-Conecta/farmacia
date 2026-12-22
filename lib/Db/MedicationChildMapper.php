<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Db;

use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The child list of a Medicamento kept one row per value (GES, Restricción,
 * Canal de abastece): a subclass names its table, entity and value column and
 * says how a column value is cast and a row is built.
 *
 * @template T of Entity
 * @template V of int|string
 * @template-extends QBMapper<T>
 */
abstract class MedicationChildMapper extends QBMapper {
	/**
	 * The most ids bound to one query: Nextcloud's QueryBuilder logs an error
	 * above 1000 array entries, and Oracle rejects the query.
	 */
	public const MAX_IDS_PER_QUERY = 1000;

	/** @param class-string<T> $entityClass */
	public function __construct(
		IDBConnection $db,
		string $table,
		string $entityClass,
		private string $valueColumn,
	) {
		parent::__construct($db, $table, $entityClass);
	}

	/** @param mixed $raw the column value as the database returns it
	 * @return V */
	abstract protected function cast(mixed $raw): int|string;

	/** @param V $value
	 * @return T */
	abstract protected function newChild(int $medicationId, int|string $value): Entity;

	/** @return list<V> the values, in insertion order */
	public function findAllFor(int $medicationId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select($this->valueColumn)
			->from($this->getTableName())
			->where($qb->expr()->eq('medication_id', $qb->createNamedParameter($medicationId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');

		$values = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$values[] = $this->cast($row[$this->valueColumn]);
		}
		$result->closeCursor();

		return $values;
	}

	/**
	 * @param int[] $medicationIds
	 * @return array<int, list<V>>
	 */
	public function forIds(array $medicationIds): array {
		if ($medicationIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('medication_id', $this->valueColumn)
			->from($this->getTableName())
			->where($qb->expr()->in('medication_id', $qb->createParameter('ids')))
			->orderBy('id', 'ASC');

		$byMedication = [];
		// A repeated id is read once, as the single IN query this loop replaces did.
		foreach (array_chunk(array_values(array_unique($medicationIds)), self::MAX_IDS_PER_QUERY) as $chunk) {
			$qb->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$byMedication[(int)$row['medication_id']][] = $this->cast($row[$this->valueColumn]);
			}
			$result->closeCursor();
		}

		return $byMedication;
	}

	/** @param list<V> $values */
	public function replaceFor(int $medicationId, array $values): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('medication_id', $qb->createNamedParameter($medicationId, IQueryBuilder::PARAM_INT)))
			->executeStatement();

		foreach ($values as $value) {
			$this->insert($this->newChild($medicationId, $value));
		}
	}
}
