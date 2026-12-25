<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use APS\Common\Csv;
use APS\Common\XlsxWriter;
use OC\DB\Connection;
use OC\DB\MigrationService;
use OCA\Farmacia\Command\Import;
use OCA\Farmacia\Db\CategoryMapper;
use OCA\Farmacia\Db\ImportBatchMapper;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Service\ImportService;
use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\VocabularyService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Shared plumbing for tests that run against the throwaway instance's real
 * PostgreSQL (make deps && make instance-up, then make integration). The unit
 * suite mocks the mappers; nothing but a real insert proves that camelCase
 * Entity properties land in the snake_case columns the migration created.
 *
 * The cleanup here is the one place in the repo that hard-deletes a
 * medication, and with raw SQL rather than through MedicationMapper::delete(),
 * which refuses.
 */
abstract class IntegrationTestCase extends TestCase {
	/** @var int[] medication rows this test made, to be removed afterwards */
	protected array $created = [];

	/** @var int[] channel rows this test made, to be removed afterwards */
	protected array $createdChannels = [];

	/** @var int[] category rows this test made, to be removed afterwards */
	protected array $createdCategories = [];

	/** @var int[] breastfeeding level rows this test made, to be removed afterwards */
	private array $createdLevels = [];

	/** @var int[] import batches this test staged, to be removed afterwards */
	protected array $createdBatches = [];

	/** @var IUser[] accounts this test made, to be removed afterwards */
	private array $accounts = [];

	protected function tearDown(): void {
		Server::get(IUserSession::class)->setUser(null);
		foreach ($this->accounts as $account) {
			$account->delete();
		}
		$this->accounts = [];

		$db = Server::get(IDBConnection::class);

		// Import batches this test staged, if any: the rows first (they carry
		// the batch id), then the batch. Staged rows reference no medication
		// — the payload holds the código as text — so this block needs no
		// coordination with the medication cleanup below.
		if ($this->createdBatches !== []) {
			$qb = $db->getQueryBuilder();
			$qb->delete('farmacia_import_row')
				->where($qb->expr()->in('batch_id', $qb->createNamedParameter(
					$this->createdBatches, IQueryBuilder::PARAM_INT_ARRAY,
				)))
				->executeStatement();

			$qb = $db->getQueryBuilder();
			$qb->delete('farmacia_import')
				->where($qb->expr()->in('id', $qb->createNamedParameter(
					$this->createdBatches, IQueryBuilder::PARAM_INT_ARRAY,
				)))
				->executeStatement();

			$this->createdBatches = [];
		}

		if ($this->createdChannels !== []) {
			$qb = $db->getQueryBuilder();
			$qb->delete('farmacia_medication_abastece')
				->where($qb->expr()->in('channel_id', $qb->createNamedParameter($this->createdChannels, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();

			$qb = $db->getQueryBuilder();
			$qb->delete('farmacia_abastece')
				->where($qb->expr()->in('id', $qb->createNamedParameter($this->createdChannels, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();

			$this->createdChannels = [];
		}

		// Categories this test made, if any — same poison argument as the
		// channels above, but sharper: SeedingTest asserts EXACTLY sixteen,
		// and a leaked test category would break it on every later run.
		if ($this->createdCategories !== []) {
			$qb = $db->getQueryBuilder();
			$qb->delete('farmacia_category')
				->where($qb->expr()->in('id', $qb->createNamedParameter(
					$this->createdCategories, IQueryBuilder::PARAM_INT_ARRAY,
				)))
				->executeStatement();

			$this->createdCategories = [];
		}

		if ($this->createdLevels !== []) {
			$qb = $db->getQueryBuilder();
			$qb->delete('farmacia_breastfeeding')
				->where($qb->expr()->in('id', $qb->createNamedParameter($this->createdLevels, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();

			$this->createdLevels = [];
		}

		if ($this->created !== []) {
			foreach ([
				'farmacia_medication_ges' => 'medication_id',
				'farmacia_medication_restriction' => 'medication_id',
				'farmacia_medication_abastece' => 'medication_id',
				'farmacia_medication' => 'id',
			] as $table => $column) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)
					->where($qb->expr()->in($column, $qb->createNamedParameter($this->created, IQueryBuilder::PARAM_INT_ARRAY)))
					->executeStatement();
			}

			$this->created = [];
		}
	}

	/** Signs in a fresh account, in $group when one is named. The cargo groups stay, as on the suite. */
	protected function signIn(?string $group = null): IUser {
		$uid = 'farmacia-test-' . bin2hex(random_bytes(6));
		$account = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
		self::assertNotFalse($account);
		$this->accounts[] = $account;
		if ($group !== null) {
			Server::get(IGroupManager::class)->createGroup($group)?->addUser($account);
		}
		Server::get(IUserSession::class)->setUser($account);

		return $account;
	}

	/** Signs in a fresh account under a name of its own, as the page shows it. */
	protected function signInNamed(): IUser {
		$account = $this->signIn();
		$account->setDisplayName('Persona de prueba ' . bin2hex(random_bytes(4)));

		return $account;
	}

	final protected function db(): IDBConnection {
		return Server::get(IDBConnection::class);
	}

	protected function categoryIdBySlug(string $slug): int {
		foreach (Server::get(CategoryMapper::class)->findAll() as $category) {
			if ($category->getSlug() === $slug) {
				return (int)$category->getId();
			}
		}

		self::fail("the seed should have created the \"$slug\" category");
	}

	/** The id of a seeded breastfeeding level. */
	protected function levelId(string $name): int {
		return $this->idOfWord(array_map(
			static fn (array $level): array => ['id' => $level['id'], 'label' => $level['name']],
			Server::get(VocabularyService::class)->breastfeedingLevels(),
		), $name);
	}

	/** A vocabulary word this test added, registered for cleanup and answered by its id. */
	protected function addCategoryTracked(string $label): int {
		$id = $this->idOfWord(Server::get(VocabularyService::class)->addCategory($label), $label);
		$this->createdCategories[] = $id;

		return $id;
	}

	/** The channel mirror of addCategoryTracked(). */
	protected function addChannelTracked(string $label): int {
		$id = $this->idOfWord(Server::get(VocabularyService::class)->addChannel($label), $label);
		$this->createdChannels[] = $id;

		return $id;
	}

	/** The level mirror of addCategoryTracked(); levels answer by name. */
	protected function addLevelTracked(string $name): int {
		$id = array_column(Server::get(VocabularyService::class)->addBreastfeedingLevel($name), 'id', 'name')[$name];
		$this->createdLevels[] = $id;

		return $id;
	}

	/** @param list<array{id: int, slug: string, label: string}> $list */
	protected function idOfWord(array $list, string $label): int {
		foreach ($list as $word) {
			if ($word['label'] === $label) {
				return (int)$word['id'];
			}
		}

		self::fail("the just-added \"$label\" is missing from the answered list");
	}

	protected function medication(string $codigo, array $extra = []): int {
		$id = (int)Server::get(MedicationService::class)->create(array_merge([
			'codigo' => $codigo,
			'producto' => 'Producto de prueba',
			'categoryId' => $this->categoryIdBySlug('otros'),
		], $extra))['id'];
		$this->created[] = $id;

		return $id;
	}

	protected function stampUpdatedAt(int $id, \DateTime $at): void {
		$qb = $this->db()->getQueryBuilder();
		$qb->update('farmacia_medication')
			->set('updated_at', $qb->createNamedParameter($at, IQueryBuilder::PARAM_DATE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/** Puts the record's last write in the second its Lote was applied, where the two stamps are equal. */
	protected function stampAsApplied(int $id, int $batchId): void {
		$this->stampUpdatedAt($id, Server::get(ImportBatchMapper::class)->find($batchId)->getAppliedAt());
	}

	/** Register medications a test made some other way than medication(), so tearDown removes them. */
	protected function registerByCodigo(string ...$codigos): void {
		$mapper = Server::get(MedicationMapper::class);
		foreach ($codigos as $codigo) {
			$this->created[] = (int)$mapper->findByCodigo($codigo)->getId();
		}
	}

	/**
	 * `occ farmacia:import --apply` over a planilla, its Lote registered for cleanup.
	 *
	 * @param array<string, string> $options
	 */
	protected function occImportApply(string $planilla, array $options = []): CommandTester {
		$path = (string)tempnam(sys_get_temp_dir(), 'farmacia');
		file_put_contents($path, $planilla);
		try {
			return $this->occImport($path, ['--apply' => true] + $options);
		} finally {
			unlink($path);
		}
	}

	/**
	 * `occ farmacia:import` over a file, its Lote registered for cleanup.
	 *
	 * @param array<string, string|bool> $options
	 */
	protected function occImport(string $path, array $options = []): CommandTester {
		$command = new CommandTester(Server::get(Import::class));
		$command->execute(['archivo' => $path] + $options);
		preg_match('/Lote #(\d+)/', $command->getDisplay(), $lote);
		$this->createdBatches[] = (int)($lote[1] ?? 0);

		return $command;
	}

	/** An upgrade runs the step alone, on a table that lacks the column; a second run finds it and changes nothing. */
	protected function upgradeColumn(string $column, string $step, string $on = 'farmacia_medication'): void {
		$connection = Server::get(Connection::class);
		$table = $connection->getPrefix() . $on;
		$connection->executeStatement("ALTER TABLE $table DROP COLUMN $column");

		$migrations = new MigrationService('farmacia', $connection);
		$migrations->executeStep($step);
		$migrations->executeStep($step);
	}

	/**
	 * A planilla staged through the real service, registered for cleanup —
	 * every batch a test stages must disappear with it, or the batches list
	 * the review reads grows rows no test owns.
	 *
	 * @return array{batch: array<string, mixed>, rows: list<array<string, mixed>>}
	 */
	protected function stage(string $contents, string $filename = 'planilla.csv'): array {
		$review = Server::get(ImportService::class)->stage($contents, $filename, 'test');
		$this->createdBatches[] = (int)$review['batch']['id'];

		return $review;
	}

	/** A CSV written as the workbook of the same cells; the caller removes it. */
	protected function workbook(string $csv): string {
		$path = sys_get_temp_dir() . '/farmacia-' . bin2hex(random_bytes(6)) . '.xlsx';
		XlsxWriter::write($path, Csv::rows($csv));

		return $path;
	}

	/**
	 * Corrects a staged row, its payload overlaid with `$cells`.
	 *
	 * @return array<string, mixed> the answered document's row on `$line`, the corrected one's when none is named
	 */
	protected function correct(array $row, array $cells = [], ?int $line = null): array {
		$doc = Server::get(ImportService::class)->correct((int)$row['id'], $cells + $row['payload']);

		return array_column($doc['rows'], null, 'lineNumber')[$line ?? $row['lineNumber']];
	}
}
