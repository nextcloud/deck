<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Controller;

use OCA\Deck\Db\Card;
use OCA\Deck\Model\OptionalNullableValue;
use OCA\Deck\Service\AssignmentService;
use OCA\Deck\Service\BoardService;
use OCA\Deck\Service\CardService;
use OCA\Deck\Service\ExternalBoardService;
use OCA\Deck\Service\StackService;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CardOcsControllerTest extends TestCase {
	private IRequest&MockObject $request;
	private CardService&MockObject $cardService;
	private CardOcsController $controller;

	public function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->cardService = $this->createMock(CardService::class);
		$this->controller = new CardOcsController(
			'deck',
			$this->request,
			$this->cardService,
			$this->createMock(AssignmentService::class),
			$this->createMock(StackService::class),
			$this->createMock(BoardService::class),
			$this->createMock(ExternalBoardService::class),
			'admin',
		);
	}

	private function expectDoneAndColor(?OptionalNullableValue $done, ?OptionalNullableValue $color): void {
		$this->cardService->expects($this->once())
			->method('update')
			->with(1, 'Title', 2, 'plain', 'admin', null, 0, null, null, null, $done, null, $color)
			->willReturn(new Card());
	}

	public function testUpdateLeavesOutDoneAndColor(): void {
		$this->request->method('getParams')->willReturn([]);
		$this->expectDoneAndColor(null, null);

		$this->controller->update(1, 'Title', 2, 'plain', 0, null, null, null);
	}

	public function testUpdatePassesNullDoneAndColor(): void {
		$this->request->method('getParams')->willReturn(['done' => null, 'color' => null]);
		$this->expectDoneAndColor(new OptionalNullableValue(null), new OptionalNullableValue(null));

		$this->controller->update(1, 'Title', 2, 'plain', 0, null, null, null, done: null, color: null);
	}

	public function testUpdatePassesDoneAndColor(): void {
		$this->request->method('getParams')->willReturn(['done' => '2026-01-02T03:04:05+00:00', 'color' => 'ff0000']);
		$this->expectDoneAndColor(new OptionalNullableValue('2026-01-02T03:04:05+00:00'), new OptionalNullableValue('ff0000'));

		$this->controller->update(1, 'Title', 2, 'plain', 0, null, null, null, done: '2026-01-02T03:04:05+00:00', color: 'ff0000');
	}
}
