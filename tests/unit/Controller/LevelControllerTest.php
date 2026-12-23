<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Farmacia\Tests\Unit\Controller;

use OCA\Farmacia\Controller\LevelController;
use OCA\Farmacia\Exception\InvalidVocabularyException;
use OCA\Farmacia\Service\VocabularyService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** What the level routes make of an absent, non-string or non-numeric field, and of a refusal. */
final class LevelControllerTest extends TestCase {
	private VocabularyService&MockObject $vocabulary;

	protected function setUp(): void {
		$this->vocabulary = $this->createMock(VocabularyService::class);
	}

	/** @return array<string, array{array<string, mixed>, list<mixed>}> request params, arguments after the id */
	public static function updateProvider(): array {
		return [
			'only a label' => [['label' => 'Nuevo'], ['Nuevo', null, 0]],
			'only a colour' => [['colour' => 'red'], [null, 'red', 0]],
			'only a move' => [['move' => '-1'], [null, null, -1]],
			'a label that is no string' => [['label' => ['x']], ['', null, 0]],
			'a colour that is no string' => [['colour' => ['x']], [null, '', 0]],
			'a move that is no number' => [['move' => 'abc'], [null, null, 0]],
		];
	}

	/**
	 * @dataProvider updateProvider
	 * @param array<string, mixed> $params
	 * @param list<mixed> $arguments
	 */
	public function testAnUpdatePassesOnWhatWasSent(array $params, array $arguments): void {
		$this->vocabulary->expects($this->once())->method('updateBreastfeedingLevel')
			->with(...array_map($this->identicalTo(...), [7, ...$arguments]));

		$this->controller($params)->update(7);
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function namelessProvider(): array {
		return [
			'no label' => [[]],
			'a label that is no string' => [['label' => ['x']]],
		];
	}

	/**
	 * @dataProvider namelessProvider
	 * @param array<string, mixed> $params
	 */
	public function testACreateWithoutATextLabelSendsABlankName(array $params): void {
		$this->vocabulary->expects($this->once())->method('addBreastfeedingLevel')->with($this->identicalTo(''));

		$this->controller($params)->create();
	}

	public function testARefusalAnswers422WithItsSentence(): void {
		$this->vocabulary->method('updateBreastfeedingLevel')
			->willThrowException(new InvalidVocabularyException('Ya existe un nivel con ese nombre.'));

		$response = $this->controller([])->update(7);

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame(['message' => 'Ya existe un nivel con ese nombre.'], $response->getData());
	}

	/** @param array<string, mixed> $params */
	private function controller(array $params): LevelController {
		$request = $this->createStub(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key): mixed => $params[$key] ?? null);

		return new LevelController($request, $this->vocabulary);
	}
}
