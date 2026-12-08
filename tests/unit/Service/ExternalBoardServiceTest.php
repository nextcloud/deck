<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Service;

use OCA\Deck\Db\Board;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Federation\DeckFederationProxy;
use OCA\Deck\Model\OptionalNullableValue;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IResponse;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ExternalBoardServiceTest extends TestCase {
	private DeckFederationProxy&MockObject $proxy;
	private Board&MockObject $board;
	private ExternalBoardService $service;
	private array $remoteParams = [];

	public function setUp(): void {
		parent::setUp();

		$this->proxy = $this->createMock(DeckFederationProxy::class);
		$response = $this->createMock(IResponse::class);
		$this->proxy->method('put')->willReturnCallback(function (string $userId, string $token, string $url, array $params) use ($response) {
			$this->remoteParams[] = $params;
			return $response;
		});
		$this->proxy->method('getOcsData')->willReturn([]);

		$participantCloudId = $this->createMock(ICloudId::class);
		$participantCloudId->method('getId')->willReturn('participant@cloud.example');
		$ownerCloudId = $this->createMock(ICloudId::class);
		$ownerCloudId->method('getRemote')->willReturn('https://owner.example');
		$cloudIdManager = $this->createMock(ICloudIdManager::class);
		$cloudIdManager->method('getCloudId')->willReturn($participantCloudId);
		$cloudIdManager->method('resolveCloudId')->willReturn($ownerCloudId);

		$this->board = $this->createMock(Board::class);
		$this->board->method('getId')->willReturn(5);
		$this->board->method('getExternalId')->willReturn(50);
		$this->board->method('getShareToken')->willReturn('share-token');
		$this->board->method('getOwner')->willReturn('owner@cloud.example');

		$this->service = new ExternalBoardService(
			$this->createMock(IUserManager::class),
			$cloudIdManager,
			$this->proxy,
			$this->createMock(ConfigService::class),
			$this->createMock(BoardService::class),
			$this->createMock(PermissionService::class),
			$this->createMock(BoardMapper::class),
			$this->createMock(IURLGenerator::class),
			'participant',
		);
	}

	public function testUpdateCardOnRemoteDistinguishesOmittedAndExplicitNullDone(): void {
		$this->updateCard();
		$this->updateCard(new OptionalNullableValue(false));
		$this->updateCard(new OptionalNullableValue(null));

		$this->assertArrayNotHasKey('done', $this->remoteParams[0]);
		$this->assertFalse($this->remoteParams[1]['done']);
		$this->assertArrayHasKey('done', $this->remoteParams[2]);
		$this->assertNull($this->remoteParams[2]['done']);
	}

	private function updateCard(?OptionalNullableValue $done = null): void {
		$this->service->updateCardOnRemote(
			localBoard: $this->board,
			cardId: 42,
			title: 'Updated title',
			stackId: 7,
			type: 'plain',
			owner: 'owner',
			done: $done,
		);
	}
}
