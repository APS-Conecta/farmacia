<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Controller;

use OCA\Farmacia\AppInfo\Application;
use OCA\Farmacia\Service\ExportService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\IRequest;

/**
 * The planilla's other door. The export is one file in the format asked for:
 * there is nothing to refuse — the whole live list is the export, and an
 * empty list is an honest headings-only planilla, not an error — and nothing
 * to confirm, because no personal data is involved (territorio's
 * plain/withContacts split and its export log exist for contacts farmacia
 * never stores; the Not-Building line keeps it that way).
 *
 * GET, not POST, on purpose: the browser can navigate to the download,
 * which makes it a plain link — no fetch, no blob handling, and no CSRF
 * token. A bare navigation never sends one, so #[NoCSRFRequired] is what
 * makes that allowed, not a property of GET (#1).
 */
class ExportController extends Controller {
	public function __construct(
		IRequest $request,
		private ExportService $exports,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** The whole live list as a Planilla the app can read back: `format=xlsx` for Excel, else CSV. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function plain(string $format = 'csv'): DataDownloadResponse {
		$file = $this->exports->export($format);

		return new DataDownloadResponse($file['body'], $file['filename'], $file['mime']);
	}

	/** The empty Planilla to fill in: the export's headings and no rows. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function template(): DataDownloadResponse {
		$file = $this->exports->template();

		return new DataDownloadResponse($file['body'], $file['filename'], $file['mime']);
	}
}
