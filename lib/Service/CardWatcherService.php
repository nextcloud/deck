<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Service;

use OCA\Deck\BadRequestException;
use OCA\Deck\Db\Acl;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\Db\CardWatcher;
use OCA\Deck\Db\CardWatcherMapper;
use OCA\Deck\Db\ChangeHelper;
use OCA\Deck\Db\User;
use OCA\Deck\Event\CardUpdatedEvent;
use OCA\Deck\NoPermissionException;
use OCA\Deck\NotFoundException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUserManager;

class CardWatcherService {
	public function __construct(
		private readonly PermissionService $permissionService,
		private readonly CardMapper $cardMapper,
		private readonly CardWatcherMapper $watcherMapper,
		private readonly ChangeHelper $changeHelper,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly IUserManager $userManager,
		private readonly ITimeFactory $timeFactory,
		private readonly ?string $userId,
	) {
	}

	/**
	 * @return User[]
	 * @throws NoPermissionException
	 */
	public function getWatchers(int $cardId): array {
		$this->permissionService->checkPermission($this->cardMapper, $cardId, Acl::PERMISSION_READ);
		return $this->toUsers($this->watcherMapper->findByCard($cardId));
	}

	/**
	 * @param int[] $cardIds
	 * @return array<int, User[]> watchers indexed by card id
	 */
	public function getWatchersForCards(array $cardIds): array {
		$result = [];
		foreach ($this->watcherMapper->findByCardIds($cardIds) as $watcher) {
			$result[$watcher->getCardId()][] = new User($watcher->getUserId(), $this->userManager);
		}
		return $result;
	}

	/**
	 * @return User[]
	 * @throws BadRequestException
	 * @throws NoPermissionException
	 */
	public function addWatcher(int $cardId, string $userId): array {
		$this->checkWatcherPermission($cardId, $userId);

		$boardId = $this->cardMapper->findBoardId($cardId);
		if (!in_array($userId, $this->getLocalBoardUserIds($boardId, true), true)) {
			throw new BadRequestException('The user is not part of the board');
		}

		if ($this->watcherMapper->findWatcher($cardId, $userId) === null) {
			$watcher = new CardWatcher();
			$watcher->setCardId($cardId);
			$watcher->setUserId($userId);
			$watcher->setCreatedAt($this->timeFactory->getTime());
			$this->watcherMapper->insert($watcher);
			$this->notifyCardChanged($cardId);
		}

		return $this->toUsers($this->watcherMapper->findByCard($cardId));
	}

	/**
	 * @return User[]
	 * @throws NotFoundException
	 * @throws NoPermissionException
	 */
	public function removeWatcher(int $cardId, string $userId): array {
		$this->checkWatcherPermission($cardId, $userId);

		$watcher = $this->watcherMapper->findWatcher($cardId, $userId);
		if ($watcher === null) {
			throw new NotFoundException('The user is not watching this card');
		}
		$this->watcherMapper->delete($watcher);
		$this->notifyCardChanged($cardId);

		return $this->toUsers($this->watcherMapper->findByCard($cardId));
	}

	/**
	 * Remove watchers of a board that lost access to it
	 */
	public function cleanupBoardAccess(int $boardId): void {
		$boardUserIds = $this->getLocalBoardUserIds($boardId, true);
		foreach ($this->watcherMapper->findByBoard($boardId) as $watcher) {
			if (!in_array($watcher->getUserId(), $boardUserIds, true)) {
				$this->watcherMapper->delete($watcher);
			}
		}
	}

	/**
	 * @return string[]
	 */
	public function getLocalBoardUserIds(int $boardId, bool $refresh = false): array {
		$userIds = [];
		foreach ($this->permissionService->findUsers($boardId, $refresh) as $user) {
			if ($user instanceof User) {
				$userIds[] = $user->getUID();
			}
		}
		return $userIds;
	}

	/**
	 * Users may (un)watch cards for themselves with read access, others need edit access
	 * @throws NoPermissionException
	 */
	private function checkWatcherPermission(int $cardId, string $userId): void {
		$permission = $userId === $this->userId ? Acl::PERMISSION_READ : Acl::PERMISSION_EDIT;
		$this->permissionService->checkPermission($this->cardMapper, $cardId, $permission);
	}

	private function notifyCardChanged(int $cardId): void {
		$this->changeHelper->cardChanged($cardId, false);
		$card = $this->cardMapper->find($cardId);
		$this->eventDispatcher->dispatchTyped(new CardUpdatedEvent($card));
	}

	/**
	 * @param CardWatcher[] $watchers
	 * @return User[]
	 */
	private function toUsers(array $watchers): array {
		return array_values(array_map(fn (CardWatcher $watcher) => new User($watcher->getUserId(), $this->userManager), $watchers));
	}
}
