<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Service;

use OCA\Farmacia\Service\AuditLog;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AuditLogTest extends TestCase {
	private const STAMP = '\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00';

	private function auditLog(?string $uid, string $expectedPattern): AuditLog {
		$session = $this->createStub(IUserSession::class);
		if ($uid === null) {
			$session->method('getUser')->willReturn(null);
		} else {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$session->method('getUser')->willReturn($user);
		}
		$request = $this->createStub(IRequest::class);
		$request->method('getRemoteAddress')->willReturn('10.1.2.3');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with(
			self::matchesRegularExpression($expectedPattern),
			['app' => 'farmacia', 'audit' => true],
		);
		return new AuditLog($request, $session, $logger);
	}

	public function testMedicationLineCarriesActorIdCodigoIpAndUtcStamp(): void {
		$this->auditLog('tester', '/^FARMACIA_AUDIT: CREATE_MEDICATION by actor=tester on medication_id=7 codigo=X1 from ip=10\.1\.2\.3 at ' . self::STAMP . '$/')
			->medication('CREATE_MEDICATION', 7, 'X1');
	}

	public function testMedicationLineFallsBackToSystemUnknownAndNone(): void {
		$this->auditLog(null, '/^FARMACIA_AUDIT: API_CREATE_MEDICATION by actor=system on medication_id=unknown codigo=none from ip=10\.1\.2\.3 at ' . self::STAMP . '$/')
			->medication('API_CREATE_MEDICATION', null, null);
	}

	public function testBatchLineCarriesActorBatchIdIpAndUtcStamp(): void {
		$this->auditLog('tester', '/^FARMACIA_AUDIT: APPLY_IMPORT_BATCH by actor=tester on batch_id=11 from ip=10\.1\.2\.3 at ' . self::STAMP . '$/')
			->batch('APPLY_IMPORT_BATCH', 11);
	}

	public function testBatchLineFallsBackToSystemActor(): void {
		$this->auditLog(null, '/^FARMACIA_AUDIT: REVERT_IMPORT_BATCH by actor=system on batch_id=11 from ip=10\.1\.2\.3 at ' . self::STAMP . '$/')
			->batch('REVERT_IMPORT_BATCH', 11);
	}
}
