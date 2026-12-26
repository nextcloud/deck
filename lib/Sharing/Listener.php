<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Deck\Sharing;

use OC\Files\Filesystem;
use OCA\Deck\Service\ConfigService;
use OCA\Files_Sharing\Event\ShareMountedEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Config\IMountProviderCollection;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Storage\IStorage;
use OCP\IUser;
use OCP\Server;
use OCP\Share\Events\BeforeShareCreatedEvent;
use OCP\Share\Events\VerifyMountPointEvent;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

class Listener {
	private ConfigService $configService;
	private IMountManager $mountManager;
	private IMountProviderCollection $mountProviderCollection;
	private IUserMountCache $userMountCache;
	private DeckShareProvider $deckShareProvider;
	private LoggerInterface $logger;

	/**
	 * Node ids by resolved target per user, which are not in the mount cache yet during the setup
	 * @var array<string, array<string, int>>
	 */
	private array $resolvedTargets = [];

	public function __construct(
		ConfigService $configService,
		IMountManager $mountManager,
		IMountProviderCollection $mountProviderCollection,
		IUserMountCache $userMountCache,
		DeckShareProvider $deckShareProvider,
		LoggerInterface $logger,
	) {
		$this->configService = $configService;
		$this->mountManager = $mountManager;
		$this->mountProviderCollection = $mountProviderCollection;
		$this->userMountCache = $userMountCache;
		$this->deckShareProvider = $deckShareProvider;
		$this->logger = $logger;
	}

	public function register(IEventDispatcher $dispatcher): void {
		/**
		 * @psalm-suppress UndefinedClass
		 */
		$dispatcher->addListener(BeforeShareCreatedEvent::class, [self::class, 'listenPreShare'], 1000);
		$dispatcher->addListener(VerifyMountPointEvent::class, [self::class, 'listenVerifyMountPointEvent'], 1000);
		$dispatcher->addListener(ShareMountedEvent::class, [self::class, 'listenShareMountedEvent']);
	}

	public static function listenPreShare(BeforeShareCreatedEvent $event): void {
		/** @var self $listener */
		$listener = Server::get(self::class);
		$listener->overwriteShareTarget($event);
	}

	public static function listenVerifyMountPointEvent(VerifyMountPointEvent $event): void {
		/** @var self $listener */
		$listener = Server::get(self::class);
		$listener->overwriteMountPoint($event);
	}

	public static function listenShareMountedEvent(ShareMountedEvent $event): void {
		/** @var self $listener */
		$listener = Server::get(self::class);
		$listener->resolveMountPoint($event);
	}

	public function overwriteShareTarget(BeforeShareCreatedEvent $event): void {
		$share = $event->getShare();

		if ($share->getShareType() !== IShare::TYPE_DECK
			&& $share->getShareType() !== DeckShareProvider::SHARE_TYPE_DECK_USER) {
			return;
		}

		$target = DeckShareProvider::DECK_FOLDER_PLACEHOLDER . '/' . $share->getNode()->getName();
		$target = Filesystem::normalizePath($target);
		$share->setTarget($target);
	}

	public function overwriteMountPoint(VerifyMountPointEvent $event): void {
		$share = $event->getShare();
		$view = $event->getView();

		if ($share->getShareType() !== IShare::TYPE_DECK
			&& $share->getShareType() !== DeckShareProvider::SHARE_TYPE_DECK_USER) {
			return;
		}

		if ($event->getParent() === DeckShareProvider::DECK_FOLDER_PLACEHOLDER) {
			try {
				$userId = $view->getOwner('/');
			} catch (\Exception $e) {
				// If we fail to get the owner of the view from the cache,
				// e.g. because the user never logged in but a cron job runs
				// We fallback to calculating the owner from the root of the view:
				if (substr_count($view->getRoot(), '/') >= 2) {
					// /37c09aa0-1b92-4cf6-8c66-86d8cac8c1d0/files
					[, $userId, ] = explode('/', $view->getRoot(), 3);
				} else {
					// Something weird is going on, we can't fallback more
					// so for now we don't overwrite the share path ¯\_(ツ)_/¯
					return;
				}
			}

			$parent = $this->configService->getAttachmentFolder($userId);
			$event->setParent($parent);
			if (!$event->getView()->is_dir($parent)) {
				$event->getView()->mkdir($parent);
			}
		}
	}

	/**
	 * Shares without a deck user share keep the placeholder for mount point
	 * validation; resolve it on mount once and store the target in a deck user
	 * share. A mount already cached under the placeholder never re-fires
	 * VerifyMountPointEvent, so this is the only remaining chance to fix it.
	 */
	public function resolveMountPoint(ShareMountedEvent $event): void {
		$mount = $event->getMount();
		$share = $mount->getShare();

		if (($share->getShareType() !== IShare::TYPE_DECK
				&& $share->getShareType() !== DeckShareProvider::SHARE_TYPE_DECK_USER)
			|| !str_starts_with($share->getTarget(), DeckShareProvider::DECK_FOLDER_PLACEHOLDER . '/')) {
			return;
		}

		$user = $mount->getUser();
		$uid = $user->getUID();
		try {
			$rootCacheEntry = $share->getNodeCacheEntry();
			if ($rootCacheEntry === null) {
				throw new \RuntimeException('Could not resolve the mount point without the share node cache entry');
			}
			$storage = $this->getHomeStorage($user);
			$attachmentFolder = $this->getUsableAttachmentFolder($storage, $this->configService->getAttachmentFolder($uid));
			$this->ensureFolderExists($storage, $attachmentFolder);
			$target = substr_replace($share->getTarget(), $attachmentFolder, 0, strlen(DeckShareProvider::DECK_FOLDER_PLACEHOLDER));
			// The root folder as attachment folder results in "//file.txt"
			$target = Filesystem::normalizePath($target);
			$target = $this->getUniqueTarget($storage, $user, $target, $share->getNodeId(), $mount->getMountProvider());
			// The share storage uses the target of the share as its mount point
			$oldMountPoint = $mount->getMountPoint();
			$share->setTarget($target);
			$mount->setMountPoint('/' . $uid . '/files' . $target . '/');

			// Not IManager::moveShare(), which would update the share mounts again
			foreach ($mount->getGroupedShares() as $groupedShare) {
				if (($groupedShare->getShareType() === IShare::TYPE_DECK
						|| $groupedShare->getShareType() === DeckShareProvider::SHARE_TYPE_DECK_USER)
					&& str_starts_with($groupedShare->getTarget(), DeckShareProvider::DECK_FOLDER_PLACEHOLDER . '/')) {
					$groupedShare->setTarget($target);
					$this->deckShareProvider->move($groupedShare, $uid);
				}
			}

			// A partial path setup adds authoritative mounts without rewriting the
			// mount index; replace the stale placeholder entry so the next lookup
			// finds the share at its resolved target.
			if ($oldMountPoint !== $mount->getMountPoint()) {
				$this->userMountCache->addMount($user, $mount->getMountPoint(), $rootCacheEntry, $mount->getMountProvider(), $mount->getMountId());
				$this->userMountCache->removeMount($oldMountPoint, $user);
			}
		} catch (\Throwable $e) {
			// files_sharing skips the whole share mount on exceptions. A failure
			// mid-loop can leave grouped shares partially moved; the state
			// converges at the next share setup, so we only log.
			$this->logger->warning('Could not resolve the mount point of deck share ' . $share->getId(), ['exception' => $e]);
		}
	}

	private function getHomeStorage(IUser $user): IStorage {
		$homeMount = $this->mountManager->getAll()['/' . $user->getUID() . '/'] ?? $this->mountProviderCollection->getHomeMountForUser($user);
		$storage = $homeMount->getStorage();
		if ($storage === null) {
			throw new \RuntimeException('Could not get the home storage of user ' . $user->getUID());
		}
		return $storage;
	}

	/**
	 * The normal flow creates the attachment folder in overwriteMountPoint();
	 * do the same here so ShareTargetValidator does not see a missing parent
	 * on the next share refresh and relocate the share, undoing the resolution.
	 */
	private function ensureFolderExists(IStorage $storage, string $folder): void {
		$path = '';
		foreach (explode('/', trim($folder, '/')) as $segment) {
			if ($segment === '') {
				continue;
			}
			$path .= '/' . $segment;
			$internalPath = 'files' . $path;
			if (!$storage->is_dir($internalPath) && !$storage->mkdir($internalPath)) {
				throw new \RuntimeException('Could not create attachment folder ' . $path);
			}
			if (!$storage->getCache()->inCache($internalPath)) {
				$storage->getUpdater()->update($internalPath);
			}
		}
	}

	/**
	 * A regular file can sit where the attachment folder should be; pick a
	 * sibling name the folder can actually occupy before a target under it is
	 * persisted.
	 */
	private function getUsableAttachmentFolder(IStorage $storage, string $folder): string {
		$cache = $storage->getCache();

		$uniqueFolder = $folder;
		for ($i = 2; ; $i++) {
			$entry = $cache->get('files' . $uniqueFolder);
			if ($entry === false || $entry->getMimeType() === 'httpd/unix-directory') {
				return $uniqueFolder;
			}
			$uniqueFolder = Filesystem::normalizePath($folder . ' (' . $i . ')');
		}
	}

	/**
	 * Like ShareTargetValidator::generateUniqueTarget() of files_sharing, without setting up the file system.
	 * A cached mount of the same node is only non-conflicting when it comes from the same mount provider.
	 */
	private function getUniqueTarget(IStorage $storage, IUser $user, string $target, int $nodeId, string $mountProvider): string {
		// The home mount is not set up yet when the share mounts of another user are updated
		$cache = $storage->getCache();
		$pathInfo = pathinfo($target);
		$extension = isset($pathInfo['extension']) ? '.' . $pathInfo['extension'] : '';

		$uniqueTarget = $target;
		for ($i = 2; ; $i++) {
			$mount = $this->userMountCache->getMountAtPath($user, '/' . $user->getUID() . '/files' . $uniqueTarget . '/');
			if (!$cache->inCache('files' . $uniqueTarget)
				&& ($mount === null || ($mount->getRootId() === $nodeId && $mount->getMountProvider() === $mountProvider))
				&& ($this->resolvedTargets[$user->getUID()][$uniqueTarget] ?? $nodeId) === $nodeId) {
				$this->resolvedTargets[$user->getUID()][$uniqueTarget] = $nodeId;
				return $uniqueTarget;
			}
			$uniqueTarget = $pathInfo['dirname'] . '/' . $pathInfo['filename'] . ' (' . $i . ')' . $extension;
			$uniqueTarget = Filesystem::normalizePath($uniqueTarget);
		}
	}
}
