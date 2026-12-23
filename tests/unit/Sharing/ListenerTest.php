<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Deck\Sharing;

use OCA\Deck\Service\ConfigService;
use OCA\Files_Sharing\Event\ShareMountedEvent;
use OCA\Files_Sharing\SharedMount;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Config\IMountProviderCollection;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;
use OCP\IUser;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ListenerTest extends TestCase {
	private ConfigService $configService;
	private IMountManager $mountManager;
	private IMountProviderCollection $mountProviderCollection;
	private IUserMountCache $userMountCache;
	private DeckShareProvider $deckShareProvider;
	private Listener $listener;

	public function setUp(): void {
		parent::setUp();
		$this->configService = $this->createMock(ConfigService::class);
		$this->mountManager = $this->createMock(IMountManager::class);
		$this->mountProviderCollection = $this->createMock(IMountProviderCollection::class);
		$this->userMountCache = $this->createMock(IUserMountCache::class);
		$this->deckShareProvider = $this->createMock(DeckShareProvider::class);
		$this->listener = new Listener(
			$this->configService,
			$this->mountManager,
			$this->mountProviderCollection,
			$this->userMountCache,
			$this->deckShareProvider,
			$this->createMock(LoggerInterface::class),
		);
	}

	private function getEvent(string $target, int $shareType = IShare::TYPE_DECK): array {
		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn($shareType);
		$share->method('getTarget')->willReturn($target);
		$share->method('getNodeId')->willReturn(42);
		$share->method('getId')->willReturn('7');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');

		$mount = $this->createMock(SharedMount::class);
		$mount->method('getShare')->willReturn($share);
		$mount->method('getUser')->willReturn($user);
		$mount->method('getGroupedShares')->willReturn([]);

		$event = $this->createMock(ShareMountedEvent::class);
		$event->method('getMount')->willReturn($mount);

		return [$event, $share, $mount];
	}

	private function getStorage(): array {
		$cache = $this->createMock(ICache::class);
		$storage = $this->createMock(IStorage::class);
		$storage->method('getCache')->willReturn($cache);
		$homeMount = $this->createMock(IMountPoint::class);
		$homeMount->method('getStorage')->willReturn($storage);
		$this->mountManager->method('getAll')->willReturn(['/user1/' => $homeMount]);
		$this->configService->method('getAttachmentFolder')->willReturn('/Deck');
		return [$storage, $cache];
	}

	public function testSkipsSharesWithoutPlaceholderTarget(): void {
		[$event, $share] = $this->getEvent('/Deck/file.txt');
		$share->expects($this->never())->method('setTarget');
		$this->listener->resolveMountPoint($event);
	}

	public function testSkipsNonDeckShares(): void {
		[$event, $share] = $this->getEvent('/{DECK_PLACEHOLDER}/file.txt', IShare::TYPE_USER);
		$share->expects($this->never())->method('setTarget');
		$this->listener->resolveMountPoint($event);
	}

	public function testResolvesTargetAndCreatesAttachmentFolder(): void {
		[$event, $share, $mount] = $this->getEvent('/{DECK_PLACEHOLDER}/board.txt');
		[$storage, $cache] = $this->getStorage();

		$cache->method('get')->willReturn(false);
		$cache->method('inCache')->willReturn(false);
		$this->userMountCache->method('getMountAtPath')->willReturn(null);

		$storage->expects($this->once())->method('mkdir')->with('files/Deck')->willReturn(true);
		$share->expects($this->once())->method('setTarget')->with('/Deck/board.txt');
		$mount->method('getMountPoint')->willReturnOnConsecutiveCalls(
			'/user1/files/{DECK_PLACEHOLDER}/board.txt/',
			'/user1/files/Deck/board.txt/'
		);
		$mount->expects($this->once())->method('setMountPoint')->with('/user1/files/Deck/board.txt/');
		$this->userMountCache->expects($this->once())->method('removeMount');

		$this->listener->resolveMountPoint($event);
	}

	public function testKeepsPlaceholderSequenceInsideFileName(): void {
		[$event, $share] = $this->getEvent('/{DECK_PLACEHOLDER}/{DECK_PLACEHOLDER}.png');
		[$storage, $cache] = $this->getStorage();

		$cache->method('get')->willReturn(false);
		$cache->method('inCache')->willReturn(false);
		$this->userMountCache->method('getMountAtPath')->willReturn(null);
		$storage->method('is_dir')->willReturn(true);

		// Only the leading placeholder is a mount point; the file name keeps its literal name
		$share->expects($this->once())->method('setTarget')->with('/Deck/{DECK_PLACEHOLDER}.png');

		$this->listener->resolveMountPoint($event);
	}

	public function testUsesSiblingFolderWhenFileOccupiesAttachmentFolder(): void {
		[$event, $share] = $this->getEvent('/{DECK_PLACEHOLDER}/file.txt');
		[$storage, $cache] = $this->getStorage();

		$fileEntry = $this->createMock(ICacheEntry::class);
		$fileEntry->method('getMimeType')->willReturn('text/plain');
		$cache->method('get')->willReturnMap([
			['files/Deck', $fileEntry],
			['files/Deck (2)', false],
		]);
		$cache->method('inCache')->willReturn(false);
		$this->userMountCache->method('getMountAtPath')->willReturn(null);

		$storage->expects($this->once())->method('mkdir')->with('files/Deck (2)')->willReturn(true);
		$share->expects($this->once())->method('setTarget')->with('/Deck (2)/file.txt');

		$this->listener->resolveMountPoint($event);
	}

	public function testKeepsPlaceholderTargetWhenFolderCannotBeCreated(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$listener = new Listener(
			$this->configService,
			$this->mountManager,
			$this->mountProviderCollection,
			$this->userMountCache,
			$this->deckShareProvider,
			$logger,
		);
		[$event, $share] = $this->getEvent('/{DECK_PLACEHOLDER}/file.txt');
		[$storage, $cache] = $this->getStorage();

		$cache->method('get')->willReturn(false);
		$storage->method('is_dir')->willReturn(false);
		$storage->method('mkdir')->willReturn(false);

		$share->expects($this->never())->method('setTarget');
		$logger->expects($this->once())->method('warning');

		$listener->resolveMountPoint($event);
	}
}
