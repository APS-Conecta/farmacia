<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OC\DB\Connection;
use OC\DB\MigrationService;
use OCA\Farmacia\Command\Import;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Service\ApplyService;
use OCA\Farmacia\Service\ExportService;
use OCA\Farmacia\Service\MedicationService;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Server;
use Symfony\Component\Console\Tester\CommandTester;

/** Who last changed a Medicamento: the account that made the write, read back as its display name. */
final class LastChangedByTest extends IntegrationTestCase {
	private MedicationService $medications;
	private string $codigo;

	protected function setUp(): void {
		$this->medications = Server::get(MedicationService::class);
		$this->codigo = 'LC-' . bin2hex(random_bytes(4));
	}

	private function signInNamed(): IUser {
		$account = $this->signIn();
		$account->setDisplayName('Persona de prueba ' . bin2hex(random_bytes(4)));

		return $account;
	}

	private function assertLastChangedBy(?IUser $account, int $id): void {
		self::assertSame($account?->getDisplayName(), $this->medications->read($id)['updatedBy']);
	}

	/** The export with this test's record renamed: a planilla that updates it. */
	private function planillaRenaming(string $producto): string {
		return str_replace('Producto de prueba', $producto, Server::get(ExportService::class)->export()['body']);
	}

	public function testEveryWriteFromTheAppRecordsThePerson(): void {
		$creator = $this->signInNamed();
		$id = $this->medication($this->codigo);
		$this->assertLastChangedBy($creator, $id);

		$editor = $this->signInNamed();
		$this->medications->update($id, ['producto' => 'Otro nombre']);
		$this->assertLastChangedBy($editor, $id);
		self::assertSame($editor->getDisplayName(), array_column($this->medications->listAll(), 'updatedBy', 'id')[$id]);

		$retirer = $this->signInNamed();
		$this->medications->retire($id);
		$this->assertLastChangedBy($retirer, $id);

		$restorer = $this->signInNamed();
		$this->medications->restore($id);
		$this->assertLastChangedBy($restorer, $id);
	}

	public function testApplyingAndUndoingALoteRecordsThePerson(): void {
		$this->signInNamed();
		$id = $this->medication($this->codigo);
		$review = $this->stage($this->planillaRenaming('Desde la planilla'));
		$apply = Server::get(ApplyService::class);

		$applier = $this->signInNamed();
		$apply->apply((int)$review['batch']['id']);
		$this->assertLastChangedBy($applier, $id);

		$undoer = $this->signInNamed();
		$this->createdBatches[] = (int)$apply->revert((int)$review['batch']['id'], $undoer->getUID())['id'];
		$this->assertLastChangedBy($undoer, $id);
	}

	public function testALoteThatCreatesRecordsThePerson(): void {
		$this->signInNamed();
		$this->medication($this->codigo);
		$planilla = str_replace($this->codigo, $this->codigo . '-B', Server::get(ExportService::class)->export()['body']);
		$review = $this->stage($planilla);

		$applier = $this->signInNamed();
		Server::get(ApplyService::class)->apply((int)$review['batch']['id']);
		$created = (int)Server::get(MedicationMapper::class)->findByCodigo($this->codigo . '-B')->getId();
		$this->created[] = $created;

		$this->assertLastChangedBy($applier, $created);
	}

	public function testAnOccImportLeavesThePersonEmpty(): void {
		$this->signInNamed();
		$id = $this->medication($this->codigo);
		self::assertNotNull($this->medications->read($id)['updatedBy']);
		$file = sys_get_temp_dir() . '/' . $this->codigo . '.csv';
		file_put_contents($file, $this->planillaRenaming('Desde occ'));

		// occ runs with no signed-in account.
		Server::get(IUserSession::class)->setUser(null);
		$command = new CommandTester(Server::get(Import::class));
		try {
			$command->execute(['archivo' => $file, '--apply' => true]);
		} finally {
			unlink($file);
		}
		preg_match('/Lote #(\d+)/', $command->getDisplay(), $lote);
		$this->createdBatches[] = (int)$lote[1];

		self::assertSame('Desde occ', $this->medications->read($id)['producto']);
		$this->assertLastChangedBy(null, $id);
	}

	public function testARemovedAccountLeavesOnlyTheDate(): void {
		$account = $this->signInNamed();
		$id = $this->medication($this->codigo);
		$this->assertLastChangedBy($account, $id);
		Server::get(IUserSession::class)->setUser(null);
		$account->delete();

		$payload = $this->medications->read($id);
		self::assertNull($payload['updatedBy']);
		self::assertNotNull($payload['updatedAt']);
	}

	public function testAnExportImportedBackStillReadsSinCambios(): void {
		$account = $this->signInNamed();
		$id = $this->medication($this->codigo);
		Server::get(IUserSession::class)->setUser(null);

		$review = $this->stage(Server::get(ExportService::class)->export()['body']);

		self::assertSame('unchanged', array_column($review['rows'], 'disposition', 'codigo')[$this->codigo]);
		$this->assertLastChangedBy($account, $id);
	}

	/** An upgrade runs the step alone, on a table that lacks the column. */
	public function testTheMigrationStepAddsTheColumn(): void {
		$connection = Server::get(Connection::class);
		$table = $connection->getPrefix() . 'farmacia_medication';
		$connection->executeStatement("ALTER TABLE $table DROP COLUMN IF EXISTS updated_by");

		$migrations = new MigrationService('farmacia', $connection);
		$migrations->executeStep('001500Date20261222000000');
		// A second run finds the column and changes nothing.
		$migrations->executeStep('001500Date20261222000000');

		$account = $this->signInNamed();
		$this->assertLastChangedBy($account, $this->medication($this->codigo));
	}
}
