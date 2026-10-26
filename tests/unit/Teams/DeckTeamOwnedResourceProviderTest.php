<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Tests\Teams;

use OCA\Deck\Activity\ActivityManager;
use OCA\Deck\BadRequestException;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\NoPermissionException;
use OCA\Deck\Service\BoardService;
use OCA\Deck\Teams\DeckTeamOwnedResourceProvider;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Common\Exception\NotPermittedException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\ITeamResourceProvider;
use OCP\Teams\TeamResource;
use PHPUnit\Framework\TestCase;

final class DeckTeamOwnedResourceProviderTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		if (!interface_exists(ITeamOwnedResourceProvider::class)) {
			$this->markTestSkipped('Requires the core owned resource provider API');
		}
	}

	private function urlGenerator(): IURLGenerator {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $parameters): string => 'https://cloud.example/index.php/apps/deck/board/' . $parameters['boardId']);
		$urls->method('imagePath')->with('deck', 'deck-current.svg')->willReturn('/apps/deck/img/deck-current.svg');
		$urls->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud.example' . $path);
		return $urls;
	}

	private function l10n(): IL10N {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		return $l10n;
	}

	private function session(): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('member');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;
	}

	public function testPhpDiscoversOnlyActiveTeamBoards(): void {
		$service = $this->createMock(BoardService::class);
		$boardMapper = $this->createMock(BoardMapper::class);
		$boards = [];
		foreach ([[1, false, 0, 'team'], [2, true, 0, 'team'], [3, false, 123, 'team'], [5, false, 0, 'other-team']] as [$id, $archived, $deleted, $teamId]) {
			$board = new Board();
			$board->setId($id);
			$board->setTitle('Board ' . $id);
			$board->setColor('0082c9');
			$board->setTeamId($teamId);
			$board->setArchived($archived);
			$board->setDeletedAt($deleted);
			$boards[] = $board;
		}
		$boardMapper->method('find')->willReturnCallback(static function (int $id) use ($boards): Board {
			foreach ($boards as $board) {
				if ($board->getId() === $id) {
					return $board;
				}
			}
			throw new DoesNotExistException('Board not found');
		});
		$provider = new DeckTeamOwnedResourceProvider($service, $boardMapper, $this->urlGenerator(), $this->l10n(), $this->session());
		$result = $provider->getOwnedByTeam('team', ['1', '2', '3', '4', '5']);
		$this->assertSame(['1'], array_map(static fn (TeamResource $resource) => $resource->getId(), $result));
		$this->assertSame('https://cloud.example/index.php/apps/deck/board/1', $result[0]->getUrl());
		$this->assertSame('https://cloud.example/apps/deck/#/board/1', $result[0]->getReferenceUrl());
	}

	public function testNavigationResolvesOnlyPinnedBoardsAndPreservesIcons(): void {
		$board = new Board();
		$board->setId(1);
		$board->setTitle('Board');
		$board->setColor('0082c9');
		$board->setTeamId('team');
		$boardMapper = $this->createMock(BoardMapper::class);
		$boardMapper->expects($this->once())->method('find')->with(1)->willReturn($board);
		$boardMapper->expects($this->never())->method('findAllAttachedToTeam');

		$provider = new DeckTeamOwnedResourceProvider(
			$this->createMock(BoardService::class),
			$boardMapper,
			$this->urlGenerator(),
			$this->l10n(),
			$this->session(),
		);
		$result = $provider->getOwnedByTeam('team', ['1']);

		$this->assertStringContainsString('#0082c9', $result[0]->getIconSvg());
		$this->assertSame('https://cloud.example/apps/deck/img/deck-current.svg', $result[0]->getIconURL());
	}

	public function testCreateActionsIncludeBoard(): void {
		$boardMapper = $this->createMock(BoardMapper::class);
		$boardMapper->expects($this->never())->method('find');
		$provider = new DeckTeamOwnedResourceProvider($this->createMock(BoardService::class), $boardMapper, $this->urlGenerator(), $this->l10n(), $this->session());
		$this->assertSame([], $provider->getOwnedByTeam('team', []));
		$this->assertSame([['id' => 'board', 'label' => 'Add board']], $provider->getCreateActions('team', 'member', null));
	}

	public function testCreationUsesTheAuthorizedTeamAndUser(): void {
		$service = $this->createMock(BoardService::class);
		$board = new Board();
		$board->setId(33);
		$board->setTitle('Team');
		$board->setColor('0082c9');
		$service->expects($this->once())->method('createForTeam')->with('Team', 'member', null, 'team')->willReturn($board);
		$provider = new DeckTeamOwnedResourceProvider($service, $this->createMock(BoardMapper::class), $this->urlGenerator(), $this->l10n(), $this->session());
		$resource = $provider->createResourceForAction('board', 'team', 'Team', 'member', null);
		$this->assertSame('33', $resource->getId());
		$this->assertSame('Team', $resource->getLabel());
	}

	public function testCreationRejectsDifferentAuthenticatedUser(): void {
		$service = $this->createMock(BoardService::class);
		$service->expects($this->never())->method('createForTeam');
		$this->expectException(NotPermittedException::class);
		(new DeckTeamOwnedResourceProvider($service, $this->createMock(BoardMapper::class), $this->urlGenerator(), $this->l10n(), $this->session()))->createResourceForAction('board', 'team', 'Team', 'other', null);
	}

	/**
	 * @dataProvider boardCreationFailures
	 */
	public function testCreationMapsBoardServiceErrors(\Exception $failure, string $expected): void {
		$service = $this->createMock(BoardService::class);
		$service->method('createForTeam')->willThrowException($failure);
		$provider = new DeckTeamOwnedResourceProvider($service, $this->createMock(BoardMapper::class), $this->urlGenerator(), $this->l10n(), $this->session());
		$this->expectException($expected);
		$this->expectExceptionMessage('Board creation failed');

		$provider->createResourceForAction('board', 'team', 'Team', 'member', null);
	}

	public static function boardCreationFailures(): array {
		return [
			[new BadRequestException('Board creation failed'), \InvalidArgumentException::class],
			[new NoPermissionException('Board creation failed'), NotPermittedException::class],
		];
	}

	public function testCreateRejectsUnknownAction(): void {
		$service = $this->createMock(BoardService::class);
		$service->expects($this->never())->method('createForTeam');
		$this->expectException(\InvalidArgumentException::class);
		(new DeckTeamOwnedResourceProvider($service, $this->createMock(BoardMapper::class), $this->urlGenerator(), $this->l10n(), $this->session()))->createResourceForAction('unknown', 'team', 'Team', 'member', null);
	}

	public function testCreationRejectsEmptyNames(): void {
		$service = $this->createMock(BoardService::class);
		$service->expects($this->never())->method('createForTeam');
		$this->expectException(\InvalidArgumentException::class);
		(new DeckTeamOwnedResourceProvider($service, $this->createMock(BoardMapper::class), $this->urlGenerator(), $this->l10n(), $this->session()))->createResourceForAction('board', 'team', ' ', 'member', null);
	}

	public function testImplementsCoreProviderWithoutLoadingATeamsModule(): void {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->expects($this->never())->method('linkTo');
		$provider = new DeckTeamOwnedResourceProvider($this->createMock(BoardService::class), $this->createMock(BoardMapper::class), $urlGenerator, $this->l10n(), $this->session());
		$this->assertInstanceOf(ITeamOwnedResourceProvider::class, $provider);
		$this->assertInstanceOf(ITeamResourceProvider::class, $provider);
	}

	public function testRenameAndDeleteTeamBoard(): void {
		$board = new Board();
		$board->setId(33);
		$board->setTitle('Old');
		$board->setColor('0082c9');
		$board->setTeamId('team');
		$board->setArchived(false);
		$board->setDeletedAt(0);
		$mapper = $this->createMock(BoardMapper::class);
		$mapper->method('find')->with(33)->willReturn($board);
		$renamed = clone $board;
		$renamed->setTitle('New');
		$service = $this->createMock(BoardService::class);
		$service->expects($this->once())->method('update')->with(33, 'New', '0082c9', false)->willReturn($renamed);
		$service->expects($this->once())->method('delete')->with(33)->willReturn($board);
		$provider = new DeckTeamOwnedResourceProvider($service, $mapper, $this->urlGenerator(), $this->l10n(), $this->session());

		$resource = $provider->renameResource('team', '33', 'member', ' New ');
		$this->assertSame('New', $resource->getLabel());
		$this->assertTrue($resource->jsonSerialize()['canRename']);
		$this->assertTrue($resource->jsonSerialize()['canDelete']);
		$provider->deleteResource('team', '33', 'member');
	}

	public function testCannotDeleteBoardBelongingToAnotherTeam(): void {
		$board = new Board();
		$board->setId(33);
		$board->setTeamId('other');
		$mapper = $this->createMock(BoardMapper::class);
		$mapper->method('find')->willReturn($board);
		$service = $this->createMock(BoardService::class);
		$service->expects($this->never())->method('delete');
		$provider = new DeckTeamOwnedResourceProvider($service, $mapper, $this->urlGenerator(), $this->l10n(), $this->session());

		$this->expectException(NotPermittedException::class);
		$provider->deleteResource('team', '33', 'member');
	}

	public function testCannotDeleteMissingBoard(): void {
		$mapper = $this->createMock(BoardMapper::class);
		$mapper->method('find')->willThrowException(new DoesNotExistException('Board not found'));
		$provider = new DeckTeamOwnedResourceProvider($this->createMock(BoardService::class), $mapper, $this->urlGenerator(), $this->l10n(), $this->session());

		$this->expectException(NotPermittedException::class);
		$provider->deleteResource('team', '33', 'member');
	}

	/**
	 * @dataProvider resourceOperations
	 */
	public function testResourceOperationsRejectDifferentAuthenticatedUser(string $operation): void {
		$mapper = $this->createMock(BoardMapper::class);
		$mapper->expects($this->never())->method('find');
		$provider = new DeckTeamOwnedResourceProvider($this->createMock(BoardService::class), $mapper, $this->urlGenerator(), $this->l10n(), $this->session());

		$this->expectException(NotPermittedException::class);
		if ($operation === 'rename') {
			$provider->renameResource('team', '33', 'other', 'New');
		} else {
			$provider->deleteResource('team', '33', 'other');
		}
	}

	/**
	 * @dataProvider resourceOperations
	 */
	public function testResourceOperationsRespectBoardPermissions(string $operation): void {
		$board = new Board();
		$board->setId(33);
		$board->setTeamId('team');
		$board->setColor('0082c9');
		$board->setArchived(false);
		$board->setDeletedAt(0);
		$mapper = $this->createMock(BoardMapper::class);
		$mapper->method('find')->willReturn($board);
		$service = $this->createMock(BoardService::class);
		$service->expects($this->once())->method($operation === 'rename' ? 'update' : 'delete')
			->willThrowException(new NoPermissionException('Permission denied'));
		$provider = new DeckTeamOwnedResourceProvider($service, $mapper, $this->urlGenerator(), $this->l10n(), $this->session());

		$this->expectException(NotPermittedException::class);
		if ($operation === 'rename') {
			$provider->renameResource('team', '33', 'member', 'New');
		} else {
			$provider->deleteResource('team', '33', 'member');
		}
	}

	public static function resourceOperations(): array {
		return [['rename'], ['delete']];
	}

	public function testRenameRejectsEmptyNameBeforeLookingUpBoard(): void {
		$mapper = $this->createMock(BoardMapper::class);
		$mapper->expects($this->never())->method('find');
		$provider = new DeckTeamOwnedResourceProvider($this->createMock(BoardService::class), $mapper, $this->urlGenerator(), $this->l10n(), $this->session());

		$this->expectException(\InvalidArgumentException::class);
		$provider->renameResource('team', '33', 'member', ' ');
	}

	public function testOwningTeamIdResolvesBoardActivityObjects(): void {
		$board = new Board();
		$board->setTeamId('team');
		$board->setArchived(false);
		$board->setDeletedAt(0);
		$mapper = $this->createMock(BoardMapper::class);
		$mapper->expects($this->once())->method('find')->with(33)->willReturn($board);
		$provider = new DeckTeamOwnedResourceProvider($this->createMock(BoardService::class), $mapper, $this->urlGenerator(), $this->l10n(), $this->session());

		$this->assertSame('team', $provider->getOwningTeamId(ActivityManager::DECK_OBJECT_BOARD, '33'));
	}

	public function testOwningTeamIdResolvesCardActivityObjects(): void {
		$board = new Board();
		$board->setTeamId('team');
		$board->setArchived(false);
		$board->setDeletedAt(0);
		$boardMapper = $this->createMock(BoardMapper::class);
		$boardMapper->expects($this->once())->method('find')->with(33)->willReturn($board);
		$cardMapper = $this->createMock(CardMapper::class);
		$cardMapper->expects($this->once())->method('findBoardId')->with(44)->willReturn(33);
		$provider = new DeckTeamOwnedResourceProvider($this->createMock(BoardService::class), $boardMapper, $this->urlGenerator(), $this->l10n(), $this->session(), $cardMapper);

		$this->assertSame('team', $provider->getOwningTeamId(ActivityManager::DECK_OBJECT_CARD, '44'));
	}

	public function testOwningTeamIdRejectsUnknownOrInactiveObjects(): void {
		$mapper = $this->createMock(BoardMapper::class);
		$mapper->method('find')->willThrowException(new DoesNotExistException('Board not found'));
		$cardMapper = $this->createMock(CardMapper::class);
		$cardMapper->method('findBoardId')->willReturn(null);
		$provider = new DeckTeamOwnedResourceProvider($this->createMock(BoardService::class), $mapper, $this->urlGenerator(), $this->l10n(), $this->session(), $cardMapper);

		$this->assertNull($provider->getOwningTeamId(ActivityManager::DECK_OBJECT_BOARD, '33'));
		$this->assertNull($provider->getOwningTeamId(ActivityManager::DECK_OBJECT_CARD, '44'));
		$this->assertNull($provider->getOwningTeamId('other', '33'));
		$this->assertNull($provider->getOwningTeamId(ActivityManager::DECK_OBJECT_BOARD, 'invalid'));
	}
}
