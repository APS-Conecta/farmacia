<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Exception\InvalidVocabularyException;
use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\VocabularyService;
use OCP\Server;

/** The pharmacy's Niveles de lactancia against the real database. */
final class BreastfeedingLevelTest extends IntegrationTestCase {
	private VocabularyService $vocabulary;
	private MedicationService $medications;

	protected function setUp(): void {
		$this->vocabulary = Server::get(VocabularyService::class);
		$this->medications = Server::get(MedicationService::class);
	}

	public function testAnAddedLevelGoesLastInGreyAndARenameReachesItsMedicamentos(): void {
		$name = 'Nivel ' . uniqid();
		$id = $this->addLevelTracked($name);
		$levels = $this->vocabulary->breastfeedingLevels();
		self::assertSame(['id' => $id, 'name' => $name, 'colour' => 'grey'], $levels[count($levels) - 1]);

		$medicationId = $this->medicationWithLevel($id);
		$this->vocabulary->updateBreastfeedingLevel($id, "$name renombrado", 'red');

		self::assertSame("$name renombrado", $this->medications->read($medicationId)['breastfeedingLevel']);
		self::assertContains(['id' => $id, 'name' => "$name renombrado", 'colour' => 'red'], $this->vocabulary->breastfeedingLevels());
	}

	public function testAMoveSwapsNeighboursAndStopsAtTheEnds(): void {
		$first = $this->addLevelTracked('Primero ' . uniqid());
		$second = $this->addLevelTracked('Segundo ' . uniqid());
		$lastTwo = fn (): array => array_slice(array_column($this->vocabulary->breastfeedingLevels(), 'id'), -2);

		$this->vocabulary->updateBreastfeedingLevel($second, move: -1);
		self::assertSame([$second, $first], $lastTwo());

		$this->vocabulary->updateBreastfeedingLevel($first, move: 1);
		self::assertSame([$second, $first], $lastTwo());

		$this->vocabulary->updateBreastfeedingLevel($second, move: 1);
		self::assertSame([$first, $second], $lastTwo());
	}

	public function testTwoLevelsCannotShareAName(): void {
		$name = 'Precisión ' . uniqid();
		$this->addLevelTracked($name);
		$other = $this->addLevelTracked('Otro ' . uniqid());
		$twin = mb_strtoupper(str_replace('ó', 'o', $name));

		foreach ([
			fn () => $this->vocabulary->addBreastfeedingLevel($twin),
			fn () => $this->vocabulary->updateBreastfeedingLevel($other, $twin),
		] as $write) {
			try {
				$write();
				self::fail('a second level with the same name must be refused');
			} catch (InvalidVocabularyException $e) {
				self::assertSame('Ya existe un nivel con ese nombre.', $e->getMessage());
			}
		}
	}

	public function testAColourOutsideTheFourIsRefused(): void {
		$id = $this->addLevelTracked('Color ' . uniqid());

		$this->expectExceptionObject(new InvalidVocabularyException('Elige uno de los cuatro colores: rojo, naranja, verde o gris.'));
		$this->vocabulary->updateBreastfeedingLevel($id, colour: 'violet');
	}

	public function testALevelInUseByARetiredMedicamentoIsRefusedAndAnUnusedOneGoes(): void {
		$used = $this->addLevelTracked('Ocupado ' . uniqid());
		$unused = $this->addLevelTracked('Libre ' . uniqid());
		$this->medications->retire($this->medicationWithLevel($used));

		self::assertNotContains($unused, array_column($this->vocabulary->removeBreastfeedingLevel($unused), 'id'));

		try {
			$this->vocabulary->removeBreastfeedingLevel($used);
			self::fail('a level in use must be refused');
		} catch (InvalidVocabularyException $e) {
			self::assertStringContainsString('hay 1 medicamento con este nivel, incluidos los retirados', $e->getMessage());
		}
	}

	private function medicationWithLevel(int $levelId): int {
		$id = (int)$this->medications->create([
			'codigo' => 'LAC-' . uniqid(),
			'producto' => 'Producto de prueba',
			'categoryId' => $this->categoryIdBySlug('otros'),
			'breastfeedingLevelId' => $levelId,
		])['id'];
		$this->created[] = $id;

		return $id;
	}
}
