<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Service;

use OCA\Farmacia\Service\MedicationService;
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

	public function testTheFdaCategoriesAreReadableOutsideTheClass(): void {
		self::assertSame(['A', 'B', 'C', 'D', 'X'], MedicationService::FDA_CATEGORIES);
	}
}
