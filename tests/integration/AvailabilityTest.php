<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Exception\InvalidMedicationException;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\ExportService;
use OCA\Farmacia\Service\MedicationService;
use OCP\Server;

/** «Sin disponibilidad»: a mark and the date it began, outside the planilla and the Lotes. */
final class AvailabilityTest extends IntegrationTestCase {
	private MedicationService $medications;
	private string $codigo;
	private int $id;

	protected function setUp(): void {
		$this->medications = Server::get(MedicationService::class);
		$this->codigo = 'SD-' . bin2hex(random_bytes(4));
		// Nothing but what every record needs.
		$this->id = $this->medication($this->codigo);
	}

	private function since(): ?string {
		return $this->medications->read($this->id)['unavailableSince'];
	}

	public function testMarkingStoresTheDateItBeganAndUnmarkingClearsIt(): void {
		self::assertNull($this->since());

		$before = gmdate('Y-m-d H:i:s');
		$this->medications->setUnavailable($this->id, true);
		$since = $this->since();
		self::assertGreaterThanOrEqual($before, $since);
		self::assertLessThanOrEqual(gmdate('Y-m-d H:i:s'), $since);

		// Marked again, it keeps the date it began: here one long past.
		$mapper = Server::get(MedicationMapper::class);
		$medication = $mapper->find($this->id);
		$medication->setUnavailableSince(new \DateTime('2026-01-02 03:04:05'));
		$mapper->update($medication);
		self::assertSame('2026-01-02 03:04:05', $this->medications->setUnavailable($this->id, true)['unavailableSince']);
		self::assertSame('2026-01-02 03:04:05', $this->since());

		self::assertNull($this->medications->setUnavailable($this->id, false)['unavailableSince']);
		self::assertNull($this->since());
	}

	public function testARetiredRecordIsNotMarked(): void {
		$this->medications->retire($this->id);

		$this->expectException(InvalidMedicationException::class);
		$this->medications->setUnavailable($this->id, true);
	}

	public function testThePlanillaAndALoteLeaveTheMarkAlone(): void {
		$export = Server::get(ExportService::class);
		$unmarked = $export->export()['body'];
		$since = $this->medications->setUnavailable($this->id, true)['unavailableSince'];
		// No column of the export carries it.
		self::assertSame($unmarked, $export->export()['body']);

		$review = $this->stage(str_replace('Producto de prueba', 'Desde la planilla', $unmarked));
		$apply = Server::get(ApplyService::class);
		$apply->apply((int)$review['batch']['id']);
		self::assertSame('Desde la planilla', $this->medications->read($this->id)['producto']);
		self::assertSame($since, $this->since());

		$this->createdBatches[] = (int)$apply->revert((int)$review['batch']['id'], 'admin')['id'];
		self::assertSame('Producto de prueba', $this->medications->read($this->id)['producto']);
		self::assertSame($since, $this->since());
	}

	public function testTheMigrationStepAddsTheColumn(): void {
		$this->upgradeColumn('unavailable_since', '001500Date20261222010000');

		self::assertNotNull($this->medications->setUnavailable($this->id, true)['unavailableSince']);
	}
}
