<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Db\ImportBatch;
use OCA\Farmacia\Db\ImportBatchMapper;
use OCA\Farmacia\Db\ImportRow;
use OCA\Farmacia\Db\ImportRowMapper;
use OCA\Farmacia\Db\Medication;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Exception\InvalidImportException;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\ImportService;
use OCA\Farmacia\Service\MedicationChildren;
use OCA\Farmacia\Service\MedicationService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Server;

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
	/** The column that names the Lote that last wrote a Medicamento, and the step that adds it. */
	private const LAST_BATCH = ['last_batch_id', '001701Date20261225000000'];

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
		$command = $this->occImportApply("Código;Producto;Categoría\nAR-034;Producto nuevo;Categoría inexistente\nAR-035;Producto nuevo;Otros\nAR-035;Producto nuevo;Otros\n", ['--actor' => 'test']);
		$said = $command->getDisplay();

		self::assertSame(0, $command->getStatusCode(), $said);
		$this->registerByCodigo('AR-035');
		self::assertStringContainsString('1 por crear', $said);
		self::assertStringContainsString('1 duplicados, 1 con problemas', $said);
		self::assertStringContainsString('2 fila(s) duplicadas o con problemas no entran.', $said);
		self::assertStringContainsString('2 fila(s) duplicadas o con problemas no entraron.', $said);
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

		$touched = Server::get(MedicationMapper::class)->findByCodigo('AR-003');
		$this->medications->update((int)$touched->getId(), ['producto' => 'Editado a mano']);
		$this->stampAsApplied((int)$touched->getId(), (int)$doc['batch']['id']);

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

	/** @return list<int> the ids the review lists as not in the Planilla */
	private function missingIds(array $doc): array {
		return array_column($doc['missing'], 'id');
	}

	/** @return array{id: int, codigo: string} what the review page sends for a ticked Medicamento */
	private function ticked(int $id, string $codigo): array {
		return ['id' => $id, 'codigo' => $codigo];
	}

	public function testTheReviewListsTheActiveMedicamentosThePlanillaDoesNotBring(): void {
		$absent = $this->medication('MR-1', ['farmaco' => 'Fármaco ficticio']);
		$unknownWord = $this->medication('MR-2');
		$badCell = $this->medication('MR-3');
		$retired = $this->medication('MR-4');
		$this->medications->retire($retired);

		$doc = $this->stage("Código;Producto;Categoría;Trazador\nMR-2;Producto de prueba;Categoría inexistente;\nMR-3;Producto de prueba;Otros;quizás\n", 'mr.csv');

		$listed = $this->missingIds($doc);
		self::assertContains($absent, $listed);
		self::assertSame([], array_values(array_intersect([$unknownWord, $badCell, $retired], $listed)), 'a row with a problem brings its Medicamento; a retired one is not missing');
		self::assertSame('MR-1', array_column($doc['missing'], null, 'id')[$absent]['codigo']);
		self::assertSame('Fármaco ficticio', array_column($doc['missing'], null, 'id')[$absent]['farmaco']);
		self::assertSame($listed, $this->missingIds($this->import->review((int)$doc['batch']['id'])));
	}

	public function testALoteCreatesChangesAndRetiresAndTheUndoRestoresTheEarlierState(): void {
		$changed = $this->medication('MR-10', ['producto' => 'Nombre original']);
		$gone = $this->medication('MR-11', ['ges' => [17], 'restricciones' => ['Solo receta retenida']]);
		$touched = $this->medication('MR-12');
		$unticked = $this->medication('MR-13');
		$mapper = Server::get(MedicationMapper::class);
		$state = fn (int $id): array => [$mapper->find($id)->comparable(), $mapper->find($id)->getRetired(), Server::get(MedicationChildren::class)->for($id)];
		$before = array_map($state, [$changed, $gone]);

		$doc = $this->stage("Código;Producto;Categoría\nMR-10;Nombre cambiado;Otros\nMR-14;Producto nuevo;Otros\n", 'mr.csv');
		$applied = $this->apply->apply((int)$doc['batch']['id'], [$this->ticked($gone, 'MR-11'), $this->ticked($touched, 'MR-12'), $this->ticked($gone, 'MR-11')], $this->missingIds($doc));
		$this->registerByCodigo('MR-14');

		self::assertSame([false, true, true, false], array_map(static fn (int $id): bool => $mapper->find($id)->getRetired(), [$changed, $gone, $touched, $unticked]));
		self::assertSame(['MR-11', 'MR-12'], array_column($applied['batch']['retirements'], 'codigo'));
		self::assertSame([], $applied['missing'], 'an applied Lote offers nothing to tick');

		// Touched after the Lote, in the same second, and retired as the Lote left it.
		$this->medications->restore($touched);
		$this->medications->retire($touched);
		$this->stampAsApplied($touched, (int)$doc['batch']['id']);

		$revert = $this->apply->revert((int)$doc['batch']['id'], 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame([3, 1], [$revert['updated'], $revert['skipped']], 'the change, the create and one retirement go back; the touched one stays');
		self::assertSame($before, array_map($state, [$changed, $gone]));
		self::assertTrue($mapper->find($touched)->getRetired());
		self::assertTrue($mapper->findByCodigo('MR-14')->getRetired());
	}

	public function testAnUndoCountsARetirementItCannotRestoreAndUndoesTheRest(): void {
		$changed = $this->medication('MR-70', ['producto' => 'Nombre original']);
		$gone = $this->medication('MR-71');
		$doc = $this->stage("Código;Producto;Categoría\nMR-70;Nombre cambiado;Otros\n", 'mr.csv');
		$this->apply->apply((int)$doc['batch']['id'], [$this->ticked($gone, 'MR-71')], $this->missingIds($doc));

		// Restored by hand in the second of the apply, before the upgrade: the touched-since guard lets it through.
		$this->medications->restore($gone);
		$this->stampAsApplied($gone, (int)$doc['batch']['id']);
		$this->stampAsApplied($changed, (int)$doc['batch']['id']);
		$this->upgradeColumn(...self::LAST_BATCH);

		$revert = $this->apply->revert((int)$doc['batch']['id'], 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame([1, 1], [$revert['updated'], $revert['skipped']]);
		$mapper = Server::get(MedicationMapper::class);
		self::assertSame('Nombre original', $mapper->find($changed)->getProducto());
		self::assertFalse($mapper->find($gone)->getRetired());
	}

	public function testALoteWithNoRowToCreateOrChangeAppliesItsTickedRetirement(): void {
		$kept = $this->medication('MR-20');
		$gone = $this->medication('MR-21');
		$doc = $this->stage("Código;Producto;Categoría\nMR-20;Producto de prueba;Otros\n", 'mr.csv');

		$applied = $this->apply->apply((int)$doc['batch']['id'], [$this->ticked($gone, 'MR-21')], $this->missingIds($doc));

		self::assertSame('applied', $applied['batch']['state']);
		self::assertTrue(Server::get(MedicationMapper::class)->find($gone)->getRetired());
		self::assertFalse(Server::get(MedicationMapper::class)->find($kept)->getRetired());
	}

	public function testOccNeverRetiresWhatThePlanillaDoesNotBring(): void {
		$absent = $this->medication('MR-30');
		$command = $this->occImportApply("Código;Producto;Categoría\nMR-31;Producto nuevo;Otros\n", ['--actor' => 'test']);
		$this->registerByCodigo('MR-31');

		self::assertSame(0, $command->getStatusCode(), $command->getDisplay());
		self::assertFalse(Server::get(MedicationMapper::class)->find($absent)->getRetired());
	}

	public function testApplyingSaysWhichTickedMedicamentoMovedAndAppliesNothing(): void {
		$retired = $this->medication('MR-40', ['producto' => 'Retirado después']);
		$renamed = $this->medication('MR-41', ['producto' => 'Recodificado']);
		$brought = $this->medication('MR-42', ['producto' => 'Ahora viene']);
		$still = $this->medication('MR-43');
		$doc = $this->stage("Código;Producto;Categoría\nMR-44;Producto nuevo;Otros\nMR-4X;Producto nuevo;Otros\n", 'mr.csv');
		$this->medications->retire($retired);
		$this->medications->update($renamed, ['codigo' => 'MR-41B']);
		$this->correct($doc['rows'][1], ['codigo' => 'MR-42']);
		$appeared = $this->medication('MR-45', ['producto' => 'Apareció después']);
		$mapper = Server::get(MedicationMapper::class);

		try {
			$this->apply->apply((int)$doc['batch']['id'], [
				$this->ticked($still, 'MR-43'), $this->ticked($retired, 'MR-40'), $this->ticked($renamed, 'MR-41'), $this->ticked($brought, 'MR-42'),
			], $this->missingIds($doc));
			self::fail('the lists moved under the review');
		} catch (InvalidImportException $e) {
			self::assertSame('No se aplicó nada, porque la lista cambió desde la revisión: «Retirado después» ya está retirado; '
				. '«Recodificado» cambió de código, de MR-41 a MR-41B; «Ahora viene» ahora viene en la planilla; «Apareció después» ahora no viene en la planilla. '
				. 'Revisa el lote y vuelve a aplicar.', $e->getMessage());
		}

		// The only thing that moved now is the one that appeared.
		try {
			$this->apply->apply((int)$doc['batch']['id'], [$this->ticked($still, 'MR-43')], $this->missingIds($doc));
			self::fail('one appeared under the review');
		} catch (InvalidImportException $e) {
			self::assertSame('No se aplicó nada, porque la lista cambió desde la revisión: «Apareció después» ahora no viene en la planilla. '
				. 'Revisa el lote y vuelve a aplicar.', $e->getMessage());
		}

		self::assertFalse($mapper->find($still)->getRetired());
		self::assertFalse($mapper->find($appeared)->getRetired());
		self::assertSame(ImportBatch::STATE_STAGED, Server::get(ImportBatchMapper::class)->find((int)$doc['batch']['id'])->getState());
		$this->expectException(DoesNotExistException::class);
		$mapper->findByCodigo('MR-44');
	}

	public function testAMedicamentoEditedAfterTheReviewIsNotOverwrittenAndTheSecondTryLands(): void {
		$edited = $this->medication('MR-46', ['producto' => 'Editado después']);
		$this->medication('MR-47', ['producto' => 'Sin editar']);
		$doc = $this->stage("Código;Producto;GES\nMR-46;De la planilla;1\nMR-47;También de la planilla;1\n", 'mr.csv');
		$batch = (int)$doc['batch']['id'];
		// Same second as the upload, and only a child list: updated_at cannot tell these apart.
		$this->medications->update($edited, ['ges' => ['2']]);
		$mapper = Server::get(MedicationMapper::class);

		try {
			$this->apply->apply($batch, [], [], [], $this->marks($doc));
			self::fail('the Medicamento was edited under the review');
		} catch (InvalidImportException $e) {
			self::assertSame('No se aplicó nada, porque la lista cambió desde la revisión: «Editado después» se editó. '
				. 'Revisa el lote y vuelve a aplicar.', $e->getMessage());
		}
		self::assertSame('Editado después', $mapper->find($edited)->getProducto());
		self::assertSame('Sin editar', $mapper->findByCodigo('MR-47')->getProducto());

		// Reading the review again, after the refusal or days later, serves what is stored now.
		$this->apply->apply($batch, [], [], [], $this->marks($this->import->review($batch)));

		self::assertSame('De la planilla', $mapper->find($edited)->getProducto());
		self::assertSame('También de la planilla', $mapper->findByCodigo('MR-47')->getProducto());
	}

	public function testThePageMustSendBackWhatItWasShownForEachRowThatChanges(): void {
		$this->medication('MR-48', ['producto' => 'Sin marca']);
		$doc = $this->stage("Código;Producto\nMR-48;De la planilla\n", 'mr.csv');
		$batch = (int)$doc['batch']['id'];

		try {
			$this->apply->apply($batch, [], [], [], []);
			self::fail('an apply without the mark of the row it changes');
		} catch (InvalidImportException $e) {
			self::assertStringContainsString('«Sin marca» llegó sin lo que revisaste: recarga la página.', $e->getMessage());
		}
		self::assertSame('Sin marca', Server::get(MedicationMapper::class)->findByCodigo('MR-48')->getProducto());

		// A corrected row is served with its own mark.
		$corrected = $this->correct($doc['rows'][0], ['producto' => 'Corregido']);
		$this->apply->apply($batch, [], [], [], [(int)$corrected['id'] => $corrected['mark']]);

		self::assertSame('Corregido', Server::get(MedicationMapper::class)->findByCodigo('MR-48')->getProducto());
	}

	/** @return array<int, string> what the review page sends back for the changing or retired rows */
	private function marks(array $doc): array {
		return array_column($doc['rows'], 'mark', 'id');
	}

	public function testAMalformedListOfRetirementsIsRefused(): void {
		$doc = $this->stage("Código;Producto;Categoría\nMR-50;Producto nuevo;Otros\n", 'mr.csv');

		foreach (['F-001', [['id' => '1', 'codigo' => 'MR-50']], [['id' => 0, 'codigo' => 'MR-50']]] as $retire) {
			try {
				$this->apply->apply((int)$doc['batch']['id'], $retire);
				self::fail('no list of Medicamentos: ' . json_encode($retire));
			} catch (InvalidImportException $e) {
				self::assertSame('La lista de medicamentos por retirar no es válida.', $e->getMessage());
			}
		}
		$tick = [$this->ticked($this->medication('MR-51'), 'MR-51')];
		foreach (['1', ['1'], ['a' => 1]] as $shown) {
			try {
				$this->apply->apply((int)$doc['batch']['id'], $tick, $shown);
				self::fail('no list of ids: ' . json_encode($shown));
			} catch (InvalidImportException $e) {
				self::assertSame('La lista de medicamentos por retirar no es válida.', $e->getMessage());
			}
		}
		self::assertSame(ImportBatch::STATE_STAGED, Server::get(ImportBatchMapper::class)->find((int)$doc['batch']['id'])->getState());
	}

	/** @return array<string, int> código → staged row id */
	private function rowIds(array $doc): array {
		return array_column($doc['rows'], 'id', 'codigo');
	}

	/** A Medicamento already retired, as a Planilla can bring it back. */
	private function retiredMedication(string $codigo, array $extra = []): int {
		$id = $this->medication($codigo, $extra);
		$this->medications->retire($id);

		return $id;
	}

	public function testApplyRestoresTheTickedRowsWithThePlanillasValuesAndTheUndoRetiresThemAgain(): void {
		$ticked = $this->retiredMedication('MR-80', ['producto' => 'Nombre original', 'ges' => [17], 'restricciones' => ['Solo receta retenida']]);
		$touched = $this->retiredMedication('MR-81');
		$unticked = $this->retiredMedication('MR-82');
		$mapper = Server::get(MedicationMapper::class);
		$state = fn (int $id): array => [$mapper->find($id)->comparable(), $mapper->find($id)->getRetired(), Server::get(MedicationChildren::class)->for($id)];
		$before = $state($ticked);

		$doc = $this->stage("Código;Producto;Categoría;GES\nMR-80;Nombre de la planilla;Otros;3\nMR-81;Producto de prueba;Otros;\nMR-82;Nombre de la planilla;Otros;\n", 'mr.csv');
		$rows = $this->rowIds($doc);
		$applied = $this->apply->apply((int)$doc['batch']['id'], restore: [$this->ticked($rows['MR-80'], 'MR-80'), $this->ticked($rows['MR-81'], 'MR-81')]);

		self::assertSame([false, false, true], array_map(static fn (int $id): bool => $mapper->find($id)->getRetired(), [$ticked, $touched, $unticked]));
		self::assertSame('Nombre de la planilla', $mapper->find($ticked)->getProducto());
		self::assertSame([3], Server::get(MedicationChildren::class)->for($ticked)['ges']);
		self::assertSame('Producto de prueba', $mapper->find($unticked)->getProducto());
		self::assertSame(['restore', 'restore', 'skipped'], array_column($applied['rows'], 'disposition'), 'the Lote records what it restored');
		self::assertSame([2, 1], [$applied['batch']['updated'], $applied['batch']['skipped']]);

		// Touched after the Lote, in the same second.
		$this->medications->update($touched, ['producto' => 'Editado a mano']);
		$this->stampAsApplied($touched, (int)$doc['batch']['id']);

		$revert = $this->apply->revert((int)$doc['batch']['id'], 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame([1, 1], [$revert['updated'], $revert['skipped']]);
		self::assertSame($before, $state($ticked));
		self::assertFalse($mapper->find($touched)->getRetired());
		self::assertTrue($mapper->find($unticked)->getRetired());
	}

	public function testALoteWithNoRowToCreateOrChangeAppliesItsTickedRestoration(): void {
		$back = $this->retiredMedication('MR-85');
		$doc = $this->stage("Código;Producto;Categoría\nMR-85;Producto de prueba;Otros\n", 'mr.csv');

		$applied = $this->apply->apply((int)$doc['batch']['id'], restore: [$this->ticked($this->rowIds($doc)['MR-85'], 'MR-85')]);

		self::assertSame('applied', $applied['batch']['state']);
		self::assertFalse(Server::get(MedicationMapper::class)->find($back)->getRetired());

		$revert = $this->apply->revert((int)$doc['batch']['id'], 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame([1, 0], [$revert['updated'], $revert['skipped']]);
		self::assertTrue(Server::get(MedicationMapper::class)->find($back)->getRetired());
	}

	public function testOccNeverRestoresARetiredMedicamento(): void {
		$back = $this->retiredMedication('MR-86');
		$command = $this->occImportApply("Código;Producto;Categoría\nMR-86;Producto de prueba;Otros\nMR-87;Producto nuevo;Otros\n", ['--actor' => 'test']);
		$this->registerByCodigo('MR-87');

		self::assertSame(0, $command->getStatusCode(), $command->getDisplay());
		self::assertTrue(Server::get(MedicationMapper::class)->find($back)->getRetired());
	}

	public function testARetiredRowWithAnUnknownWordIsAProblemAndCannotBeRestored(): void {
		$back = $this->retiredMedication('MR-88');
		$doc = $this->stage("Código;Producto;Categoría;Abastece\nMR-88;Producto de prueba;Otros;CANAL INEXISTENTE\n", 'mr.csv');

		self::assertSame(['skipped', 'unresolved-vocabulary'], [$doc['rows'][0]['disposition'], $doc['rows'][0]['status']]);
		$this->expectException(InvalidImportException::class);
		try {
			$this->apply->apply((int)$doc['batch']['id'], restore: [$this->ticked($doc['rows'][0]['id'], 'MR-88')]);
		} finally {
			self::assertTrue(Server::get(MedicationMapper::class)->find($back)->getRetired());
		}
	}

	/** v0.15.0 stored a retired row that owes a word as skipped and staged; a stored row is never judged again. */
	public function testATickedRowStoredOwingAWordIsRefused(): void {
		$channel = $this->addChannelTracked('Canal de revisión');
		$back = $this->retiredMedication('MR-96', ['abastece' => [$channel]]);
		$children = Server::get(MedicationChildren::class);
		$before = $children->for($back);
		$doc = $this->stage("Código;Producto;Categoría;Abastece\nMR-96;Producto de prueba;Otros;CANAL INEXISTENTE\n", 'mr.csv');
		$rows = Server::get(ImportRowMapper::class);
		$row = $rows->find((int)$doc['rows'][0]['id']);
		$row->setStatus(ImportRow::STATUS_STAGED);
		$rows->update($row);

		$served = $this->import->review((int)$doc['batch']['id'])['rows'][0];
		self::assertArrayHasKey('changes', $served);
		self::assertNull($served['changes'], 'a row that owes a word compares nothing');

		try {
			$this->apply->apply((int)$doc['batch']['id'], restore: [$this->ticked($doc['rows'][0]['id'], 'MR-96')]);
			self::fail('the ticked row still owes a word');
		} catch (InvalidImportException $e) {
			self::assertStringContainsString('«Producto de prueba» tiene una categoría o un canal sin declarar, importa la planilla de nuevo', $e->getMessage());
		}

		self::assertTrue(Server::get(MedicationMapper::class)->find($back)->getRetired());
		self::assertSame($before, $children->for($back));
		self::assertSame(ImportBatch::STATE_STAGED, Server::get(ImportBatchMapper::class)->find((int)$doc['batch']['id'])->getState());
	}

	public function testApplyingSaysWhichTickedRowMovedAndRestoresNothing(): void {
		$restored = $this->retiredMedication('MR-90', ['producto' => 'Restaurado después']);
		$recoded = $this->retiredMedication('MR-91', ['producto' => 'Corregido']);
		$still = $this->retiredMedication('MR-92');
		$doc = $this->stage("Código;Producto;Categoría\nMR-90;Restaurado después;Otros\nMR-91;Corregido;Otros\nMR-92;Producto de prueba;Otros\n", 'mr.csv');
		$rows = $this->rowIds($doc);
		$this->medications->restore($restored);
		$this->correct($doc['rows'][1], ['codigo' => 'MR-93']);

		try {
			$this->apply->apply((int)$doc['batch']['id'], restore: [
				$this->ticked($rows['MR-92'], 'MR-92'), $this->ticked($rows['MR-90'], 'MR-90'), $this->ticked($rows['MR-91'], 'MR-91'),
			]);
			self::fail('the rows moved under the review');
		} catch (InvalidImportException $e) {
			self::assertSame('No se aplicó nada, porque la lista cambió desde la revisión: «Restaurado después» ya no está retirado; '
				. '«Corregido» cambió en la planilla. Revisa el lote y vuelve a aplicar.', $e->getMessage());
		}

		self::assertTrue(Server::get(MedicationMapper::class)->find($still)->getRetired());
		self::assertSame(ImportBatch::STATE_STAGED, Server::get(ImportBatchMapper::class)->find((int)$doc['batch']['id'])->getState());
	}

	public function testARetiredMedicamentoChangedAfterTheReviewStopsTheApplyOnlyWhenItsRowIsTicked(): void {
		$edited = $this->retiredMedication('MR-97', ['producto' => 'Editado después']);
		$unticked = $this->retiredMedication('MR-98');
		$doc = $this->stage("Código;Producto;Categoría\nMR-97;Nombre de la planilla;Otros\nMR-98;Nombre de la planilla;Otros\n", 'mr.csv');
		$batch = (int)$doc['batch']['id'];
		$rows = $this->rowIds($doc);
		foreach ([$edited, $unticked] as $id) {
			$this->medications->restore($id);
			$this->medications->update($id, ['farmaco' => 'Cambiado después']);
			$this->medications->retire($id);
		}

		try {
			$this->apply->apply($batch, restore: [$this->ticked($rows['MR-97'], 'MR-97')], marks: $this->marks($doc));
			self::fail('the record moved under the review');
		} catch (InvalidImportException $e) {
			self::assertSame('No se aplicó nada, porque la lista cambió desde la revisión: «Editado después» se editó. Revisa el lote y vuelve a aplicar.', $e->getMessage());
		}
		$mapper = Server::get(MedicationMapper::class);
		self::assertTrue($mapper->find($edited)->getRetired());

		// The fresh mark of the ticked row, and the stale one of the row left unticked.
		$fresh = $this->marks($this->import->review($batch))[$rows['MR-97']];
		$this->apply->apply($batch, restore: [$this->ticked($rows['MR-97'], 'MR-97')], marks: [$rows['MR-97'] => $fresh] + $this->marks($doc));

		self::assertSame([false, true], [$mapper->find($edited)->getRetired(), $mapper->find($unticked)->getRetired()]);
	}

	public function testAMalformedListOfRestorationsIsRefused(): void {
		$doc = $this->stage("Código;Producto;Categoría\nMR-95;Producto nuevo;Otros\n", 'mr.csv');

		foreach (['1', [['id' => '1', 'codigo' => 'MR-95']], [['id' => 0, 'codigo' => 'MR-95']]] as $restore) {
			try {
				$this->apply->apply((int)$doc['batch']['id'], restore: $restore);
				self::fail('no list of rows: ' . json_encode($restore));
			} catch (InvalidImportException $e) {
				self::assertSame('La lista de medicamentos por restaurar no es válida.', $e->getMessage());
			}
		}
		self::assertSame(ImportBatch::STATE_STAGED, Server::get(ImportBatchMapper::class)->find((int)$doc['batch']['id'])->getState());
	}

	/** Both Lotes are staged before either applies, so the second one's row is an update that writes nothing. */
	public function testALoteThatWritesNothingDoesNotStopTheUndoOfAnEarlierOne(): void {
		$id = $this->medication('MR-110');
		$planilla = "Código;Producto;Categoría\nMR-110;Nombre cambiado;Otros\n";
		$first = (int)$this->stage($planilla, 'mr.csv')['batch']['id'];
		$second = (int)$this->stage($planilla, 'mr.csv')['batch']['id'];
		$this->apply->apply($first);
		$this->apply->apply($second);

		$revert = $this->apply->revert($first, 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame([1, 0], [$revert['updated'], $revert['skipped']]);
		self::assertSame('Producto de prueba', $this->medications->read($id)['producto']);
	}

	/** An upgrade runs the step alone; the stamps decide until a record's first write after it. */
	public function testTheUndoOfALoteAppliedBeforeTheUpgradeLeavesTheEditedOnesAlone(): void {
		$untouched = $this->medication('MR-100');
		$editedBefore = $this->medication('MR-101');
		$editedAfter = $this->medication('MR-102');
		$doc = $this->stage("Código;Producto;Categoría\nMR-100;Nombre cambiado;Otros\nMR-101;Nombre cambiado;Otros\nMR-102;Nombre cambiado;Otros\n", 'mr.csv');
		$batchId = (int)$doc['batch']['id'];
		$this->apply->apply($batchId);
		$this->medications->update($editedBefore, ['producto' => 'Editado a mano']);
		$this->stampUpdatedAt($editedBefore, new \DateTime('+1 minute'));
		$this->stampAsApplied($untouched, $batchId);

		$this->upgradeColumn(...self::LAST_BATCH);
		$this->medications->update($editedAfter, ['producto' => 'Editado a mano']);
		$this->stampAsApplied($editedAfter, $batchId);
		$revert = $this->apply->revert($batchId, 'test');
		$this->createdBatches[] = (int)$revert['id'];

		self::assertSame([1, 2], [$revert['updated'], $revert['skipped']]);
		self::assertSame(
			['Producto de prueba', 'Editado a mano', 'Editado a mano'],
			array_map(fn (int $id): string => $this->medications->read($id)['producto'], [$untouched, $editedBefore, $editedAfter]),
		);
	}

	/** An upgrade runs the step alone; a Lote stored before it retired nothing. */
	public function testTheUpgradeGivesAStoredLoteNoRetirements(): void {
		$doc = $this->stage("Código;Producto;Categoría\nMR-60;Producto nuevo;Otros\n", 'mr.csv');
		$this->upgradeColumn('retirements', '001600Date20261223020000', 'farmacia_import');

		self::assertSame([], $this->import->review((int)$doc['batch']['id'])['batch']['retirements']);
	}
}
