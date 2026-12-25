<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Controller\ApiController;
use OCA\Farmacia\Controller\MedicationController;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\AuditLog;
use OCA\Farmacia\Service\MedicationService;
use OCA\Farmacia\Service\VocabularyService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\Server;

/** «Guardar» from a form opened before a Lote changed its Medicamento (#324). */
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
