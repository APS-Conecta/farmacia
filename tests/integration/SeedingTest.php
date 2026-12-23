<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Integration;

use OCA\Farmacia\Db\BreastfeedingLevelMapper;
use OCA\Farmacia\Db\CategoryMapper;
use OCA\Farmacia\Db\ChannelMapper;
use OCA\Farmacia\Migration\EnsureSeedData;
use OCA\Farmacia\Service\VocabularyService;
use OCP\IAppConfig;
use OCP\Server;

/**
 * What the seed owes an install: sixteen therapeutic categories, an ABASTECE
 * vocabulary that stays empty, and a second run that writes nothing. The
 * counts are pinned here on purpose — editing the seed list is a decision
 * this file forces someone to make consciously, and the no-op test is the
 * reintroduce-the-bug check for the hasRows guard: delete the guard, run the
 * step twice, and this file says 32 where it said 16.
 */
final class SeedingTest extends IntegrationTestCase {
	public function testTheInstallSeededExactlySixteenCategories(): void {
		$categories = Server::get(CategoryMapper::class)->findAll();
		self::assertCount(16, $categories, 'the seed must have run at enable: exactly the sixteen therapeutic categories');
	}

	public function testTheKnownSlugsArePresent(): void {
		$slugs = array_map(static fn ($c) => $c->getSlug(), Server::get(CategoryMapper::class)->findAll());
		foreach (['analgesicos_antipireticos_antiinflamatorios', 'salud_mental_incluye_tto_oh', 'otros'] as $expected) {
			self::assertContains($expected, $slugs, "the seed should have created the \"$expected\" category");
		}
	}

	public function testNoSlugRepeats(): void {
		$slugs = array_map(static fn ($c) => $c->getSlug(), Server::get(CategoryMapper::class)->findAll());
		self::assertCount(16, array_unique($slugs), 'the unique index would refuse it, but the seed itself must never try');
	}

	/** CONTEXT.md's «Canal de abastece»: which channels exist is the clinic's to say. */
	public function testTheAbasteceVocabularyStartsEmpty(): void {
		self::assertSame([], Server::get(ChannelMapper::class)->findAll());
	}

	public function testTheInstallSeededTheThreeBreastfeedingLevelsInOrder(): void {
		self::assertSame(
			[['Evitar', 'red'], ['Precaución', 'orange'], ['Compatible', 'green']],
			array_map(static fn (array $level): array => [$level['name'], $level['colour']], Server::get(VocabularyService::class)->breastfeedingLevels()),
		);
	}

	/** An upgrade or reinstall runs the step again: a removed level stays removed, the last one too. */
	public function testRunningTheSeedAgainNeverDuplicatesOrRestoresALevel(): void {
		$mapper = Server::get(BreastfeedingLevelMapper::class);
		$seeded = $mapper->findAll();
		$run = function () use ($mapper): array {
			Server::get(EnsureSeedData::class)->run($this->stubOutput());
			return array_map(static fn ($level) => $level->getName(), $mapper->findAll());
		};

		try {
			self::assertSame(['Evitar', 'Precaución', 'Compatible'], $run());
			// A reinstall can lose the app's config and keep its tables: nothing is added to them.
			Server::get(IAppConfig::class)->deleteKey('farmacia', 'breastfeeding_levels_seeded');
			self::assertSame(['Evitar', 'Precaución', 'Compatible'], $run());
			$mapper->delete($seeded[1]);
			self::assertSame(['Evitar', 'Compatible'], $run());
			$mapper->delete($seeded[0]);
			$mapper->delete($seeded[2]);
			self::assertSame([], $run());
		} finally {
			// The other tests read the seeded three, under the ids they had.
			foreach ($mapper->findAll() as $left) {
				$mapper->delete($left);
			}
			foreach ($seeded as $level) {
				$insert = $this->db()->getQueryBuilder();
				$insert->insert('farmacia_breastfeeding')->values([
					'id' => $insert->createNamedParameter($level->getId()),
					'name' => $insert->createNamedParameter($level->getName()),
					'sort_order' => $insert->createNamedParameter($level->getSortOrder()),
					'colour' => $insert->createNamedParameter($level->getColour()),
				])->executeStatement();
			}
		}
	}

	public function testRunningTheSeedAgainIsANoOp(): void {
		$before = count(Server::get(CategoryMapper::class)->findAll());
		Server::get(EnsureSeedData::class)->run($this->stubOutput());
		$after = count(Server::get(CategoryMapper::class)->findAll());

		self::assertSame($before, $after, 'the guard exists so a re-run never duplicates: a clinic that renamed a category does not get it restored');
	}

	private function stubOutput(): \OCP\Migration\IOutput {
		return new class implements \OCP\Migration\IOutput {
			public function info($message): void {
			}

			public function warning($message): void {
			}

			public function debug($message): void {
			}

			public function startProgress($max = 0): void {
			}

			public function advance($step = 1, $description = ''): void {
			}

			public function finishProgress(): void {
			}
		};
	}
}
