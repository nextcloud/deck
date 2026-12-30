<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Service;

use OCA\Deck\Db\Assignment;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\FederatedUser;
use OCA\Deck\Db\User;
use OCA\Deck\Federation\DeckFederationProxy;
use OCA\Deck\Sharing\DeckShareProvider;
use OCA\Deck\Sharing\RemoteShareHelper;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IResponse;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ExternalBoardServiceTest extends TestCase {
	private IUserManager|MockObject $userManager;
	private ICloudIdManager|MockObject $cloudIdManager;
	private DeckFederationProxy|MockObject $proxy;
	private ConfigService|MockObject $configService;
	private PermissionService|MockObject $permissionService;
	private \OCA\Deck\Db\BoardMapper|MockObject $boardMapper;
	private IURLGenerator|MockObject $urlGenerator;
	private DeckShareProvider|MockObject $deckShareProvider;
	private RemoteShareHelper|MockObject $remoteShareHelper;
	private FilesAppService|MockObject $filesAppService;
	private ExternalBoardService $service;

	public function setUp(): void {
		parent::setUp();
		$this->userManager = $this->createMock(IUserManager::class);
		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
		$this->proxy = $this->createMock(DeckFederationProxy::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->boardMapper = $this->createMock(\OCA\Deck\Db\BoardMapper::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->deckShareProvider = $this->createMock(DeckShareProvider::class);
		$this->remoteShareHelper = $this->createMock(RemoteShareHelper::class);
		$this->filesAppService = $this->createMock(FilesAppService::class);

		$this->service = new ExternalBoardService(
			$this->userManager,
			$this->cloudIdManager,
			$this->proxy,
			$this->configService,
			$this->permissionService,
			$this->boardMapper,
			$this->urlGenerator,
			$this->deckShareProvider,
			$this->remoteShareHelper,
			$this->filesAppService,
			'participant'
		);
	}

	public function testLocalizeRemoteUserReturnsNullForMissingUid(): void {
		$board = new Board();
		$this->assertNull($this->service->localizeRemoteUser($board, ['uid' => '']));
	}

	public function testLocalizeRemoteUserReturnsLocalUserForLocalCloudId(): void {
		$cloudId = $this->createCloudId('local-user@local.example', 'https://local.example', 'local-user');
		$this->cloudIdManager->expects($this->once())
			->method('isValidCloudId')
			->with('local-user@local.example')
			->willReturn(true);
		$this->cloudIdManager->expects($this->exactly(2))
			->method('resolveCloudId')
			->with('local-user@local.example')
			->willReturn($cloudId);
		$this->urlGenerator->expects($this->once())
			->method('getBaseUrl')
			->willReturn('https://local.example');

		$result = $this->service->localizeRemoteUser(new Board(), ['uid' => 'local-user@local.example']);
		$this->assertInstanceOf(User::class, $result);
		$this->assertSame('local-user', $result->getUID());
	}

	public function testLocalizeRemoteUserReturnsFederatedUserForRemoteCloudId(): void {
		$cloudId = $this->createCloudId('alice@https://remote.example', 'https://remote.example', 'alice');
		$this->cloudIdManager->expects($this->once())
			->method('isValidCloudId')
			->with('alice@https://remote.example')
			->willReturn(true);
		$this->cloudIdManager->expects($this->exactly(2))
			->method('resolveCloudId')
			->with('alice@https://remote.example')
			->willReturn($cloudId);
		$this->urlGenerator->expects($this->once())
			->method('getBaseUrl')
			->willReturn('https://local.example');

		$result = $this->service->localizeRemoteUser(new Board(), ['uid' => 'alice@https://remote.example']);
		$this->assertInstanceOf(FederatedUser::class, $result);
		$this->assertSame('alice@https://remote.example', $result->getCloudId()->getId());
	}

	public function testLocalizeRemoteUserBuildsFederatedUserForRemoteUid(): void {
		$ownerCloudId = $this->createCloudId('owner@https://remote.example', 'https://remote.example', 'owner');
		$localizedCloudId = $this->createCloudId('external-user@https://remote.example', 'https://remote.example', 'external-user');
		$board = new Board();
		$board->setOwner('owner@https://remote.example');
		$board->resolveRelation('owner', static fn () => new FederatedUser($ownerCloudId));
		$this->cloudIdManager->expects($this->once())
			->method('isValidCloudId')
			->with('external-user')
			->willReturn(false);
		$this->cloudIdManager->expects($this->once())
			->method('getCloudId')
			->with('external-user', 'https://remote.example')
			->willReturn($localizedCloudId);

		$result = $this->service->localizeRemoteUser($board, ['uid' => 'external-user']);
		$this->assertInstanceOf(FederatedUser::class, $result);
		$this->assertSame('external-user@https://remote.example', $result->getCloudId()->getId());
	}

	public function testAssignUserOnRemoteMapsLocalUserAsRemoteAssignmentType(): void {
		$board = $this->createRemoteBoard();
		$ownerCloudId = $this->createCloudId('owner@https://remote.example', 'https://remote.example', 'owner');
		$localCloudId = $this->createCloudId('local-user@local.example', 'https://local.example', 'local-user');
		$returnedParticipant = $this->createCloudId('assignee@https://remote.example', 'https://remote.example', 'assignee');
		$response = $this->createMock(IResponse::class);

		$this->configService->expects($this->once())->method('ensureFederationEnabled');
		$this->cloudIdManager->expects($this->exactly(3))
			->method('resolveCloudId')
			->withConsecutive(['owner@https://remote.example'], ['assignee@https://remote.example'], ['assignee@https://remote.example'])
			->willReturnOnConsecutiveCalls($ownerCloudId, $returnedParticipant, $returnedParticipant);
		$this->cloudIdManager->expects($this->exactly(2))
			->method('isValidCloudId')
			->withConsecutive(['local-user'], ['assignee@https://remote.example'])
			->willReturnOnConsecutiveCalls(false, true);
		$this->cloudIdManager->expects($this->once())
			->method('getCloudId')
			->with('local-user', null)
			->willReturn($localCloudId);
		$this->proxy->expects($this->once())
			->method('post')
			->with(
				'owner@https://remote.example',
				'shared-token',
				'https://remote.example/ocs/v2.php/apps/deck/api/v1.0/cards/23/assign',
				['userId' => 'local-user@local.example', 'type' => Assignment::TYPE_REMOTE, 'boardId' => 99]
			)
			->willReturn($response);
		$this->proxy->expects($this->once())
			->method('getOcsData')
			->with($response)
			->willReturn(['participant' => ['uid' => 'assignee@https://remote.example']]);
		$this->urlGenerator->expects($this->once())
			->method('getBaseUrl')
			->willReturn('https://local.example');

		$result = $this->service->assignUserOnRemote($board, 23, 'local-user');
		$this->assertInstanceOf(FederatedUser::class, $result['participant']);
		$this->assertSame('assignee@https://remote.example', $result['participant']->getCloudId()->getId());
	}

	public function testUnAssignUserOnRemoteMapsCloudIdFromOwnerRemoteAsLocalUserType(): void {
		$board = $this->createRemoteBoard();
		$ownerCloudId = $this->createCloudId('owner@https://remote.example', 'https://remote.example', 'owner');
		$userCloudId = $this->createCloudId('alice@https://remote.example', 'https://remote.example', 'alice');
		$response = $this->createMock(IResponse::class);

		$this->configService->expects($this->once())->method('ensureFederationEnabled');
		$this->cloudIdManager->expects($this->exactly(2))
			->method('resolveCloudId')
			->withConsecutive(['owner@https://remote.example'], ['alice@https://remote.example'])
			->willReturnOnConsecutiveCalls($ownerCloudId, $userCloudId);
		$this->cloudIdManager->expects($this->once())
			->method('isValidCloudId')
			->with('alice@https://remote.example')
			->willReturn(true);
		$this->proxy->expects($this->once())
			->method('put')
			->with(
				'owner@https://remote.example',
				'shared-token',
				'https://remote.example/ocs/v2.php/apps/deck/api/v1.0/cards/11/unassign',
				['userId' => 'alice', 'type' => Assignment::TYPE_USER, 'boardId' => 99]
			)
			->willReturn($response);
		$this->proxy->expects($this->once())
			->method('getOcsData')
			->with($response)
			->willReturn(['ok' => true]);

		$result = $this->service->unAssignUserOnRemote($board, 11, 'alice@https://remote.example');
		$this->assertSame(['ok' => true], $result);
	}

	public function testGetExternalBoardFromRemoteUpdatesLocalBoardData(): void {
		$board = $this->createRemoteBoard();
		$board->setTitle('Old title');
		$board->setColor('000000');
		$board->setArchived(false);

		$participantCloudId = $this->createCloudId('participant@local.example', 'https://local.example', 'participant');
		$ownerCloudId = $this->createCloudId('owner@https://remote.example', 'https://remote.example', 'owner');
		$remoteBoard = [
			'title' => 'New title',
			'color' => 'FF0000',
			'archived' => true,
			'stacks' => [],
			'users' => [],
		];
		$response = $this->createMock(IResponse::class);

		$this->configService->expects($this->once())->method('ensureFederationEnabled');
		$this->cloudIdManager->expects($this->once())
			->method('getCloudId')
			->with('participant', null)
			->willReturn($participantCloudId);
		$this->cloudIdManager->expects($this->once())
			->method('resolveCloudId')
			->with('owner@https://remote.example')
			->willReturn($ownerCloudId);
		$this->proxy->expects($this->once())
			->method('get')
			->with(
				'participant@local.example',
				'shared-token',
				'https://remote.example/ocs/v2.php/apps/deck/api/v1.0/board/99'
			)
			->willReturn($response);
		$this->proxy->expects($this->once())
			->method('getOCSData')
			->with($response)
			->willReturn($remoteBoard);
		$this->boardMapper->expects($this->once())->method('update')->with($board);

		$response = $this->service->getExternalBoardFromRemote($board);
		$this->assertSame('New title', $board->getTitle());
		$this->assertSame('FF0000', $board->getColor());
		$this->assertTrue($board->isArchived());
		$this->assertIsArray($response->getData());
		$this->assertSame($board->getId(), $response->getData()['id']);
	}

	private function createRemoteBoard(): Board {
		$board = new Board();
		$board->setId(10);
		$board->setShareToken('shared-token');
		$board->setOwner('owner@https://remote.example');
		$board->setExternalId(99);
		$board->setAcl([]);
		$board->setPermissions([]);
		return $board;
	}

	private function createCloudId(string $id, string $remote, string $user): ICloudId {
		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getId')->willReturn($id);
		$cloudId->method('getRemote')->willReturn($remote);
		$cloudId->method('getUser')->willReturn($user);
		return $cloudId;
	}
}
