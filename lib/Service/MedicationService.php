<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Service;

use APS\Common\Text;
use OCA\Farmacia\Db\BreastfeedingLevelMapper;
use OCA\Farmacia\Db\CategoryMapper;
use OCA\Farmacia\Db\ChannelMapper;
use OCA\Farmacia\Db\Medication;
use OCA\Farmacia\Db\MedicationAbasteceMapper;
use OCA\Farmacia\Db\MedicationGesMapper;
use OCA\Farmacia\Db\MedicationMapper;
use OCA\Farmacia\Db\MedicationRestrictionMapper;
use OCA\Farmacia\Exception\InvalidMedicationException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\IUserManager;

class MedicationService {
	/** The Categoría FDA values; empty, no data, is not one of them. */
	public const FDA_CATEGORIES = ['A', 'B', 'C', 'D', 'X'];

	/**
	 * The most distinct values one multi-value list keeps, whichever side
	 * counts it: cap() refuses past it at the write, and the staging judge
	 * reads it so a row the apply would refuse for the whole lote is already
	 * invalid at the review.
	 */
	public const LIST_CAP = 200;

	public const UNIT_WITHOUT_VALUE = 'Falta la concentración: escríbela o borra la unidad.';

	private const CODIGO_MAX = 128;
	private const PRODUCTO_MAX = 255;

	private const OPTIONAL_TEXT = [
		// [setter, the Spanish sentence label, the column's VARCHAR width —
		// or null for the TEXT columns, which carry no app-side ceiling:
		// a planilla cell caps at ImportService's stage table and a typed
		// note has no length a clinic reaches; documented here because L2-05
		// asks the TEXT bounds to be DECIDED, and the decision is "none,
		// because the column is TEXT"].
		'farmaco' => ['setFarmaco', 'El fármaco (DCI)', 255],
		'mg' => ['setMg', 'La concentración', 64],
		'unit' => ['setUnit', 'La unidad', 64],
		'presentacion' => ['setPresentacion', 'La presentación', 255],
		'programa' => ['setPrograma', 'El programa', 128],
		'indicacion' => ['setIndicacion', 'La indicación', null],
		'dosificacion' => ['setDosificacion', 'La dosificación', null],
		'precauciones' => ['setPrecauciones', 'Las precauciones', null],
		'observaciones' => ['setObservaciones', 'Las observaciones', null],
		'ajusteRenal' => ['setAjusteRenal', 'El ajuste renal', null],
		'pregnancyNote' => ['setPregnancyNote', 'La nota de embarazo', null],
		'breastfeedingNote' => ['setBreastfeedingNote', 'La nota de lactancia', null],
	];

	/**
	 * The cell caps the planilla stage echoes in its review sentence — one
	 * table, read from the write path that enforces it (L2-05). Key →
	 * [max, the column's Spanish name], with codigo/producto's own caps
	 * folded in so the stage never states a number this service does not
	 * refuse by.
	 *
	 * @return array<string, array{int, string}>
	 */
	public const CELL_CAPS = [
		'codigo' => [self::CODIGO_MAX, 'Código'],
		'producto' => [self::PRODUCTO_MAX, 'Producto'],
		'farmaco' => [255, 'Fármaco (DCI)'],
		'mg' => [64, 'Mg'],
		'unit' => [64, 'Unidad'],
		'presentacion' => [255, 'Presentación'],
		'programa' => [128, 'Programa'],
	];

	/**
	 * The largest number the Types::INTEGER (signed 32-bit)
	 * `farmacia_medication_ges.number` column holds.
	 */
	private const GES_NUMBER_MAX = 2147483647;

	public function __construct(
		private MedicationMapper $medications,
		private MedicationGesMapper $ges,
		private MedicationRestrictionMapper $restrictions,
		private MedicationAbasteceMapper $abastece,
		private CategoryMapper $categories,
		private ChannelMapper $channels,
		private VocabularyService $vocabulary,
		private MedicationChildren $children,
		private IUserManager $accounts,
		private BreastfeedingLevelMapper $breastfeedingLevels,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function listAll(): array {
		return $this->withChildren($this->medications->findAll());
	}

	/** @return list<array<string, mixed>> */
	public function listRetired(): array {
		return $this->withChildren($this->medications->findRetired());
	}

	/**
	 * One medication by id, children attached — the OCS door for a consumer
	 * following an id it got from the list (the browser never needs it: the
	 * initial state already holds every row). A retired record answers with
	 * its retired flag rather than a refusal: it is recoverable data, and
	 * «no such record» would say a thing that exists does not — the
	 * sidebar's own honesty, restated for a consumer.
	 *
	 * @return array<string, mixed>
	 * @throws DoesNotExistException when there is no such medication
	 */
	public function read(int $id): array {
		return $this->payloadOf($this->medications->find($id));
	}

	/**
	 * @param array<string, mixed> $input
	 * @param bool $fromPlanilla a Planilla's value may come without its unit, and is stored so
	 */
	public function create(array $input, bool $fromPlanilla = false): array {
		$medication = $this->apply(new Medication(), $input, whole: true, fromPlanilla: $fromPlanilla);
		$ges = $this->gesList(self::listIn($input, 'ges'));
		$restrictions = $this->restrictionList(self::listIn($input, 'restricciones'));
		$channels = $this->channelList(self::listIn($input, 'abastece'));

		return $this->medications->transactionally(function () use ($medication, $ges, $restrictions, $channels): array {
			$this->recheckWords((int)$medication->getCategoryId(), $channels, $medication->getBreastfeedingLevelId());
			$created = $this->insert($medication);
			$this->ges->replaceFor((int)$created->getId(), $ges);
			$this->restrictions->replaceFor((int)$created->getId(), $restrictions);
			$this->abastece->replaceFor((int)$created->getId(), $channels);

			return $this->payloadOf($created);
		});
	}

	/**
	 * @param array<string, mixed> $input
	 * @param bool $fromPlanilla an import, or its undo, may leave a value without its unit; a
	 *                           value it changes without naming a unit empties the stored one
	 * @param ?string $openedAt the `updatedAt` the form was opened with, which every write raises; null when no form sends the edit
	 */
	public function update(int $id, array $input, bool $fromPlanilla = false, ?string $openedAt = null): array {
		$medication = $this->findActive($id);

		$before = $medication->comparable();
		$childrenBefore = $this->children->for((int)$medication->getId());

		$this->apply($medication, $input, whole: false, fromPlanilla: $fromPlanilla);

		$ges = array_key_exists('ges', $input) ? $this->gesList(self::listIn($input, 'ges')) : null;
		$restrictions = array_key_exists('restricciones', $input) ? $this->restrictionList(self::listIn($input, 'restricciones')) : null;
		$channels = array_key_exists('abastece', $input) ? $this->channelList(self::listIn($input, 'abastece')) : null;
		$categoryId = array_key_exists('categoryId', $input) ? (int)$medication->getCategoryId() : null;

		$childrenChanged = ($ges !== null && $ges !== $childrenBefore['ges'])
			|| ($restrictions !== null && $restrictions !== $childrenBefore['restricciones'])
			|| ($channels !== null && $channels !== $childrenBefore['abastece']);

		if ($medication->comparable() === $before && !$childrenChanged) {
			return $this->payloadOf($medication);
		}

		$levelId = array_key_exists('breastfeedingLevelId', $input) ? $medication->getBreastfeedingLevelId() : null;

		return $this->medications->transactionally(function () use ($id, $input, $fromPlanilla, $ges, $restrictions, $channels, $categoryId, $levelId, $openedAt): array {
			$this->medications->lock($id);
			// An apply this edit waited for may have retired or changed it.
			$stored = $this->findActive($id);
			if ($openedAt !== null && $stored->toClient()['updatedAt'] !== $openedAt) {
				throw new InvalidMedicationException('Este medicamento cambió después de que abriste el formulario y no se guardó nada. '
					. 'Copia lo que escribiste, recarga la página y vuelve a editarlo.');
			}
			// Onto the stored record: the write leaves out a field that equals the record the input went onto.
			$this->apply($stored, $input, whole: false, fromPlanilla: $fromPlanilla);
			$this->recheckWords($categoryId, $channels ?? [], $levelId);
			try {
				$written = $this->medications->update($stored);
			} catch (DbException $e) {
				// The mirror of insert()'s catch (L2-06): the one write the OCS
				// contract exposes answered a duplicate código with the database's
				// own error through a 500 — the sentence-style posture breaking on
				// exactly the write a consumer can reach.
				if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
				throw new InvalidMedicationException(sprintf('El código «%s» ya existe.', $stored->getCodigo()), 0, $e);
			}
			if ($ges !== null) {
				$this->ges->replaceFor((int)$written->getId(), $ges);
			}
			if ($restrictions !== null) {
				$this->restrictions->replaceFor((int)$written->getId(), $restrictions);
			}
			if ($channels !== null) {
				$this->abastece->replaceFor((int)$written->getId(), $channels);
			}

			return $this->payloadOf($written);
		});
	}

	/**
	 * What an import's update() would change, field by field, through the same code that writes, and
	 * writing nothing.
	 *
	 * @param array<string, mixed> $input
	 * @param bool $restoring the record is retired, and the import would restore it before the update()
	 * @return list<array{field: string, before: mixed, after: mixed}>
	 * @throws InvalidMedicationException when the update would be refused
	 */
	public function changes(int $id, array $input, bool $restoring = false): array {
		$medication = $restoring ? $this->findRetired($id) : $this->findActive($id);
		$before = $medication->comparable() + $this->children->for($id);
		$after = $this->apply($medication, $input, whole: false, fromPlanilla: true)->comparable() + $before;
		foreach (['ges' => 'gesList', 'restricciones' => 'restrictionList', 'abastece' => 'channelList'] as $key => $list) {
			if (array_key_exists($key, $input)) {
				$after[$key] = $this->$list(self::listIn($input, $key));
			}
		}

		$changes = [];
		foreach ($before as $field => $value) {
			if ($after[$field] !== $value) {
				$changes[] = ['field' => $field, 'before' => $value, 'after' => $after[$field]];
			}
		}

		// As update(): a row that changes nothing is not refused, and only the words it names are checked.
		if ($changes !== []) {
			$this->recheckWords(
				array_key_exists('categoryId', $input) ? (int)$medication->getCategoryId() : null,
				array_key_exists('abastece', $input) ? $after['abastece'] : [],
				array_key_exists('breastfeedingLevelId', $input) ? $medication->getBreastfeedingLevelId() : null,
				lock: false,
			);
		}

		return $changes;
	}

	public function retire(int $id): array {
		$medication = $this->medications->find($id);
		if ($medication->getRetired()) {
			throw new InvalidMedicationException('El registro ya estaba retirado.');
		}

		return $this->onStored($id, $this->medications->retire(...));
	}

	public function restore(int $id): array {
		$this->findRetired($id);

		return $this->onStored($id, $this->medications->restore(...));
	}

	/** «Sin disponibilidad» on or off. A record already marked keeps the date it began. */
	public function setUnavailable(int $id, bool $unavailable): array {
		$this->findActive($id);

		return $this->onStored($id, function (Medication $stored) use ($unavailable): Medication {
			if ($unavailable !== ($stored->getUnavailableSince() !== null)) {
				$stored->setUnavailableSince($unavailable ? new \DateTime() : null);
				$this->medications->update($stored);
			}

			return $stored;
		});
	}

	/**
	 * Writes onto the Medicamento as stored and answers it: an apply this write waited for may have changed it.
	 *
	 * @param callable(Medication): Medication $write
	 */
	private function onStored(int $id, callable $write): array {
		return $this->medications->transactionally(function () use ($id, $write): array {
			$this->medications->lock($id);

			return $this->payloadOf($write($this->medications->find($id)));
		});
	}

	/** The record a restore may bring back. */
	private function findRetired(int $id): Medication {
		$medication = $this->medications->find($id);
		if (!$medication->getRetired()) {
			throw new InvalidMedicationException('El registro no está retirado.');
		}

		return $medication;
	}

	/** The record an edit may change: a retired one is restored first. */
	private function findActive(int $id): Medication {
		$medication = $this->medications->find($id);
		if ($medication->getRetired()) {
			throw new InvalidMedicationException('El registro está retirado. Restáuralo antes de editarlo.');
		}

		return $medication;
	}

	private function apply(Medication $medication, array $input, bool $whole, bool $fromPlanilla): Medication {
		if ($whole || array_key_exists('codigo', $input)) {
			$codigo = self::text($input['codigo'] ?? '', 'El código');
			if ($codigo === '') {
				throw new InvalidMedicationException('El medicamento necesita un código.');
			}
			if (mb_strlen($codigo) > self::CODIGO_MAX) {
				throw new InvalidMedicationException(sprintf('El código no puede pasar de %d caracteres.', self::CODIGO_MAX));
			}
			$medication->setCodigo($codigo);
		}

		if ($whole || array_key_exists('producto', $input)) {
			$producto = self::text($input['producto'] ?? '', 'El producto');
			if ($producto === '') {
				throw new InvalidMedicationException('El medicamento necesita un producto.');
			}
			if (mb_strlen($producto) > self::PRODUCTO_MAX) {
				throw new InvalidMedicationException(sprintf('El producto no puede pasar de %d caracteres.', self::PRODUCTO_MAX));
			}
			$medication->setProducto($producto);
		}

		if ($whole || array_key_exists('categoryId', $input)) {
			// `is_int || ctype_digit`, never a bare cast: `(int)['x']` is 1, so a
			// `categoryId[]=7` request silently classified a real medication under
			// seeded category 1 after find(1) succeeded (L2-03) — a data-corruption
			// path dressed as a validation pass.
			$given = $input['categoryId'] ?? null;
			$categoryId = is_int($given) || (is_string($given) && ctype_digit($given)) ? (int)$given : null;
			if ($categoryId === null) {
				throw new InvalidMedicationException('La categoría tiene que ser un número.');
			}
			$medication->setCategoryId($categoryId);
		}

		$storedMg = $medication->getMg();
		foreach (self::OPTIONAL_TEXT as $key => [$setter, $label, $cap]) {
			if (!array_key_exists($key, $input)) {
				continue;
			}
			$value = self::text($input[$key], $label);
			if ($key === 'unit') {
				$value = self::unit($value);
			}
			if ($cap !== null && mb_strlen($value) > $cap) {
				throw new InvalidMedicationException(sprintf('%s no puede pasar de %d caracteres.', $label, $cap));
			}
			$medication->$setter($value === '' ? null : $value);
		}

		// The stored unit may not be the new value's.
		if ($fromPlanilla && array_key_exists('mg', $input) && !array_key_exists('unit', $input)
			&& (string)$medication->getMg() !== trim((string)$storedMg)) {
			$medication->setUnit(null);
		}

		// A value that carries its unit never gets a second one.
		if (array_key_exists('unit', $input) && $medication->getMg() !== null && $medication->getUnit() !== null) {
			$medication->setMg(self::valueBeside($medication->getMg(), $medication->getUnit()));
		}

		// A write that names neither leaves a record without its unit as it is.
		if (!$fromPlanilla && (array_key_exists('mg', $input) || array_key_exists('unit', $input))) {
			$mg = $medication->getMg();
			// A changed value names its unit: the stored one may not be the new value's.
			$changed = $storedMg !== null && $mg !== trim($storedMg) && !array_key_exists('unit', $input);
			if ($mg !== null && ($changed || $medication->getUnit() === null)) {
				throw new InvalidMedicationException('Falta la unidad de la concentración.');
			}
			if ($medication->getMg() === null && $medication->getUnit() !== null) {
				throw new InvalidMedicationException(self::UNIT_WITHOUT_VALUE);
			}
		}

		if (array_key_exists('breastfeedingLevelId', $input)) {
			// Null or blank is «sin dato»; anything else is an id, never a bare cast (L2-03).
			$given = $input['breastfeedingLevelId'];
			if ($given !== null && $given !== '' && !is_int($given) && !(is_string($given) && ctype_digit($given))) {
				throw new InvalidMedicationException('El nivel de lactancia tiene que ser un número.');
			}
			$medication->setBreastfeedingLevelId($given === null || $given === '' ? null : (int)$given);
		}

		if (array_key_exists('trazador', $input)) {
			$medication->setTrazador(self::flagOrThrow($input['trazador'], 'El trazador'));
		}
		if (array_key_exists('riesgoColinergicoAm', $input)) {
			$medication->setRiesgoColinergicoAm(self::flagOrThrow($input['riesgoColinergicoAm'], 'El riesgo colinérgico AM'));
		}
		if (array_key_exists('fdaEmbarazo', $input)) {
			$medication->setFdaEmbarazo($this->fda($input['fdaEmbarazo']));
		}

		return $medication;
	}

	/** Re-checks that the referenced words exist. A write takes their row locks inside its transaction, so a concurrent remove and that save never both land; a read passes $lock false. */
	private function recheckWords(?int $categoryId, array $channels, ?int $levelId, bool $lock = true): void {
		$word = fn (CategoryMapper|ChannelMapper|BreastfeedingLevelMapper $mapper, int $id) => $lock
			? $this->vocabulary->lockWord($mapper, $id)
			: $mapper->find($id);
		if ($levelId !== null) {
			try {
				$word($this->breastfeedingLevels, $levelId);
			} catch (DoesNotExistException $e) {
				throw new InvalidMedicationException(sprintf('El nivel de lactancia %d no existe.', $levelId), 0, $e);
			}
		}
		if ($categoryId !== null) {
			try {
				$word($this->categories, $categoryId);
			} catch (DoesNotExistException $e) {
				throw new InvalidMedicationException(sprintf('La categoría %d no existe.', $categoryId), 0, $e);
			}
		}
		foreach ($channels as $channelId) {
			try {
				$word($this->channels, $channelId);
			} catch (DoesNotExistException $e) {
				throw new InvalidMedicationException(sprintf('El canal de abastece %d no existe.', $channelId), 0, $e);
			}
		}
	}

	private function insert(Medication $medication): Medication {
		try {
			return $this->medications->insert($medication);
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			throw new InvalidMedicationException(sprintf('El código «%s» ya existe.', $medication->getCodigo()), 0, $e);
		}
	}

	/**
	 * The one gate every text field reads, before any cast: a non-scalar —
	 * `codigo[]=X` form-encoded, or a JSON array or object — must be refused
	 * with the field's own sentence, because `(string)` on an array stores
	 * the literal «Array» and on an object is a fatal (L2-03's posture, the
	 * text twin of categoryId's check). Null stays the empty text: the
	 * optional fields read it as absent, and codigo/producto refuse it as blank.
	 */
	private static function text(mixed $value, string $label): string {
		if ($value !== null && !is_scalar($value)) {
			throw new InvalidMedicationException(sprintf('%s tiene que ser un texto.', $label));
		}
		return trim((string)$value);
	}

	/** A unit written one way: «µg» is «mcg», «cc» is «mL». Nothing converts between units. */
	public static function unit(string $unit): string {
		if (strcasecmp($unit, 'U') === 0) {
			throw new InvalidMedicationException('Escribe «UI»: una «U» sola se puede leer como un cero.');
		}

		return (string)preg_replace(['/[µμ]g/u', '/\bcc\b/iu'], ['mcg', 'mL'], $unit);
	}

	/**
	 * A «Mg» cell as value and unit: split only where it is a number followed by a unit the
	 * app offers, so nothing is guessed.
	 *
	 * @return array{string, ?string}
	 * @throws InvalidMedicationException on a lone «U»
	 */
	public static function splitUnit(string $cell): array {
		if (preg_match('/^(\d[\d.,:\/+]*)\s*(\D.*)$/u', $cell, $parts) !== 1) {
			return [$cell, null];
		}
		$unit = self::unit($parts[2]);
		$offered = array_merge(...array_values(json_decode((string)file_get_contents(__DIR__ . '/../units.json'), true)));

		return in_array($unit, $offered, true) ? [$parts[1], $unit] : [$cell, null];
	}

	/**
	 * The value to store beside a unit: without the known unit it carries, when that is the same one.
	 *
	 * @throws InvalidMedicationException when the value carries another unit, or a lone «U»
	 */
	public static function valueBeside(string $mg, string $unit): string {
		[$value, $carried] = self::splitUnit($mg);
		if ($carried !== null && $carried !== $unit) {
			throw new InvalidMedicationException(sprintf('La concentración «%s» ya trae la unidad «%s» y no se le puede poner «%s».', $mg, $carried, $unit));
		}

		return $value;
	}

	private function fda(mixed $value): ?string {
		$category = strtoupper(self::text($value, 'La categoría FDA'));
		if ($category === '') {
			return null;
		}
		if (!in_array($category, self::FDA_CATEGORIES, true)) {
			throw new InvalidMedicationException('La categoría FDA debe ser A, B, C, D o X (o vacía, para sin dato).');
		}
		return $category;
	}

	/**
	 * The one sí/no rule every door reads — the planilla's Trazador and
	 * Riesgo colinérgico AM cells, the OCS writes and the renal_ajuste
	 * narrowing — so a value means the same thing wherever it comes in:
	 * `1`, `true` and `sí` are yes, `0`, `false`, `no` and empty are no, case,
	 * accents and surrounding spaces aside. A value none of these spell (a
	 * «?» a pharmacist meant as unsure, a «-» as no data) is null: the door
	 * that asked refuses it in its own words, never guesses.
	 *
	 * Fold only well-formed UTF-8: an ill-formed string folds to '' and
	 * would read as no.
	 */
	public static function flag(mixed $value): ?bool {
		if ($value === null || is_bool($value)) {
			return (bool)$value;
		}
		$folded = is_int($value) || (is_string($value) && mb_check_encoding($value, 'UTF-8')) ? Text::fold((string)$value) : null;
		if (in_array($folded, ['1', 'true', 'si'], true)) {
			return true;
		}
		if (in_array($folded, ['0', 'false', 'no', ''], true)) {
			return false;
		}
		return null;
	}

	/** The write door's own refusal: the 422 the OCS contract already answers with. */
	private static function flagOrThrow(mixed $value, string $label): bool {
		$flag = self::flag($value);
		if ($flag === null) {
			throw new InvalidMedicationException(sprintf('%s debe ser sí o no.', $label));
		}
		return $flag;
	}

	/**
	 * Whether a value is a GES number: whole, from 1 to GES_NUMBER_MAX. The
	 * write, the staging judge and the derivation all read this.
	 */
	public static function isGesNumber(mixed $value): bool {
		return (is_int($value) || (is_string($value) && ctype_digit($value)))
			&& (int)$value >= 1 && (int)$value <= self::GES_NUMBER_MAX;
	}

	private function gesList(array $values): array {
		$numbers = [];
		foreach ($values as $value) {
			if (!self::isGesNumber($value)) {
				throw new InvalidMedicationException(sprintf('El número GES «%s» no es un número de problema GES.', is_scalar($value) ? (string)$value : gettype($value)));
			}
			$numbers[] = (int)$value;
		}
		$numbers = array_values(array_unique($numbers));
		self::cap($numbers, 'números GES');
		return $numbers;
	}

	/** A Restricción is one line, trimmed: the form's text lists one per line. */
	public static function oneLine(string $restriction): string {
		return trim(preg_replace('/\s*[\r\n]\s*/', ' ', $restriction));
	}

	private function restrictionList(array $values): array {
		$restrictions = [];
		foreach ($values as $value) {
			if (!is_scalar($value)) {
				throw new InvalidMedicationException('Cada restricción es un texto.');
			}
			$restriction = self::oneLine((string)$value);
			if ($restriction === '') {
				continue;
			}
			if (str_contains($restriction, '|')) {
				// cleanLabel's own sentence, restated for the field it names (L2-13):
				// the export joins a medication's restrictions with «|», so a
				// stored one carrying it cannot round-trip — refused where it is
				// typed rather than discovered at the review of a LATER import.
				throw new InvalidMedicationException('Cada restricción no puede contener «|»: es el separador con el que la planilla une varios valores en una celda.');
			}
			$restrictions[] = $restriction;
		}
		$restrictions = array_values(array_unique($restrictions));
		self::cap($restrictions, 'restricciones');
		return $restrictions;
	}

	private function channelList(array $values): array {
		$channels = [];
		foreach ($values as $value) {
			$channelId = is_int($value) || (is_string($value) && ctype_digit($value)) ? (int)$value : null;
			if ($channelId === null || $channelId < 1) {
				throw new InvalidMedicationException('Cada canal de abastece es un número.');
			}
			$channels[] = $channelId;
		}
		$channels = array_values(array_unique($channels));
		self::cap($channels, 'canales de abastece');
		return $channels;
	}

	private static function cap(array $list, string $what): void {
		if (count($list) > self::LIST_CAP) {
			throw new InvalidMedicationException(sprintf('Una lista no puede pasar de %d %s.', self::LIST_CAP, $what));
		}
	}

	/** An array is the list as sent; an absent key, null or a blank string is the empty list; any other value is refused. */
	private static function listIn(array $input, string $key): array {
		$value = $input[$key] ?? null;
		if (is_array($value)) {
			return $value;
		}
		if ($value === null || (is_string($value) && trim($value) === '')) {
			return [];
		}
		throw new InvalidMedicationException(sprintf('El campo «%1$s» es una lista: envía cada valor en una clave «%1$s[]=» repetida.', $key));
	}

	private function withChildren(array $medications): array {
		$ids = array_map(static fn (Medication $m): int => (int)$m->getId(), $medications);
		$children = $this->children->forIds($ids);
		$levels = array_column($this->vocabulary->breastfeedingLevels(), 'name', 'id');
		return array_map(fn (Medication $m): array => $this->toPayload($m, $children[(int)$m->getId()], $levels), $medications);
	}

	private function payloadOf(Medication $medication): array {
		return $this->toPayload($medication, $this->children->for((int)$medication->getId()), array_column($this->vocabulary->breastfeedingLevels(), 'name', 'id'));
	}

	/**
	 * An account that no longer exists has no name, so its change shows the date alone.
	 *
	 * @param array<int, string> $levels
	 */
	private function toPayload(Medication $medication, array $children, array $levels): array {
		$uid = $medication->getUpdatedBy();

		return $medication->toClient(
			$uid === null ? null : $this->accounts->getDisplayName($uid),
			$levels[$medication->getBreastfeedingLevelId() ?? 0] ?? null,
		) + $children;
	}
}
