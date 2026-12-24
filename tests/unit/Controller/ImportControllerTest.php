<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Controller;

use OCA\Farmacia\Controller\ImportController;
use OCA\Farmacia\Db\BreastfeedingLevelMapper;
use OCA\Farmacia\Db\CategoryMapper;
use OCA\Farmacia\Db\ChannelMapper;
use OCA\Farmacia\Db\ImportBatchMapper;
use OCA\Farmacia\Db\ImportRowMapper;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Exception\InvalidImportException;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\AuditLog;
use OCA\Farmacia\Service\CsvReader;
use OCA\Farmacia\Service\ImportService;
use OCA\Farmacia\Service\MedicationChildren;
use OCA\Farmacia\Service\MedicationService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The controller's one job: which status code a refusal becomes, and that
 * the upload's sourcing refusals (no file, too big) fire before the service
 * is reached at all. Each mock is configured once per test — stubs answer
 * in registration order, so a second registration on the same method is
 * dead weight (territorio's controller tests state the same rule by shape).
 */
final class ImportControllerTest extends TestCase {
	private ImportService&MockObject $import;
	private ApplyService&MockObject $apply;
	private IUserSession&MockObject $session;
	private AuditLog&MockObject $audit;
	private string $tmp = '';

	protected function setUp(): void {
		$this->import = $this->createMock(ImportService::class);
		$this->apply = $this->createMock(ApplyService::class);
		$this->session = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('tester');
		$this->session->method('getUser')->willReturn($user);
		$this->audit = $this->createMock(AuditLog::class);
	}

	protected function tearDown(): void {
		if ($this->tmp !== '') {
			@unlink($this->tmp);
		}
	}

	/** A request stub whose uploaded file is a real temp file. */
	private function requestWithFile(array $overrides = []): IRequest {
		$this->tmp = (string)tempnam(sys_get_temp_dir(), 'farmacia');
		file_put_contents($this->tmp, "Código;Producto\nF-001;Paracetamol\n");

		$request = $this->createStub(IRequest::class);
		$request->method('getUploadedFile')->willReturn(array_merge([
			'error' => UPLOAD_ERR_OK,
			'size' => 100,
			'tmp_name' => $this->tmp,
			'name' => 'planilla.csv',
		], $overrides));
		return $request;
	}

	public function testAnUploadAnswersTheReviewDocumentAndNamesTheActor(): void {
		$request = $this->requestWithFile();
		$this->import->expects(self::once())->method('stage')
			->with("Código;Producto\nF-001;Paracetamol\n", 'planilla.csv', 'tester')
			->willReturn(['batch' => ['id' => 11], 'rows' => []]);

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->upload();

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(11, $response->getData()['batch']['id']);
	}

	public function testAnUploadWithoutAFileIsRefusedAndTheServiceIsNeverReached(): void {
		$request = $this->createStub(IRequest::class);
		$request->method('getUploadedFile')->willReturn(null);
		$this->import->expects(self::never())->method('stage');

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->upload();

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('No llegó ningún archivo.', $response->getData()['message']);
	}

	public function testAnOversizedUploadIsRefusedWithoutBeingRead(): void {
		$request = $this->requestWithFile(['size' => 9 * 1024 * 1024]);
		$this->import->expects(self::never())->method('stage');

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->upload();

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('El archivo supera los 8 MB.', $response->getData()['message']);
	}

	public function testARefusedPlanillaIsUnprocessableWithItsSentence(): void {
		$request = $this->requestWithFile();
		$this->import->method('stage')->willThrowException(new InvalidImportException('El archivo no tiene filas debajo del encabezado.'));

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->upload();

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('El archivo no tiene filas debajo del encabezado.', $response->getData()['message']);
	}

	public function testAFileThatIsNotAWorkbookIsUnprocessableAndStagesNothing(): void {
		$request = $this->requestWithFile(['name' => 'planilla.xlsx']);
		$batches = $this->createMock(ImportBatchMapper::class);
		$batches->expects(self::never())->method('transactionally');
		$import = new ImportService(
			new CsvReader(),
			$this->createStub(CategoryMapper::class),
			$this->createStub(ChannelMapper::class),
			$this->createStub(MedicationMapper::class),
			$this->createStub(MedicationChildren::class),
			$batches,
			$this->createStub(ImportRowMapper::class),
			$this->createStub(BreastfeedingLevelMapper::class),
			$this->createStub(MedicationService::class),
		);

		$response = (new ImportController($request, $import, $this->apply, $this->session, $this->audit))->upload();

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('El archivo no es una planilla Excel (.xlsx).', $response->getData()['message']);
	}

	public function testReviewAnswersTheDocument(): void {
		$request = $this->createStub(IRequest::class);
		$this->import->method('review')->willReturn(['batch' => ['id' => 5], 'rows' => []]);

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->review(5);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(5, $response->getData()['batch']['id']);
	}

	public function testReviewOfTheGoneIsNotFound(): void {
		$request = $this->createStub(IRequest::class);
		$this->import->method('review')->willThrowException(new DoesNotExistException('gone'));

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->review(404);

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testACorrectionSendsTheCellsAndAnswersTheDocument(): void {
		$request = $this->createStub(IRequest::class);
		$request->method('getParam')->willReturn(['codigo' => 'F-001']);
		$this->import->expects(self::once())->method('correct')->with(31, ['codigo' => 'F-001'])
			->willReturn(['batch' => ['id' => 11], 'rows' => []]);

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->correct(31);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(11, $response->getData()['batch']['id']);
	}

	public function testACorrectionsRefusalIsUnprocessableWithItsSentence(): void {
		$request = $this->createStub(IRequest::class);
		$this->import->method('correct')->willThrowException(new InvalidImportException('El lote ya no está en revisión.'));

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->correct(31);

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('El lote ya no está en revisión.', $response->getData()['message']);
	}

	public function testApplyAnswersTheDocument(): void {
		$request = $this->createStub(IRequest::class);
		$params = ['retire' => [['id' => 7, 'codigo' => 'F-007']], 'shown' => [7, 8], 'restore' => [['id' => 3, 'codigo' => 'F-003']], 'marks' => [31 => 'abc']];
		$request->method('getParam')->willReturnCallback(static fn (string $key, $default = null) => $params[$key] ?? $default);
		$this->apply->expects(self::once())->method('apply')->with(11, $params['retire'], $params['shown'], $params['restore'], $params['marks'])
			->willReturn(['batch' => ['id' => 11, 'state' => 'applied'], 'rows' => []]);

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->apply(11);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame('applied', $response->getData()['batch']['state']);
	}

	/** An apply from the route is always compared with what the person saw: without marks, none of it matches. */
	public function testAnApplyThatSendsNoMarksAsksForThemAll(): void {
		$request = $this->createStub(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, $default = null) => $default);
		$this->apply->expects(self::once())->method('apply')->with(11, [], [], [], [])->willReturn(['batch' => [], 'rows' => []]);

		(new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->apply(11);
	}

	public function testARefusedApplyIsUnprocessableWithItsSentence(): void {
		$request = $this->createStub(IRequest::class);
		$this->audit->expects(self::never())->method('batch');
		$this->apply->method('apply')->willThrowException(new InvalidImportException('No hay nada que aplicar: ninguna fila crea ni cambia un medicamento.'));

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->apply(11);

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('No hay nada que aplicar: ninguna fila crea ni cambia un medicamento.', $response->getData()['message']);
	}

	public function testDiscardAnswersTheDocument(): void {
		$request = $this->createStub(IRequest::class);
		$this->apply->method('discard')->willReturn(['batch' => ['id' => 11, 'state' => 'discarded'], 'rows' => []]);

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->discard(11);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame('discarded', $response->getData()['batch']['state']);
	}

	public function testRevertAnswersTheRevertBatchAndNamesTheActor(): void {
		$request = $this->createStub(IRequest::class);
		$this->apply->expects(self::once())->method('revert')
			->with(11, 'tester')
			->willReturn(['id' => 21, 'revertsId' => 11, 'updated' => 3, 'skipped' => 1]);

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->revert(11);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(21, $response->getData()['id']);
	}

	/** @return array<string, array{string, string}> action, route */
	public static function batchChangeProvider(): array {
		return [
			'apply' => ['APPLY_IMPORT_BATCH', 'apply'],
			'revert' => ['REVERT_IMPORT_BATCH', 'revert'],
		];
	}

	/** @dataProvider batchChangeProvider */
	public function testApplyAndRevertAreAudited(string $action, string $route): void {
		$request = $this->createStub(IRequest::class);
		$this->apply->method($route)->willReturn(['id' => 11]);
		$this->audit->expects(self::once())->method('batch')->with($action, 11);

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->{$route}(11);

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(['id' => 11], $response->getData());
	}

	public function testARevertRefusalIsUnprocessableWithItsSentence(): void {
		$request = $this->createStub(IRequest::class);
		$this->apply->method('revert')->willThrowException(new InvalidImportException('Ese lote ya está deshecho.'));
		$this->audit->expects(self::never())->method('batch');

		$response = (new ImportController($request, $this->import, $this->apply, $this->session, $this->audit))->revert(11);

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame('Ese lote ya está deshecho.', $response->getData()['message']);
	}
}
