<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Provider;

use OC\Security\SecureRandom;
use OCA\Deck\Db\Acl;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\NoPermissionException;
use OCA\Deck\Service\CardService;
use OCA\Deck\Service\PermissionService;
use OCA\Text\Context\IContext;
use OCA\Text\Context\SessionInfo;
use OCA\Text\Db\Document;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;

class TextContextProvider implements IContext {
	public const CONTEXT_TYPE = 'deck_card';

	public function __construct(
		private readonly SecureRandom $secureRandom,
		private readonly CardService $cardService,
		private readonly CardMapper $cardMapper,
		private readonly PermissionService $permissionService,
		private readonly ?string $userId,
		private readonly int $cardId,
	) {
	}
	#[\Override]
	public function getId(): int {
		return $this->cardId;
	}

	#[\Override]
	public function getType(): string {
		return self::CONTEXT_TYPE;
	}

	#[\Override]
	public function toString(): string {
		return $this->getType() . ' (' . $this->getId() . ')';
	}

	#[\Override]
	public function buildDocument(): Document {
		$document = new Document();
		$document->setContextType($this->getType());
		$document->setContextId($this->getId());
		$document->setLastSavedVersion(0);
		$document->setLastSavedVersionTime($this->getLastModified());
		$document->setLastSavedVersionEtag($this->secureRandom->generate(6));

		$document->setChecksum($this->computeChecksum());
		$document->setBaseVersionEtag(uniqid());
		return $document;
	}

	#[\Override]
	public function prepareSession(): SessionInfo {
		return new SessionInfo(
			readOnly: $this->isReadOnly(),
			lock: null,
			canAttachFiles: false,
		);
	}

	#[\Override]
	public function isReadOnly(): bool {
		// A denied read is not "read-only": revoked share or deleted card
		// must keep failing. This runs under Text's controllers, so deny
		// through the public OCP contract rather than Deck exceptions.
		try {
			if (!$this->permissionService->checkPermission($this->cardMapper, $this->cardId, Acl::PERMISSION_READ, $this->userId)) {
				throw new NotPermittedException('No read permission for card');
			}
		} catch (NoPermissionException|DoesNotExistException $e) {
			throw new NotPermittedException($e->getMessage(), 0, $e);
		}
		try {
			return !$this->permissionService->checkPermission($this->cardMapper, $this->cardId, Acl::PERMISSION_EDIT, $this->userId);
		} catch (NoPermissionException) {
			return true;
		}
	}

	#[\Override]
	public function updateDocument(Document $document): void {
		$document->setChecksum($this->computeChecksum());
		$document->setLastSavedVersionTime($this->getLastModified());
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	private function findCard(): Card {
		try {
			return $this->cardService->find($this->cardId);
		} catch (DoesNotExistException $e) {
			throw new NotFoundException($e->getMessage(), 0, $e);
		} catch (NoPermissionException $e) {
			throw new NotPermittedException($e->getMessage(), 0, $e);
		}
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	private function getLastModified(): int {
		$card = $this->findCard();
		return (int)($card->getLastModified() ?: time());
	}

	#[\Override]
	public function getFile(): ?File {
		return null;
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	#[\Override]
	public function loadContent(): ?string {
		$card = $this->findCard();
		return $card->getDescription();
	}

	#[\Override]
	public function cleanup(): void {
	}

	#[\Override]
	public function save(string $content, callable $afterSave): void {
		$this->cardService->updateDescription($this->cardId, $content);
		$afterSave();
	}

	/**
	 * @throws NotFoundException
	 * @throws NotPermittedException
	 */
	private function computeChecksum(): string {
		$card = $this->findCard();
		return hash('crc32', $card->getDescription());
	}

}
