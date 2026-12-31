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
use OCP\Files\Cache\IUpdater;
use OCP\Files\Config\ICachedMountInfo;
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
	private const SHARE_MOUNT_PROVIDER = 'OCA\\Files_Sharing\\MountProvider';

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

	private function createNodeCacheEntry(): ICacheEntry {
		$entry = $this->createMock(ICacheEntry::class);
		$entry->method('getId')->willReturn(42);
		$entry->method('getStorageId')->willReturn(1);
		$entry->method('getPath')->willReturn('files/file.txt');
		return $entry;
	}

	private function getShare(string $target, int $shareType, ?ICacheEntry $nodeCacheEntry, string $id = '7'): IShare {
		$share = $this->createMock(IShare::class);
		$currentTarget = $target;
		$share->method('getShareType')->willReturn($shareType);
		$share->method('getTarget')->willReturnCallback(static function () use (&$currentTarget): string {
			return $currentTarget;
		});
		$share->method('setTarget')->willReturnCallback(static function (string $newTarget) use (&$currentTarget, $share): IShare {
			$currentTarget = $newTarget;
			return $share;
		});
		$share->method('getNodeId')->willReturn(42);
		$share->method('getId')->willReturn($id);
		$share->method('getNodeCacheEntry')->willReturn($nodeCacheEntry);
		return $share;
	}

	private function getEvent(
		string $target,
		int $shareType = IShare::TYPE_DECK,
		array $groupedShares = [],
		?ICacheEntry $nodeCacheEntry = null,
	): array {
		$nodeCacheEntry ??= $this->createNodeCacheEntry();
		$share = $this->getShare($target, $shareType, $nodeCacheEntry);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');

		$mountPoint = '/user1/files' . $target . '/';
		$mount = $this->createMock(SharedMount::class);
		$mount->method('getShare')->willReturn($share);
		$mount->method('getUser')->willReturn($user);
		$mount->method('getGroupedShares')->willReturn($groupedShares);
		$mount->method('getMountProvider')->willReturn(self::SHARE_MOUNT_PROVIDER);
		$mount->method('getMountPoint')->willReturnCallback(static function () use (&$mountPoint): string {
			return $mountPoint;
		});
		$mount->method('setMountPoint')->willReturnCallback(static function (string $newMountPoint) use (&$mountPoint): void {
			$mountPoint = $newMountPoint;
		});

		$event = $this->createMock(ShareMountedEvent::class);
		$event->method('getMount')->willReturn($mount);

		return [$event, $share, $mount, $user];
	}

	private function getStorage(): array {
		$cache = $this->createMock(ICache::class);
		$updater = $this->createMock(IUpdater::class);
		$storage = $this->createMock(IStorage::class);
		$storage->method('getCache')->willReturn($cache);
		$storage->method('getUpdater')->willReturn($updater);
		$homeMount = $this->createMock(IMountPoint::class);
		$homeMount->method('getStorage')->willReturn($storage);
		$this->mountManager->method('getAll')->willReturn(['/user1/' => $homeMount]);
		$this->configService->method('getAttachmentFolder')->willReturn('/Deck');
		return [$storage, $cache, $updater];
	}

	public function testSkipsSharesWithoutPlaceholderTarget(): void {
		[$event, $share] = $this->getEvent('/Deck/file.txt');

		$this->listener->resolveMountPoint($event);

		$this->assertSame('/Deck/file.txt', $share->getTarget());
	}

	public function testSkipsNonDeckShares(): void {
		[$event, $share] = $this->getEvent('/{DECK_PLACEHOLDER}/file.txt', IShare::TYPE_USER);

		$this->listener->resolveMountPoint($event);

		$this->assertSame('/{DECK_PLACEHOLDER}/file.txt', $share->getTarget());
	}

	public function testResolvesTargetAndCreatesAttachmentFolder(): void {
		[$event, $share, $mount] = $this->getEvent('/{DECK_PLACEHOLDER}/board.txt');
		[$storage, $cache, $updater] = $this->getStorage();

		$cache->method('get')->willReturn(false);
		$cache->method('inCache')->willReturn(false);
		$this->userMountCache->method('getMountAtPath')->willReturn(null);
		$storage->method('is_dir')->willReturn(false);

		$storage->expects($this->once())->method('mkdir')->with('files/Deck')->willReturn(true);
		$updater->expects($this->once())->method('update')->with('files/Deck');

		$this->listener->resolveMountPoint($event);

		$this->assertSame('/Deck/board.txt', $share->getTarget());
		$this->assertSame('/user1/files/Deck/board.txt/', $mount->getMountPoint());
	}

	public function testKeepsPlaceholderSequenceInsideFileName(): void {
		[$event, $share] = $this->getEvent('/{DECK_PLACEHOLDER}/{DECK_PLACEHOLDER}.png');
		[$storage, $cache] = $this->getStorage();

		$cache->method('get')->willReturn(false);
		$cache->method('inCache')->willReturn(false);
		$this->userMountCache->method('getMountAtPath')->willReturn(null);
		$storage->method('is_dir')->willReturn(true);

		$this->listener->resolveMountPoint($event);

		// Only the leading placeholder is a mount point; the file name keeps its literal name
		$this->assertSame('/Deck/{DECK_PLACEHOLDER}.png', $share->getTarget());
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

		$this->listener->resolveMountPoint($event);

		$this->assertSame('/Deck (2)/file.txt', $share->getTarget());
	}

	public function testUsesUniqueFileNameWhenTargetExistsInCache(): void {
		[$event, $share] = $this->getEvent('/{DECK_PLACEHOLDER}/file.txt');
		[$storage, $cache] = $this->getStorage();

		$cache->method('get')->willReturn(false);
		$cache->method('inCache')->willReturnMap([
			['files/Deck', true],
			['files/Deck/file.txt', true],
			['files/Deck/file (2).txt', false],
		]);
		$this->userMountCache->method('getMountAtPath')->willReturn(null);
		$storage->method('is_dir')->willReturn(true);

		$this->listener->resolveMountPoint($event);

		$this->assertSame('/Deck/file (2).txt', $share->getTarget());
	}

	public function testSameNodeMountFromAnotherProviderIsAConflict(): void {
		[$event, $share, $mount, $user] = $this->getEvent('/{DECK_PLACEHOLDER}/file.txt');
		[$storage, $cache] = $this->getStorage();

		$cache->method('get')->willReturn(false);
		$cache->method('inCache')->willReturn(false);
		$storage->method('is_dir')->willReturn(true);

		$conflictingMount = $this->createMock(ICachedMountInfo::class);
		$conflictingMount->method('getRootId')->willReturn(42);
		$conflictingMount->method('getMountProvider')->willReturn('OCA\\GroupFolders\\MountProvider');
		$this->userMountCache->method('getMountAtPath')->willReturnCallback(
			static function (IUser $mountUser, string $path) use ($user, $conflictingMount): ?ICachedMountInfo {
				if ($mountUser !== $user || $path !== '/user1/files/Deck/file.txt/') {
					return null;
				}
				return $conflictingMount;
			}
		);

		$this->listener->resolveMountPoint($event);

		$this->assertSame('/Deck/file (2).txt', $share->getTarget());
	}

	public function testSameNodeMountFromShareProviderIsNotAConflict(): void {
		[$event, $share, $mount, $user] = $this->getEvent('/{DECK_PLACEHOLDER}/file.txt');
		[$storage, $cache] = $this->getStorage();

		$cache->method('get')->willReturn(false);
		$cache->method('inCache')->willReturn(false);
		$storage->method('is_dir')->willReturn(true);

		$shareMount = $this->createMock(ICachedMountInfo::class);
		$shareMount->method('getRootId')->willReturn(42);
		$shareMount->method('getMountProvider')->willReturn(self::SHARE_MOUNT_PROVIDER);
		$this->userMountCache->method('getMountAtPath')->willReturn($shareMount);

		$this->listener->resolveMountPoint($event);

		$this->assertSame('/Deck/file.txt', $share->getTarget());
	}

	public function testMovesGroupedShareAndReplacesMountCacheEntry(): void {
		$nodeCacheEntry = $this->createNodeCacheEntry();
		$groupedShare = $this->getShare('/{DECK_PLACEHOLDER}/file.txt', IShare::TYPE_DECK, $nodeCacheEntry, '8');
		[$event, $share, $mount, $user] = $this->getEvent(
			'/{DECK_PLACEHOLDER}/file.txt',
			IShare::TYPE_DECK,
			[$groupedShare],
			$nodeCacheEntry,
		);
		[$storage, $cache] = $this->getStorage();

		$cache->method('get')->willReturn(false);
		$cache->method('inCache')->willReturnMap([
			['files/Deck', true],
			['files/Deck/file.txt', false],
		]);
		$this->userMountCache->method('getMountAtPath')->willReturn(null);
		$storage->method('is_dir')->willReturn(true);

		$this->deckShareProvider->expects($this->once())
			->method('move')
			->with(
				$this->callback(static fn (IShare $movedShare): bool => $movedShare === $groupedShare
					&& $movedShare->getTarget() === '/Deck/file.txt'),
				'user1',
			);

		$this->userMountCache->expects($this->once())
			->method('addMount')
			->with($user, '/user1/files/Deck/file.txt/', $nodeCacheEntry, self::SHARE_MOUNT_PROVIDER, null);
		$this->userMountCache->expects($this->once())
			->method('removeMount')
			->with('/user1/files/{DECK_PLACEHOLDER}/file.txt/', $user);

		$this->listener->resolveMountPoint($event);

		$this->assertSame('/Deck/file.txt', $groupedShare->getTarget());
		$this->assertSame('/user1/files/Deck/file.txt/', $mount->getMountPoint());
	}

	public function testKeepsPlaceholderTargetWhenHomeStorageIsMissing(): void {
		[$event, $share] = $this->getEvent('/{DECK_PLACEHOLDER}/file.txt');
		$homeMount = $this->createMock(IMountPoint::class);
		$homeMount->method('getStorage')->willReturn(null);
		$this->mountManager->method('getAll')->willReturn(['/user1/' => $homeMount]);

		$this->listener->resolveMountPoint($event);

		$this->assertSame('/{DECK_PLACEHOLDER}/file.txt', $share->getTarget());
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

		$logger->expects($this->once())->method('warning');

		$listener->resolveMountPoint($event);

		$this->assertSame('/{DECK_PLACEHOLDER}/file.txt', $share->getTarget());
	}
}
