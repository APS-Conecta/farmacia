<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Service;

use OCA\Farmacia\Db\MedicationAbasteceMapper;
use OCA\Farmacia\Db\MedicationGesMapper;
use OCA\Farmacia\Db\MedicationRestrictionMapper;
use OCA\Farmacia\Service\MedicationChildren;
use PHPUnit\Framework\TestCase;

class MedicationChildrenTest extends TestCase {
	public function testForReadsTheThreeListsInMapperOrder(): void {
		$ges = $this->createMock(MedicationGesMapper::class);
		$restrictions = $this->createMock(MedicationRestrictionMapper::class);
		$abastece = $this->createMock(MedicationAbasteceMapper::class);
		$ges->expects(self::once())->method('findAllFor')->with(1)->willReturn([17, 3]);
		$restrictions->expects(self::once())->method('findAllFor')->with(1)->willReturn(['b', 'a']);
		$abastece->expects(self::once())->method('findAllFor')->with(1)->willReturn([8, 7]);

		self::assertSame(
			['ges' => [17, 3], 'restricciones' => ['b', 'a'], 'abastece' => [8, 7]],
			(new MedicationChildren($ges, $restrictions, $abastece))->for(1),
		);
	}

	public function testForIdsAnswersEveryRequestedId(): void {
		$ges = $this->createMock(MedicationGesMapper::class);
		$restrictions = $this->createMock(MedicationRestrictionMapper::class);
		$abastece = $this->createMock(MedicationAbasteceMapper::class);
		$ges->expects(self::once())->method('forIds')->with([1, 2])->willReturn([1 => [17]]);
		$restrictions->expects(self::once())->method('forIds')->with([1, 2])->willReturn([1 => ['a']]);
		$abastece->expects(self::once())->method('forIds')->with([1, 2])->willReturn([1 => [7]]);

		self::assertSame(
			[
				1 => ['ges' => [17], 'restricciones' => ['a'], 'abastece' => [7]],
				2 => ['ges' => [], 'restricciones' => [], 'abastece' => []],
			],
			(new MedicationChildren($ges, $restrictions, $abastece))->forIds([1, 2]),
		);
	}

	public function testForIdsOfNoMedicationIsEmpty(): void {
		$children = new MedicationChildren(
			$this->createMock(MedicationGesMapper::class),
			$this->createMock(MedicationRestrictionMapper::class),
			$this->createMock(MedicationAbasteceMapper::class),
		);

		self::assertSame([], $children->forIds([]));
	}
}
