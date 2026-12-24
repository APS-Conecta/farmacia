<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Controller;

use APS\Common\Refuses;
use OCA\Farmacia\AppInfo\Application;
use OCA\Farmacia\Exception\InvalidImportException;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\AuditLog;
use OCA\Farmacia\Service\ImportService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The browser's door to the staged import.
 *
 * #[NoAdminRequired] because the people who edit are not Nextcloud
 * administrators: Access\EditorsOnly decides who passes (ADR-0006). Nothing
 * lands in the medication tables until the batch is applied from its review.
 *
 * The occ command runs through the same ImportService, so the two doors
 * cannot drift (territorio's doctrine).
 */
class ImportController extends Controller {
	use Refuses;
	/**
	 * A planilla is a few hundred rows of text — well under a megabyte.
	 * The cap fails a mistaken upload immediately and cheaply, before PHP
	 * has read it all into memory (territorio's ImportController lesson).
	 */
	private const MAX_BYTES = 8 * 1024 * 1024;

	private const TOO_BIG = 'El archivo supera los 8 MB.';

	public function __construct(
		IRequest $request,
		private ImportService $import,
		private ApplyService $apply,
		private IUserSession $userSession,
		private AuditLog $audit,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Stage an uploaded planilla for review. The answer is the review
	 * document — the batch with its counters, and every staged row with its
	 * disposition and problems — because the review screen reads
	 * exactly what the staging concluded.
	 */
	#[NoAdminRequired]
	public function upload(): JSONResponse {
		$file = $this->request->getUploadedFile('file');

		if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
			return $this->refuse('No llegó ningún archivo.');
		}
		if (($file['size'] ?? 0) > self::MAX_BYTES) {
			return $this->refuse(self::TOO_BIG);
		}

		$contents = file_get_contents((string)($file['tmp_name'] ?? ''));
		if ($contents === false) {
			return $this->refuse('No se pudo leer el archivo subido.');
		}

		try {
			return new JSONResponse($this->import->stage(
				$contents,
				(string)($file['name'] ?? ''),
				$this->userSession->getUser()?->getUID(),
			));
		} catch (InvalidImportException $e) {
			return $this->refuse($e->getMessage());
		}
	}

	/** The recent runs, as the batches list shows them. */
	#[NoAdminRequired]
	public function batches(): JSONResponse {
		return new JSONResponse($this->import->batches());
	}

	/**
	 * The review document of one batch — the upload's own answer shape, so
	 * a staged batch reopened after a page reload reads the same as one
	 * just uploaded.
	 */
	#[NoAdminRequired]
	public function review(int $id): JSONResponse {
		return $this->attempt(fn (): array => $this->import->review($id));
	}

	/**
	 * Replace one staged row's cells and judge it again. The answer is the review document,
	 * because a changed código judges other rows too.
	 */
	#[NoAdminRequired]
	public function correct(int $id): JSONResponse {
		return $this->attempt(fn (): array => $this->import->correct($id, $this->request->getParam('cells')));
	}

	/**
	 * Land the reviewed batch. The answer is the review document, re-served:
	 * the batch applied, its rows now carrying the before-images the revert
	 * will read. `retire` is the ticked Medicamentos the Planilla does not bring,
	 * `shown` the ids of all those the review listed, `restore` the ticked rows
	 * of retired Medicamentos, `marks` what the review served with each changing or retired row.
	 */
	#[NoAdminRequired]
	public function apply(int $id): JSONResponse {
		return $this->attempt(function () use ($id): array {
			$res = $this->apply->apply($id, $this->request->getParam('retire', []), $this->request->getParam('shown', []), $this->request->getParam('restore', []), $this->request->getParam('marks', []));
			$this->audit->batch('APPLY_IMPORT_BATCH', $id);
			return $res;
		});
	}

	/**
	 * Close a staged batch without landing anything. The rows stay — they
	 * are the record of what was refused — but correct() and apply() both
	 * refuse a batch that is no longer in review.
	 */
	#[NoAdminRequired]
	public function discard(int $id): JSONResponse {
		return $this->attempt(fn (): array => $this->apply->discard($id));
	}

	/**
	 * Take an applied batch back out — territorio's own route name. The undo
	 * is recorded.
	 */
	#[NoAdminRequired]
	public function revert(int $id): JSONResponse {
		return $this->attempt(function () use ($id): array {
			$res = $this->apply->revert(
				$id,
				$this->userSession->getUser()?->getUID(),
			);
			$this->audit->batch('REVERT_IMPORT_BATCH', $id);
			return $res;
		});
	}
}
