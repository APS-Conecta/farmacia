<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Service;

use OCA\Farmacia\AppInfo\Application;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Writes the one HIPAA_AUDIT line an audited action leaves in nextcloud.log
 * (ADR-0005): the actor, the remote IP and the UTC time are read here, so a
 * controller only says which action happened to which Medicamento or lote.
 */
class AuditLog {
	public function __construct(
		private IRequest $request,
		private IUserSession $userSession,
		private LoggerInterface $logger,
	) {
	}

	public function medication(string $action, ?int $id, ?string $codigo): void {
		$this->write($action, sprintf(
			'medication_id=%s codigo=%s',
			$id !== null ? (string)$id : 'unknown',
			$codigo ?? 'none',
		));
	}

	public function batch(string $action, int $batchId): void {
		$this->write($action, 'batch_id=' . $batchId);
	}

	private function write(string $action, string $entity): void {
		$this->logger->warning(sprintf(
			'HIPAA_AUDIT: %s by actor=%s on %s from ip=%s at %s',
			$action,
			$this->userSession->getUser()?->getUID() ?? 'system',
			$entity,
			$this->request->getRemoteAddress(),
			(new \DateTime('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
		), ['app' => Application::APP_ID, 'audit' => true]);
	}
}
