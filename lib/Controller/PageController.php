<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Controller;

use OCA\Farmacia\Access\Access;
use OCA\Farmacia\AppInfo\Application;
use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\VocabularyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Defaults;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\Util;

class PageController extends Controller {
	/**
	 * The app's config key for the centre's name every printed sheet is headed with: the suite's Provisionador sets it,
	 * and the administrator sets it with occ on a server installed otherwise. Empty, the sheets carry the instance's name.
	 */
	public const ESTABLISHMENT = 'establishment';

	public function __construct(
		IRequest $request,
		private IInitialState $initialState,
		private MedicationService $medications,
		private VocabularyService $vocabulary,
		private Access $access,
		private Defaults $defaults,
		private IAppConfig $config,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	// A top-level navigation carries no request token; without NoCSRFRequired
	// NC 34's CSRF middleware answers 412 and the browser shows the login shell (#1).
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		// Two documents, not one filtered on the client. The arsenal and the
		// retired list are different datasets, and the retired list needs its
		// own source — listAll() returns only live rows (findAll's retired=false
		// guard), so filtering that for retired always yields [].
		$edits = $this->access->edits();
		$this->initialState->provideInitialState('edits', $edits);
		$this->initialState->provideInitialState('establishment', $this->config->getValueString(Application::APP_ID, self::ESTABLISHMENT) ?: $this->defaults->getName());
		$this->initialState->provideInitialState('medications', $this->medications->listAll());
		// The retired list is for editors (ADR-0006): a reader's page never carries it.
		$this->initialState->provideInitialState('retired', $edits ? $this->medications->listRetired() : []);
		$this->initialState->provideInitialState('categories', $this->vocabulary->categories());
		$this->initialState->provideInitialState('abastece', $this->vocabulary->abastece());
		$this->initialState->provideInitialState('breastfeedingLevels', $this->vocabulary->breastfeedingLevels());

		Util::addScript(Application::APP_ID, Application::APP_ID . '-main');
		return new TemplateResponse(Application::APP_ID, 'index');
	}
}
