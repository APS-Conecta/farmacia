<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Service;

use OCA\Farmacia\Db\MedicationAbasteceMapper;
use OCA\Farmacia\Db\MedicationGesMapper;
use OCA\Farmacia\Db\MedicationRestrictionMapper;
use OCA\Farmacia\Service\MedicationChildren;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MedicationChildrenTest extends TestCase {
	private MedicationGesMapper&MockObject $ges;
	private MedicationRestrictionMapper&MockObject $restrictions;
	private MedicationAbasteceMapper&MockObject $abastece;
	private MedicationChildren $children;

	protected function setUp(): void {
		$this->ges = $this->createMock(MedicationGesMapper::class);
		$this->restrictions = $this->createMock(MedicationRestrictionMapper::class);
		$this->abastece = $this->createMock(MedicationAbasteceMapper::class);
		$this->children = new MedicationChildren($this->ges, $this->restrictions, $this->abastece);
	}

	public function testForReadsTheThreeListsInMapperOrder(): void {
		$this->ges->expects(self::once())->method('findAllFor')->with(1)->willReturn([17, 3]);
		$this->restrictions->expects(self::once())->method('findAllFor')->with(1)->willReturn(['b', 'a']);
		$this->abastece->expects(self::once())->method('findAllFor')->with(1)->willReturn([8, 7]);

		self::assertSame(
			['ges' => [17, 3], 'restricciones' => ['b', 'a'], 'abastece' => [8, 7]],
			$this->children->for(1),
		);
	}

	public function testForIdsAnswersEveryRequestedId(): void {
		$this->ges->expects(self::once())->method('forIds')->with([1, 2])->willReturn([1 => [17]]);
		$this->restrictions->expects(self::once())->method('forIds')->with([1, 2])->willReturn([1 => ['a']]);
		$this->abastece->expects(self::once())->method('forIds')->with([1, 2])->willReturn([1 => [7]]);

		self::assertSame(
			[
				1 => ['ges' => [17], 'restricciones' => ['a'], 'abastece' => [7]],
				2 => ['ges' => [], 'restricciones' => [], 'abastece' => []],
			],
			$this->children->forIds([1, 2]),
		);
	}

	public function testForIdsOfNoMedicationIsEmpty(): void {
		self::assertSame([], $this->children->forIds([]));
	}
}
