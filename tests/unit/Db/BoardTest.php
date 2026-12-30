<?php

namespace OCA\Deck\Db;

use PHPUnit\Framework\TestCase;

class BoardTest extends TestCase {
	private function createBoard() {
		$board = new Board();
		$board->setId(1);
		$board->setTitle('My Board');
		$board->setOwner('admin');
		$board->setColor('000000');
		$board->setArchived(false);
		// TODO: relation shared labels acl
		return $board;
	}
	public function testJsonSerialize() {
		$board = $this->createBoard();
		$board->setUsers(['user1', 'user2']);
		$this->assertEquals([
			'id' => 1,
			'title' => 'My Board',
			'owner' => 'admin',
			'color' => '000000',
			'labels' => [],
			'permissions' => [],
			'stacks' => [],
			'deletedAt' => 0,
			'lastModified' => 0,
			'acl' => [],
			'archived' => false,
			'users' => ['user1', 'user2'],
			'settings' => [],
			'activeSessions' => [],
			'ETag' => $board->getETag(),
			'shareToken' => null,
			'externalId' => null,
			'teamId' => null,
		], $board->jsonSerialize());
	}

	public function testUnfetchedValues() {
		$board = $this->createBoard();
		$board->setUsers(['user1', 'user2']);
		self::assertNull($board->getAcl());
		self::assertNull($board->getLabels());
		$this->assertEquals([
			'id' => 1,
			'title' => 'My Board',
			'owner' => 'admin',
			'color' => '000000',
			'labels' => [],
			'permissions' => [],
			'stacks' => [],
			'deletedAt' => 0,
			'lastModified' => 0,
			'acl' => [],
			'archived' => false,
			'users' => ['user1', 'user2'],
			'settings' => [],
			'activeSessions' => [],
			'ETag' => $board->getETag(),
			'shareToken' => null,
			'externalId' => null,
			'teamId' => null,
		], $board->jsonSerialize());
	}

	public function testSetLabels() {
		$board = $this->createBoard();
		$board->setLabels(['foo', 'bar']);
		$this->assertEquals([
			'id' => 1,
			'title' => 'My Board',
			'owner' => 'admin',
			'color' => '000000',
			'labels' => ['foo', 'bar'],
			'permissions' => [],
			'stacks' => [],
			'deletedAt' => 0,
			'lastModified' => 0,
			'acl' => [],
			'archived' => false,
			'users' => [],
			'settings' => [],
			'activeSessions' => [],
			'ETag' => $board->getETag(),
			'shareToken' => null,
			'externalId' => null,
			'teamId' => null,
		], $board->jsonSerialize());
	}
	public function testSetAcl() {
		$acl = new Acl();
		$acl->setId(1);
		$board = $this->createBoard();
		$board->setAcl([$acl]);
		$result = $board->getAcl()[0];
		$this->assertEquals($acl, $result);
	}
	public function testSetShared() {
		$board = $this->createBoard();
		$board->setShared(1);
		$this->assertEquals([
			'id' => 1,
			'title' => 'My Board',
			'owner' => 'admin',
			'color' => '000000',
			'labels' => [],
			'permissions' => [],
			'stacks' => [],
			'deletedAt' => 0,
			'lastModified' => 0,
			'acl' => [],
			'archived' => false,
			'shared' => 1,
			'users' => [],
			'settings' => [],
			'activeSessions' => [],
			'ETag' => $board->getETag(),
			'shareToken' => null,
			'externalId' => null,
			'teamId' => null,
		], $board->jsonSerialize());
	}

	public function testETagWithoutSettings() {
		$board = $this->createBoard();
		$board->setLastModified(1234);
		$this->assertEquals(md5('1234'), $board->getETag());
	}

	public function testETagChangesWithSettings() {
		$board = $this->createBoard();
		$board->setLastModified(1234);
		$board->setSettings(['notify-due' => 'assigned', 'calendar' => true]);
		$before = $board->getETag();
		$this->assertNotEquals(md5('1234'), $before);
		$this->assertEquals($before, $board->getETag());

		$board->setSettings(['notify-due' => 'off', 'calendar' => true]);
		$after = $board->getETag();
		$this->assertNotEquals($before, $after);

		$board->setSettings(['notify-due' => 'off', 'calendar' => false]);
		$this->assertNotEquals($after, $board->getETag());
	}

	public function testETagDiffersPerUserSettings() {
		$alice = $this->createBoard();
		$alice->setLastModified(1234);
		$alice->setSettings(['notify-due' => 'off', 'calendar' => true]);
		$bob = $this->createBoard();
		$bob->setLastModified(1234);
		$bob->setSettings(['notify-due' => 'assigned', 'calendar' => true]);
		$this->assertNotEquals($alice->getETag(), $bob->getETag());
	}
}
