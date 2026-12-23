<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Controller;

use APS\Common\Refuses;
use OCA\Farmacia\AppInfo\Application;
use OCA\Farmacia\Service\VocabularyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Editing the Niveles de lactancia, the third vocabulary. CategoryController's shape: every action
 * answers with the whole served list, and Access\EditorsOnly decides who passes (ADR-0006). The name
 * travels as `label`, the key the other two vocabularies send.
 */
class LevelController extends Controller {
	use Refuses;
	public function __construct(
		IRequest $request,
		private VocabularyService $vocabulary,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function create(): JSONResponse {
		return $this->attempt(fn (): array
			=> $this->vocabulary->addBreastfeedingLevel(self::text($this->request->getParam('label')) ?? ''));
	}

	/** Takes any of `label`, `colour` and `move` (-1 up, 1 down); what is absent stays. */
	#[NoAdminRequired]
	public function update(int $id): JSONResponse {
		$move = $this->request->getParam('move');

		return $this->attempt(fn (): array => $this->vocabulary->updateBreastfeedingLevel(
			$id,
			self::text($this->request->getParam('label')),
			self::text($this->request->getParam('colour')),
			is_numeric($move) ? (int)$move : 0,
		));
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->attempt(fn (): array => $this->vocabulary->removeBreastfeedingLevel($id));
	}

	/** Null when absent; anything but a string reads as blank, which the service refuses. */
	private static function text(mixed $value): ?string {
		if ($value === null) {
			return null;
		}

		return is_string($value) ? $value : '';
	}
}
