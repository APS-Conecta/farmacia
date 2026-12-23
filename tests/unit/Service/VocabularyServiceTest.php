<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Service;

use OCA\Farmacia\Db\Category;
use OCA\Farmacia\Db\CategoryMapper;
use OCA\Farmacia\Db\Channel;
use OCA\Farmacia\Db\ChannelMapper;
use OCA\Farmacia\Db\MedicationAbasteceMapper;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Exception\InvalidVocabularyException;
use OCA\Farmacia\Service\VocabularyService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The vocabulary's four rules — what a label may contain, the address it
 * makes, that a name answers to one word only, and what removal has to
 * refuse — plus the shape every write answers with (the whole served list,
 * never the single row).
 *
 * The mappers are mocked because they are what has to be OBSERVED here, not
 * exercised: the whole of the removal decision is that nothing is deleted
 * while a refusal is due, and a mock is the only thing that can assert
 * `delete()` was never reached. The integration suite (VocabularyGuardTest)
 * proves the other half — that the count really sees a retired medication,
 * which no mock can know (territorio's TaxonomyRemovalTest split).
 *
 * The counts are stubbed with the ids they are HANDED (`->with()`), not
 * merely with numbers: an implementation that counted the wrong row would
 * pass every assertion about the message while orphaning the real ones.
 */
final class VocabularyServiceTest extends TestCase {
	private CategoryMapper&MockObject $categories;
	private ChannelMapper&MockObject $channels;
	private MedicationMapper&MockObject $medications;
	private MedicationAbasteceMapper&MockObject $assignments;
	private IDBConnection&MockObject $db;
	private VocabularyService $service;

	protected function setUp(): void {
		$this->categories = $this->createMock(CategoryMapper::class);
		$this->channels = $this->createMock(ChannelMapper::class);
		$this->medications = $this->createMock(MedicationMapper::class);
		$this->assignments = $this->createMock(MedicationAbasteceMapper::class);
		$this->db = $this->createMock(IDBConnection::class);
		// lockWord()'s row lock is a query-builder chain over the mocked
		// connection: a fluent stub, so the removal tests run the real decision
		// logic around a no-op lock — the SQL itself is the integration suite's
		// to prove (VocabularyRemoveRaceTest).
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('update')->willReturnSelf();
		$qb->method('set')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
		$this->db->method('getQueryBuilder')->willReturn($qb);
		$this->service = new VocabularyService(
			$this->categories, $this->channels, $this->medications, $this->assignments, $this->db,
			$this->createMock(\OCA\Farmacia\Db\BreastfeedingLevelMapper::class),
		);
	}

	private static function category(int $id, string $slug, string $label): Category {
		$word = new Category();
		$word->setId($id);
		$word->setSlug($slug);
		$word->setLabel($label);

		return $word;
	}

	private static function channel(int $id, string $slug, string $label): Channel {
		$word = new Channel();
		$word->setId($id);
		$word->setSlug($slug);
		$word->setLabel($label);

		return $word;
	}

	/**
	 * The unique index's complaint, as the live server throws it. The OCP
	 * base class ships a getReason() that answers null — at runtime the
	 * mapper throws the DBAL-backed subclass that answers — so the stand-in
	 * subclasses rather than constructs the base, which every caller in
	 * this app would read as "not a unique violation" and rethrow.
	 */
	private static function uniqueViolation(): DbException {
		return new class('duplicate key value violates unique constraint') extends DbException {
			public function getReason(): ?int {
				return self::REASON_UNIQUE_CONSTRAINT_VIOLATION;
			}
		};
	}

	public function testSlugForFoldsLabelsTheWayTheSeedWasPreFolded(): void {
		// Real pairs from EnsureSeedData::CATEGORIES: the seed's comment
		// promises its slugs are exactly what slugFor derives, and this is
		// the pin that keeps the promise observable.
		self::assertSame('analgesicos_antipireticos_antiinflamatorios', VocabularyService::slugFor('Analgésicos / antipiréticos / antiinflamatorios'));
		self::assertSame('cardiovasculares_hta_dm_dlp', VocabularyService::slugFor('Cardiovasculares (HTA · DM · DLP)'));
		self::assertSame('cremas_vaselinas_bengue_pasta_lassar', VocabularyService::slugFor('Cremas (vaselinas, bengue, pasta Lassar)'));
	}

	public function testABlankLabelIsRefusedAndNothingIsInserted(): void {
		$this->categories->expects(self::never())->method('insert');

		try {
			$this->service->addCategory('   ');
			self::fail('a blank label must be refused');
		} catch (InvalidVocabularyException $e) {
			self::assertSame('El nombre no puede quedar vacío.', $e->getMessage());
		}
	}

	public function testALabelThatFoldsToNoSlugIsRefused(): void {
		$this->channels->expects(self::never())->method('insert');

		try {
			$this->service->addChannel('///');
			self::fail('a label with no letters or numbers must be refused');
		} catch (InvalidVocabularyException $e) {
			self::assertSame('El nombre necesita alguna letra o algún número.', $e->getMessage());
		}
	}

	public function testALabelCarryingThePlanillaSeparatorIsRefusedForBothVocabularies(): void {
		$this->categories->expects(self::never())->method('insert');
		$this->channels->expects(self::never())->method('insert');

		foreach ([['addCategory', $this->categories], ['addChannel', $this->channels]] as [$method, $mapper]) {
			try {
				$this->service->$method('Urgencias | CECOSF');
				self::fail("$method must refuse a label carrying the planilla separator");
			} catch (InvalidVocabularyException $e) {
				self::assertSame('El nombre no puede contener «|»: es el separador con el que la planilla une varios valores en una celda.', $e->getMessage());
			}
		}
	}

	public function testAnOverlongLabelIsRefused(): void {
		$this->categories->expects(self::never())->method('insert');

		try {
			$this->service->addCategory(str_repeat('a', 129));
			self::fail('a label past the column length must be refused');
		} catch (InvalidVocabularyException $e) {
			self::assertSame('El nombre no puede pasar de 128 caracteres.', $e->getMessage());
		}
	}

	public function testAnAddedWordIsInsertedFoldedAndAnswersWithTheWholeList(): void {
		// findAll follows the table: the word is there only once inserted.
		$inserted = false;
		$this->categories->expects(self::once())->method('insert')
			->with(self::callback(static function (Category $word): bool {
				return $word->getSlug() === 'salud_mental' && $word->getLabel() === 'Salud Mental';
			}))
			->willReturnCallback(static function (Category $word) use (&$inserted): Category {
				$inserted = true;

				return $word;
			});
		$this->categories->method('findAll')->willReturnCallback(static function () use (&$inserted): array {
			return $inserted
				? [self::category(1, 'dental', 'Dental'), self::category(2, 'salud_mental', 'Salud Mental')]
				: [self::category(1, 'dental', 'Dental')];
		});

		$list = $this->service->addCategory('  Salud Mental  ');

		self::assertSame([
			['id' => 1, 'slug' => 'dental', 'label' => 'Dental'],
			['id' => 2, 'slug' => 'salud_mental', 'label' => 'Salud Mental'],
		], $list);
	}

	public function testAddingANameARenamedWordAlreadyShowsIsRefused(): void {
		// The slug index sees `odontologia` free, but the renamed word already
		// shows «Odontología»: once the new word owns that slug, the planilla
		// would file the renamed word's medications under it.
		$this->categories->method('findAll')->willReturn([self::category(1, 'dental', 'Odontología')]);
		$this->categories->expects(self::never())->method('insert');

		try {
			$this->service->addCategory('Odontología');
			self::fail('a name another word already shows must be refused');
		} catch (InvalidVocabularyException $e) {
			self::assertSame('Ya existe una categoría con ese nombre.', $e->getMessage());
		}
	}

	public function testANameWhoseSlugAlreadyExistsIsRefusedNamingTheLabel(): void {
		$this->categories->method('insert')->willThrowException(self::uniqueViolation());

		try {
			$this->service->addCategory('Comité de Vivienda');
			self::fail('a duplicate slug must be refused');
		} catch (InvalidVocabularyException $e) {
			// Of the name, not of the slug: the slug is derived, so the
			// person never typed it.
			self::assertSame('Ya existe una categoría con ese nombre.', $e->getMessage());
		}
	}

	public function testAChannelWhoseSlugAlreadyExistsIsRefusedNamingTheLabel(): void {
		$this->channels->method('insert')->willThrowException(self::uniqueViolation());

		try {
			$this->service->addChannel('CECOSF');
			self::fail('a duplicate channel slug must be refused');
		} catch (InvalidVocabularyException $e) {
			self::assertSame('Ya existe un canal con ese nombre.', $e->getMessage());
		}
	}

	public function testADatabaseFailureThatIsNotAUniqueViolationEscapesUntranslated(): void {
		$this->categories->method('insert')->willThrowException(new DbException('connection lost'));

		try {
			$this->service->addCategory('Dental');
			self::fail('the raw database failure must escape');
		} catch (InvalidVocabularyException) {
			self::fail('a connection loss is not a refusal anyone can act on');
		} catch (DbException $e) {
			self::assertSame('connection lost', $e->getMessage());
		}
	}

	public function testARemovedCategoryIsRefusedWhileAMedicationIsFiledUnderIt(): void {
		$dental = self::category(7, 'dental', 'Dental');
		$this->categories->method('findBySlug')->with('dental')->willReturn($dental);
		// lockWord() reads the word back after taking its row lock.
		$this->categories->method('find')->with(7)->willReturn($dental);
		$this->medications->expects(self::once())->method('countByCategory')->with(7)->willReturn(3);
		$this->categories->expects(self::never())->method('delete');

		try {
			$this->service->removeCategory('dental');
			self::fail('an in-use category must not be removed');
		} catch (InvalidVocabularyException $e) {
			self::assertStringContainsString('«Dental»', $e->getMessage());
			self::assertStringContainsString('hay 3 medicamentos clasificados ahí', $e->getMessage());
			self::assertStringContainsString('incluidos los retirados', $e->getMessage());
		}
	}

	public function testARemovedChannelIsRefusedWhileAnyAssignmentPointsAtIt(): void {
		$urgencias = self::channel(4, 'urgencias', 'URGENCIAS');
		$this->channels->method('findBySlug')->with('urgencias')->willReturn($urgencias);
		$this->channels->method('find')->with(4)->willReturn($urgencias);
		$this->assignments->expects(self::once())->method('countByChannel')->with(4)->willReturn(2);
		$this->channels->expects(self::never())->method('delete');

		try {
			$this->service->removeChannel('urgencias');
			self::fail('an in-use channel must not be removed');
		} catch (InvalidVocabularyException $e) {
			self::assertStringContainsString('«URGENCIAS»', $e->getMessage());
			self::assertStringContainsString('hay 2 medicamentos que provienen de este canal', $e->getMessage());
		}
	}

	public function testTheRefusalsCountWithSingulars(): void {
		$dental = self::category(7, 'dental', 'Dental');
		$this->categories->method('findBySlug')->willReturn($dental);
		$this->categories->method('find')->willReturn($dental);
		$this->medications->method('countByCategory')->willReturn(1);
		$urgencias = self::channel(4, 'urgencias', 'URGENCIAS');
		$this->channels->method('findBySlug')->willReturn($urgencias);
		$this->channels->method('find')->willReturn($urgencias);
		$this->assignments->method('countByChannel')->willReturn(1);

		try {
			$this->service->removeCategory('dental');
			self::fail('an in-use category must not be removed');
		} catch (InvalidVocabularyException $e) {
			self::assertStringContainsString('hay 1 medicamento clasificado ahí', $e->getMessage());
		}

		try {
			$this->service->removeChannel('urgencias');
			self::fail('an in-use channel must not be removed');
		} catch (InvalidVocabularyException $e) {
			self::assertStringContainsString('hay 1 medicamento que proviene de este canal', $e->getMessage());
		}
	}

	public function testACategoryNothingUsesIsDeletedAndAnswersWithTheList(): void {
		$dental = self::category(7, 'dental', 'Dental');
		$this->categories->method('findBySlug')->willReturn($dental);
		$this->categories->method('find')->willReturn($dental);
		$this->medications->method('countByCategory')->willReturn(0);
		$this->categories->expects(self::once())->method('delete')->with($dental);
		$this->categories->method('findAll')->willReturn([self::category(1, 'corticoides', 'Corticoides')]);

		$list = $this->service->removeCategory('dental');

		self::assertSame([['id' => 1, 'slug' => 'corticoides', 'label' => 'Corticoides']], $list);
	}

	public function testARenameChangesTheLabelAndLeavesTheSlugAlone(): void {
		$dental = self::category(7, 'dental', 'Dental');
		$this->categories->method('findBySlug')->willReturn($dental);
		$this->categories->expects(self::once())->method('update')->with($dental);
		$this->categories->method('findAll')->willReturn([$dental]);

		$this->service->renameCategory('dental', ' Odontología ');

		self::assertSame('dental', $dental->getSlug());
		self::assertSame('Odontología', $dental->getLabel());
	}

	public function testARenameCarryingTheSeparatorIsRefusedAndNothingIsWritten(): void {
		$this->categories->method('findBySlug')->willReturn(self::category(7, 'dental', 'Dental'));
		$this->categories->expects(self::never())->method('update');

		try {
			$this->service->renameCategory('dental', 'Dental | Odontología');
			self::fail('a rename carrying the separator must be refused');
		} catch (InvalidVocabularyException $e) {
			self::assertSame('El nombre no puede contener «|»: es el separador con el que la planilla une varios valores en una celda.', $e->getMessage());
		}
	}

	public function testARenameOntoAnotherCategorysNameIsRefusedAndNothingIsWritten(): void {
		// The planilla finds a word by the fold of its label: this label
		// would file every «Antibióticos orales» medication under
		// «Antimicrobianos» on the next import, with nothing to review.
		$oral = self::category(2, 'antibioticos_orales', 'Antibióticos orales');
		$this->categories->method('findBySlug')->with('antibioticos_orales')->willReturn($oral);
		$this->categories->method('findAll')->willReturn([self::category(1, 'antimicrobianos', 'Antimicrobianos'), $oral]);
		$this->categories->expects(self::never())->method('update');

		try {
			$this->service->renameCategory('antibioticos_orales', 'Antimicrobianos');
			self::fail('a rename onto another category\'s name must be refused');
		} catch (InvalidVocabularyException $e) {
			self::assertSame('Ya existe una categoría con ese nombre.', $e->getMessage());
		}
		self::assertSame('Antibióticos orales', $oral->getLabel());
	}

	public function testARenameOntoAnotherChannelsNameIsRefused(): void {
		$cecosf = self::channel(5, 'cecosf', 'CECOSF');
		$this->channels->method('findBySlug')->with('cecosf')->willReturn($cecosf);
		$this->channels->method('findAll')->willReturn([self::channel(4, 'urgencias', 'URGENCIAS'), $cecosf]);
		$this->channels->expects(self::never())->method('update');

		try {
			$this->service->renameChannel('cecosf', 'Urgencias');
			self::fail('a rename onto another channel\'s name must be refused');
		} catch (InvalidVocabularyException $e) {
			self::assertSame('Ya existe un canal con ese nombre.', $e->getMessage());
		}
	}

	public function testARenameOntoWhatAnotherWordsLabelFoldsToIsRefused(): void {
		// «Dental» was renamed «Odontología» earlier: its slug stays `dental`,
		// but the planilla now writes «Odontología», which folds to
		// `odontologia` — the name this rename would also answer to.
		$corticoides = self::category(9, 'corticoides', 'Corticoides');
		$this->categories->method('findBySlug')->with('corticoides')->willReturn($corticoides);
		$this->categories->method('findAll')->willReturn([self::category(1, 'dental', 'Odontología'), $corticoides]);
		$this->categories->expects(self::never())->method('update');

		try {
			$this->service->renameCategory('corticoides', 'odontologia');
			self::fail('a rename onto what another word\'s label folds to must be refused');
		} catch (InvalidVocabularyException $e) {
			self::assertSame('Ya existe una categoría con ese nombre.', $e->getMessage());
		}
	}

	public function testARenameOntoAnotherWordsSlugIsRefusedEvenAfterThatWordWasRenamed(): void {
		// «Dental» now shows «Odontología», but the planilla still resolves
		// «Dental» through the slug `dental` to that word: this rename would
		// send every «Corticoides» medication there on the next import.
		$corticoides = self::category(9, 'corticoides', 'Corticoides');
		$this->categories->method('findBySlug')->with('corticoides')->willReturn($corticoides);
		$this->categories->method('findAll')->willReturn([self::category(1, 'dental', 'Odontología'), $corticoides]);
		$this->categories->expects(self::never())->method('update');

		try {
			$this->service->renameCategory('corticoides', 'Dental');
			self::fail('a rename onto another word\'s slug must be refused');
		} catch (InvalidVocabularyException $e) {
			self::assertSame('Ya existe una categoría con ese nombre.', $e->getMessage());
		}
	}

	public function testARenameThatOnlyRecasesItsOwnLabelIsAllowed(): void {
		$dental = self::category(7, 'dental', 'Odontología');
		$this->categories->method('findBySlug')->willReturn($dental);
		$this->categories->method('findAll')->willReturn([$dental, self::category(9, 'corticoides', 'Corticoides')]);
		$this->categories->expects(self::once())->method('update')->with($dental);

		$this->service->renameCategory('dental', 'ODONTOLOGÍA');

		self::assertSame('ODONTOLOGÍA', $dental->getLabel());
	}

	public function testARenameToItsOwnSlugIsAllowedEvenWhenAnotherLabelAlreadyFoldsThere(): void {
		// The planilla resolves `dental` to this word whatever else answers
		// to it, so refusing the rightful owner would repair nothing.
		$dental = self::category(7, 'dental', 'Dental');
		$this->categories->method('findBySlug')->willReturn($dental);
		$this->categories->method('findAll')->willReturn([$dental, self::category(8, 'odontologia', 'Dental')]);
		$this->categories->expects(self::once())->method('update')->with($dental);

		$this->service->renameCategory('dental', 'DÉNTAL');

		self::assertSame('DÉNTAL', $dental->getLabel());
	}

	public function testARenameToALabelThatFoldsToNothingIsRefusedForBothVocabularies(): void {
		// The add door refuses a label with no letter or number because the
		// planilla resolves it to no word at all: a rename that stored one
		// would strand every medication under it on the next import, with
		// nothing to review but a pending decision. One rule, both doors,
		// both vocabularies.
		$dental = self::category(7, 'dental', 'Dental');
		$this->categories->method('findBySlug')->willReturn($dental);
		$cecosf = self::channel(5, 'cecosf', 'CECOSF');
		$this->channels->method('findBySlug')->willReturn($cecosf);
		$this->categories->expects(self::never())->method('update');
		$this->channels->expects(self::never())->method('update');

		foreach ([['renameCategory', 'dental', $dental], ['renameChannel', 'cecosf', $cecosf]] as [$method, $slug, $word]) {
			$label = $word->getLabel();
			try {
				$this->service->$method($slug, '!!!');
				self::fail("$method must refuse a label with no letters or numbers");
			} catch (InvalidVocabularyException $e) {
				self::assertSame('El nombre necesita alguna letra o algún número.', $e->getMessage());
			}
			self::assertSame($label, $word->getLabel());
		}
	}

	public function testAnUnknownSlugEscapesForTheControllerToAnswer404(): void {
		$this->categories->method('findBySlug')->willThrowException(new DoesNotExistException('no'));

		$this->expectException(DoesNotExistException::class);
		$this->service->removeCategory('nada');
	}

	public function testAWordRemovedWhileTheRemoveWaitedForItsLockEscapesAs404(): void {
		// Two removes of one word: the slug resolves, then the word is gone by
		// the time the row lock is taken and the word read back — the lock is
		// the existence check, so the loser escapes with the same 404 as an
		// unknown slug instead of counting or deleting anything.
		$this->categories->method('findBySlug')->willReturn(self::category(7, 'dental', 'Dental'));
		$this->categories->method('find')->willThrowException(new DoesNotExistException('no'));
		$this->medications->expects(self::never())->method('countByCategory');
		$this->categories->expects(self::never())->method('delete');

		$this->expectException(DoesNotExistException::class);
		$this->service->removeCategory('dental');
	}
}
