<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Federation;

use Exception;
use OCA\Deck\AuditLog\Operation;
use OCA\Deck\Db\Acl;
use OCA\Deck\Db\AclMapper;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Db\ChangeHelper;
use OCA\Deck\Exceptions\FederationDisabledException;
use OCA\Deck\Service\ConfigService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\Common\Exception\NotFoundException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\Exceptions\ProviderCouldNotAddShareException;
use OCP\Federation\ICloudFederationShare;
use OCP\Federation\ICloudIdManager;
use OCP\Federation\ISignedCloudFederationProvider;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Notification\IManager as INotificationManager;

class DeckFederationProvider implements ISignedCloudFederationProvider {
	public const PROVIDER_ID = 'deck';

	public function __construct(
		private readonly ICloudIdManager $cloudIdManager,
		private INotificationManager $notificationManager,
		private BoardMapper $boardMapper,
		private AclMapper $aclMapper,
		private ChangeHelper $changeHelper,
		private ConfigService $configService,
		private IEventDispatcher $eventDispatcher,
	) {
	}

	#[\Override]
	public function getShareType(): string {
		return self::PROVIDER_ID;
	}

	#[\Override]
	public function shareReceived(ICloudFederationShare $share): string {
		try {
			$this->configService->ensureFederationEnabled();
		} catch (FederationDisabledException $e) {
			throw new ProviderCouldNotAddShareException('Deck federation is disabled on this server', '', Http::STATUS_SERVICE_UNAVAILABLE, $e);
		}

		$externalBoard = new Board();
		$externalBoard->setTitle($share->getResourceName());
		$externalBoard->setExternalId((int)$share->getProviderId());
		$externalBoard->setOwner($share->getSharedBy());
		$externalBoard->setShareToken($share->getShareSecret());
		$insertedBoard = $this->boardMapper->insert($externalBoard);

		$acl = new Acl();
		$acl->setBoardId($insertedBoard->getId());
		$acl->setType(Acl::PERMISSION_TYPE_USER);
		$acl->setParticipant($share->getShareWith());
		$acl->setPermissionEdit(false);
		$acl->setPermissionShare(false);
		$acl->setPermissionManage(false);
		$this->aclMapper->insert($acl);

		$this->changeHelper->boardChanged($insertedBoard->getId());

		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Board %s was shared by "%s" with "%s" from the remote board %s',
			[
				'boardId' => $insertedBoard->getId(),
				'sharedBy' => $share->getSharedBy(),
				'sharedWith' => $share->getShareWith(),
				'remoteBoardId' => $share->getProviderId(),
			],
			false,
			Operation::BoardShareReceived->value,
		));

		$notification = $this->notificationManager->createNotification();
		$notification->setApp('deck');
		$notification->setUser($share->getShareWith());
		$notification->setDateTime(new \DateTime());
		$notification->setObject('remote-board-shared', (string)$insertedBoard->getId());
		$notification->setSubject('remote-board-shared', [$share->getResourceName(), $share->getSharedBy()]);

		$this->notificationManager->notify($notification);
		return (string)$insertedBoard->getId();
	}

	#[\Override]
	public function notificationReceived($notificationType, $providerId, $notification): array {
		switch ($notificationType) {
			case 'update-permissions':
				$localBoards = $this->boardMapper->findByExternalId((int)$providerId);
				foreach ($localBoards as $board) {
					if ($board->getShareToken() === $notification['sharedSecret']) {
						$localBoard = $board;
					}
				}
				if (!isset($localBoard)) {
					throw new NotFoundException('Board not found for provider ID: ' . $providerId);
				}
				$localParticipant = $this->cloudIdManager->resolveCloudId($notification[0]['participant']['uid'])->getUser();
				$acls = $this->aclMapper->findAll($localBoard->getId());
				foreach ($acls as $acl) {
					if ($acl->getParticipant() === $localParticipant) {
						$localAcl = $acl;
						break;
					}
				}
				if (!isset($localAcl)) {
					throw new NotFoundException('ACL entry not found for participant: ' . $localParticipant);
				}
				$acl->setPermissionEdit($notification[0]['permissionEdit']);
				$acl->setPermissionManage($notification[0]['permissionManage']);
				$acl->setPermissionShare($notification[0]['permissionShare']);
				$this->aclMapper->update($acl);
				break;
			default:
				throw new Exception('Unknown notification type: ' . $notificationType);
		}
		return [];
	}

	#[\Override]
	public function getSupportedShareTypes(): array {
		return ['user'];
	}

	#[\Override]
	public function getFederationIdFromSharedSecret(#[\SensitiveParameter] string $sharedSecret, array $payload): string {
		try {
			return $this->boardMapper->findByShareToken($sharedSecret)->getOwner();
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return '';
		}
	}
}
