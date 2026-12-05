<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\DAV;

use OCA\DAV\CalDAV\Integration\ExternalCalendar;
use OCA\DAV\CalDAV\Integration\ICalendarProvider;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\CalendarSyncStore;
use OCA\Deck\Service\ConfigService;
use Sabre\DAV\Exception\NotFound;

class CalendarPlugin implements ICalendarProvider {

	private const USER_PRINCIPAL_PREFIX = 'principals/users/';

	/** @var DeckCalendarBackend */
	private $backend;
	/** @var ConfigService */
	private $configService;
	/** @var bool */
	private $calendarIntegrationEnabled;

	public function __construct(DeckCalendarBackend $backend, ConfigService $configService, private CalendarSyncStore $syncStore) {
		$this->backend = $backend;
		$this->configService = $configService;
		$this->calendarIntegrationEnabled = $configService->get('calendar');
	}

	public function getAppId(): string {
		return 'deck';
	}

	public function fetchAllForCalendarHome(string $principalUri): array {
		if (!$this->calendarIntegrationEnabled || !$this->isOwnCalendarHome($principalUri)) {
			return [];
		}

		$configService = $this->configService;
		return array_map(function (Board $board) use ($principalUri) {
			return new Calendar($principalUri, 'board-' . $board->getId(), $board, $this->backend, $this->syncStore);
		}, array_filter($this->backend->getBoards(), function ($board) use ($configService) {
			return $configService->isCalendarEnabled($board->getId());
		}));
	}

	public function hasCalendarInCalendarHome(string $principalUri, string $calendarUri): bool {
		if (!$this->calendarIntegrationEnabled || !$this->isOwnCalendarHome($principalUri)) {
			return false;
		}

		$boards = array_map(static function (Board $board) {
			return 'board-' . $board->getId();
		}, $this->backend->getBoards());
		return in_array($calendarUri, $boards, true);
	}

	public function getCalendarInCalendarHome(string $principalUri, string $calendarUri): ?ExternalCalendar {
		if (!$this->calendarIntegrationEnabled) {
			return null;
		}

		if ($this->hasCalendarInCalendarHome($principalUri, $calendarUri)) {
			try {
				$board = $this->backend->getBoard((int)str_replace('board-', '', $calendarUri));
				return new Calendar($principalUri, $calendarUri, $board, $this->backend, $this->syncStore);
			} catch (NotFound $e) {
				// We can just return null if we have no matching board
			}
		}
		return null;
	}

	private function isOwnCalendarHome(string $principalUri): bool {
		$userId = $this->configService->getUserId();

		return $userId !== null && $principalUri === self::USER_PRINCIPAL_PREFIX . $userId;
	}
}
