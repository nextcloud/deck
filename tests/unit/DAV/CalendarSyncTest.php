<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Tests\unit\DAV;

use OCA\Deck\DAV\Calendar;
use OCA\Deck\DAV\DeckCalendarBackend;
use OCA\Deck\Db\Acl;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\CalendarSyncStore;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\Stack;
use PHPUnit\Framework\TestCase;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;

class CalendarSyncTest extends TestCase {
	private array $items = [];
	private array $snapshots = [];
	private bool $canRead = true;
	private DeckCalendarBackend $backend;
	private CalendarSyncStore $store;

	protected function setUp(): void {
		parent::setUp();
		$this->backend = $this->createMock(DeckCalendarBackend::class);
		$this->backend->method('getChildren')->willReturnCallback(fn (int $id): array => $this->items[$id] ?? []);
		$this->backend->method('checkBoardPermission')->with($this->isType('int'), Acl::PERMISSION_READ)
			->willReturnCallback(fn (): bool => $this->canRead);
		$this->store = $this->createMock(CalendarSyncStore::class);
		$this->store->method('get')->willReturnCallback(fn (string $scope, string $token): ?array => $this->snapshots[$scope][$token] ?? null);
		$this->store->method('save')->willReturnCallback(function (string $scope, string $token, array $snapshot): void {
			$this->snapshots[$scope][$token] = $snapshot;
		});
	}

	public function testInitialAndUnchangedSync(): void {
		$stack = new Stack();
		$stack->setId(11);
		$stack->setTitle('Todo');
		$this->items[1] = ['card' => $this->card(1), 'stack' => $stack];

		$initial = $this->assertChanges(1, null, ['card-1.ics', 'stack-11.ics']);
		$this->items[1] = array_reverse($this->items[1]);
		// Editing cards can touch the stack without changing its VTODO.
		$stack->setLastModified(1700000001);
		$this->assertSame($initial, $this->assertChanges(1, $initial));
		$this->assertSame($initial, $this->calendar()->getSyncToken());
	}

	public function testAddedChangedAndDeletedCards(): void {
		$this->items[1] = [$this->card(1), $this->card(2)];
		$token = $this->calendar()->getSyncToken();

		// The edit has the same last-modified timestamp as the original.
		$this->items[1] = [$this->card(2, 'Edited'), $this->card(3)];
		$this->assertChanges(1, $token, ['card-3.ics'], ['card-2.ics'], ['card-1.ics']);
	}

	public function testCardMovesWithinAndBetweenBoards(): void {
		$this->items[1] = [$this->card(1)];
		$first = $this->calendar()->getSyncToken();
		$second = $this->calendar(2)->getSyncToken();

		$this->items[1] = [$this->card(1, stack: 12)];
		$first = $this->assertChanges(1, $first, [], ['card-1.ics']);

		$this->items[1] = [];
		$this->items[2] = [$this->card(1, stack: 21)];
		$this->assertChanges(1, $first, [], [], ['card-1.ics']);
		$this->assertChanges(2, $second, ['card-1.ics']);
	}

	public function testRevokedBoardPermissionPreventsSync(): void {
		$this->items[1] = [$this->card(1)];
		$token = $this->calendar()->getSyncToken();
		$this->canRead = false;
		$this->store->expects($this->never())->method('get');

		$this->expectException(Forbidden::class);
		$this->calendar()->getChanges($token, 1);
	}

	public function testTokensAreScopedToBoardAndReader(): void {
		$this->items[1] = [$this->card(1)];
		$ownerToken = $this->calendar()->getSyncToken();
		$this->assertNull($this->calendar(2)->getChanges($ownerToken, 1));
		$this->assertNull($this->calendar(1, 'reader')->getChanges($ownerToken, 1));

		// A newly granted reader can sync the board using their own token.
		$reader = $this->calendar(1, 'reader')->getChanges(null, 1);
		$this->assertSame(['card-1.ics'], $reader['added']);
		$this->assertNotSame($ownerToken, $reader['syncToken']);
	}

	public function testUnknownOrExpiredTokenRequiresFullSync(): void {
		$token = $this->calendar()->getSyncToken();
		$this->snapshots = [];
		$this->assertNull($this->calendar()->getChanges($token, 1));
		$this->assertChanges(1, null);
	}

	public function testLimitedSyncUsesAnIntermediateToken(): void {
		$this->items[1] = [$this->card(1), $this->card(2)];
		$token = $this->calendar()->getSyncToken();
		$this->items[1] = [$this->card(2, 'Edited'), $this->card(3)];

		$page = $this->calendar()->getChanges($token, 1, 2);
		$this->assertTrue($page['result_truncated']);
		$this->assertSame(['card-3.ics'], $page['added']);
		$this->assertSame(['card-2.ics'], $page['modified']);
		$this->assertSame([], $page['deleted']);
		$this->assertNotSame($token, $page['syncToken']);
		$last = $this->calendar()->getChanges($page['syncToken'], 1, 2);
		$this->assertArrayNotHasKey('result_truncated', $last);
		$this->assertSame([], $last['added']);
		$this->assertSame([], $last['modified']);
		$this->assertSame(['card-1.ics'], $last['deleted']);
		$this->assertSame($this->calendar()->getSyncToken(), $last['syncToken']);
	}

	public function testSyncRejectsNonPositiveLimit(): void {
		$this->expectException(BadRequest::class);
		$this->calendar()->getChanges(null, 1, 0);
	}

	private function calendar(int $id = 1, string $user = 'owner'): Calendar {
		$board = new Board();
		$board->setId($id);
		return new Calendar('principals/users/' . $user, 'board-' . $id, $board, $this->backend, $this->store);
	}

	private function card(int $id, string $title = 'Task', int $stack = 11): Card {
		$card = new Card();
		$card->setId($id);
		$card->setTitle($title);
		$card->setDescription('');
		$card->setStackId($stack);
		$card->setCreatedAt(1700000000);
		$card->setLastModified(1700000000);
		return $card;
	}

	private function assertChanges(int $board, ?string $token, array $added = [], array $modified = [], array $deleted = []): string {
		$result = $this->calendar($board)->getChanges($token, 1);
		$this->assertNotNull($result);
		$this->assertSame($added, $result['added']);
		$this->assertSame($modified, $result['modified']);
		$this->assertSame($deleted, $result['deleted']);
		return $result['syncToken'];
	}
}
