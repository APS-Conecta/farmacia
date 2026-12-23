<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Command\Import;
use OCA\Farmacia\Db\ImportBatch;
use OCA\Farmacia\Db\ImportBatchMapper;
use OCA\Farmacia\Db\Medication;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Exception\InvalidImportException;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\ImportService;
use OCA\Farmacia\Service\MedicationService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Server;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The second phase against the real database: the apply must really land
 * the reviewed rows through MedicationService, the revert must really put
 * them back, and the touched-since guard must really skip what someone
 * touched in between — the three properties no mock can know. The cleanup
 * registers everything a batch lands (its medications resolve by the
 * código the apply wrote) and the revert batches themselves, so a second
 * run stages a clean arsenal again.
 */
final class ApplyRevertTest extends IntegrationTestCase {
	private ApplyService $apply;
	private ImportService $import;
	private MedicationService $medications;

	/** The committed fixture — the realistic planilla. */
	private const FIXTURE = __DIR__ . '/../fixtures/planilla.csv';

	protected function setUp(): void {
		$this->apply = Server::get(ApplyService::class);
		$this->import = Server::get(ImportService::class);
		$this->medications = Server::get(MedicationService::class);
	}

	/** @return array{?int, ?string} the level and the note */
	private function lactation(Medication $medication): array {
		return [$medication->getBreastfeedingLevelId(), $medication->getBreastfeedingNote()];
	}

	/** The fixture staged with every owed decision resolved. */
	private function stagedFixture(): array {
		$doc = $this->stage((string)file_get_contents(self::FIXTURE), 'planilla.csv');
		$this->addChannelTracked('Canal de revisión');

		foreach ($doc['rows'] as $row) {
			if ($row['status'] === 'unresolved-vocabulary') {
				$this->correct($row, ['abastece' => ['Canal de revisión']]);
			}
		}

		return $this->import->review((int)$doc['batch']['id']);
	}

	/** Register every medication a batch landed, so tearDown removes it. */
	private function registerByCodigo(string ...$codigos): void {
		$mapper = Server::get(MedicationMapper::class);
		foreach ($codigos as $codigo) {
			$this->created[] = (int)$mapper->findByCodigo($codigo)->getId();
		}
	}

	public function testApplyLandsTheReviewAndClosesTheBatch(): void {
		$doc = $this->stagedFixture();

		$applied = $this->apply->apply((int)$doc['batch']['id']);

		self::assertSame('applied', $applied['batch']['state']);
		self::assertNotNull($applied['batch']['appliedAt']);
		self::assertSame(5, $applied['batch']['created']);

		$this->registerByCodigo('F-001', 'F-002', 'F-003', 'F-004', 'F-005');
		$landed = Server::get(MedicationMapper::class)->findByCodigo('F-001');
		self::assertSame('Paracetamol 500 mg comprimidos', $landed->getProducto());
		self::assertSame($this->categoryIdBySlug('analgesicos_antipireticos_antiinflamatorios'), $landed->getCategoryId());
		self::assertSame('B', $landed->getFdaEmbarazo());
		self::assertSame([17], Server::get(\OCA\Farmacia\Db\MedicationGesMapper::class)->findAllFor((int)$landed->getId()));

		// The creates carry no before-image: there was nothing to go back to.
		foreach ($applied['rows'] as $row) {
			self::assertNull($row['beforeValues']);
		}

		// The apply is not repeatable.
		try {
			$this->apply->apply((int)$doc['batch']['id']);
			self::fail('an applied batch cannot be applied again');
		} catch (InvalidImportException $e) {
			self::assertSame('El lote ya no está en revisión.', $e->getMessage());
		}
	}

	public function testARowWithAnUnknownCategoryIsLeftOutAndTheUndoIgnoresIt(): void {
		$id = $this->medication('AR-030');
		$mapper = Server::get(MedicationMapper::class);
		$stamp = $mapper->find($id)->getUpdatedAt()->format('c');
		$doc = $this->stage("Código;Producto;Categoría\nAR-030;Nombre cambiado;Categoría inexistente\n"
			. "AR-031;Producto nuevo;Categoría inexistente\nAR-032;Producto nuevo;Otros\n", 'ar.csv');

		$applied = $this->apply->apply((int)$doc['batch']['id']);
		$this->registerByCodigo('AR-032');

		self::assertSame([1, 0, 2], [$applied['batch']['created'], $applied['batch']['updated'], $applied['batch']['unsupported']]);
		$untouched = fn (): array => [$mapper->find($id)->getProducto(), $mapper->find($id)->getUpdatedAt()->format('c'), $mapper->find($id)->getRetired()];
		self::assertSame(['Producto de prueba', $stamp, false], $untouched());

		$revert = $this->apply->revert((int)$doc['batch']['id'], 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame([1, 0], [$revert['updated'], $revert['skipped']], 'only the row that entered is undone');
		self::assertSame(['Producto de prueba', $stamp, false], $untouched());
	}

	public function testALoteWithNoRowToApplyIsRefusedAndStaysInReview(): void {
		$doc = $this->stage("Código;Producto;Categoría\nAR-033;Producto nuevo;Categoría inexistente\n", 'ar.csv');

		try {
			$this->apply->apply((int)$doc['batch']['id']);
			self::fail('there is nothing to apply');
		} catch (InvalidImportException $e) {
			self::assertSame('No hay nada que aplicar: ninguna fila crea ni cambia un medicamento.', $e->getMessage());
		}
		self::assertSame(ImportBatch::STATE_STAGED, Server::get(ImportBatchMapper::class)->find((int)$doc['batch']['id'])->getState());
	}

	public function testOccAppliesTheOtherRowsAndSaysHowManyWereLeftOut(): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'farmacia');
		file_put_contents($path, "Código;Producto;Categoría\nAR-034;Producto nuevo;Categoría inexistente\nAR-035;Producto nuevo;Otros\n");
		$output = new BufferedOutput();

		$exit = Server::get(Import::class)->run(new ArrayInput(['archivo' => $path, '--apply' => true, '--actor' => 'test']), $output);
		unlink($path);
		$said = $output->fetch();
		preg_match('/Lote #(\d+)/', $said, $lote);
		$this->createdBatches[] = (int)($lote[1] ?? 0);

		self::assertSame(0, $exit, $said);
		$this->registerByCodigo('AR-035');
		self::assertStringContainsString('1 por crear', $said);
		self::assertStringContainsString('1 fila(s) con problemas: no entran.', $said);
		self::assertStringContainsString('1 fila(s) con problemas no entraron.', $said);
	}

	public function testApplyRefusesARowWhoseStoredCodigoChangedBeforeItsCorrection(): void {
		$id = $this->medication('AR-RENAME');
		$doc = $this->stage("Código;Producto;Categoría\nAR-RENAME;Producto de prueba;Categoría inexistente\n", 'renombrado.csv');
		$batchId = (int)$doc['batch']['id'];
		$row = $doc['rows'][0];
		self::assertSame('update', $row['disposition']);
		self::assertSame('unresolved-vocabulary', $row['status']);

		// A colleague corrects the código in the sidebar while the lote waits for its review.
		$this->medications->update($id, ['codigo' => 'AR-RENAMED']);

		$corrected = $this->correct($row, ['categoria' => 'Otros']);
		self::assertSame('update', $corrected['disposition'], 'a create would land a second medication under the old código');

		try {
			$this->apply->apply($batchId);
			$this->registerByCodigo('AR-RENAME');
			self::fail('the apply must refuse an update whose record no longer resolves');
		} catch (InvalidImportException $e) {
			self::assertSame('La línea 2 actualizaría el código «AR-RENAME», que ya no está en la lista: importa la planilla de nuevo.', $e->getMessage());
		}

		try {
			Server::get(MedicationMapper::class)->findByCodigo('AR-RENAME');
			$this->registerByCodigo('AR-RENAME');
			self::fail('no medication may carry the old código');
		} catch (DoesNotExistException) {
			// Nothing landed.
		}
		self::assertSame(ImportBatch::STATE_STAGED, Server::get(ImportBatchMapper::class)->find($batchId)->getState());
	}

	public function testAPlanillaWritesTheLactanciaAndTheRevertRestoresIt(): void {
		$this->medication('AR-020', ['breastfeedingLevelId' => $this->levelId('Evitar'), 'breastfeedingNote' => 'Aviso ficticio']);
		$this->medication('AR-021', ['breastfeedingLevelId' => $this->levelId('Evitar'), 'breastfeedingNote' => 'Aviso ficticio']);
		$mapper = Server::get(MedicationMapper::class);
		$lactation = fn (string $codigo): array => $this->lactation($mapper->findByCodigo($codigo));
		$before = [$this->levelId('Evitar'), 'Aviso ficticio'];

		$doc = $this->stage("Código;Lactancia;Lactancia nota\nAR-020;PRECAUCION;Aviso nuevo\nAR-021;;\n", 'ar.csv');
		$this->apply->apply((int)$doc['batch']['id']);

		self::assertSame([$this->levelId('Precaución'), 'Aviso nuevo'], $lactation('AR-020'));
		self::assertSame([null, null], $lactation('AR-021'), 'an empty cell clears');

		$revert = $this->apply->revert((int)$doc['batch']['id'], 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame($before, $lactation('AR-020'));
		self::assertSame($before, $lactation('AR-021'));
	}

	public function testApplyThenRevertRestoresTheArsenal(): void {
		$id = $this->medication('AR-001', ['producto' => 'Nombre original', 'ges' => [17], 'restricciones' => ['Solo receta retenida'], 'pregnancyNote' => 'Nota original',
			'breastfeedingLevelId' => $this->levelId('Evitar'), 'breastfeedingNote' => 'Aviso ficticio']);
		$before = [$this->levelId('Evitar'), 'Aviso ficticio'];

		$doc = $this->stage("Código;Producto;Categoría;GES;Embarazo nota\nAR-001;Nombre cambiado;Otros;1;Nota cambiada\nAR-002;Producto nuevo;Otros;;\n", 'ar.csv');
		$applied = $this->apply->apply((int)$doc['batch']['id']);
		$this->registerByCodigo('AR-002');

		$updated = Server::get(MedicationMapper::class)->findByCodigo('AR-001');
		self::assertSame('Nombre cambiado', $updated->getProducto());
		self::assertSame('Nota cambiada', $updated->getPregnancyNote());
		self::assertSame($before, $this->lactation($updated), 'a Planilla without the columns leaves the breastfeeding level and note');

		$revert = $this->apply->revert((int)$doc['batch']['id'], 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame(2, $revert['updated']);
		self::assertSame(0, $revert['skipped']);

		$restored = Server::get(MedicationMapper::class)->find($id);
		self::assertSame('Nombre original', $restored->getProducto(), 'the before-image overlay');
		self::assertSame('Nota original', $restored->getPregnancyNote());
		self::assertSame($before, $this->lactation($restored));
		self::assertSame([17], Server::get(\OCA\Farmacia\Db\MedicationGesMapper::class)->findAllFor($id));
		self::assertSame(['Solo receta retenida'], Server::get(\OCA\Farmacia\Db\MedicationRestrictionMapper::class)->findAllFor($id));

		$created = Server::get(MedicationMapper::class)->findByCodigo('AR-002');
		self::assertTrue($created->getRetired(), 'the inverse of a create is retirement, never deletion');
		$found = array_values(array_filter(
			$this->medications->listRetired(),
			static fn (array $row): bool => $row['codigo'] === 'AR-002',
		));
		self::assertCount(1, $found, 'the retired read offers it back, children attached');
		self::assertSame([], $found[0]['ges']);
	}

	public function testTheTouchedSinceGuardSkipsAHandEdit(): void {
		$doc = $this->stage("Código;Producto;Categoría\nAR-003;Producto nuevo;Otros\nAR-004;Otro producto;Otros\n", 'tocado.csv');
		$this->apply->apply((int)$doc['batch']['id']);
		$this->registerByCodigo('AR-003', 'AR-004');

		// Second precision: the guard compares DATETIME stamps, so the hand
		// edit needs a second of distance to be a different one.
		sleep(1);
		$touched = Server::get(MedicationMapper::class)->findByCodigo('AR-003');
		$this->medications->update((int)$touched->getId(), ['producto' => 'Editado a mano']);

		$revert = $this->apply->revert((int)$doc['batch']['id'], 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame(1, $revert['updated']);
		self::assertSame(1, $revert['skipped']);

		$stillTouched = Server::get(MedicationMapper::class)->findByCodigo('AR-003');
		self::assertFalse($stillTouched->getRetired(), 'the hand edit owns the record now');
		self::assertSame('Editado a mano', $stillTouched->getProducto());
		self::assertTrue(Server::get(MedicationMapper::class)->findByCodigo('AR-004')->getRetired());
	}

	public function testRevertingTwiceIsRefused(): void {
		$doc = $this->stage("Código;Producto;Categoría\nAR-005;Producto nuevo;Otros\n", 'dos.csv');
		$this->apply->apply((int)$doc['batch']['id']);
		$this->registerByCodigo('AR-005');

		$revert = $this->apply->revert((int)$doc['batch']['id'], 'test');
		$this->createdBatches[] = (int)$revert['id'];

		try {
			$this->apply->revert((int)$doc['batch']['id'], 'test');
			self::fail('the second undo must be refused');
		} catch (InvalidImportException $e) {
			self::assertSame('Ese lote ya está deshecho.', $e->getMessage());
		}
	}

	public function testDiscardClosesTheBatchAndShutsItsDoors(): void {
		$doc = $this->stage("Código;Producto;Categoría\nAR-006;Producto;Otros\n", 'cerrar.csv');

		$discarded = $this->apply->discard((int)$doc['batch']['id']);

		self::assertSame('discarded', $discarded['batch']['state']);

		try {
			$this->apply->apply((int)$doc['batch']['id']);
			self::fail('a discarded batch cannot be applied');
		} catch (InvalidImportException $e) {
			self::assertSame('El lote ya no está en revisión.', $e->getMessage());
		}

		$row = $discarded['rows'][0];
		try {
			$this->correct($row);
			self::fail('a discarded batch no longer takes corrections');
		} catch (InvalidImportException $e) {
			self::assertSame('El lote ya no está en revisión.', $e->getMessage());
		}
	}

	public function testAnUnchangedRowAppliesWithoutStamping(): void {
		$id = $this->medication('AR-007', ['producto' => 'Producto de prueba']);
		$before = Server::get(MedicationMapper::class)->find($id)->getUpdatedAt()->format('Y-m-d H:i:s');

		// The second row gives the lote something to apply: with none it is refused.
		$doc = $this->stage("Código;Producto;Categoría\nAR-007;Producto de prueba;Otros\nAR-008;Producto nuevo;Otros\n", 'igual.csv');
		self::assertSame('unchanged', $doc['rows'][0]['disposition'], 'the fixture must judge the row unchanged for this test to mean anything');

		$this->apply->apply((int)$doc['batch']['id']);
		$this->registerByCodigo('AR-008');

		$after = Server::get(MedicationMapper::class)->find($id)->getUpdatedAt()->format('Y-m-d H:i:s');
		self::assertSame($before, $after, 'a row judged unchanged must apply as a no-op: the stage\'s prediction IS the apply\'s write');
	}

	public function testANarrowPlanillaAppliesItsUpdatesAndNeverCreatesTheNewCodigo(): void {
		$this->medication('AR-009', ['pregnancyNote' => 'Nota que se queda']);

		$doc = $this->stage("Código;FDA embarazo\nAR-009;C\nAR-010;C\n", 'estrecha.csv');
		$rows = array_column($doc['rows'], null, 'codigo');
		self::assertSame(['unsupported', 'invalid'], [$rows['AR-010']['disposition'], $rows['AR-010']['status']], 'a new código the apply cannot create must stage invalid, or it refuses the whole lote');
		self::assertStringContainsString('la fila no trae producto', (string)$rows['AR-010']['notes']);

		$applied = $this->apply->apply((int)$doc['batch']['id']);

		self::assertSame('applied', $applied['batch']['state']);
		self::assertSame([1, 0, 1], [$applied['batch']['updated'], $applied['batch']['created'], $applied['batch']['unsupported']]);
		$mapper = Server::get(MedicationMapper::class);
		self::assertSame('C', $mapper->findByCodigo('AR-009')->getFdaEmbarazo());
		self::assertSame('Nota que se queda', $mapper->findByCodigo('AR-009')->getPregnancyNote(), 'a Planilla without the column leaves the note');
		$this->expectException(DoesNotExistException::class);
		$mapper->findByCodigo('AR-010');
	}

	public function testTheRevertBatchIsListedAndMarksTheOriginalUndone(): void {
		$doc = $this->stage("Código;Producto;Categoría\nAR-008;Producto nuevo;Otros\n", 'lista.csv');
		$this->apply->apply((int)$doc['batch']['id']);
		$this->registerByCodigo('AR-008');

		$revert = $this->apply->revert((int)$doc['batch']['id'], 'test');
		$this->createdBatches[] = (int)$revert['id'];

		$batches = $this->import->batches();
		$byId = [];
		foreach ($batches as $batch) {
			$byId[(int)$batch['id']] = $batch;
		}

		self::assertArrayHasKey((int)$revert['id'], $byId);
		self::assertTrue($byId[(int)$revert['id']]['isRevert']);
		self::assertSame((int)$doc['batch']['id'], $byId[(int)$revert['id']]['revertsId']);
		self::assertTrue($byId[(int)$doc['batch']['id']]['undone'], 'the list stops offering Deshacer on the original');
	}
}
