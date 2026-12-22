<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Controller;

use APS\Common\Refuses;
use OCA\Farmacia\AppInfo\Application;
use OCA\Farmacia\Service\AuditLog;
use OCA\Farmacia\Service\MedicationService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

class MedicationController extends Controller {
	use Refuses;
	public function __construct(
		IRequest $request,
		private MedicationService $medications,
		private AuditLog $audit,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->attempt(function (): array {
			$res = $this->medications->create($this->request->getParams());
			$this->audit->medication('CREATE_MEDICATION', $res['id'] ?? null, $res['codigo'] ?? null);
			return $res;
		});
	}

	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		return $this->attempt(function () use ($id): array {
			$res = $this->medications->update($id, $this->request->getParams());
			$this->audit->medication('UPDATE_MEDICATION', $id, $res['codigo'] ?? null);
			return $res;
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->attempt(function () use ($id): array {
			$res = $this->medications->retire($id);
			$this->audit->medication('RETIRE_MEDICATION', $id, $res['codigo'] ?? null);
			return $res;
		});
	}

	#[NoAdminRequired]
	public function restore(int $id): JSONResponse {
		return $this->attempt(function () use ($id): array {
			$res = $this->medications->restore($id);
			$this->audit->medication('RESTORE_MEDICATION', $id, $res['codigo'] ?? null);
			return $res;
		});
	}

	#[NoAdminRequired]
	public function retired(): JSONResponse {
		return $this->attempt(fn (): array => $this->medications->listRetired());
	}
}
