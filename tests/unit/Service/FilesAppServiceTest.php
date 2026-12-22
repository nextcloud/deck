<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Service;

use OCA\Deck\BadRequestException;
use OCA\Deck\Db\Attachment;
use OCA\Deck\NoPermissionException;
use OCA\Deck\Sharing\DeckShareProvider;
use OCA\Deck\Sharing\RemoteShareHelper;
use OCA\Files_Sharing\External\ExternalShare;
use OCP\Constants;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Federation\ICloudIdManager;
use OCP\Files\File;
use OCP\Files\IFilenameValidator;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IPreview;
use OCP\IRequest;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class FilesAppServiceTest extends TestCase {

	private IRequest&MockObject $request;
	private IFilenameValidator&MockObject $filenameValidator;
	private IL10N&MockObject $l10n;
	private \OCP\Files\IRootFolder&MockObject $rootFolder;
	private ConfigService&MockObject $configService;
	private \OCP\Share\IManager&MockObject $shareManager;
	private DeckShareProvider&MockObject $shareProvider;
	private PermissionService&MockObject $permissionService;
	private ICloudIdManager&MockObject $cloudIdManager;
	private RemoteShareHelper&MockObject $remoteShareHelper;
	private IPreview&MockObject $preview;
	private IDBConnection&MockObject $connection;
	private FilesAppService $filesAppService;

	public function setUp(): void {
		parent::setUp();
		$this->request = $this->createMock(IRequest::class);
		$this->filenameValidator = $this->createMock(IFilenameValidator::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->expects($this->any())
			->method('t')
			->willReturnCallback(fn ($string, $args = []) => vsprintf($string, $args));

		$this->rootFolder = $this->createMock(\OCP\Files\IRootFolder::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->shareManager = $this->createMock(\OCP\Share\IManager::class);
		$this->shareProvider = $this->createMock(DeckShareProvider::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
		$this->remoteShareHelper = $this->createMock(RemoteShareHelper::class);
		$this->preview = $this->createMock(IPreview::class);
		$this->connection = $this->createMock(IDBConnection::class);
		$this->filesAppService = $this->makeFilesAppService('admin');
	}

	private function makeFilesAppService(?string $userId): FilesAppService {
		return new FilesAppService(
			$this->request,
			$this->l10n,
			$this->rootFolder,
			$this->shareManager,
			$this->configService,
			$this->shareProvider,
			$this->preview,
			$this->createMock(\OCP\Files\IMimeTypeDetector::class),
			$this->permissionService,
			$this->createMock(\OCA\Deck\Db\CardMapper::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
			$this->connection,
			$this->filenameValidator,
			$this->cloudIdManager,
			$this->remoteShareHelper,
			$userId
		);
	}

	/** @return array{Attachment, IShare&MockObject, File&MockObject} */
	private function prepareAttachment(string $requestUser = 'admin'): array {
		$attachment = new Attachment();
		$attachment->setId(42);
		$attachment->setCardId(123);
		$share = $this->createMock(IShare::class);
		$file = $this->createMock(File::class);
		$this->shareProvider->expects($this->once())->method('getShareById')->with('42')->willReturn($share);
		$share->method('getSharedWith')->willReturn('123');
		$share->method('getNode')->willReturn($file);
		$this->permissionService->method('getUserId')->willReturn($requestUser);
		$this->cloudIdManager->method('isValidCloudId')->with($requestUser)->willReturn($requestUser !== 'admin');
		return [$attachment, $share, $file];
	}

	public function testExtendDataWithLocalFile(): void {
		[$attachment, $share, $node] = $this->prepareAttachment();
		$node->method('getId')->willReturn(55);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ);
		$folder = $this->createMock(\OCP\Files\IUserFolder::class);
		$this->rootFolder->expects($this->once())->method('getUserFolder')->with('admin')->willReturn($folder);
		$file = $this->createMock(File::class);
		$folder->expects($this->once())->method('getFirstNodeById')->with(55)->willReturn($file);
		$file->method('getPath')->willReturn('/admin/files/deck/report.txt');
		$folder->method('getRelativePath')->with('/admin/files/deck/report.txt')->willReturn('deck/report.txt');
		$file->method('getId')->willReturn(55);
		$file->method('getName')->willReturn('report.txt');
		$file->method('getSize')->willReturn(1234);
		$file->method('getMimeType')->willReturn('text/plain');
		$this->preview->expects($this->once())->method('isAvailable')->with($file)->willReturn(true);
		$this->remoteShareHelper->expects($this->never())->method('findFederatedAttachmentShareToken');

		$this->assertSame($attachment, $this->filesAppService->extendData($attachment));
		$this->assertSame([
			'path' => 'deck/report.txt',
			'fileid' => 55,
			'data' => 'report.txt',
			'filesize' => 1234,
			'mimetype' => 'text/plain',
			'info' => pathinfo('report.txt'),
			'hasPreview' => true,
			'permissions' => Constants::PERMISSION_READ,
		], $attachment->getExtendedData());
	}

	public function testExtendDataWhenFileIsNotInUserFolder(): void {
		[$attachment, , $node] = $this->prepareAttachment();
		$node->method('getId')->willReturn(55);
		$folder = $this->createMock(\OCP\Files\IUserFolder::class);
		$this->rootFolder->method('getUserFolder')->with('admin')->willReturn($folder);
		$folder->expects($this->once())->method('getFirstNodeById')->with(55)->willReturn(null);
		$this->preview->expects($this->never())->method('isAvailable');

		$this->assertSame($attachment, $this->filesAppService->extendData($attachment));
		$this->assertSame([], $attachment->getExtendedData());
	}

	public function testExtendDataWithoutLocalUser(): void {
		[$attachment] = $this->prepareAttachment();
		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$this->assertSame($attachment, $this->makeFilesAppService(null)->extendData($attachment));
		$this->assertSame([], $attachment->getExtendedData());
	}

	/** @dataProvider externalShareProvider */
	public function testExtendDataForFederatedOwner(bool $found): void {
		[$attachment, $share, $file] = $this->prepareAttachment('alice@example.com');
		$share->method('getSharedBy')->willReturn('alice@example.com');
		$file->method('getName')->willReturn('remote.txt');
		$externalShare = false;
		if ($found) {
			$externalShare = new ExternalShare();
			$externalShare->setRefreshToken('refresh-token');
		}
		$this->remoteShareHelper->expects($this->once())->method('findRootExternalShare')
			->with($share, 'alice@example.com')->willReturn($externalShare);
		$this->shareManager->expects($this->never())->method('createShare');

		$this->assertSame($attachment, $this->makeFilesAppService(null)->extendData($attachment));
		$this->assertSame(['data' => 'remote.txt', 'shareToken' => $found ? 'refresh-token' : null], $attachment->getExtendedData());
	}

	public static function externalShareProvider(): array {
		return ['found' => [true], 'missing' => [false]];
	}

	/** @dataProvider externalShareProvider */
	public function testExtendDataForFederatedOwnerWithLocalUser(bool $found): void {
		[$attachment, $share, $node] = $this->prepareAttachment('alice@example.com');
		$share->method('getSharedBy')->willReturn('alice@example.com');
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ);
		$node->method('getId')->willReturn(55);
		$node->method('getName')->willReturn('remote.txt');
		$externalShare = new ExternalShare();
		$externalShare->setRefreshToken('refresh-token');
		$this->remoteShareHelper->expects($this->once())->method('findRootExternalShare')
			->with($share, 'alice@example.com')->willReturn($externalShare);
		$folder = $this->createMock(\OCP\Files\IUserFolder::class);
		$this->rootFolder->expects($this->once())->method('getUserFolder')->with('admin')->willReturn($folder);
		$file = $this->createMock(File::class);
		$folder->expects($this->once())->method('getFirstNodeById')->with(55)->willReturn($found ? $file : null);
		$file->method('getPath')->willReturn('/admin/files/local.txt');
		$file->method('getName')->willReturn('local.txt');
		$file->method('getId')->willReturn(55);
		$file->method('getSize')->willReturn(10);
		$file->method('getMimeType')->willReturn('text/plain');
		$folder->method('getRelativePath')->with('/admin/files/local.txt')->willReturn('local.txt');
		$this->preview->method('isAvailable')->with($file)->willReturn(false);

		$this->assertSame($attachment, $this->filesAppService->extendData($attachment));
		$this->assertSame($found ? [
			'path' => 'local.txt',
			'fileid' => 55,
			'data' => 'local.txt',
			'filesize' => 10,
			'mimetype' => 'text/plain',
			'info' => pathinfo('local.txt'),
			'hasPreview' => false,
			'permissions' => Constants::PERMISSION_READ,
		] : ['data' => 'remote.txt', 'shareToken' => 'refresh-token'], $attachment->getExtendedData());
	}

	public function testExtendDataReusesFederatedShare(): void {
		[$attachment, $share, $file] = $this->prepareAttachment('bob@example.com');
		$share->method('getSharedBy')->willReturn('alice');
		$file->method('getId')->willReturn(55);
		$this->remoteShareHelper->expects($this->once())->method('findFederatedAttachmentShareToken')
			->with(55, 'bob@example.com')->willReturn('existing-token');
		$this->shareManager->expects($this->never())->method('createShare');

		$this->assertSame($attachment, $this->makeFilesAppService(null)->extendData($attachment));
		$this->assertSame(['shareToken' => 'existing-token'], $attachment->getExtendedData());
	}

	public function testExtendDataCreatesFederatedShareAndLinksParent(): void {
		[$attachment, $share, $file] = $this->prepareAttachment('bob@example.com');
		$share->method('getSharedBy')->willReturn('alice');
		$share->method('getShareOwner')->willReturn('alice');
		$share->method('getId')->willReturn('42');
		$file->method('getId')->willReturn(55);
		$this->remoteShareHelper->expects($this->once())->method('findFederatedAttachmentShareToken')
			->with(55, 'bob@example.com')->willReturn(null);
		$remoteShare = $this->createMock(IShare::class);
		$remoteShare->expects($this->once())->method('setNode')->with($file);
		$remoteShare->expects($this->once())->method('setShareType')->with(IShare::TYPE_REMOTE);
		$remoteShare->expects($this->once())->method('setSharedWith')->with('bob@example.com');
		$remoteShare->expects($this->once())->method('setPermissions')->with(Constants::PERMISSION_READ);
		$remoteShare->expects($this->once())->method('setSharedBy')->with('alice');
		$remoteShare->expects($this->once())->method('setShareOwner')->with('alice');
		$remoteShare->method('getId')->willReturn('99');
		$remoteShare->method('getToken')->willReturn('new-token');
		$this->shareManager->expects($this->once())->method('newShare')->willReturn($remoteShare);
		$this->shareManager->expects($this->once())->method('createShare')->with($remoteShare)->willReturn($remoteShare);
		$qb = $this->createMock(IQueryBuilder::class);
		$expr = $this->createMock(IExpressionBuilder::class);
		$this->connection->expects($this->once())->method('getQueryBuilder')->willReturn($qb);
		$qb->expects($this->once())->method('update')->with('share')->willReturnSelf();
		$qb->method('createNamedParameter')->willReturnCallback(static function ($value, $type) {
			self::assertSame(IQueryBuilder::PARAM_INT, $type);
			return ':p' . $value;
		});
		$qb->expects($this->once())->method('set')->with('parent', ':p42')->willReturnSelf();
		$qb->method('expr')->willReturn($expr);
		$expr->expects($this->once())->method('eq')->with('id', ':p99')->willReturn('id = :p99');
		$qb->expects($this->once())->method('andWhere')->with('id = :p99')->willReturnSelf();
		$qb->expects($this->once())->method('executeStatement')->willReturn(1);

		$this->assertSame($attachment, $this->makeFilesAppService(null)->extendData($attachment));
		$this->assertSame(['shareToken' => 'new-token'], $attachment->getExtendedData());
	}

	public function testExtendDataHandlesFederatedShareFailure(): void {
		[$attachment, $share, $file] = $this->prepareAttachment('bob@example.com');
		$share->method('getSharedBy')->willReturn('alice');
		$file->method('getId')->willReturn(55);
		$this->remoteShareHelper->expects($this->once())->method('findFederatedAttachmentShareToken')
			->with(55, 'bob@example.com')->willThrowException(new \RuntimeException('Share failed'));
		$this->shareManager->expects($this->never())->method('createShare');

		$this->assertSame($attachment, $this->makeFilesAppService(null)->extendData($attachment));
		$this->assertSame(['shareToken' => null], $attachment->getExtendedData());
	}

	public function testExtendDataHandlesFederatedShareCreationFailure(): void {
		[$attachment, $share, $file] = $this->prepareAttachment('bob@example.com');
		$share->method('getSharedBy')->willReturn('alice');
		$share->method('getShareOwner')->willReturn('alice');
		$file->method('getId')->willReturn(55);
		$this->remoteShareHelper->expects($this->once())->method('findFederatedAttachmentShareToken')
			->with(55, 'bob@example.com')->willReturn(null);
		$remoteShare = $this->createMock(IShare::class);
		$this->shareManager->expects($this->once())->method('newShare')->willReturn($remoteShare);
		$this->shareManager->expects($this->once())->method('createShare')->with($remoteShare)
			->willThrowException(new \RuntimeException('Share creation failed'));
		$this->connection->expects($this->never())->method('getQueryBuilder');

		$this->assertSame($attachment, $this->makeFilesAppService(null)->extendData($attachment));
		$this->assertSame(['shareToken' => null], $attachment->getExtendedData());
	}

	public function testExtendDataRejectsMissingShare(): void {
		$attachment = new Attachment();
		$attachment->setId(42);
		$attachment->setCardId(123);
		$this->shareProvider->expects($this->once())->method('getShareById')->with('42')->willThrowException(new ShareNotFound());
		$this->expectException(NoPermissionException::class);
		$this->filesAppService->extendData($attachment);
	}

	public function testExtendDataRejectsShareForAnotherCard(): void {
		$attachment = new Attachment();
		$attachment->setId(42);
		$attachment->setCardId(123);
		$share = $this->createMock(IShare::class);
		$share->method('getSharedWith')->willReturn('456');
		$share->expects($this->never())->method('getNode');
		$this->shareProvider->expects($this->once())->method('getShareById')->with('42')->willReturn($share);
		$this->expectException(NoPermissionException::class);
		$this->filesAppService->extendData($attachment);
	}

	public function testCreateWithInvalidFilename() {
		$this->expectException(BadRequestException::class);

		$attachment = new Attachment();
		$attachment->setCardId(123);

		$this->request->expects($this->once())
			->method('getUploadedFile')
			->with('file')
			->willReturn([
				'name' => 'test:file.txt',
				'tmp_name' => __FILE__,
				'error' => UPLOAD_ERR_OK,
			]);

		$this->filenameValidator->expects($this->once())
			->method('validateFilename')
			->with('test:file.txt')
			->willThrowException(new \OCP\Files\InvalidPathException('":\" is not allowed inside a file or folder name.'));

		$this->filesAppService->create($attachment);
	}

	public function testCreateWithValidFilename() {
		$attachment = new Attachment();
		$attachment->setCardId(123);

		$this->request->expects($this->once())
			->method('getUploadedFile')
			->with('file')
			->willReturn([
				'name' => 'valid-file.txt',
				'tmp_name' => __FILE__,
				'error' => UPLOAD_ERR_OK,
			]);

		$this->filenameValidator->expects($this->once())
			->method('validateFilename')
			->with('valid-file.txt');

		$userFolder = $this->createMock(\OCP\Files\IUserFolder::class);
		$this->rootFolder->expects($this->any())
			->method('getUserFolder')
			->willReturn($userFolder);

		$this->configService->expects($this->any())
			->method('getAttachmentFolder')
			->willReturn('deck');

		$folder = $this->createMock(\OCP\Files\Folder::class);
		$userFolder->expects($this->any())
			->method('get')
			->willReturn($folder);

		$folder->expects($this->any())
			->method('isShared')
			->willReturn(false);

		$folder->expects($this->any())
			->method('getNonExistingName')
			->willReturnArgument(0);

		$file = $this->createMock(\OCP\Files\File::class);
		$folder->expects($this->any())
			->method('newFile')
			->willReturn($file);

		$file->expects($this->any())
			->method('putContent');

		$file->expects($this->any())
			->method('getName')
			->willReturn('valid-file.txt');

		$share = $this->createMock(\OCP\Share\IShare::class);
		$share->expects($this->any())
			->method('getId')
			->willReturn('123');
		$share->expects($this->any())
			->method('setNode')
			->willReturnSelf();
		$share->expects($this->any())
			->method('setShareType')
			->willReturnSelf();
		$share->expects($this->any())
			->method('setSharedWith')
			->willReturnSelf();
		$share->expects($this->any())
			->method('setPermissions')
			->willReturnSelf();
		$share->expects($this->any())
			->method('setSharedBy')
			->willReturnSelf();

		$this->shareManager->expects($this->any())
			->method('newShare')
			->willReturn($share);
		$this->shareManager->expects($this->any())
			->method('createShare')
			->willReturn($share);

		try {
			$this->filesAppService->create($attachment);
		} catch (BadRequestException $e) {
			$this->fail('Validation should pass for valid filename, but BadRequestException was thrown: ' . $e->getMessage());
		} catch (\Exception $e) {
			// Other exceptions are expected since not everything is mocked.
		}
	}

	private function mockShare(int $permissions): \OCP\Share\IShare&MockObject {
		$share = $this->createMock(\OCP\Share\IShare::class);
		$share->method('getSharedWith')->willReturn('123');
		$share->method('getNodeId')->willReturn(279);
		$share->method('getPermissions')->willReturn($permissions);
		$this->shareProvider->method('getShareById')->with('6')->willReturn($share);
		return $share;
	}

	private function createUpdateAttachment(): Attachment {
		$attachment = new Attachment();
		$attachment->setId(6);
		$attachment->setCardId(123);
		return $attachment;
	}

	public function testUpdateUsesCurrentUsersNode() {
		$share = $this->mockShare(\OCP\Constants::PERMISSION_READ | \OCP\Constants::PERMISSION_UPDATE);
		$share->expects($this->never())->method('getNode');

		$readOnlyFile = $this->createMock(\OCP\Files\File::class);
		$readOnlyFile->method('getPermissions')->willReturn(\OCP\Constants::PERMISSION_READ);
		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('getPermissions')->willReturn(\OCP\Constants::PERMISSION_READ | \OCP\Constants::PERMISSION_UPDATE);
		$userFolder = $this->createMock(\OCP\Files\IUserFolder::class);
		$userFolder->expects($this->once())
			->method('getById')
			->with(279)
			->willReturn([$readOnlyFile, $file]);
		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('admin')
			->willReturn($userFolder);

		$this->request->method('getUploadedFile')
			->with('file')
			->willReturn([
				'name' => 'normal.md',
				'tmp_name' => __FILE__,
				'error' => UPLOAD_ERR_OK,
			]);
		$readOnlyFile->expects($this->never())->method('putContent');
		$file->expects($this->once())->method('putContent');

		$attachment = $this->filesAppService->update($this->createUpdateAttachment());
		$this->assertEquals('normal.md', $attachment->getData());
	}

	public function testUpdateRejectsWhenNoNodeIsWritable() {
		$this->mockShare(\OCP\Constants::PERMISSION_READ | \OCP\Constants::PERMISSION_UPDATE);
		$readOnlyFile = $this->createMock(\OCP\Files\File::class);
		$readOnlyFile->method('getPermissions')->willReturn(\OCP\Constants::PERMISSION_READ);
		$userFolder = $this->createMock(\OCP\Files\IUserFolder::class);
		$userFolder->method('getById')->willReturn([$readOnlyFile]);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$this->request->expects($this->never())->method('getUploadedFile');
		$this->expectException(NoPermissionException::class);
		$this->filesAppService->update($this->createUpdateAttachment());
	}

	public function testUpdateNodeNotAccessibleForUser() {
		$this->mockShare(\OCP\Constants::PERMISSION_READ | \OCP\Constants::PERMISSION_UPDATE);
		$userFolder = $this->createMock(\OCP\Files\IUserFolder::class);
		$userFolder->method('getById')->willReturn([]);
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$this->expectException(\OCP\Files\NotFoundException::class);
		$this->filesAppService->update($this->createUpdateAttachment());
	}
}
