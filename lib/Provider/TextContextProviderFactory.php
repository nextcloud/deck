<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Provider;

use OC\Security\SecureRandom;
use OCA\Deck\Db\Acl;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\NoPermissionException;
use OCA\Deck\Service\CardService;
use OCA\Deck\Service\PermissionService;
use OCA\Text\Context\IContext;
use OCA\Text\Context\IContextFactory;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\NotPermittedException;
use OCP\IUser;
use OCP\Share\IShare;

class TextContextProviderFactory implements IContextFactory {
	public function __construct(
		private readonly SecureRandom $secureRandom,
		private readonly CardService $cardService,
		private readonly CardMapper $cardMapper,
		private readonly PermissionService $permissionService,
		private readonly ?string $userId,
	) {
	}

	/**
	 * @throws NotPermittedException if the user cannot read the card
	 */
	#[\Override]
	public function build(IUser|IShare $auth, string $type, int $id): IContext {
		try {
			$this->permissionService->checkPermission($this->cardMapper, $id, Acl::PERMISSION_READ, $this->userId);
		} catch (NoPermissionException|DoesNotExistException $e) {
			throw new NotPermittedException($e->getMessage(), 0, $e);
		}
		return $this->buildForCard($id);
	}

	public function buildForCard(int $cardId): TextContextProvider {
		return new TextContextProvider(
			secureRandom: $this->secureRandom,
			cardService: $this->cardService,
			cardMapper: $this->cardMapper,
			permissionService: $this->permissionService,
			userId: $this->userId,
			cardId: $cardId,
		);
	}
}
