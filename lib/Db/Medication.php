<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One medication of the arsenal — see CONTEXT.md.
 *
 * The three child relations (GES numbers, restrictions, abastece channels) are
 * NOT on this entity: territorio's doctrine, inherited wholesale, is that a
 * one-to-many read is assembled in the service (bulk IN read, grouped in PHP),
 * so toClient() stays flat and ships ids, and the child rows ride along beside
 * the payload, not inside the entity.
 *
 * @method string getCodigo()
 * @method void setCodigo(string $codigo)
 * @method string getProducto()
 * @method void setProducto(string $producto)
 * @method ?string getFarmaco()
 * @method void setFarmaco(?string $farmaco)
 * @method ?string getMg()
 * @method void setMg(?string $mg)
 * @method ?string getUnit()
 * @method void setUnit(?string $unit)
 * @method ?string getPresentacion()
 * @method void setPresentacion(?string $presentacion)
 * @method ?string getPrograma()
 * @method void setPrograma(?string $programa)
 * @method bool getTrazador()
 * @method void setTrazador(bool $trazador)
 * @method ?string getIndicacion()
 * @method void setIndicacion(?string $indicacion)
 * @method ?string getDosificacion()
 * @method void setDosificacion(?string $dosificacion)
 * @method ?string getPrecauciones()
 * @method void setPrecauciones(?string $precauciones)
 * @method ?string getObservaciones()
 * @method void setObservaciones(?string $observaciones)
 * @method bool getRiesgoColinergicoAm()
 * @method void setRiesgoColinergicoAm(bool $riesgoColinergicoAm)
 * @method ?string getFdaEmbarazo()
 * @method void setFdaEmbarazo(?string $fdaEmbarazo)
 * @method ?string getPregnancyNote()
 * @method void setPregnancyNote(?string $pregnancyNote)
 * @method ?int getBreastfeedingLevelId()
 * @method void setBreastfeedingLevelId(?int $breastfeedingLevelId)
 * @method ?string getBreastfeedingNote()
 * @method void setBreastfeedingNote(?string $breastfeedingNote)
 * @method ?string getAjusteRenal()
 * @method void setAjusteRenal(?string $ajusteRenal)
 * @method int getCategoryId()
 * @method void setCategoryId(int $categoryId)
 * @method bool getRetired()
 * @method void setRetired(bool $retired)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 * @method ?string getUpdatedBy()
 * @method ?\DateTime getUnavailableSince()
 * @method void setUnavailableSince(?\DateTime $unavailableSince)
 * @method ?int getLastBatchId()
 */
class Medication extends Entity {
	protected $codigo = '';
	protected $producto = '';
	protected $farmaco = null;
	protected $mg = null;
	protected $unit = null;
	protected $presentacion = null;
	protected $programa = null;
	protected $trazador = false;
	protected $indicacion = null;
	protected $dosificacion = null;
	protected $precauciones = null;
	protected $observaciones = null;
	protected $riesgoColinergicoAm = false;
	protected $fdaEmbarazo = null;
	protected $pregnancyNote = null;
	protected $breastfeedingLevelId = null;
	protected $breastfeedingNote = null;
	protected $ajusteRenal = null;
	protected $categoryId = 0;
	protected $retired = false;
	// Null until the mapper's first stamp — every write path sets it, so no
	// stored row is ever without one. Not initialised to a DateTime: a default
	// here would be a second clock (lesson #74's shape, one door earlier).
	protected $updatedAt = null;
	// The account's uid; comparable() leaves it out, so no import compares it.
	protected $updatedBy = null;
	// «Sin disponibilidad» since this moment; null is available. comparable() leaves it out, as updatedBy.
	protected $unavailableSince = null;
	// The Lote whose apply made the last write, 0 when it was another write; null is a record not written
	// since the column exists. comparable() leaves it out, as updatedBy.
	protected $lastBatchId = null;

	public function __construct() {
		$this->addType('categoryId', 'integer');
		$this->addType('breastfeedingLevelId', 'integer');
		$this->addType('trazador', 'boolean');
		$this->addType('riesgoColinergicoAm', 'boolean');
		$this->addType('retired', 'boolean');
		$this->addType('updatedAt', 'datetime');
		$this->addType('unavailableSince', 'datetime');
		$this->addType('lastBatchId', 'integer');
	}

	/** Always part of the write, as clearLastBatchId(): the apply may have named another person. */
	public function setUpdatedBy(?string $updatedBy): void {
		$this->updatedBy = $updatedBy;
		$this->markFieldUpdated('updatedBy');
	}

	/** Always part of the write: an apply this write waited for may have named its Lote since the record was read. */
	public function clearLastBatchId(): void {
		$this->lastBatchId = 0;
		$this->markFieldUpdated('lastBatchId');
	}

	/**
	 * What the browser gets. Flat, and the Category is an id only: the client
	 * already holds the vocabularies from the initial state, so expanding the
	 * label here would repeat it on every row for nothing. The breastfeeding
	 * level's name travels beside its id for OCS consumers. The
	 * child lists (ges, restricciones, abastece) are attached by the service
	 * beside this array — the entity cannot reach them (territorio's doctrine).
	 *
	 * @param ?string $updatedBy the display name of the account that made the last change; the uid never travels
	 * @param ?string $breastfeedingLevel the level's name
	 * @return array<string, mixed>
	 */
	public function toClient(?string $updatedBy = null, ?string $breastfeedingLevel = null): array {
		return [
			'id' => (int)$this->getId(),
			'codigo' => $this->getCodigo(),
			'producto' => $this->getProducto(),
			'farmaco' => $this->getFarmaco(),
			'mg' => $this->getMg(),
			'unit' => $this->getUnit(),
			'presentacion' => $this->getPresentacion(),
			'programa' => $this->getPrograma(),
			'trazador' => (bool)$this->getTrazador(),
			'indicacion' => $this->getIndicacion(),
			'dosificacion' => $this->getDosificacion(),
			'precauciones' => $this->getPrecauciones(),
			'observaciones' => $this->getObservaciones(),
			'riesgoColinergicoAm' => (bool)$this->getRiesgoColinergicoAm(),
			'fdaEmbarazo' => $this->getFdaEmbarazo(),
			'pregnancyNote' => $this->getPregnancyNote(),
			'breastfeedingLevelId' => $this->getBreastfeedingLevelId(),
			'breastfeedingLevel' => $breastfeedingLevel,
			'breastfeedingNote' => $this->getBreastfeedingNote(),
			'ajusteRenal' => $this->getAjusteRenal(),
			'categoryId' => $this->getCategoryId(),
			'retired' => (bool)$this->getRetired(),
			'updatedAt' => $this->getUpdatedAt()?->format('Y-m-d H:i:s'),
			'updatedBy' => $updatedBy,
			'unavailableSince' => $this->getUnavailableSince()?->format('Y-m-d H:i:s'),
		];
	}

	public function comparable(): array {
		return [
			'codigo' => $this->getCodigo(),
			'producto' => $this->getProducto(),
			'farmaco' => $this->getFarmaco(),
			'mg' => $this->getMg(),
			'unit' => $this->getUnit(),
			'presentacion' => $this->getPresentacion(),
			'programa' => $this->getPrograma(),
			'trazador' => $this->getTrazador(),
			'indicacion' => $this->getIndicacion(),
			'dosificacion' => $this->getDosificacion(),
			'precauciones' => $this->getPrecauciones(),
			'observaciones' => $this->getObservaciones(),
			'riesgoColinergicoAm' => $this->getRiesgoColinergicoAm(),
			'fdaEmbarazo' => $this->getFdaEmbarazo(),
			'pregnancyNote' => $this->getPregnancyNote(),
			'breastfeedingLevelId' => $this->getBreastfeedingLevelId(),
			'breastfeedingNote' => $this->getBreastfeedingNote(),
			'ajusteRenal' => $this->getAjusteRenal(),
			'categoryId' => $this->getCategoryId(),
		];
	}
}
