<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2018 Julius Härtl <jus@bitgrid.net>
 *
 * @author Julius Härtl <jus@bitgrid.net>
 *
 * @license GNU AGPL version 3 or any later version
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 *
 */

namespace OCA\Deck\Service;

use OCA\Deck\Activity\ActivityManager;
use OCA\Deck\AppInfo\Application;
use OCA\Deck\Cache\AttachmentCacheHelper;
use OCA\Deck\Cron\ScanFederatedAttachment;
use OCA\Deck\Db\Acl;
use OCA\Deck\Db\Attachment;
use OCA\Deck\Db\AttachmentMapper;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\Db\ChangeHelper;
use OCA\Deck\InvalidAttachmentType;
use OCA\Deck\NoPermissionException;
use OCA\Deck\NotFoundException;
use OCA\Deck\Sharing\RemoteShareHelper;
use OCA\Deck\Validators\AttachmentServiceValidator;
use OCP\AppFramework\Http\Response;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Test\TestCase;

/** @internal Just for testing the service registration */
class MyAttachmentService implements IAttachmentService {
	public function extendData(Attachment $attachment) {
	}
	public function display(Attachment $attachment) {
	}
	public function create(Attachment $attachment) {
	}
	public function update(Attachment $attachment) {
	}
	public function delete(Attachment $attachment) {
	}
	public function allowUndo() {
	}
	public function markAsDeleted(Attachment $attachment) {
	}
}

class AttachmentServiceTest extends TestCase {

	/** @var IUserManager|MockObject */
	private $userManager;
	/** @var ConfigService */
	private $configService;
	/** @var AttachmentMapper|MockObject */
	private $attachmentMapper;
	/** @var CardMapper|MockObject */
	private $cardMapper;
	/** @var PermissionService|MockObject */
	private $permissionService;
	/** @var string */
	private $userId = 'admin';
	/** @var Application|MockObject */
	private $application;
	private $attachmentCacheHelper;
	/** @var AttachmentService */
	private $attachmentService;
	/** @var MockObject */
	private $attachmentServiceImpl;
	/** @var ActivityManager */
	private $activityManager;
	private $appContainer;
	/** @var IL10N */
	private $l10n;
	/** @var ChangeHelper */
	private $changeHelper;
	/**
	 * @var IAttachmentService|MockObject
	 */
	private $filesAppServiceImpl;
	/**
	 * @var AttachmentServiceValidator
	 */
	private $attachmentServiceValidator;
	private IEventDispatcher&MockObject $eventDispatcher;
	/** @var list<CriticalActionPerformedEvent> */
	private array $auditEvents = [];
	/** @var RemoteShareHelper|MockObject */
	private $remoteShareHelper;
	/**
	 * @var ICloudIdManager|MockObject
	 */
	private $cloudIdManager;
	/**
	 * @var IJobList|MockObject
	 */
	private $jobList;

	public function setUp(): void {
		parent::setUp();

		$this->attachmentServiceImpl = $this->createMock(IAttachmentService::class);
		$this->filesAppServiceImpl = $this->createMock(IAttachmentService::class);

		$this->appContainer = $this->createMock(ContainerInterface::class);

		$this->configService = $this->createMock(ConfigService::class);

		$this->userManager = $this->createMock(IUserManager::class);
		$this->attachmentMapper = $this->createMock(AttachmentMapper::class);
		$this->cardMapper = $this->createMock(CardMapper::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->application = $this->createMock(Application::class);
		$this->attachmentCacheHelper = $this->createMock(AttachmentCacheHelper::class);
		$this->activityManager = $this->createMock(ActivityManager::class);
		$this->remoteShareHelper = $this->createMock(RemoteShareHelper::class);
		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
		$this->jobList = $this->createMock(IJobList::class);

		$this->appContainer->expects($this->exactly(2))
			->method('get')
			->willReturnMap([
				[FileService::class, $this->attachmentServiceImpl],
				[FilesAppService::class, $this->filesAppServiceImpl],
			]);

		$this->application->expects($this->any())
			->method('getContainer')
			->willReturn($this->appContainer);

		$this->l10n = $this->createMock(IL10N::class);
		$this->changeHelper = $this->createMock(ChangeHelper::class);
		$this->attachmentServiceValidator = $this->createMock(AttachmentServiceValidator::class);
		$this->auditEvents = [];
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					$this->auditEvents[] = $event;
				}
			});

		$this->attachmentService = new AttachmentService(
			$this->configService,
			$this->attachmentMapper,
			$this->cardMapper,
			$this->userManager,
			$this->changeHelper,
			$this->permissionService,
			$this->application,
			$this->attachmentCacheHelper,
			$this->userId,
			$this->l10n,
			$this->activityManager,
			$this->attachmentServiceValidator,
			$this->eventDispatcher,
			$this->remoteShareHelper,
			$this->cloudIdManager,
			$this->jobList,
		);
	}

	public function testRegisterAttachmentService() {
		$application = $this->createMock(Application::class);
		$appContainer = $this->createMock(ContainerInterface::class);
		$fileServiceMock = $this->createMock(FileService::class);
		$fileAppServiceMock = $this->createMock(FilesAppService::class);

		$appContainer->expects($this->exactly(3))
			->method('get')
			->withConsecutive(
				[FileService::class],
				[FilesAppService::class],
				[MyAttachmentService::class]
			)
			->willReturnOnConsecutiveCalls(
				$fileServiceMock,
				$fileAppServiceMock,
				new MyAttachmentService()
			);

		$application->expects($this->any())
			->method('getContainer')
			->willReturn($appContainer);
		$attachmentService = new AttachmentService(
			$this->configService,
			$this->attachmentMapper,
			$this->cardMapper,
			$this->userManager,
			$this->changeHelper,
			$this->permissionService,
			$application,
			$this->attachmentCacheHelper,
			$this->userId,
			$this->l10n,
			$this->activityManager,
			$this->attachmentServiceValidator,
			$this->eventDispatcher,
			$this->remoteShareHelper,
			$this->cloudIdManager,
			$this->jobList,
		);
		$attachmentService->registerAttachmentService('custom', MyAttachmentService::class);
		$this->assertEquals($fileServiceMock, $attachmentService->getService('deck_file'));
		$this->assertEquals(MyAttachmentService::class, get_class($attachmentService->getService('custom')));
	}

	public function testRegisterAttachmentServiceNotExisting() {
		$this->expectException(InvalidAttachmentType::class);
		$application = $this->createMock(Application::class);
		$appContainer = $this->createMock(ContainerInterface::class);
		$fileServiceMock = $this->createMock(FileService::class);
		$fileAppServiceMock = $this->createMock(FilesAppService::class);

		$appContainer->expects($this->exactly(3))
			->method('get')
			->willReturnMap([
				[FileService::class, $fileServiceMock],
				[FilesAppService::class, $fileAppServiceMock],
				[MyAttachmentService::class, new MyAttachmentService()],
			]);

		$application->expects($this->any())
			->method('getContainer')
			->willReturn($appContainer);

		$attachmentService = new AttachmentService(
			$this->configService,
			$this->attachmentMapper,
			$this->cardMapper,
			$this->userManager,
			$this->changeHelper,
			$this->permissionService,
			$application,
			$this->attachmentCacheHelper,
			$this->userId,
			$this->l10n,
			$this->activityManager,
			$this->attachmentServiceValidator,
			$this->eventDispatcher,
			$this->remoteShareHelper,
			$this->cloudIdManager,
			$this->jobList,
		);
		$attachmentService->registerAttachmentService('custom', MyAttachmentService::class);
		$attachmentService->getService('deck_file_invalid');
	}

	private function mockPermission($permission) {
		$this->permissionService->expects($this->once())
			->method('checkPermission')
			->with($this->cardMapper, 123, $permission);
	}

	private function createAttachment($type, $data) {
		$attachment = new Attachment();
		$attachment->setType($type);
		$attachment->setData($data);
		$attachment->setCardId(123);
		return $attachment;
	}

	public function testFindAll() {
		$this->mockPermission(Acl::PERMISSION_READ);
		$attachments = [
			$this->createAttachment('deck_file', 'file1'),
			$this->createAttachment('deck_file', 'file2'),
			$this->createAttachment('deck_file_invalid', 'file3'),
		];
		$this->attachmentMapper->expects($this->once())
			->method('findAll')
			->with(123)
			->willReturn($attachments);

		$this->attachmentServiceImpl->expects($this->exactly(2))
			->method('extendData')
			->withConsecutive(
				[$attachments[0]],
				[$attachments[1]],
			)
			->willReturnOnConsecutiveCalls(
				$attachments[0],
				$attachments[1],
			);

		$this->assertEquals($attachments, $this->attachmentService->findAll(123, false));
	}

	public function testFindAllWithDeleted() {
		$this->mockPermission(Acl::PERMISSION_READ);
		$attachments = [
			$this->createAttachment('deck_file', 'file1'),
			$this->createAttachment('deck_file', 'file2'),
			$this->createAttachment('deck_file_invalid', 'file3'),
		];
		$attachmentsDeleted = [
			$this->createAttachment('deck_file', 'file4'),
			$this->createAttachment('deck_file', 'file5'),
			$this->createAttachment('deck_file_invalid', 'file6'),
		];
		$this->attachmentMapper->expects($this->once())
			->method('findAll')
			->with(123)
			->willReturn($attachments);
		$this->configService->expects($this->once())
			->method('getTrashRetention')
			->willReturn(3600);
		$this->attachmentMapper->expects($this->once())
			->method('findToDelete')
			->with($this->anything(), 123, false)
			->willReturn($attachmentsDeleted);

		$this->attachmentServiceImpl->expects($this->exactly(4))
			->method('extendData')
			->withConsecutive(
				[$attachments[0]],
				[$attachments[1]],
				[$attachmentsDeleted[0]],
				[$attachmentsDeleted[1]]
			);

		$this->assertEquals(array_merge($attachments, $attachmentsDeleted), $this->attachmentService->findAll(123, true));
	}

	public function testCount() {
		$this->attachmentCacheHelper->expects($this->once())->method('getAttachmentCount')->with(123)->willReturn(null);
		$this->attachmentMapper->expects($this->once())->method('findCountByCardIds')->with([123])->willReturn([123 => 4]);
		$this->attachmentCacheHelper->expects($this->once())->method('setAttachmentCount')->with(123, 4);
		$this->assertEquals(4, $this->attachmentService->count(123));
	}

	public function testCountCacheHit() {
		$this->attachmentCacheHelper->expects($this->once())->method('getAttachmentCount')->with(123)->willReturn(4);
		$this->assertEquals(4, $this->attachmentService->count(123));
	}

	public function testCreate() {
		$attachment = $this->createAttachment('deck_file', 'file_name.jpg');
		$expected = $this->createAttachment('deck_file', 'file_name.jpg');
		$this->mockPermission(Acl::PERMISSION_EDIT);
		$this->attachmentCacheHelper->expects($this->once())->method('clearAttachmentCount')->with(123);
		$this->attachmentServiceImpl->expects($this->once())
			->method('create');
		$this->attachmentMapper->expects($this->once())
			->method('insert')
			->willReturn($attachment);
		$this->attachmentServiceImpl->expects($this->once())
			->method('extendData')
			->willReturnCallback(function ($a) {
				$a->setExtendedData(['mime' => 'image/jpeg']);
			});

		$actual = $this->attachmentService->create(123, 'deck_file', 'file_name.jpg');

		$expected->setExtendedData([
			'mime' => 'image/jpeg',
			'attachmentCreator' => [
				'displayName' => '',
				'id' => '',
				'email' => null,
			],
		]);
		$this->assertEquals($expected, $actual);
		$this->assertAuditOperations(['deck.attachment.created']);
	}

	/**
	 * @dataProvider accessTokenProvider
	 */
	public function testAcceptRemoteAttachment(?string $accessToken): void {
		$this->mockPermission(Acl::PERMISSION_EDIT);
		$this->cardMapper->expects($this->once())->method('findBoardId')->with(123)->willReturn(42);
		$this->permissionService->expects($this->once())->method('userCanShareBoard')->with(42, 'receiver')->willReturn(true);
		$this->permissionService->expects($this->once())->method('getUserId')->willReturn('sender@remote.example');
		$this->permissionService->expects($this->once())->method('getAccessToken')->willReturn($accessToken);
		$this->cloudIdManager->expects($this->once())->method('isValidCloudId')->with('sender@remote.example')->willReturn(true);
		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->expects($this->once())->method('getRemote')->willReturn('remote.example');
		$this->cloudIdManager->expects($this->once())->method('resolveCloudId')->with('sender@remote.example')->willReturn($cloudId);
		$share = new class {
			public function getId(): int {
				return 456;
			}
			public function getUser(): string {
				return 'share-owner';
			}
		};
		$this->remoteShareHelper->expects($this->once())->method('ensureAcceptRemoteShare')
			->with('share-token', 'remote.example', 'receiver')->willReturn($share);
		$this->jobList->expects($this->once())->method('add')->with(ScanFederatedAttachment::class, [
			'cardId' => 123,
			'shareId' => 456,
			'userId' => 'share-owner',
			'accessToken' => $accessToken,
		]);

		$this->attachmentService->acceptRemoteAttachment(123, 'share-token', 'receiver');
	}

	public function accessTokenProvider(): array {
		return [['access-token'], [null]];
	}

	public function testAcceptRemoteAttachmentWithoutEditPermission(): void {
		$this->permissionService->expects($this->once())->method('checkPermission')
			->with($this->cardMapper, 123, Acl::PERMISSION_EDIT)
			->willThrowException(new NoPermissionException('Permission denied'));
		$this->cardMapper->expects($this->never())->method('findBoardId');
		$this->remoteShareHelper->expects($this->never())->method('ensureAcceptRemoteShare');
		$this->jobList->expects($this->never())->method('add');
		$this->expectException(NoPermissionException::class);
		$this->expectExceptionMessage('Permission denied');

		$this->attachmentService->acceptRemoteAttachment(123, 'share-token', 'receiver');
	}

	public function testAcceptRemoteAttachmentWithoutSharePermission(): void {
		$this->mockPermission(Acl::PERMISSION_EDIT);
		$this->cardMapper->expects($this->once())->method('findBoardId')->with(123)->willReturn(42);
		$this->permissionService->expects($this->once())->method('userCanShareBoard')->with(42, 'receiver')->willReturn(false);
		$this->permissionService->expects($this->never())->method('getUserId');
		$this->cloudIdManager->expects($this->never())->method('isValidCloudId');
		$this->remoteShareHelper->expects($this->never())->method('ensureAcceptRemoteShare');
		$this->jobList->expects($this->never())->method('add');
		$this->expectException(NoPermissionException::class);
		$this->expectExceptionMessage('Permission denied for remote attachment');

		$this->attachmentService->acceptRemoteAttachment(123, 'share-token', 'receiver');
	}

	public function testAcceptRemoteAttachmentWithNonFederatedUser(): void {
		$this->mockPermission(Acl::PERMISSION_EDIT);
		$this->cardMapper->expects($this->once())->method('findBoardId')->with(123)->willReturn(42);
		$this->permissionService->expects($this->once())->method('userCanShareBoard')->with(42, 'receiver')->willReturn(true);
		$this->permissionService->expects($this->once())->method('getUserId')->willReturn('local-user');
		$this->cloudIdManager->expects($this->once())->method('isValidCloudId')->with('local-user')->willReturn(false);
		$this->cloudIdManager->expects($this->never())->method('resolveCloudId');
		$this->remoteShareHelper->expects($this->never())->method('ensureAcceptRemoteShare');
		$this->jobList->expects($this->never())->method('add');
		$this->expectException(NoPermissionException::class);
		$this->expectExceptionMessage('Only federated user is allowed');

		$this->attachmentService->acceptRemoteAttachment(123, 'share-token', 'receiver');
	}

	public function testAcceptRemoteAttachmentWhenRemoteShareFails(): void {
		$this->mockPermission(Acl::PERMISSION_EDIT);
		$this->cardMapper->expects($this->once())->method('findBoardId')->with(123)->willReturn(42);
		$this->permissionService->expects($this->once())->method('userCanShareBoard')->with(42, 'receiver')->willReturn(true);
		$this->permissionService->expects($this->once())->method('getUserId')->willReturn('sender@remote.example');
		$this->cloudIdManager->expects($this->once())->method('isValidCloudId')->with('sender@remote.example')->willReturn(true);
		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->expects($this->once())->method('getRemote')->willReturn('remote.example');
		$this->cloudIdManager->expects($this->once())->method('resolveCloudId')->with('sender@remote.example')->willReturn($cloudId);
		$this->remoteShareHelper->expects($this->once())->method('ensureAcceptRemoteShare')
			->with('share-token', 'remote.example', 'receiver')->willThrowException(new \RuntimeException('Share unavailable'));
		$this->permissionService->expects($this->never())->method('getAccessToken');
		$this->jobList->expects($this->never())->method('add');
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Share unavailable');

		$this->attachmentService->acceptRemoteAttachment(123, 'share-token', 'receiver');
	}

	public function testDisplay() {
		$attachment = $this->createAttachment('deck_file', 'filename');
		$response = new Response();
		$this->mockPermission(Acl::PERMISSION_READ);
		$this->attachmentMapper->expects($this->once())
			->method('find')
			->with(1)
			->willReturn($attachment);
		$this->attachmentServiceImpl->expects($this->once())
			->method('display')
			->with($attachment)
			->willReturn($response);
		$actual = $this->attachmentService->display(1, 1);
		$this->assertEquals($response, $actual);
	}

	public function testDisplayInvalid() {
		$this->expectException(NotFoundException::class);
		$attachment = $this->createAttachment('deck_file', 'filename');
		$response = new Response();
		$this->mockPermission(Acl::PERMISSION_READ);
		$this->attachmentMapper->expects($this->once())
			->method('find')
			->with(1)
			->willReturn($attachment);
		$this->attachmentServiceImpl->expects($this->once())
			->method('display')
			->with($attachment)
			->will($this->throwException(new NotFoundException('deck_file')));
		$this->attachmentService->display(1, 1);
	}
	public function testUpdate() {
		$attachment = $this->createAttachment('deck_file', 'file_name.jpg');
		$expected = $this->createAttachment('deck_file', 'file_name.jpg');
		$this->mockPermission(Acl::PERMISSION_EDIT);
		$this->attachmentCacheHelper->expects($this->once())->method('clearAttachmentCount')->with(1);
		$this->attachmentMapper->expects($this->once())
			->method('find')
			->with(1)
			->willReturn($attachment);
		$this->attachmentServiceImpl->expects($this->once())
			->method('update');
		$this->attachmentMapper->expects($this->once())
			->method('update')
			->willReturn($attachment);
		$this->attachmentServiceImpl->expects($this->once())
			->method('extendData')
			->willReturnCallback(function ($a) {
				$a->setExtendedData(['mime' => 'image/jpeg']);
			});

		$actual = $this->attachmentService->update(1, 1, 'file_name.jpg');

		$expected->setExtendedData([
			'mime' => 'image/jpeg',
			'attachmentCreator' => [
				'displayName' => '',
				'id' => '',
				'email' => null,
			],
		]);
		$expected->setLastModified($attachment->getLastModified());
		$this->assertEquals($expected, $actual);
	}

	public function testDelete() {
		$attachment = $this->createAttachment('deck_file', 'file_name.jpg');
		$expected = $this->createAttachment('deck_file', 'file_name.jpg');
		$this->mockPermission(Acl::PERMISSION_EDIT);
		$this->attachmentCacheHelper->expects($this->once())->method('clearAttachmentCount')->with(1);
		$this->attachmentMapper->expects($this->once())
			->method('find')
			->with(1)
			->willReturn($attachment);
		$this->attachmentServiceImpl->expects($this->once())
			->method('allowUndo')
			->willReturn(false);
		$this->attachmentServiceImpl->expects($this->once())
			->method('delete');
		$this->attachmentMapper->expects($this->once())
			->method('delete')
			->willReturn($attachment);
		$actual = $this->attachmentService->delete(1, 1);
		$this->assertEquals($expected, $actual);
		$this->assertAuditOperations(['deck.attachment.deleted']);
	}

	public function testDeleteWithUndo() {
		$attachment = $this->createAttachment('deck_file', 'file_name.jpg');
		$expected = $this->createAttachment('deck_file', 'file_name.jpg');
		$this->mockPermission(Acl::PERMISSION_EDIT);
		$this->attachmentCacheHelper->expects($this->once())->method('clearAttachmentCount')->with(1);
		$this->attachmentMapper->expects($this->once())
			->method('find')
			->with(1)
			->willReturn($attachment);
		$this->attachmentServiceImpl->expects($this->once())
			->method('allowUndo')
			->willReturn(true);
		$this->attachmentServiceImpl->expects($this->once())
			->method('markAsDeleted')
			->willReturnCallback(function ($a) {
				$a->setDeletedAt(23);
			});
		$this->attachmentMapper->expects($this->once())
			->method('update')
			->willReturn($attachment);
		$expected->setDeletedAt(23);
		$actual = $this->attachmentService->delete(1, 1);
		$this->assertEquals($expected, $actual);
		$this->assertAuditOperations(['deck.attachment.deleted']);
	}

	public function testRestore() {
		$attachment = $this->createAttachment('deck_file', 'file_name.jpg');
		$expected = $this->createAttachment('deck_file', 'file_name.jpg');
		$this->mockPermission(Acl::PERMISSION_EDIT);
		$this->attachmentCacheHelper->expects($this->once())->method('clearAttachmentCount')->with(1);
		$this->attachmentMapper->expects($this->once())
			->method('find')
			->with(1)
			->willReturn($attachment);
		$this->attachmentServiceImpl->expects($this->once())
			->method('allowUndo')
			->willReturn(true);
		$this->attachmentMapper->expects($this->once())
			->method('update')
			->willReturn($attachment);
		$expected->setDeletedAt(0);
		$actual = $this->attachmentService->restore(1, 1);
		$this->assertEquals($expected, $actual);
		$this->assertAuditOperations(['deck.attachment.restored']);
		$this->assertSame(['attachmentId' => null, 'attachmentType' => 'deck_file', 'cardId' => 123], $this->auditEvents[0]->getParameters());
	}

	public function testRestoreNotAllowed() {
		$this->expectException(NoPermissionException::class);
		$attachment = $this->createAttachment('deck_file', 'file_name.jpg');
		$expected = $this->createAttachment('deck_file', 'file_name.jpg');
		$this->mockPermission(Acl::PERMISSION_EDIT);
		$this->attachmentCacheHelper->expects($this->once())->method('clearAttachmentCount')->with(1);
		$this->attachmentMapper->expects($this->once())
			->method('find')
			->with(1)
			->willReturn($attachment);
		$this->attachmentServiceImpl->expects($this->once())
			->method('allowUndo')
			->willReturn(false);
		$actual = $this->attachmentService->restore(1, 1);
		$this->assertEquals($expected, $actual);
	}

	public function testFileAttachmentIsNotLogged(): void {
		$attachment = $this->createAttachment('file', 'file_name.jpg');
		$this->attachmentMapper->method('find')->willReturn($attachment);
		$this->attachmentServiceImpl->method('allowUndo')->willReturn(false);
		$this->attachmentMapper->method('delete')->willReturn($attachment);
		$this->mockPermission(Acl::PERMISSION_EDIT);

		$this->attachmentService->delete(1, 1, 'file');

		$this->assertSame([], $this->auditEvents);
	}

	/**
	 * @param list<string> $operations
	 */
	private function assertAuditOperations(array $operations): void {
		$this->assertSame($operations, array_map(static fn (CriticalActionPerformedEvent $event): ?string => $event->getOperation(), $this->auditEvents));
	}
}
