<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Controller;

use APS\Common\Text;
use OCA\Farmacia\Controller\ApiController;
use OCA\Farmacia\Exception\InvalidMedicationException;
use OCA\Farmacia\Service\AuditLog;
use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\VocabularyService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The controller's own decisions: which narrowings make sense, and which
 * status a refusal becomes — the MedicationControllerTest discipline,
 * restated for the surface whose refusals a consumer reads. The narrowing
 * fold itself is pinned here too: the private methods are exercised through
 * index(), with the service mocked to two rows and the vocabulary mocked to
 * the two categories they sit in (Text::fold stays real — it is static and
 * pure).
 */
final class ApiControllerTest extends TestCase {
	private MedicationService&MockObject $medications;
	private AuditLog&MockObject $audit;
	private ApiController $controller;
	private array $rows = self::ROWS;
	private array $params = [];

	/** Two rows and their two categories: the minimum a narrowing can disagree about. */
	private const ROWS = [
		['id' => 1, 'producto' => 'Paracetamol 500 mg comprimidos', 'farmaco' => 'paracetamol', 'categoryId' => 7, 'fdaEmbarazo' => 'B', 'ajusteRenal' => null],
		['id' => 2, 'producto' => 'Enalapril 10 mg comprimidos', 'farmaco' => 'enalapril', 'categoryId' => 8, 'fdaEmbarazo' => 'D', 'ajusteRenal' => 'Reducir dosis en insuficiencia renal'],
	];

	private const CATEGORIES = [
		['id' => 7, 'slug' => 'analgesicos_antiinflamatorios', 'label' => 'Analgésicos / antipiréticos / antiinflamatorios'],
		['id' => 8, 'slug' => 'cardiovasculares_hta_dm_dlp', 'label' => 'Cardiovasculares (HTA · DM · DLP)'],
	];

	protected function setUp(): void {
		$request = $this->createStub(IRequest::class);
		$request->method('getParams')->willReturnCallback(fn (): array => $this->params);

		$this->medications = $this->createMock(MedicationService::class);
		$this->medications->method('listAll')->willReturnCallback(fn (): array => $this->rows);

		$vocabulary = $this->createMock(VocabularyService::class);
		$vocabulary->method('categories')->willReturn(self::CATEGORIES);

		$this->audit = $this->createMock(AuditLog::class);

		$this->controller = new ApiController($request, $this->medications, $vocabulary, $this->audit);
	}

	/** @return array<string, array{string, string, string, list<int>, int}> action, route, service method, route arguments, status */
	public static function ocsCallProvider(): array {
		return [
			'create' => ['API_CREATE_MEDICATION', 'create', 'create', [], Http::STATUS_CREATED],
			'show' => ['API_READ_MEDICATION', 'show', 'read', [7], Http::STATUS_OK],
			'update' => ['API_UPDATE_MEDICATION', 'update', 'update', [7], Http::STATUS_OK],
		];
	}

	/** @dataProvider ocsCallProvider */
	public function testEachOcsCallIsAudited(string $action, string $route, string $serviceMethod, array $args, int $status): void {
		$this->medications->method($serviceMethod)->willReturn(['id' => 7, 'codigo' => 'X1']);
		$this->audit->expects(self::once())->method('medication')->with($action, 7, 'X1');

		$response = $this->controller->{$route}(...$args);

		self::assertSame($status, $response->getStatus());
		self::assertSame(['id' => 7, 'codigo' => 'X1'], $response->getData());
	}

	/** @return list<array<string, mixed>> the rows the envelope carried */
	private function answered(mixed $response): array {
		self::assertSame(Http::STATUS_OK, $response->getStatus());

		return $response->getData();
	}

	public function testAnUnaskedQuestionReturnsTheWholeArsenal(): void {
		self::assertSame(self::ROWS, $this->answered($this->controller->index(null, null, null, null)));

		// The blank twin: a consumer building `&gestacion=${picked}` with
		// nothing picked sent '', and '' must read as not asked — epi's
		// lesson, or the empty string becomes a filter that matches nothing.
		self::assertSame(self::ROWS, $this->answered($this->controller->index('', '', '', '')));
		self::assertSame(self::ROWS, $this->answered($this->controller->index(" \t ", null, null, null)));
		self::assertSame(self::ROWS, $this->answered($this->controller->index("\u{A0}", null, null, null)));
	}

	public function testASearchOfSymbolsNarrowsLiterallyAsTheAppDoes(): void {
		$this->rows = [
			...self::ROWS,
			['id' => 3, 'producto' => 'Betametasona dipropionato 0,05% + clotrimazol 1% crema tubo 15 g', 'farmaco' => 'betametasona', 'categoryId' => 7],
		];

		self::assertSame([$this->rows[2]], $this->answered($this->controller->index('%', null, null, null)));
		self::assertSame([], $this->answered($this->controller->index('??', null, null, null)));
	}

	public function testASearchThatIsNotUtf8IsRefused(): void {
		$response = $this->controller->index("\xFF", null, null, null);

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertStringContainsString('search', $response->getData()['message'], 'the sentence names the parameter it is about');
	}

	public function testAGestationOutsideTheDomainIsRefused(): void {
		$response = $this->controller->index(null, null, 'Q', null);

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame('La categoría FDA debe ser A, B, C, D o X.', $response->getData()['message']);
	}

	/** @return array<string, array{string}> a renal_ajuste the one flag rule cannot read: 400, never a guess */
	public static function renalAjusteRefusals(): array {
		return [
			'maybe' => ['maybe'],
			'?' => ['?'],
			'ill-formed UTF-8' => ["S\xED"],
		];
	}

	/** @dataProvider renalAjusteRefusals */
	public function testARenalAjusteThatIsNotAFlagIsRefused(string $renalAjuste): void {
		$response = $this->controller->index(null, null, null, $renalAjuste);

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertStringContainsString('renal_ajuste', $response->getData()['message'], 'the sentence names the parameter it is about');
	}

	public function testAnUnknownCategoriaSlugIsNotFound(): void {
		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller->index(null, 'no-existe', null, null)->getStatus());
	}

	public function testSearchFoldsAccentsAndMatchesItsSixFields(): void {
		// The same needle the UI folds: a missed accent still finds the row.
		self::assertSame([self::ROWS[0]], $this->answered($this->controller->index('paracetámol', null, null, null)));
		// The fields are the app's own search's (filters.js's one definition,
		// mirrored).
		self::assertSame([self::ROWS[1]], $this->answered($this->controller->index('cardiovascular', null, null, null)));

		$this->rows = [
			self::ROWS[0],
			self::ROWS[1] + ['codigo' => 'FAR-0042', 'indicacion' => 'Hipertensión arterial', 'programa' => 'Salud del adulto'],
		];
		foreach (['far-0042', 'hipertension', 'SALUD DEL ADULTO'] as $needle) {
			self::assertSame([$this->rows[1]], $this->answered($this->controller->index($needle, null, null, null)), $needle);
		}
	}

	public function testSearchFindsAWordPastTheSlugCut(): void {
		$this->rows = [
			['id' => 3, 'producto' => 'Clorfenamina maleato 2 mg/5 ml jarabe frasco 120 ml uso pediátrico', 'farmaco' => 'clorfenamina', 'categoryId' => 7],
			['id' => 4, 'producto' => 'Betametasona dipropionato 0,05% + clotrimazol 1% + gentamicina 0,1% crema tubo 15 g', 'farmaco' => 'betametasona', 'categoryId' => 7],
			['id' => 5, 'producto' => 'Antigripal jarabe 120 ml', 'farmaco' => 'clorfenamina maleato + paracetamol + fenilefrina clorhidrato + dextrometorfano bromhidrato', 'categoryId' => 7],
		];
		[$a, $b, $c] = $this->rows;
		self::assertGreaterThan(Text::SLUG_LENGTH, mb_strlen($a['producto']));
		self::assertGreaterThan(Text::SLUG_LENGTH, mb_strlen($b['producto']));
		self::assertGreaterThan(Text::SLUG_LENGTH, mb_strlen($c['farmaco']));

		self::assertSame([$a], $this->answered($this->controller->index('pediátrico', null, null, null)));
		self::assertSame([$b], $this->answered($this->controller->index('crema', null, null, null)));
		self::assertSame([$c], $this->answered($this->controller->index('bromhidrato', null, null, null)));
	}

	public function testSearchAnswersASpacingAcuteAsAMarkBothSearchesKeep(): void {
		// «Agua D´Alibour» writes its apostrophe as a spacing acute (U+00B4).
		// Text::fold keeps it, so the API misses «dalibour» for this row — and
		// the in-app search (matches, over the same shared corpus) answers the
		// same way, which is what #82 asks the two searches to do.
		$this->rows = [
			['id' => 6, 'producto' => 'Agua D´Alibour', 'farmaco' => null, 'categoryId' => 7],
		];
		[$row] = $this->rows;

		self::assertSame([], $this->answered($this->controller->index('dalibour', null, null, null)));
		self::assertSame([$row], $this->answered($this->controller->index('d´alibour', null, null, null)));
	}

	public function testCategoriaNarrowsBySlug(): void {
		self::assertSame([self::ROWS[1]], $this->answered(
			$this->controller->index(null, 'cardiovasculares_hta_dm_dlp', null, null),
		));
	}

	public function testGestacionAndRenalNarrow(): void {
		self::assertSame([self::ROWS[1]], $this->answered($this->controller->index(null, null, 'D', null)));
		self::assertSame([self::ROWS[1]], $this->answered($this->controller->index(null, null, null, '1')));

		// The read door reads the one flag rule the write door reads
		// (MedicationService::flag): every yes spelling narrows, and the
		// explicit no spellings do not — where a JavaScript undefined would.
		self::assertSame([self::ROWS[1]], $this->answered($this->controller->index(null, null, null, 'true')));
		self::assertSame([self::ROWS[1]], $this->answered($this->controller->index(null, null, null, 'sí')));

		// `0` is the explicit no — it must not read as the renal set the way
		// an undefined would in JavaScript.
		self::assertSame(self::ROWS, $this->answered($this->controller->index(null, null, null, '0')));
		self::assertSame(self::ROWS, $this->answered($this->controller->index(null, null, null, 'false')));
		self::assertSame(self::ROWS, $this->answered($this->controller->index(null, null, null, 'no')));
	}

	public function testACreatedMedicationAnswersCreated(): void {
		$this->medications->method('create')->willReturn(['id' => 12, 'codigo' => 'F-001', 'ges' => [1, 17]]);

		$created = $this->controller->create();

		self::assertSame(Http::STATUS_CREATED, $created->getStatus(), '201 is the honest answer for a resource that now exists');
		self::assertSame(12, $created->getData()['id']);
		self::assertSame([1, 17], $created->getData()['ges']);
	}

	public function testARefusedCreateIsUnprocessable(): void {
		$this->medications->method('create')
			->willThrowException(new InvalidMedicationException('El medicamento necesita un código.'));
		$this->audit->expects(self::never())->method('medication');

		$refused = $this->controller->create();

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $refused->getStatus());
		self::assertSame('El medicamento necesita un código.', $refused->getData()['message']);
	}

	public function testACodigoSentAsAnArrayIsRefusedNotCreated(): void {
		// `codigo[]=X`, form-encoded: PHP's request parser hands the route
		// `['codigo' => ['X']]`, and the service's refusal must reach the
		// consumer as 422 with the sentence — never 201 with a stored «Array».
		$this->params = ['codigo' => ['F-1'], 'producto' => 'Producto', 'categoryId' => 7];
		$this->medications->method('create')->willReturnCallback(static function (array $input): array {
			self::assertSame(['F-1'], $input['codigo'], 'the array the form parser built reaches the service unchanged');
			throw new InvalidMedicationException('El código tiene que ser un texto.');
		});

		$refused = $this->controller->create();

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $refused->getStatus());
		self::assertSame('El código tiene que ser un texto.', $refused->getData()['message']);
	}

	public function testShowServesOneMedication(): void {
		$this->medications->method('read')->willReturn(['id' => 3, 'retired' => false]);

		$shown = $this->controller->show(3);

		self::assertSame(Http::STATUS_OK, $shown->getStatus());
		self::assertSame(3, $shown->getData()['id']);
	}

	public function testAShowThatIsGoneIsNotFound(): void {
		$this->medications->method('read')->willThrowException(new DoesNotExistException('gone'));

		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller->show(404)->getStatus());
	}

	public function testAnUpdateReturnsTheStoredMedication(): void {
		$this->medications->method('update')->willReturn(['id' => 3, 'producto' => 'Nuevo nombre']);

		$updated = $this->controller->update(3);

		self::assertSame(Http::STATUS_OK, $updated->getStatus());
		self::assertSame('Nuevo nombre', $updated->getData()['producto']);
	}

	public function testARefusedUpdateIsUnprocessable(): void {
		$this->medications->method('update')
			->willThrowException(new InvalidMedicationException('El registro está retirado. Restáuralo antes de editarlo.'));

		$this->audit->expects(self::never())->method('medication');

		$refused = $this->controller->update(3);

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $refused->getStatus());
		self::assertSame('El registro está retirado. Restáuralo antes de editarlo.', $refused->getData()['message']);
	}

	public function testAnUpdateThatIsGoneIsNotFound(): void {
		$this->medications->method('update')->willThrowException(new DoesNotExistException('gone'));

		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller->update(404)->getStatus());
	}
}
