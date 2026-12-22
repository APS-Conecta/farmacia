<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Access;

use OCA\Farmacia\Controller\ApiController;
use OCA\Farmacia\Controller\PageController;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Middleware;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCSController;

/**
 * The one check of ADR-0006, in front of every controller of the app. A route
 * is for editors unless it is named here, so a new one starts closed.
 */
class EditorsOnly extends Middleware {
	private const EVERYONE = [
		PageController::class => ['index'],
		ApiController::class => ['index', 'show'],
	];

	private const REFUSAL = 'Solo la Jefatura de Farmacia, el Químico/a Farmacéutico/a o un administrador pueden hacer cambios o exportar.';

	public function __construct(
		private Access $access,
	) {
	}

	/**
	 * @param Controller $controller
	 * @param string $methodName
	 * @throws OCSForbiddenException
	 */
	public function beforeController($controller, $methodName): void {
		foreach (self::EVERYONE as $class => $methods) {
			if ($controller instanceof $class && in_array($methodName, $methods, true)) {
				return;
			}
		}
		if (!$this->access->edits()) {
			throw new OCSForbiddenException(self::REFUSAL);
		}
	}

	/**
	 * On OCS the exception goes on, and Nextcloud answers it in the envelope.
	 *
	 * @param Controller $controller
	 * @param string $methodName
	 */
	public function afterException($controller, $methodName, \Exception $exception): JSONResponse {
		if ($exception instanceof OCSForbiddenException && !$controller instanceof OCSController) {
			return new JSONResponse(['message' => $exception->getMessage()], Http::STATUS_FORBIDDEN);
		}
		throw $exception;
	}
}
