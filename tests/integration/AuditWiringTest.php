<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Controller\ApiController;
use OCA\Farmacia\Controller\ImportController;
use OCA\Farmacia\Controller\MedicationController;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The audited controllers as Nextcloud's container builds them: the audit
 * service is a required constructor dependency, so a controller the container
 * builds is a wired one (ADR-0005).
 */
final class AuditWiringTest extends TestCase {
	/** @return array<string, array{class-string}> */
	public static function controllerProvider(): array {
		return [
			'MedicationController' => [MedicationController::class],
			'ApiController' => [ApiController::class],
			'ImportController' => [ImportController::class],
		];
	}

	/** @dataProvider controllerProvider */
	public function testContainerBuildsEachAuditedController(string $class): void {
		self::assertInstanceOf($class, Server::get($class));
	}
}
