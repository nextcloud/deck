<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Service;

use OCA\Deck\BadRequestException;
use OCA\Deck\Db\Acl;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\Db\CardWatcher;
use OCA\Deck\Db\CardWatcherMapper;
use OCA\Deck\Db\ChangeHelper;
use OCA\Deck\Db\FederatedUser;
use OCA\Deck\Db\User;
use OCA\Deck\NoPermissionException;
use OCA\Deck\NotFoundException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CardWatcherServiceTest extends TestCase {
	private PermissionService&MockObject $permissionService;
	private CardMapper&MockObject $cardMapper;
	private CardWatcherMapper&MockObject $watcherMapper;
	private ChangeHelper&MockObject $changeHelper;
	private IEventDispatcher&MockObject $eventDispatcher;
	private IUserManager&MockObject $userManager;
	private ITimeFactory&MockObject $timeFactory;
	private CardWatcherService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->cardMapper = $this->createMock(CardMapper::class);
		$this->watcherMapper = $this->createMock(CardWatcherMapper::class);
		$this->changeHelper = $this->createMock(ChangeHelper::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->timeFactory->method('getTime')->willReturn(1234);
		$this->cardMapper->method('find')->willReturn(new Card());
		$this->service = new CardWatcherService(
			$this->permissionService,
			$this->cardMapper,
			$this->watcherMapper,
			$this->changeHelper,
			$this->eventDispatcher,
			$this->userManager,
			$this->timeFactory,
			'admin',
		);
	}

	private function mockBoardUsers(array $userIds): void {
		$users = [];
		foreach ($userIds as $userId) {
			$users[$userId] = new User($userId, $this->userManager);
		}
		$users['remote@example.com'] = $this->createMock(FederatedUser::class);
		$this->cardMapper->method('findBoardId')->willReturn(42);
		$this->permissionService->method('findUsers')->with(42)->willReturn($users);
	}

	private function createWatcher(string $userId, int $cardId = 1): CardWatcher {
		$watcher = new CardWatcher();
		$watcher->setCardId($cardId);
		$watcher->setUserId($userId);
		return $watcher;
	}

	public function testAddSelfRequiresReadPermission(): void {
		$this->mockBoardUsers(['admin']);
		$this->permissionService->expects($this->once())
			->method('checkPermission')
			->with($this->cardMapper, 1, Acl::PERMISSION_READ);
		$this->watcherMapper->method('findWatcher')->willReturn(null);
		$this->watcherMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (CardWatcher $w) => $w->getCardId() === 1 && $w->getUserId() === 'admin' && $w->getCreatedAt() === 1234));
		$this->watcherMapper->method('findByCard')->willReturn([$this->createWatcher('admin')]);

		$result = $this->service->addWatcher(1, 'admin');
		$this->assertCount(1, $result);
		$this->assertSame('admin', $result[0]->getUID());
	}

	public function testAddOtherRequiresEditPermission(): void {
		$this->permissionService->expects($this->once())
			->method('checkPermission')
			->with($this->cardMapper, 1, Acl::PERMISSION_EDIT)
			->willThrowException(new NoPermissionException('denied'));
		$this->watcherMapper->expects($this->never())->method('insert');

		$this->expectException(NoPermissionException::class);
		$this->service->addWatcher(1, 'userB');
	}

	public function testAddUserNotOnBoard(): void {
		$this->mockBoardUsers(['admin']);
		$this->watcherMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestException::class);
		$this->service->addWatcher(1, 'outsider');
	}

	public function testAddRemoteUserIsRejected(): void {
		$this->mockBoardUsers(['admin']);
		$this->watcherMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestException::class);
		$this->service->addWatcher(1, 'remote@example.com');
	}

	public function testAddExistingWatcherIsIdempotent(): void {
		$this->mockBoardUsers(['admin', 'userB']);
		$this->watcherMapper->method('findWatcher')->willReturn($this->createWatcher('userB'));
		$this->watcherMapper->expects($this->never())->method('insert');
		$this->changeHelper->expects($this->never())->method('cardChanged');
		$this->watcherMapper->method('findByCard')->willReturn([$this->createWatcher('userB')]);

		$this->assertCount(1, $this->service->addWatcher(1, 'userB'));
	}

	public function testRemoveWatcher(): void {
		$watcher = $this->createWatcher('admin');
		$this->watcherMapper->method('findWatcher')->with(1, 'admin')->willReturn($watcher);
		$this->watcherMapper->expects($this->once())->method('delete')->with($watcher);
		$this->watcherMapper->method('findByCard')->willReturn([]);
		$this->changeHelper->expects($this->once())->method('cardChanged')->with(1, false);

		$this->assertSame([], $this->service->removeWatcher(1, 'admin'));
	}

	public function testRemoveMissingWatcher(): void {
		$this->watcherMapper->method('findWatcher')->willReturn(null);

		$this->expectException(NotFoundException::class);
		$this->service->removeWatcher(1, 'admin');
	}

	public function testCleanupBoardAccess(): void {
		$this->mockBoardUsers(['admin']);
		$stale = $this->createWatcher('gone');
		$this->watcherMapper->method('findByBoard')->with(42)->willReturn([
			$this->createWatcher('admin'),
			$stale,
		]);
		$this->watcherMapper->expects($this->once())->method('delete')->with($stale);

		$this->service->cleanupBoardAccess(42);
	}
}
