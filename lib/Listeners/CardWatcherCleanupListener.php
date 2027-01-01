<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Listeners;

use OCA\Deck\Event\AclDeletedEvent;
use OCA\Deck\Service\CardWatcherService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/** @template-implements IEventListener<Event|AclDeletedEvent> */
class CardWatcherCleanupListener implements IEventListener {
	public function __construct(
		private CardWatcherService $cardWatcherService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof AclDeletedEvent) {
			$this->cardWatcherService->cleanupBoardAccess($event->getBoardId());
		}
	}
}
