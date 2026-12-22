<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Db;

use OCA\Farmacia\Db\MedicationAbasteceMapper;
use OCA\Farmacia\Db\MedicationChildMapper;
use OCA\Farmacia\Db\MedicationGesMapper;
use OCA\Farmacia\Db\MedicationRestrictionMapper;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * The child mappers' bulk read, forIds(): Nextcloud's QueryBuilder logs a core
 * error for an array parameter over 1000 entries and Oracle rejects the query,
 * so a longer id list (MedicationChildMapper::MAX_IDS_PER_QUERY) is read in
 * chunks into the same map one query would give. Their per-medication read,
 * findAllFor(), and write, replaceFor(), behave the same on every child mapper.
 */
class MedicationChildMappersTest extends TestCase {
	/** @var list<list<int>> the id list each executed query carried */
	private array $executed = [];
	private int $queries = 0;
	/** @var int result cursors opened by executeQuery() and not yet closed */
	private int $openCursors = 0;
	/** @var list<array{string, string}> */
	private array $orderBy = [];
	/** @var list<mixed> */
	private array $bound = [];
	/** @var list<string> the statement kinds executed, in order */
	private array $statements = [];
	/** @var list<array<string, mixed>> */
	private array $inserted = [];
	/** @var array<string, mixed> */
	private array $row = [];
	private string $pending = '';

	/** @return array<string, array{class-string, string, callable-string}> */
	public static function mapperProvider(): array {
		return [
			'ges' => [MedicationGesMapper::class, 'number', 'intval'],
			'restricciones' => [MedicationRestrictionMapper::class, 'restriction', 'strval'],
			'abastece' => [MedicationAbasteceMapper::class, 'channel_id', 'intval'],
		];
	}

	/** @dataProvider mapperProvider */
	public function testForIdsReadsAtMostAThousandIdsPerQuery(string $class, string $column, string $cast): void {
		$max = MedicationChildMapper::MAX_IDS_PER_QUERY;
		$all = range(1, 2 * $max + 500);
		$mapper = new $class($this->connection($column));
		$byMedication = $mapper->forIds($all);

		self::assertSame([$max, $max, 500], array_map('count', $this->executed));
		self::assertSame($all, array_merge(...$this->executed));
		$expected = [];
		foreach ($all as $id) {
			$expected[$id] = [$cast((string)$id)];
		}
		$expected[1500][] = $cast('1');
		self::assertSame($expected, $byMedication);
		self::assertSame(0, $this->openCursors);
	}

	/**
	 * A repeated id is read once, as the single IN query the chunked loop
	 * replaces read it: an id that lands in two chunks must not append its
	 * Medicamento's children twice.
	 * @dataProvider mapperProvider
	 */
	public function testForIdsWithARepeatedIdReadsItsChildrenOnce(string $class, string $column, string $cast): void {
		$max = MedicationChildMapper::MAX_IDS_PER_QUERY;
		$ids = array_merge([7], range(8, $max + 506), [7]);

		$byMedication = (new $class($this->connection($column)))->forIds($ids);

		self::assertSame([$cast('7')], $byMedication[7]);
		$bound = array_merge(...$this->executed);
		self::assertSame($bound, array_values(array_unique($bound)));
		self::assertSame([$max, 500], array_map('count', $this->executed));
	}

	/** @dataProvider mapperProvider */
	public function testForIdsWithNoIdsRunsNoQuery(string $class): void {
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::never())->method('getQueryBuilder');

		self::assertSame([], (new $class($db))->forIds([]));
	}

	/** @dataProvider mapperProvider */
	public function testFindAllForReadsOneMedicationsValuesInInsertionOrderInOneQuery(string $class, string $column, string $cast): void {
		$qb = $this->recordingQueryBuilder();
		$qb->method('executeQuery')->willReturnCallback(function () use ($column) {
			$this->queries++;
			$rows = array_map(fn (string $v) => ['medication_id' => '42', $column => $v], ['3', '1', '2']);
			$result = $this->createMock(IResult::class);
			$result->method('fetch')->willReturnCallback(function () use (&$rows) {
				return array_shift($rows) ?? false;
			});
			return $result;
		});

		$values = (new $class($this->dbReturning($qb)))->findAllFor(42);

		self::assertSame([$cast('3'), $cast('1'), $cast('2')], $values);
		self::assertSame(1, $this->queries);
		self::assertSame([['id', 'ASC']], $this->orderBy);
	}

	/** @dataProvider mapperProvider */
	public function testFindAllForAMedicationWithNoRowsIsEmptyInOneQuery(string $class): void {
		$qb = $this->recordingQueryBuilder();
		$qb->method('executeQuery')->willReturnCallback(function () {
			$this->executed[] = $this->bound;
			$result = $this->createMock(IResult::class);
			$result->method('fetch')->willReturn(false);
			return $result;
		});

		self::assertSame([], (new $class($this->dbReturning($qb)))->findAllFor(42));
		self::assertCount(1, $this->executed);
	}

	/** @dataProvider mapperProvider */
	public function testReplaceForDeletesTheMedicationsRowsThenInsertsEachValue(string $class, string $column, string $cast): void {
		$qb = $this->recordingQueryBuilder();

		(new $class($this->dbReturning($qb)))->replaceFor(42, [$cast('5'), $cast('6')]);

		self::assertSame(['delete', 'insert', 'insert'], $this->statements);
		self::assertSame([
			['medication_id' => 42, $column => $cast('5')],
			['medication_id' => 42, $column => $cast('6')],
		], $this->inserted);
		self::assertContains(42, $this->bound);
	}

	/** @dataProvider mapperProvider */
	public function testReplaceForWithNoValuesOnlyDeletes(string $class): void {
		$qb = $this->recordingQueryBuilder();

		(new $class($this->dbReturning($qb)))->replaceFor(42, []);

		self::assertSame(['delete'], $this->statements);
		self::assertSame([], $this->inserted);
	}

	private function dbReturning(IQueryBuilder $qb): IDBConnection {
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		return $db;
	}

	/**
	 * A query builder that records the ordering, the bound values, each
	 * executed statement kind and the column values of each inserted row.
	 */
	private function recordingQueryBuilder(): IQueryBuilder {
		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'from', 'where'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		$qb->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
		$qb->method('createNamedParameter')->willReturnCallback(function ($value) {
			$this->bound[] = $value;
			return $value;
		});
		$qb->method('orderBy')->willReturnCallback(function (...$args) use ($qb) {
			$this->orderBy[] = $args;
			return $qb;
		});
		$qb->method('delete')->willReturnCallback(function () use ($qb) {
			$this->pending = 'delete';
			return $qb;
		});
		$qb->method('insert')->willReturnCallback(function () use ($qb) {
			$this->pending = 'insert';
			$this->row = [];
			return $qb;
		});
		$qb->method('setValue')->willReturnCallback(function ($column, $value) use ($qb) {
			$this->row[$column] = $value;
			return $qb;
		});
		$qb->method('executeStatement')->willReturnCallback(function () {
			$this->statements[] = $this->pending;
			if ($this->pending === 'insert') {
				unset($this->row['id']);
				$this->inserted[] = $this->row;
			}
			return 1;
		});
		$qb->method('getLastInsertId')->willReturn(1);

		return $qb;
	}

	/**
	 * A connection whose query builder records the id list bound when each
	 * query executes, and answers one row per id plus a later-inserted second
	 * row for medication 1500.
	 */
	private function connection(string $column): IDBConnection {
		$current = [];
		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'from', 'where', 'orderBy'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		$qb->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
		$qb->method('createNamedParameter')->willReturnCallback(function ($value) use (&$current) {
			if (is_array($value)) {
				$current = $value;
			}
		});
		$qb->method('setParameter')->willReturnCallback(function ($key, $value) use (&$current, $qb) {
			if (is_array($value)) {
				$current = $value;
			}
			return $qb;
		});
		$qb->method('executeQuery')->willReturnCallback(function () use (&$current, $column) {
			// The previous chunk's cursor must be closed before the next query runs.
			self::assertSame(0, $this->openCursors);
			$this->openCursors++;
			$this->executed[] = $current;
			$rows = array_map(fn (int $id) => ['medication_id' => (string)$id, $column => (string)$id], $current);
			if (in_array(1500, $current, true)) {
				$rows[] = ['medication_id' => '1500', $column => '1'];
			}
			$result = $this->createMock(IResult::class);
			$result->method('fetch')->willReturnCallback(function () use (&$rows) {
				return array_shift($rows) ?? false;
			});
			$result->expects(self::once())->method('closeCursor')->willReturnCallback(function () {
				$this->openCursors--;
				return true;
			});
			return $result;
		});

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		return $db;
	}
}
