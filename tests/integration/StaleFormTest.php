<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Controller\ApiController;
use OCA\Farmacia\Controller\MedicationController;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\AuditLog;
use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\VocabularyService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\Server;

/** «Guardar» from a form opened before its Medicamento changed (#324, #330). */
final class StaleFormTest extends IntegrationTestCase {
	/** @return array<string, array{array<string, string>}> what the person changed in the form */
	public static function typedProvider(): array {
		return [
			'another field' => [['dosificacion' => 'Escrita en el formulario']],
			'the same field' => [['producto' => 'Escrito en el formulario']],
		];
	}

	/** @dataProvider typedProvider */
	public function testAFormOpenedBeforeAnApplyIsRefusedAndTheImportedValueStays(array $typed): void {
		[$id, $opened] = $this->openedBeforeAnApply('SF-001');

		$answer = $this->save($id, $typed + $opened, $opened['updatedAt']);

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $answer->getStatus());
		self::assertSame('Este medicamento cambió después de que abriste el formulario y no se guardó nada. '
			. 'Copia lo que escribiste, recarga la página y vuelve a editarlo.', $answer->getData()['message']);
		$stored = Server::get(MedicationService::class)->read($id);
		self::assertSame(['Nombre de la planilla', null], [$stored['producto'], $stored['dosificacion']]);
	}

	public function testAFormOverTheStoredRecordSavesAndSavesOnceMore(): void {
		$id = $this->medication('SF-002');
		$opened = Server::get(MedicationService::class)->read($id);

		$first = $this->save($id, ['producto' => 'Primero'] + $opened, $opened['updatedAt']);
		self::assertSame(Http::STATUS_OK, $first->getStatus());
		$second = $this->save($id, ['producto' => 'Segundo'] + $first->getData(), $first->getData()['updatedAt']);

		self::assertSame([Http::STATUS_OK, 'Segundo'], [$second->getStatus(), $second->getData()['producto']]);
	}

	/** The two writes share a second of the clock, so only what the write itself raises can tell them apart (#330). */
	public function testAFormOpenedBetweenTwoWritesOfOneSecondIsRefused(): void {
		$medications = Server::get(MedicationService::class);
		$id = $this->medication('SF-004');
		$try = 0;
		do {
			$second = time();
			$medications->update($id, ['producto' => 'Antes ' . ++$try]);
			$opened = $medications->read($id);
			$medications->update($id, ['producto' => 'Después ' . $try]);
		} while (time() !== $second);

		$answer = $this->save($id, ['dosificacion' => 'Escrita en el formulario'] + $opened, $opened['updatedAt']);

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $answer->getStatus());
		$stored = $medications->read($id);
		self::assertSame(['Después ' . $try, null], [$stored['producto'], $stored['dosificacion']]);
	}

	/** The stored stamp is an hour ahead of the clock, so no write can pass it by the time alone. */
	public function testEveryWriteRaisesTheStampTheFormSendsBack(): void {
		$medications = Server::get(MedicationService::class);
		$mapper = Server::get(MedicationMapper::class);
		$apply = Server::get(ApplyService::class);
		$id = $this->medication('SF-005');
		$this->stampUpdatedAt($id, new \DateTime('+1 hour'));
		$start = $mapper->find($id)->getUpdatedAt();
		$stale = null;
		$batchId = 0;
		$writes = [
			'edit' => fn () => $medications->update($id, ['producto' => 'Editado']),
			'apply' => function () use ($apply, &$batchId): void {
				$batchId = (int)$this->stage("Código;Producto;Categoría\nSF-005;Nombre de la planilla;Otros\n")['batch']['id'];
				$apply->apply($batchId);
			},
			'undo' => function () use ($apply, &$batchId): void {
				$this->createdBatches[] = (int)$apply->revert($batchId, 'test')['id'];
			},
			'retire' => fn () => $medications->retire($id),
			'restore' => function () use ($medications, $mapper, $id, &$stale): void {
				$medications->restore($id);
				$stale = $mapper->find($id);
			},
			'unavailable' => fn () => $medications->setUnavailable($id, true),
			'a write of a record read before the last one' => function () use ($mapper, &$stale): void {
				$mapper->update($stale);
			},
		];

		$raised = [];
		foreach ($writes as $name => $write) {
			$write();
			$raised[$name] = $mapper->find($id)->getUpdatedAt()->getTimestamp() - $start->getTimestamp();
		}

		self::assertSame(array_combine(array_keys($writes), range(1, count($writes))), $raised);
	}

	public function testAWriteOfAnOlderRecordIsStampedWithTheTimeOfTheWrite(): void {
		$id = $this->medication('SF-006');
		$this->stampUpdatedAt($id, new \DateTime('-1 hour'));
		$start = time();

		Server::get(MedicationService::class)->update($id, ['producto' => 'Editado']);

		self::assertGreaterThanOrEqual($start, Server::get(MedicationMapper::class)->find($id)->getUpdatedAt()->getTimestamp());
	}

	/** A consumer that sends back the record it read, `updatedAt` included, is not a form. */
	public function testAnApiEditWithAnOlderRecordIsSaved(): void {
		[$id, $read] = $this->openedBeforeAnApply('SF-003');
		$api = new ApiController(
			$this->request(['producto' => 'Desde la API'] + $read),
			Server::get(MedicationService::class),
			Server::get(VocabularyService::class),
			Server::get(AuditLog::class),
		);

		$answer = $api->update($id);

		self::assertSame([Http::STATUS_OK, 'Desde la API'], [$answer->getStatus(), $answer->getData()['producto']]);
	}

	/** @return array{int, array<string, mixed>} the Medicamento, and the record as the form read it a minute before the apply */
	private function openedBeforeAnApply(string $codigo): array {
		$id = $this->medication($codigo);
		$this->stampUpdatedAt($id, new \DateTime('-1 minute'));
		$opened = Server::get(MedicationService::class)->read($id);
		$doc = $this->stage("Código;Producto;Categoría\n$codigo;Nombre de la planilla;Otros\n");
		Server::get(ApplyService::class)->apply((int)$doc['batch']['id']);

		return [$id, $opened];
	}

	/** @param array<string, mixed> $fields */
	private function save(int $id, array $fields, string $openedAt): JSONResponse {
		return (new MedicationController($this->request($fields), Server::get(MedicationService::class), Server::get(AuditLog::class)))
			->update($id, $openedAt);
	}

	/** @param array<string, mixed> $params */
	private function request(array $params): IRequest {
		$request = $this->createStub(IRequest::class);
		$request->method('getParams')->willReturn($params);

		return $request;
	}
}
