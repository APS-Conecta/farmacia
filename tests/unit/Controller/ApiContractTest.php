<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Controller;

use OCA\Farmacia\Db\Medication;
use PHPUnit\Framework\TestCase;

/**
 * The schema↔served-payload drift test (L2-10): openapi.json's medication
 * response names exactly the keys the route actually serves — toClient()'s
 * 19 plus the three child arrays MedicationService attaches. A rename on
 * either side breaks here, loudly, in one place — before a consumer's
 * integration does it quietly in production.
 *
 * The spec is generated from the controller's @return docblock, and the
 * served shape is read from the code that builds it, so this test holds the
 * two together without either copying the other.
 */
final class ApiContractTest extends TestCase {
	private const SERVED = [
		'id', 'codigo', 'producto', 'farmaco', 'mg', 'unit', 'presentacion', 'programa',
		'trazador', 'indicacion', 'dosificacion', 'precauciones', 'observaciones',
		'riesgoColinergicoAm', 'fdaEmbarazo', 'pregnancyNote', 'breastfeedingLevelId', 'breastfeedingLevel', 'breastfeedingNote', 'ajusteRenal', 'categoryId',
		'retired', 'updatedAt', 'updatedBy', 'unavailableSince',
		// MedicationService::withChildren()/payloadOf() attach the three
		// child lists onto toClient()'s row.
		'ges', 'restricciones', 'abastece',
	];

	/** The keys the served payload actually carries, read from the code. */
	public function testToClientPlusChildrenNamesTheServedKeys(): void {
		$medication = new Medication();
		$medication->setCodigo('P-1');
		$medication->setProducto('Paracetamol 500 mg');
		$medication->setCategoryId(1);

		$payload = $medication->toClient() + ['ges' => [], 'restricciones' => [], 'abastece' => []];

		self::assertSame(
			self::SERVED,
			array_keys($payload),
			'the served key set moved — update the @return docblock and regenerate the spec',
		);
	}

	/** The spec's 200 response for the list names the same keys, and only those. */
	public function testTheSpecNamesExactlyTheServedKeys(): void {
		$spec = $this->spec();

		$schema = $spec['paths']['/ocs/v2.php/apps/farmacia/api/v1/medicamentos']['get']['responses']['200']
			?? null;
		self::assertNotNull($schema, 'the medicamentos GET 200 response is gone from the spec');

		$json = json_encode($schema['content']['application/json']['schema']);
		self::assertIsString($json);
		preg_match_all('/"([a-zA-Z]+)":\s*\{/', $json, $matches);
		$named = array_values(array_unique($matches[1]));

		// The inline schema names every payload property; anything in SERVED
		// missing from the spec, or any spec property not served, is drift.
		self::assertSame(
			[],
			array_values(array_diff(self::SERVED, $named)),
			'the spec no longer names these served keys',
		);
		self::assertSame(
			[],
			array_values(array_diff($named, self::SERVED, ['type', 'properties', 'required', 'items', 'description', 'ocs', 'meta', 'data'])),
			'the spec names keys the route does not serve',
		);
	}

	/** The published contract, decoded: generated from the controller, never hand-edited. */
	private function spec(): array {
		$spec = json_decode(
			(string)file_get_contents(dirname(__DIR__, 3) . '/openapi.json'),
			true,
		);
		self::assertIsArray($spec, 'openapi.json is missing or unparseable');
		return $spec;
	}

	/** The operation as the published spec carries it, by its operation id. */
	private function operation(string $id): array {
		foreach ($this->spec()['paths'] as $operations) {
			foreach ($operations as $operation) {
				if (is_array($operation) && ($operation['operationId'] ?? null) === $id) {
					return $operation;
				}
			}
		}
		self::fail("operation $id is gone from the spec");
	}

	/**
	 * The generator joins a docblock line with its continuation marker when a
	 * quoted phrase is split across lines, so a ` * ` inside any string of the
	 * spec is comment markup a consumer reads as prose: reflow the docblock so
	 * the phrase sits on one line (#84).
	 */
	public function testNoSpecStringCarriesADocblockContinuationMarker(): void {
		$stack = [$this->spec()];
		while ($stack !== []) {
			$value = array_pop($stack);
			if (is_array($value)) {
				foreach ($value as $child) {
					$stack[] = $child;
				}
			} elseif (is_string($value)) {
				self::assertStringNotContainsString(
					' * ',
					$value,
					'the spec carries a docblock continuation marker — reflow the controller docblock so the phrase sits on one line and regenerate openapi.json',
				);
			}
		}
	}

	/**
	 * The one operation whose payload can destroy stored data states its own
	 * rules (#99): api-update's description carries the absent-key rule, the
	 * bare list key that clears, the list encoding, the 422s and the flag
	 * spellings — instead of leaving them on api-create alone.
	 *
	 * @param string $needle the phrase the rule reads by, as the spec publishes it
	 * @param string $rule the rule the phrase pins, for the failure message
	 * @dataProvider provideUpdatePayloadRules
	 */
	public function testTheUpdateDescriptionCarriesTheEditPayloadRules(string $needle, string $rule): void {
		$description = $this->operation('api-update')['description'] ?? '';

		self::assertNotSame('', $description, 'api-update has no description — the edit payload rules are undocumented');
		self::assertStringContainsString($needle, $description, "api-update's description no longer states $rule");
	}

	/** Each rule on the operation it applies to (#99): the clearing clause belongs to the edit alone. */
	public function testTheCreateDescriptionKeepsTheCreateRulesOnly(): void {
		$description = $this->operation('api-create')['description'] ?? '';

		self::assertNotSame('', $description, 'api-create has no description');
		self::assertStringContainsString('repeated `ges[]=…` keys', $description, 'api-create no longer documents the list encoding');
		self::assertStringContainsString('a bare `ges=` sends the empty list', $description, 'api-create no longer documents the bare list key');
		self::assertStringContainsString('`trazador` and `riesgoColinergicoAm` read', $description, 'api-create no longer documents the flag spellings');
		self::assertStringNotContainsString(
			'which on an update clears it',
			$description,
			'api-create carries the update-only clearing clause — it belongs on api-update',
		);
	}

	/**
	 * The read door's own parameter states the one sí/no rule the writes read
	 * (#89): the yes spellings narrow, the no spellings and empty do not,
	 * and a value the rule cannot read is a 400.
	 */
	public function testTheIndexRenalAjusteStatesTheOneFlagRule(): void {
		$description = '';
		foreach ($this->operation('api-index')['parameters'] ?? [] as $parameter) {
			if (($parameter['name'] ?? null) === 'renal_ajuste') {
				$description = (string)($parameter['description'] ?? '');
			}
		}
		self::assertNotSame('', $description, 'renal_ajuste has no description in the spec');

		self::assertStringContainsString('`1`, `true` or `sí` to keep only renal-adjusted rows', $description, "the yes spellings are the writes' own");
		self::assertStringContainsString('`0`, `false`, `no` or empty to not narrow', $description, "the no spellings are the writes' own");
	}

	public static function provideUpdatePayloadRules(): array {
		return [
			'absent key' => ['an unsent key leaves its field alone', 'the absent-key rule'],
			'bare list key clears' => ['a list key sent bare (`ges=`, `restricciones=`, `abastece=`) clears that list', 'the bare list key clearing that list'],
			'list encoding' => ['repeated `ges[]=…` keys', 'the list encoding'],
			'list refusal' => ['any other single value for a list key is refused with 422', 'the 422 for any other single value for a list key'],
			'flags yes' => ['`trazador` and `riesgoColinergicoAm` read `true`, `1` or `sí` as yes', "the flags' yes spellings"],
			'flags no' => ['`false`, `0`, `no` or empty as no', "the flags' no spellings"],
		];
	}
}
