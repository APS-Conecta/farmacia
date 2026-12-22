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
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

/** Who edits, read from real accounts and groups, and what each one's page carries (ADR-0006). */
final class AccessTest extends IntegrationTestCase {
	/** @var IUser[] */
	private array $accounts = [];

	protected function tearDown(): void {
		Server::get(IUserSession::class)->setUser(null);
		foreach ($this->accounts as $account) {
			$account->delete();
		}
		$this->accounts = [];
		parent::tearDown();
	}

	/** Signs in a fresh account, in $group when one is named. The cargo groups stay, as on the suite. */
	private function signIn(?string $group): void {
		$uid = 'farmacia-access-' . bin2hex(random_bytes(6));
		$account = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
		self::assertNotFalse($account);
		$this->accounts[] = $account;
		if ($group !== null) {
			Server::get(IGroupManager::class)->createGroup($group)?->addUser($account);
		}
		Server::get(IUserSession::class)->setUser($account);
	}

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
			self::assertFalse($state['edits'], ($group ?? 'no group') . ' reads');
			self::assertSame([], $state['retired']);
		}
	}
}
