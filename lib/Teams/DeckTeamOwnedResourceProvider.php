<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Teams;

use InvalidArgumentException;
use OCA\Deck\Activity\ActivityManager;
use OCA\Deck\BadRequestException;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\NoPermissionException;
use OCA\Deck\Service\BoardService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Common\Exception\NotPermittedException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamFolder;
use OCP\Teams\TeamResource;

class DeckTeamOwnedResourceProvider extends DeckTeamResourceProvider implements ITeamOwnedResourceProvider {
	public function __construct(
		private BoardService $boards,
		BoardMapper $boardMapper,
		IURLGenerator $urlGenerator,
		private IL10N $l10n,
		private IUserSession $userSession,
		private ?CardMapper $cardMapper = null,
	) {
		parent::__construct($boardMapper, $urlGenerator);
	}

	/**
	 * @param list<string> $resourceIds
	 * @return list<TeamResource>
	 */
	#[\Override]
	public function getOwnedByTeam(string $teamId, array $resourceIds): array {
		$entries = [];
		foreach ($resourceIds as $resourceId) {
			if (!ctype_digit($resourceId)) {
				continue;
			}
			try {
				$board = $this->boardMapper->find((int)$resourceId);
			} catch (DoesNotExistException) {
				continue;
			}
			if ((string)$board->getId() !== $resourceId || $board->getTeamId() !== $teamId || $board->getArchived() || $board->getDeletedAt()) {
				continue;
			}
			$entries[] = $this->toTeamResource($board);
		}
		return $entries;
	}

	#[\Override]
	public function getCreateActions(string $teamId, string $userId, ?TeamFolder $folder): array {
		return [['id' => 'board', 'label' => $this->l10n->t('Add board')]];
	}

	#[\Override]
	public function createResourceForAction(string $actionId, string $teamId, string $teamName, string $userId, ?TeamFolder $folder): TeamResource {
		if ($actionId !== 'board') {
			throw new InvalidArgumentException('Unknown Teams create action');
		}
		$this->requireAuthenticatedUser($userId);
		$title = $teamName;
		if (trim($title) === '') {
			throw new InvalidArgumentException('Board name must not be empty');
		}
		try {
			$board = $this->boards->createForTeam(trim($title), $userId, null, $teamId);
		} catch (BadRequestException $e) {
			throw new InvalidArgumentException($e->getMessage(), 0, $e);
		} catch (NoPermissionException $e) {
			throw new NotPermittedException($e->getMessage(), 0, $e);
		}
		return $this->toTeamResource($board);
	}

	private function requireAuthenticatedUser(string $userId): void {
		if ($this->userSession->getUser()?->getUID() !== $userId) {
			throw new NotPermittedException('Authenticated user does not match');
		}
	}

	#[\Override]
	public function renameResource(string $teamId, string $resourceId, string $userId, string $name): TeamResource {
		$this->requireAuthenticatedUser($userId);
		$name = trim($name);
		if ($name === '') {
			throw new InvalidArgumentException('Board name must not be empty');
		}
		$board = $this->ownedBoard($teamId, $resourceId);
		try {
			$board = $this->boards->update($board->getId(), $name, $board->getColor(), $board->getArchived());
		} catch (BadRequestException $e) {
			throw new InvalidArgumentException($e->getMessage(), 0, $e);
		} catch (NoPermissionException $e) {
			throw new NotPermittedException($e->getMessage(), 0, $e);
		}
		return $this->toTeamResource($board);
	}

	#[\Override]
	public function deleteResource(string $teamId, string $resourceId, string $userId): void {
		$this->requireAuthenticatedUser($userId);
		$board = $this->ownedBoard($teamId, $resourceId);
		try {
			$this->boards->delete($board->getId());
		} catch (NoPermissionException $e) {
			throw new NotPermittedException($e->getMessage(), 0, $e);
		}
	}

	#[\Override]
	public function getOwningTeamId(string $objectType, string $objectId): ?string {
		if (!ctype_digit($objectId) || (string)(int)$objectId !== $objectId) {
			return null;
		}

		$boardId = null;
		if ($objectType === ActivityManager::DECK_OBJECT_BOARD) {
			$boardId = (int)$objectId;
		} elseif ($objectType === ActivityManager::DECK_OBJECT_CARD) {
			if ($this->cardMapper === null) {
				return null;
			}
			$boardId = $this->cardMapper->findBoardId((int)$objectId);
		} else {
			return null;
		}

		if ($boardId === null) {
			return null;
		}

		try {
			$board = $this->boardMapper->find($boardId);
		} catch (DoesNotExistException) {
			return null;
		}
		if ($board->getArchived() || $board->getDeletedAt()) {
			return null;
		}
		return $board->getTeamId();
	}

	private function ownedBoard(string $teamId, string $resourceId): Board {
		if (!ctype_digit($resourceId) || (string)(int)$resourceId !== $resourceId) {
			throw new InvalidArgumentException('Invalid board ID');
		}
		try {
			$board = $this->boardMapper->find((int)$resourceId);
		} catch (DoesNotExistException $e) {
			throw new NotPermittedException('Board does not belong to this team', 0, $e);
		}
		if ($board->getTeamId() !== $teamId || $board->getArchived() || $board->getDeletedAt()) {
			throw new NotPermittedException('Board does not belong to this team');
		}
		return $board;
	}

	private function toTeamResource(Board $board): TeamResource {
		$resourceId = (string)$board->getId();
		return new TeamResource(
			$this,
			$resourceId,
			$board->getTitle(),
			$this->urlGenerator->linkToRouteAbsolute('deck.page.indexBoard', ['boardId' => $resourceId]),
			$this->getBoardBulletIcon($board),
			$this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath('deck', 'deck-current.svg')),
			referenceUrl: $this->urlGenerator->getAbsoluteURL('/apps/deck/#/board/' . $resourceId),
			canRename: true,
			canDelete: true,
		);
	}
}
