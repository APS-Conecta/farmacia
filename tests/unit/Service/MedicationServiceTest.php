<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Service;

use OCA\Farmacia\Db\BreastfeedingLevelMapper;
use OCA\Farmacia\Db\Category;
use OCA\Farmacia\Db\CategoryMapper;
use OCA\Farmacia\Db\ChannelMapper;
use OCA\Farmacia\Db\Medication;
use OCA\Farmacia\Db\MedicationAbasteceMapper;
use OCA\Farmacia\Db\MedicationGesMapper;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Db\MedicationRestrictionMapper;
use OCA\Farmacia\Service\MedicationChildren;
use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\VocabularyService;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

final class MedicationServiceTest extends TestCase {
	/** @return array<string, array{mixed, bool}> */
	public static function gesNumbers(): array {
		return [
			'int 1' => [1, true],
			'string 1' => ['1', true],
			'leading zeros' => ['0001', true],
			'int at the column bound' => [2147483647, true],
			'string at the column bound' => ['2147483647', true],
			'int 0' => [0, false],
			'string 0' => ['0', false],
			'negative int' => [-1, false],
			'negative string' => ['-1', false],
			'empty string' => ['', false],
			'padded string' => [' 1', false],
			'decimal string' => ['1.5', false],
			'string past the column bound' => ['2147483648', false],
			'int past the column bound' => [3000000000, false],
			'string past the integer range' => ['9999999999999999999999999', false],
			'float' => [1.0, false],
			'bool' => [true, false],
			'null' => [null, false],
			'list' => [['1'], false],
		];
	}

	/** @dataProvider gesNumbers */
	public function testWhatCountsAsAGesNumber(mixed $value, bool $expected): void {
		self::assertSame($expected, MedicationService::isGesNumber($value));
	}

	public function testARestrictionWithLineBreaksIsStoredOnOneLine(): void {
		$medications = $this->createMock(MedicationMapper::class);
		$medications->method('transactionally')->willReturnCallback(static fn (callable $write) => $write());
		$medications->method('insert')->willReturnCallback(static function (Medication $medication): Medication {
			$medication->setId(1);
			return $medication;
		});
		$restrictions = $this->createMock(MedicationRestrictionMapper::class);
		$restrictions->expects(self::once())->method('replaceFor')->with(1, ['solo con receta', 'uno dos tres']);
		$vocabulary = $this->createMock(VocabularyService::class);
		$vocabulary->method('lockWord')->willReturn(new Category());
		$service = new MedicationService(
			$medications,
			$this->createMock(MedicationGesMapper::class),
			$restrictions,
			$this->createMock(MedicationAbasteceMapper::class),
			$this->createMock(CategoryMapper::class),
			$this->createMock(ChannelMapper::class),
			$vocabulary,
			$this->createMock(MedicationChildren::class),
			$this->createMock(IUserManager::class),
			$this->createMock(BreastfeedingLevelMapper::class),
		);

		$service->create(['codigo' => 'F-001', 'producto' => 'Producto', 'categoryId' => 1,
			'restricciones' => ["solo \r\n con receta\n", "uno\n\ndos\rtres", 'solo con receta']]);
	}

	public function testTheFdaCategoriesAreReadableOutsideTheClass(): void {
		self::assertSame(['A', 'B', 'C', 'D', 'X'], MedicationService::FDA_CATEGORIES);
	}
}
