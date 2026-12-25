<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Db;

use BadFunctionCallException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;
use Throwable;

/** @template-extends QBMapper<Medication> */
class MedicationMapper extends QBMapper {
	public function __construct(
		IDBConnection $db,
		private IUserSession $session,
	) {
		parent::__construct($db, 'farmacia_medication', Medication::class);
	}

	/**
	 * No hard DELETE anywhere in the app — with the child tables this is more
	 * load-bearing than territorio ever needed it to be: there is no foreign
	 * key that would catch three orphaned child sets, so the refusal here is
	 * the referential guarantee the schema deliberately does not carry.
	 */
	public function delete(Entity $entity): Entity {
		throw new BadFunctionCallException(
			'Medications are never hard-deleted; retire them instead',
		);
	}

	public function insert(Entity $entity): Entity {
		$this->stamp($entity);

		return parent::insert($entity);
	}

	/** Reads the stored stamp under the row's lock: the record may have been read before another write. */
	public function update(Entity $entity): Entity {
		return $this->transactionally(function () use ($entity): Entity {
			$id = (int)$entity->getId();
			$this->lock($id);
			$this->stamp($entity, $this->find($id)->getUpdatedAt());

			return parent::update($entity);
		});
	}

	/**
	 * When and by whom: no one is signed in under occ, which leaves the person empty. The time is at
	 * least one second past the stored one, so no two writes share it: a form's save tells by it
	 * whether its Medicamento changed (MedicationService::update).
	 */
	private function stamp(Medication $medication, ?\DateTime $stored = null): void {
		$now = new \DateTime();
		$medication->setUpdatedAt($stored === null ? $now : max($now, $stored->modify('+1 second')));
		$medication->setUpdatedBy($this->session->getUser()?->getUID());
		$medication->clearLastBatchId();
	}

	/** Names the Lote whose apply just wrote the Medicamento, in that apply's transaction. */
	public function nameLastBatch(int $id, int $batchId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('last_batch_id', $qb->createNamedParameter($batchId, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function retire(Medication $medication): Medication {
		$medication->setRetired(true);
		$this->update($medication);

		return $medication;
	}

	public function restore(Medication $medication): Medication {
		$medication->setRetired(false);
		$this->update($medication);

		return $medication;
	}

	/**
	 * Everything the arsenal still shows.
	 *
	 * ponytail: unpaginated, exactly as territorio's findAll. One CESFAM's
	 * vademécum is hundreds of rows; paginate when a real install makes this
	 * slow, not before.
	 *
	 * @return Medication[]
	 */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('retired', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
			->orderBy('id', 'DESC');

		return $this->findEntities($qb);
	}

	/** @return Medication[] */
	public function findRetired(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('retired', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->orderBy('updated_at', 'DESC');

		return $this->findEntities($qb);
	}

	/** @throws DoesNotExistException */
	public function find(int $id): Medication {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		return $this->findEntity($qb);
	}

	/**
	 * The medication a planilla row matches on: the código, which the
	 * schema keeps globally unique (farm_med_codigo_idx). The apply
	 * resolves its update rows through this read, and the revert its
	 * created ones — sound for the revert because the touched-since guard
	 * covers exactly the drift: a código someone edited after the apply
	 * cleared last_batch_id with it, so a row the guard would still revert
	 * is a row whose código still resolves.
	 *
	 * @throws DoesNotExistException
	 */
	public function findByCodigo(string $codigo): Medication {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('codigo', $qb->createNamedParameter($codigo)));

		return $this->findEntity($qb);
	}

	/**
	 * Locks the Medicamento, or every one when no id is given, until the
	 * caller's open transaction ends: a self-assignment, since SQLite rejects
	 * `FOR UPDATE`. Taken before any word's lock, so an edit, an apply and
	 * its undo wait for each other in one order and never deadlock.
	 */
	public function lock(?int $id = null): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())->set('id', 'id');
		if ($id !== null) {
			$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		}
		$qb->executeStatement();
	}

	/**
	 * How many medications — live AND retired — are classified under one
	 * category: the vocabulary's in-use count (VocabularyService). The
	 * retired are included on territorio#ADR-0016's argument, which the schema makes
	 * stronger here than it was in territorio: no foreign key exists to
	 * catch the dangling reference a restore would resurrect, so the count
	 * answers "what would be orphaned" and never "what is somebody
	 * looking at".
	 */
	public function countByCategory(int $categoryId): int {
		return $this->countBy('category_id', $categoryId);
	}

	/** The level mirror of countByCategory(), retired medications included. */
	public function countByBreastfeedingLevel(int $levelId): int {
		return $this->countBy('breastfeeding_level_id', $levelId);
	}

	private function countBy(string $column, int $id): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from($this->getTableName())
			->where($qb->expr()->eq($column, $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}

	/**
	 * One transaction for the service's parent+children writes.
	 *
	 * @template T
	 * @param callable(): T $write
	 * @return T
	 */
	public function transactionally(callable $write): mixed {
		$this->db->beginTransaction();
		try {
			$written = $write();
			$this->db->commit();

			return $written;
		} catch (Throwable $e) {
			$this->db->rollBack();

			throw $e;
		}
	}
}
