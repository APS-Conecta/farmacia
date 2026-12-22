<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends MedicationChildMapper<MedicationAbastece, int> */
class MedicationAbasteceMapper extends MedicationChildMapper {
	protected const VALUE_COLUMN = 'channel_id';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'farmacia_medication_abastece', MedicationAbastece::class);
	}

	protected function cast(mixed $raw): int {
		return (int)$raw;
	}

	protected function newRow(int $medicationId, int|string $value): MedicationAbastece {
		$row = new MedicationAbastece();
		$row->setMedicationId($medicationId);
		$row->setChannelId($value);

		return $row;
	}

	/**
	 * How many channel assignments — including those on retired medications,
	 * which keep their rows — point at one channel: the vocabulary's in-use
	 * count (VocabularyService). Counting the assignments rather than the
	 * medications is the honest unit: every row is one reference the schema
	 * will not catch (no FK), so a channel is removable only when no row
	 * anywhere points back at it.
	 */
	public function countByChannel(int $channelId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from($this->getTableName())
			->where($qb->expr()->eq('channel_id', $qb->createNamedParameter($channelId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}
}
