<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Sharing;

use OCA\Deck\Cache\AttachmentCacheHelper;
use OCA\Deck\Service\ConfigService;
use OCP\BackgroundJob\IJobList;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\Federation\ICloudIdManager;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\IUserFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Node;
use OCP\IDBConnection;
use OCP\IPreview;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Test\TestCase;

class RemoteShareHelperTest extends TestCase {
	private IDBConnection&MockObject $dbConnection;
	private IManager&MockObject $shareManager;
	private AttachmentCacheHelper&MockObject $attachmentCacheHelper;
	private IUserManager&MockObject $userManager;
	private ICloudIdManager&MockObject $cloudIdManager;
	private ConfigService&MockObject $configService;
	private IJobList&MockObject $jobList;
	private IRootFolder&MockObject $rootFolder;
	private IPreview&MockObject $preview;
	private IMountManager&MockObject $mountManager;
	private ISetupManager&MockObject $setupManager;
	private ContainerInterface&MockObject $container;
	private RemoteShareHelper $helper;

	public function setUp(): void {
		parent::setUp();

		$this->dbConnection = $this->createMock(IDBConnection::class);
		$this->shareManager = $this->createMock(IManager::class);
		$this->attachmentCacheHelper = $this->createMock(AttachmentCacheHelper::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->preview = $this->createMock(IPreview::class);
		$this->mountManager = $this->createMock(IMountManager::class);
		$this->setupManager = $this->createMock(ISetupManager::class);
		$this->container = $this->createMock(ContainerInterface::class);

		$this->helper = $this->createHelper();
	}

	public function testCleanupRemoteSharesForAclDeletionReturnsEarlyForInvalidCloudId(): void {
		$this->cloudIdManager->expects($this->once())
			->method('isValidCloudId')
			->with('not-a-cloud-id')
			->willReturn(false);
		$this->dbConnection->expects($this->never())->method('getQueryBuilder');

		$this->helper->cleanupRemoteSharesForAclDeletion(42, 'not-a-cloud-id');
	}

	public function testCleanupRemoteSharesForAclDeletionReturnsWhenBoardHasNoDeckShares(): void {
		$this->cloudIdManager->expects($this->once())->method('isValidCloudId')
			->with('alice@remote.example')->willReturn(true);
		$this->dbConnection->expects($this->once())->method('getQueryBuilder')
			->willReturn($this->createBoardSharesQuery(42, []));
		$this->shareManager->expects($this->never())->method('getShareByToken');
		$this->shareManager->expects($this->never())->method('getShareById');
		$this->shareManager->expects($this->never())->method('deleteShare');

		$this->helper->cleanupRemoteSharesForAclDeletion(42, 'alice@remote.example');
	}

	public function testCleanupRemoteSharesForAclDeletionWithNoMatchingShares(): void {
		$cloudId = 'alice@remote.example';
		$this->cloudIdManager->method('isValidCloudId')->with($cloudId)->willReturn(true);
		$this->dbConnection->expects($this->exactly(3))->method('getQueryBuilder')
			->willReturnOnConsecutiveCalls(
				$this->createBoardSharesQuery(42, [['id' => '101']]),
				$this->createRemoteSharesQuery([101], $cloudId, []),
				$this->createExternalSharesQuery([101], $cloudId, []),
			);
		$this->shareManager->expects($this->never())->method('getShareByToken');
		$this->shareManager->expects($this->never())->method('getShareById');
		$this->shareManager->expects($this->never())->method('deleteShare');

		$this->helper->cleanupRemoteSharesForAclDeletion(42, $cloudId);
	}

	public function testCleanupRemoteSharesForAclDeletionDeletesMatchingShares(): void {
		$cloudId = 'alice@remote.example';
		$this->cloudIdManager->expects($this->once())->method('isValidCloudId')
			->with($cloudId)->willReturn(true);
		$this->dbConnection->expects($this->exactly(3))->method('getQueryBuilder')
			->willReturnOnConsecutiveCalls(
				$this->createBoardSharesQuery(42, [['id' => '101'], ['id' => '102']]),
				$this->createRemoteSharesQuery([101, 102], $cloudId, [['token' => ''], ['token' => 'token-1'], ['token' => 'token-2']]),
				$this->createExternalSharesQuery([101, 102], $cloudId, [['id' => '101'], ['id' => '102']]),
			);

		$remoteShare1 = $this->createMock(IShare::class);
		$remoteShare2 = $this->createMock(IShare::class);
		$externalShare1 = $this->createMock(IShare::class);
		$externalShare2 = $this->createMock(IShare::class);
		$this->shareManager->expects($this->exactly(2))->method('getShareByToken')
			->withConsecutive(['token-1'], ['token-2'])
			->willReturnOnConsecutiveCalls($remoteShare1, $remoteShare2);
		$this->shareManager->expects($this->exactly(2))->method('getShareById')
			->withConsecutive(['deck:101'], ['deck:102'])
			->willReturnOnConsecutiveCalls($externalShare1, $externalShare2);
		$this->shareManager->expects($this->exactly(4))->method('deleteShare')
			->withConsecutive([$remoteShare1], [$remoteShare2], [$externalShare1], [$externalShare2]);

		$this->helper->cleanupRemoteSharesForAclDeletion(42, $cloudId);
	}

	public function testCleanupRemoteSharesForAclDeletionContinuesAfterShareFailures(): void {
		$cloudId = 'alice@remote.example';
		$this->cloudIdManager->method('isValidCloudId')->with($cloudId)->willReturn(true);
		$this->dbConnection->expects($this->exactly(3))->method('getQueryBuilder')
			->willReturnOnConsecutiveCalls(
				$this->createBoardSharesQuery(42, [['id' => '101'], ['id' => '102'], ['id' => '103']]),
				$this->createRemoteSharesQuery([101, 102, 103], $cloudId, [['token' => 'missing'], ['token' => 'delete-fails'], ['token' => 'valid']]),
				$this->createExternalSharesQuery([101, 102, 103], $cloudId, [['id' => '101'], ['id' => '102'], ['id' => '103']]),
			);

		$remoteFailure = $this->createMock(IShare::class);
		$remoteSuccess = $this->createMock(IShare::class);
		$externalFailure = $this->createMock(IShare::class);
		$externalSuccess = $this->createMock(IShare::class);
		$this->shareManager->expects($this->exactly(3))->method('getShareByToken')
			->withConsecutive(['missing'], ['delete-fails'], ['valid'])
			->willReturnCallback(static function (string $token) use ($remoteFailure, $remoteSuccess): IShare {
				return match ($token) {
					'missing' => throw new \RuntimeException('Share not found'),
					'delete-fails' => $remoteFailure,
					'valid' => $remoteSuccess,
				};
			});
		$this->shareManager->expects($this->exactly(3))->method('getShareById')
			->withConsecutive(['deck:101'], ['deck:102'], ['deck:103'])
			->willReturnCallback(static function (string $id) use ($externalFailure, $externalSuccess): IShare {
				return match ($id) {
					'deck:101' => throw new \RuntimeException('Share not found'),
					'deck:102' => $externalFailure,
					'deck:103' => $externalSuccess,
				};
			});
		$this->shareManager->expects($this->exactly(4))->method('deleteShare')
			->withConsecutive([$remoteFailure], [$remoteSuccess], [$externalFailure], [$externalSuccess])
			->willReturnCallback(static function (IShare $share) use ($remoteFailure, $externalFailure): void {
				if ($share === $remoteFailure || $share === $externalFailure) {
					throw new \RuntimeException('Deletion failed');
				}
			});

		$this->helper->cleanupRemoteSharesForAclDeletion(42, $cloudId);
	}

	public function testDeleteRemoteSharesByParentsReturnsEarlyWhenNoParentIds(): void {
		$this->dbConnection->expects($this->never())->method('getQueryBuilder');
		$this->shareManager->expects($this->never())->method('getShareByToken');
		$this->shareManager->expects($this->never())->method('deleteShare');

		$this->helper->deleteRemoteSharesByParents([]);
	}

	public function testDeleteRemoteSharesByParentsDeletesNonEmptyTokensWithoutRecipientFilter(): void {
		$this->dbConnection->expects($this->once())->method('getQueryBuilder')
			->willReturn($this->createRemoteSharesByParentsQuery([11, 12], [
				['token' => ''],
				['token' => 'token-1'],
				['token' => 'token-2'],
			]));

		$share1 = $this->createMock(IShare::class);
		$share2 = $this->createMock(IShare::class);
		$this->shareManager->expects($this->exactly(2))->method('getShareByToken')
			->withConsecutive(['token-1'], ['token-2'])
			->willReturnOnConsecutiveCalls($share1, $share2);
		$this->shareManager->expects($this->exactly(2))->method('deleteShare')
			->withConsecutive([$share1], [$share2]);

		$this->helper->deleteRemoteSharesByParents([11, 12]);
	}

	public function testDeleteRemoteSharesByParentsFiltersByRecipientAndContinuesAfterErrors(): void {
		$shareWith = 'alice@remote.example';
		$this->dbConnection->expects($this->once())->method('getQueryBuilder')
			->willReturn($this->createRemoteSharesByParentsQuery([21], [
				['token' => 'missing'],
				['token' => 'delete-fails'],
				['token' => 'valid'],
			], $shareWith));

		$shareToDeleteFail = $this->createMock(IShare::class);
		$shareToDelete = $this->createMock(IShare::class);
		$this->shareManager->expects($this->exactly(3))->method('getShareByToken')
			->withConsecutive(['missing'], ['delete-fails'], ['valid'])
			->willReturnCallback(static function (string $token) use ($shareToDeleteFail, $shareToDelete): IShare {
				return match ($token) {
					'missing' => throw new \RuntimeException('Share not found'),
					'delete-fails' => $shareToDeleteFail,
					'valid' => $shareToDelete,
				};
			});
		$this->shareManager->expects($this->exactly(2))->method('deleteShare')
			->withConsecutive([$shareToDeleteFail], [$shareToDelete])
			->willReturnCallback(static function (IShare $share) use ($shareToDeleteFail): void {
				if ($share === $shareToDeleteFail) {
					throw new \RuntimeException('Deletion failed');
				}
			});

		$this->helper->deleteRemoteSharesByParents([21], $shareWith);
	}

	public function testGetRemoteFileReturnsNullWhenExternalShareUserCannotBeResolved(): void {
		$externalShare = $this->getMockBuilder(\stdClass::class)
			->addMethods(['getUser', 'getMountpoint'])
			->getMock();
		$externalShare->method('getUser')->willReturn('remote-user');

		$helper = $this->getMockBuilder(RemoteShareHelper::class)
			->setConstructorArgs($this->getConstructorArgs())
			->onlyMethods(['ensureAcceptRemoteShare'])
			->getMock();
		$helper->expects($this->once())
			->method('ensureAcceptRemoteShare')
			->with('token', 'https://remote.example', 'local-user')
			->willReturn($externalShare);

		$this->userManager->expects($this->once())
			->method('get')
			->with('remote-user')
			->willReturn(null);

		$this->assertNull($helper->getRemoteFile('token', 'https://remote.example', 'local-user'));
	}

	public function testGetRemoteFileReturnsNodeDataWithoutPreviewWhenByIdLookupReturnsEmpty(): void {
		$externalShare = $this->getMockBuilder(\stdClass::class)
			->addMethods(['getUser', 'getMountpoint'])
			->getMock();
		$externalShare->method('getUser')->willReturn('remote-user');
		$externalShare->method('getMountpoint')->willReturn('/Deck/Attachment.pdf');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('remote-user');

		$node = $this->createMock(Node::class);
		$node->method('getId')->willReturn(77);
		$node->method('getSize')->willReturn(2048);
		$node->method('getMimetype')->willReturn('application/pdf');
		$node->method('getName')->willReturn('Attachment.pdf');

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->expects($this->once())
			->method('get')
			->with('/Deck/Attachment.pdf')
			->willReturn($node);
		$userFolder->expects($this->once())
			->method('getById')
			->with(77)
			->willReturn([]);

		$helper = $this->getMockBuilder(RemoteShareHelper::class)
			->setConstructorArgs($this->getConstructorArgs())
			->onlyMethods(['ensureAcceptRemoteShare'])
			->getMock();
		$helper->method('ensureAcceptRemoteShare')->willReturn($externalShare);

		$this->userManager->method('get')->with('remote-user')->willReturn($user);
		$this->rootFolder->method('getUserFolder')->with('remote-user')->willReturn($userFolder);
		$this->preview->expects($this->never())->method('isAvailable');

		$this->assertEquals([
			'path' => '/Deck/Attachment.pdf',
			'fileid' => 77,
			'filesize' => 2048,
			'mimetype' => 'application/pdf',
			'info' => [
				'dirname' => '.',
				'basename' => 'Attachment.pdf',
				'extension' => 'pdf',
				'filename' => 'Attachment',
			],
			'hasPreview' => false,
		], $helper->getRemoteFile('token', 'https://remote.example', 'local-user'));
	}

	public function testGetRemoteFileReturnsResolvedFileDataWhenByIdLookupHasEntries(): void {
		$externalShare = $this->getMockBuilder(\stdClass::class)
			->addMethods(['getUser', 'getMountpoint'])
			->getMock();
		$externalShare->method('getUser')->willReturn('remote-user');
		$externalShare->method('getMountpoint')->willReturn('/Deck/original-name.pdf');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('remote-user');

		$node = $this->createMock(Node::class);
		$node->method('getId')->willReturn(99);

		$file = $this->createMock(Node::class);
		$file->method('getPath')->willReturn('/remote-user/files/deck/Renamed.png');
		$file->method('getId')->willReturn(1001);
		$file->method('getSize')->willReturn(4096);
		$file->method('getMimeType')->willReturn('image/png');
		$file->method('getName')->willReturn('Renamed.png');

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')->with('/Deck/original-name.pdf')->willReturn($node);
		$userFolder->method('getById')->with(99)->willReturn([$file]);
		$userFolder->method('getRelativePath')
			->with('/remote-user/files/deck/Renamed.png')
			->willReturn('deck/Renamed.png');

		$helper = $this->getMockBuilder(RemoteShareHelper::class)
			->setConstructorArgs($this->getConstructorArgs())
			->onlyMethods(['ensureAcceptRemoteShare'])
			->getMock();
		$helper->method('ensureAcceptRemoteShare')->willReturn($externalShare);

		$this->userManager->method('get')->with('remote-user')->willReturn($user);
		$this->rootFolder->method('getUserFolder')->with('remote-user')->willReturn($userFolder);
		$this->preview->expects($this->once())->method('isAvailable')->with($file)->willReturn(true);

		$this->assertEquals([
			'path' => 'deck/Renamed.png',
			'fileid' => 1001,
			'filesize' => 4096,
			'mimetype' => 'image/png',
			'info' => [
				'dirname' => '.',
				'basename' => 'Renamed.png',
				'extension' => 'png',
				'filename' => 'Renamed',
			],
			'hasPreview' => true,
		], $helper->getRemoteFile('token', 'https://remote.example', 'local-user'));
	}

	private function createBoardSharesQuery(int $boardId, array $rows): IQueryBuilder {
		$qb = $this->createMock(IQueryBuilder::class);
		$expr = $this->createMock(IExpressionBuilder::class);
		$cast = $this->createMock(IQueryFunction::class);
		$qb->method('expr')->willReturn($expr);
		$expr->expects($this->once())->method('castColumn')
			->with('c.id', IQueryBuilder::PARAM_STR)->willReturn($cast);
		$expr->expects($this->exactly(4))->method('eq')
			->withConsecutive([$cast, 's.share_with'], ['st.id', 'c.stack_id'], ['s.share_type', ':type'], ['st.board_id', ':board'])
			->willReturnOnConsecutiveCalls('card join', 'stack join', 'deck type', 'board');
		$qb->expects($this->exactly(2))->method('createNamedParameter')
			->withConsecutive([IShare::TYPE_DECK, IQueryBuilder::PARAM_INT], [$boardId, IQueryBuilder::PARAM_INT])
			->willReturnOnConsecutiveCalls(':type', ':board');
		$qb->expects($this->once())->method('select')->with('s.id')->willReturnSelf();
		$qb->expects($this->once())->method('from')->with('share', 's')->willReturnSelf();
		$qb->expects($this->exactly(2))->method('innerJoin')
			->withConsecutive(['s', 'deck_cards', 'c', 'card join'], ['c', 'deck_stacks', 'st', 'stack join'])->willReturnSelf();
		$qb->expects($this->once())->method('where')->with('deck type')->willReturnSelf();
		$qb->expects($this->once())->method('andWhere')->with('board')->willReturnSelf();
		$qb->expects($this->once())->method('executeQuery')->willReturn($this->createQueryResult($rows));
		return $qb;
	}

	private function createRemoteSharesQuery(array $parentIds, string $cloudId, array $rows): IQueryBuilder {
		$qb = $this->createMock(IQueryBuilder::class);
		$expr = $this->createMock(IExpressionBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$expr->expects($this->exactly(2))->method('eq')
			->withConsecutive(['share_type', ':type'], ['share_with', ':cloud'])->willReturnOnConsecutiveCalls('remote type', 'recipient');
		$expr->expects($this->once())->method('in')->with('parent', ':parents')->willReturn('parents');
		$qb->expects($this->exactly(3))->method('createNamedParameter')
			->withConsecutive([IShare::TYPE_REMOTE, IQueryBuilder::PARAM_INT], [$parentIds, IQueryBuilder::PARAM_INT_ARRAY], [$cloudId])
			->willReturnOnConsecutiveCalls(':type', ':parents', ':cloud');
		$qb->expects($this->once())->method('select')->with('token')->willReturnSelf();
		$qb->expects($this->once())->method('from')->with('share')->willReturnSelf();
		$qb->expects($this->once())->method('where')->with('remote type')->willReturnSelf();
		$qb->expects($this->exactly(2))->method('andWhere')->withConsecutive(['parents'], ['recipient'])->willReturnSelf();
		$qb->expects($this->once())->method('executeQuery')->willReturn($this->createQueryResult($rows));
		return $qb;
	}

	private function createExternalSharesQuery(array $shareIds, string $cloudId, array $rows): IQueryBuilder {
		$qb = $this->createMock(IQueryBuilder::class);
		$expr = $this->createMock(IExpressionBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$expr->expects($this->once())->method('in')->with('id', ':ids')->willReturn('ids');
		$expr->expects($this->once())->method('eq')->with('uid_initiator', ':cloud')->willReturn('initiator');
		$qb->expects($this->exactly(2))->method('createNamedParameter')
			->withConsecutive([$shareIds, IQueryBuilder::PARAM_INT_ARRAY], [$cloudId])
			->willReturnOnConsecutiveCalls(':ids', ':cloud');
		$qb->expects($this->once())->method('select')->with('id')->willReturnSelf();
		$qb->expects($this->once())->method('from')->with('share')->willReturnSelf();
		$qb->expects($this->once())->method('where')->with('ids')->willReturnSelf();
		$qb->expects($this->once())->method('andWhere')->with('initiator')->willReturnSelf();
		$qb->expects($this->once())->method('executeQuery')->willReturn($this->createQueryResult($rows));
		return $qb;
	}

	private function createRemoteSharesByParentsQuery(array $parentIds, array $rows, ?string $shareWith = null): IQueryBuilder {
		$qb = $this->createMock(IQueryBuilder::class);
		$expr = $this->createMock(IExpressionBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$eqCalls = [['share_type', ':type']];
		$eqResults = ['remote type'];
		if ($shareWith !== null) {
			$eqCalls[] = ['share_with', ':shareWith'];
			$eqResults[] = 'recipient';
		}
		$expr->expects($this->exactly(count($eqCalls)))->method('eq')
			->withConsecutive(...$eqCalls)->willReturnOnConsecutiveCalls(...$eqResults);
		$expr->expects($this->once())->method('in')->with('parent', ':parents')->willReturn('parents');
		$qb->expects($this->exactly($shareWith === null ? 2 : 3))->method('createNamedParameter')
			->withConsecutive(...array_merge(
				[[IShare::TYPE_REMOTE, IQueryBuilder::PARAM_INT], [$parentIds, IQueryBuilder::PARAM_INT_ARRAY]],
				$shareWith === null ? [] : [[$shareWith]],
			))
			->willReturnOnConsecutiveCalls(...array_merge([':type', ':parents'], $shareWith === null ? [] : [':shareWith']));
		$qb->expects($this->once())->method('select')->with('token')->willReturnSelf();
		$qb->expects($this->once())->method('from')->with('share')->willReturnSelf();
		$qb->expects($this->once())->method('where')->with('remote type')->willReturnSelf();
		$qb->expects($this->exactly($shareWith === null ? 1 : 2))->method('andWhere')
			->withConsecutive(...($shareWith === null ? [['parents']] : [['parents'], ['recipient']]))
			->willReturnSelf();
		$qb->expects($this->once())->method('executeQuery')->willReturn($this->createQueryResult($rows));
		return $qb;
	}

	private function createQueryResult(array $rows): IResult {
		$result = $this->createMock(IResult::class);
		$result->expects($this->exactly(count($rows) + 1))->method('fetchAssociative')
			->willReturnOnConsecutiveCalls(...array_merge($rows, [false]));
		$result->expects($this->once())->method('closeCursor')->willReturn(true);
		return $result;
	}

	private function createHelper(): RemoteShareHelper {
		return new RemoteShareHelper(...$this->getConstructorArgs());
	}

	/**
	 * @return array<int, mixed>
	 */
	private function getConstructorArgs(): array {
		return [
			$this->dbConnection,
			$this->shareManager,
			$this->attachmentCacheHelper,
			$this->userManager,
			$this->cloudIdManager,
			$this->configService,
			$this->jobList,
			$this->rootFolder,
			$this->preview,
			$this->mountManager,
			$this->setupManager,
			$this->container,
		];
	}
}
