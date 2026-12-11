<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Teams;

use InvalidArgumentException;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Service\BoardService;
use OCP\IURLGenerator;
use OCP\Teams\ITeamManager;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamResource;

class DeckTeamResourceProvider extends DeckTeamResourceProvider35 implements ITeamOwnedResourceProvider {
	public function __construct(
		private BoardService $boards,
		BoardMapper $boardMapper,
		private ITeamManager $teamManager,
		IURLGenerator $urlGenerator,
	) {
		parent::__construct($boardMapper, $urlGenerator);
	}

	#[\Override]
	public function getOwnedByTeam(string $teamId, string $userId, bool $isAdmin, ?\OCP\Teams\TeamFolder $folder): array {
		$boards = [];
		foreach ($this->boardMapper->findAllAttachedToTeam($teamId) as $board) {
			if (!$board->getArchived() && !$board->getDeletedAt()) {
				$boards[(string)$board->getId()] = $board;
			}
		}
		$entries = [];
		foreach ($this->teamManager->getSharedWith($teamId, $userId) as $resource) {
			$resourceId = $resource->getId();
			if ($resource->getProvider()->getId() !== 'deck' || !isset($boards[$resourceId])) {
				continue;
			}
			$board = $boards[$resourceId];
			$url = $this->urlGenerator->linkToRouteAbsolute('deck.page.indexBoard', ['boardId' => $resourceId]);
			$referenceUrl = $this->urlGenerator->getAbsoluteURL('/apps/deck/#/board/' . $resourceId);
			$entries[$resourceId] = new TeamResource(
				$resource->getProvider(),
				$resourceId,
				$board->getTitle(),
				$url,
				iconSvg: $resource->getIconSvg(),
				iconURL: $resource->getIconURL(),
				iconEmoji: $resource->getIconEmoji(),
				referenceUrl: $referenceUrl,
			);
		}
		usort($entries, static fn (TeamResource $left, TeamResource $right): int => strnatcasecmp($left->getLabel(), $right->getLabel()));
		return $entries;
	}

	#[\Override]
	public function canCreateResource(string $teamId, string $userId, bool $isAdmin, ?\OCP\Teams\TeamFolder $folder): bool {
		return $isAdmin;
	}

	#[\Override]
	public function createResource(string $teamId, string $teamName, string $userId, bool $isAdmin, ?\OCP\Teams\TeamFolder $folder): string {
		if (!$this->canCreateResource($teamId, $userId, $isAdmin, $folder)) {
			throw new InvalidArgumentException('Unknown or unauthorized Teams action');
		}
		$title = $teamName;
		if (trim($title) === '') {
			throw new InvalidArgumentException('Board name must not be empty');
		}
		$board = $this->boards->createForTeam(trim($title), $userId, null, $teamId);
		return (string)$board->getId();
	}
}
