<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * ADR-0004: the arsenal is a vademécum, so farmacia_medication never gets a
 * quantity, expiry, lot or order column. The ADR names the kinds, this test
 * reads the migrations for them.
 */
class MedicationSchemaTest extends TestCase {
	private const MIGRATIONS = __DIR__ . '/../../lib/Migration/*.php';
	private const FORBIDDEN_WORDS = [
		'quantity', 'qty', 'cantidad', 'stock', 'expiry', 'expires', 'expiration',
		'vencimiento', 'lot', 'lote', 'order', 'reorder', 'pedido',
	];

	/**
	 * Every addColumn the scan attributes to a table: the ones between a
	 * `$table = $schema->getTable|createTable('...')` handle and the next one.
	 *
	 * @return list<array{string, string}> [table, column]
	 */
	private function attributedColumns(string $source): array {
		$parts = preg_split(
			"/\\\$table = \\\$schema->(?:getTable|createTable)\\('(\\w+)'\\);/",
			$source,
			-1,
			PREG_SPLIT_DELIM_CAPTURE,
		);
		$columns = [];
		for ($i = 1; $i < count($parts); $i += 2) {
			preg_match_all("/addColumn\\('(\\w+)'/", $parts[$i + 1], $found);
			foreach ($found[1] as $name) {
				$columns[] = [$parts[$i], $name];
			}
		}
		return $columns;
	}

	/**
	 * Column names a migration source adds to farmacia_medication.
	 *
	 * @return list<string>
	 */
	private function medicationColumns(string $source): array {
		$names = [];
		foreach ($this->attributedColumns($source) as [$table, $name]) {
			if ($table === 'farmacia_medication') {
				$names[] = $name;
			}
		}
		return $names;
	}

	/** addColumn calls in the source that the scan cannot attribute to a table. */
	private function unattributedColumns(string $source): int {
		return substr_count($source, "addColumn('") - count($this->attributedColumns($source));
	}

	/** @return list<string> */
	private function forbidden(string $source): array {
		return array_values(array_filter(
			$this->medicationColumns($source),
			static fn (string $name): bool => array_intersect(explode('_', $name), self::FORBIDDEN_WORDS) !== [],
		));
	}

	public function testNoMigrationAddsAStockColumnToTheMedicationTable(): void {
		$files = glob(self::MIGRATIONS);
		self::assertNotEmpty($files);
		$read = 0;
		foreach ($files as $file) {
			$columns = $this->medicationColumns((string)file_get_contents($file));
			$read += count($columns);
			self::assertSame([], $this->forbidden((string)file_get_contents($file)), basename($file));
			self::assertSame(0, $this->unattributedColumns((string)file_get_contents($file)), basename($file) . ': addColumn outside a `$table = $schema->...` handle');
		}
		self::assertGreaterThan(0, $read, 'the scan must find farmacia_medication columns');
	}

	public function testTheScanCatchesAStockColumnOnlyOnTheMedicationTable(): void {
		$sample = "\$table = \$schema->getTable('farmacia_medication');\n"
			. "\$table->addColumn('expiry_date', Types::DATE);\n"
			. "\$table->addColumn('lot', Types::STRING);\n"
			. "\$table->addColumn('quantity_on_hand', Types::INTEGER);\n"
			. "\$table->addColumn('reorder_point', Types::INTEGER);\n"
			. "\$table = \$schema->getTable('farmacia_category');\n"
			. "\$table->addColumn('sort_order', Types::INTEGER);\n";
		self::assertSame(['expiry_date', 'lot', 'quantity_on_hand', 'reorder_point'], $this->forbidden($sample));
	}

	public function testTheScanFlagsAnAddColumnOnADifferentlyNamedHandle(): void {
		$sample = "\$medication = \$schema->getTable('farmacia_medication');\n"
			. "\$medication->addColumn('quantity', Types::INTEGER);\n";
		self::assertSame([], $this->forbidden($sample));
		self::assertSame(1, $this->unattributedColumns($sample));
	}
}
