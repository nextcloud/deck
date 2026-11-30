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

	public function testDeleteRemoteSharesByParentsReturnsEarlyWhenNoParentIds(): void {
		$this->dbConnection->expects($this->never())->method('getQueryBuilder');
		$this->shareManager->expects($this->never())->method('getShareByToken');
		$this->shareManager->expects($this->never())->method('deleteShare');

		$this->helper->deleteRemoteSharesByParents([]);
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
