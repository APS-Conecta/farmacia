<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Access\Access;
use OCA\Farmacia\Controller\PageController;
use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\VocabularyService;
use OCP\AppFramework\Services\IInitialState;
use OCP\Defaults;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\Server;

/** Who edits, read from real accounts and groups, and what each one's page carries (ADR-0006). */
final class AccessTest extends IntegrationTestCase {
	/** @return array<string, mixed> the page's initial state, as the signed-in account gets it */
	private function pageState(): array {
		$state = [];
		$initialState = $this->createStub(IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(static function (string $key, mixed $value) use (&$state): void {
			$state[$key] = $value;
		});
		(new PageController(
			Server::get(IRequest::class),
			$initialState,
			Server::get(MedicationService::class),
			Server::get(VocabularyService::class),
			Server::get(Access::class),
			Server::get(Defaults::class),
			Server::get(IAppConfig::class),
		))->index();

		return $state;
	}

	public function testOnlyAnEditorsPageCarriesTheRetiredRecords(): void {
		$medications = Server::get(MedicationService::class);
		$created = $medications->create([
			'codigo' => 'ACCESS-' . bin2hex(random_bytes(4)),
			'producto' => 'Retirado de prueba',
			'categoryId' => $this->addCategoryTracked('Categoría de acceso ' . bin2hex(random_bytes(4))),
		]);
		$this->created[] = (int)$created['id'];
		$medications->retire((int)$created['id']);

		foreach (['role-jefe-farmacia', 'role-quimico-farmaceutico', 'admin'] as $group) {
			$this->signIn($group);
			$state = $this->pageState();
			self::assertTrue($state['edits'], "$group edits");
			self::assertContains($created['id'], array_column($state['retired'], 'id'), "$group sees the retired list");
		}
		foreach (['role-tens-farmacia', null] as $group) {
			$this->signIn($group);
			$state = $this->pageState();
			self::assertSame(Server::get(Defaults::class)->getName(), $state['establishment']);
			self::assertNotSame('', $state['establishment']);
			self::assertFalse($state['edits'], ($group ?? 'no group') . ' reads');
			self::assertSame([], $state['retired']);
		}
	}

	public function testThePageCarriesTheCentresNameWhenTheServerKeepsOne(): void {
		$config = Server::get(IAppConfig::class);
		$this->signIn(null);
		$config->setValueString('farmacia', 'establishment', 'CESFAM X');
		try {
			self::assertSame('CESFAM X', $this->pageState()['establishment']);
			$config->setValueString('farmacia', 'establishment', '');
			self::assertSame(Server::get(Defaults::class)->getName(), $this->pageState()['establishment']);
		} finally {
			$config->deleteKey('farmacia', 'establishment');
		}
	}
}
