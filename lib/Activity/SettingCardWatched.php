<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Activity;

/**
 * Lets users opt out of notifications about cards they are watching in the activity notification settings
 */
class SettingCardWatched extends SettingBase {
	public const IDENTIFIER = 'deck_card_watched';

	#[\Override]
	public function getIdentifier(): string {
		return self::IDENTIFIER;
	}

	#[\Override]
	public function getName(): string {
		return $this->l->t('Changes to <strong>cards I am watching</strong>');
	}

	#[\Override]
	public function getPriority(): int {
		return 92;
	}

	#[\Override]
	public function canChangeStream(): bool {
		return false;
	}

	#[\Override]
	public function isDefaultEnabledStream(): bool {
		return false;
	}

	#[\Override]
	public function canChangeMail(): bool {
		return false;
	}

	#[\Override]
	public function isDefaultEnabledMail(): bool {
		return false;
	}

	#[\Override]
	public function canChangeNotification(): bool {
		return true;
	}

	#[\Override]
	public function isDefaultEnabledNotification(): bool {
		return true;
	}
}
