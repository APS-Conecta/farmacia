<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Service;

use OCA\Farmacia\Db\MedicationAbasteceMapper;
use OCA\Farmacia\Db\MedicationGesMapper;
use OCA\Farmacia\Db\MedicationRestrictionMapper;

/** A Medicamento's three child lists: GES, Restricción and Canal de abastece. */
class MedicationChildren {
	public function __construct(
		private MedicationGesMapper $ges,
		private MedicationRestrictionMapper $restrictions,
		private MedicationAbasteceMapper $abastece,
	) {
	}

	/** @return array{ges: list<int>, restricciones: list<string>, abastece: list<int>} */
	public function for(int $medicationId): array {
		return [
			'ges' => $this->ges->findAllFor($medicationId),
			'restricciones' => $this->restrictions->findAllFor($medicationId),
			'abastece' => $this->abastece->findAllFor($medicationId),
		];
	}

	/** @return array<int, array{ges: list<int>, restricciones: list<string>, abastece: list<int>}> an entry for every requested id */
	public function forIds(array $medicationIds): array {
		$ges = $this->ges->forIds($medicationIds);
		$restrictions = $this->restrictions->forIds($medicationIds);
		$abastece = $this->abastece->forIds($medicationIds);
		return array_combine($medicationIds, array_map(static fn (int $id): array => [
			'ges' => $ges[$id] ?? [],
			'restricciones' => $restrictions[$id] ?? [],
			'abastece' => $abastece[$id] ?? [],
		], $medicationIds));
	}
}
