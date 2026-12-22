<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Controller;

use OCA\Farmacia\Access\Access;
use OCA\Farmacia\Access\EditorsOnly;
use OCA\Farmacia\Controller\ApiController;
use OCA\Farmacia\Controller\PageController;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Who passes each route (farmacia#193). The routes are read from
 * appinfo/routes.php, so a new one is tested the day it is added.
 */
final class EditorsOnlyTest extends TestCase {
	/** Who may edit: [the groups the account is in, whether it administers Nextcloud]. */
	private const EDITORS = [
		'Jefe/a de Farmacia' => [['role-jefe-farmacia'], false],
		'Químico/a Farmacéutico/a' => [['role-quimico-farmaceutico'], false],
		'administrator' => [[], true],
	];
	private const READERS = [
		'TENS de Farmacia' => [['role-tens-farmacia'], false],
		'no group' => [[], false],
		'signed out' => [null, false],
	];
	private const SENTENCE = 'Solo la Jefatura de Farmacia, el Químico/a Farmacéutico/a o un administrador pueden hacer cambios o exportar.';

	/** @param ?list<string> $in */
	private function middleware(?array $in, bool $admin): EditorsOnly {
		$session = $this->createStub(IUserSession::class);
		if ($in !== null) {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn('person');
			$session->method('getUser')->willReturn($user);
		}
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('isAdmin')->willReturn($admin);
		$groups->method('isInGroup')->willReturnCallback(static fn (string $uid, string $gid): bool => in_array($gid, $in ?? [], true));

		return new EditorsOnly(new Access($groups, $session));
	}

	/** @return iterable<string, array{class-string<Controller>, string}> every route but the page, and the OCS writes */
	public static function guardedRoutes(): iterable {
		foreach ((require __DIR__ . '/../../../appinfo/routes.php')['routes'] as $route) {
			[$controller, $method] = explode('#', $route['name']);
			if ($controller !== 'page') {
				yield $route['name'] => ['OCA\\Farmacia\\Controller\\' . ucfirst($controller) . 'Controller', $method];
			}
		}
		yield 'OCS create' => [ApiController::class, 'create'];
		yield 'OCS update' => [ApiController::class, 'update'];
	}

	/** @dataProvider guardedRoutes */
	public function testOnlyAnEditorPasses(string $controller, string $method): void {
		$target = $this->createStub($controller);
		foreach (self::EDITORS as [$in, $admin]) {
			$this->middleware($in, $admin)->beforeController($target, $method);
		}
		foreach (self::READERS as $who => [$in, $admin]) {
			try {
				$this->middleware($in, $admin)->beforeController($target, $method);
				self::fail("$who passed");
			} catch (OCSForbiddenException $e) {
				self::assertSame(self::SENTENCE, $e->getMessage());
			}
		}
		$this->addToAssertionCount(1);
	}

	public function testThePageAndTheOcsReadsStayOpen(): void {
		$reader = $this->middleware([], false);
		$reader->beforeController($this->createStub(PageController::class), 'index');
		$reader->beforeController($this->createStub(ApiController::class), 'index');
		$reader->beforeController($this->createStub(ApiController::class), 'show');
		$this->addToAssertionCount(1);
	}

	public function testARefusalIsA403WithTheSentence(): void {
		$refusal = new OCSForbiddenException(self::SENTENCE);
		$response = $this->middleware([], false)->afterException($this->createStub(Controller::class), 'create', $refusal);

		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame(['message' => self::SENTENCE], $response->getData());

		// Any other failure goes on as it was.
		$other = new \RuntimeException('other');
		try {
			$this->middleware([], false)->afterException($this->createStub(Controller::class), 'create', $other);
			self::fail('another exception was answered');
		} catch (\RuntimeException $e) {
			self::assertSame($other, $e);
		}

		// On OCS the exception goes on to Nextcloud, which answers 403 in the envelope.
		$this->expectExceptionObject($refusal);
		$this->middleware([], false)->afterException($this->createStub(ApiController::class), 'create', $refusal);
	}
}
