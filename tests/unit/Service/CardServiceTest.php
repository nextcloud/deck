<?php

/**
 * @copyright Copyright (c) 2016 Julius Härtl <jus@bitgrid.net>
 *
 * @author Julius Härtl <jus@bitgrid.net>
 *
 * @license GNU AGPL version 3 or any later version
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as
 *  published by the Free Software Foundation, either version 3 of the
 *  License, or (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 */

namespace OCA\Deck\Service;

use OCA\Deck\Activity\ActivityManager;
use OCA\Deck\Db\Assignment;
use OCA\Deck\Db\AssignmentMapper;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\Db\ChangeHelper;
use OCA\Deck\Db\Label;
use OCA\Deck\Db\LabelMapper;
use OCA\Deck\Db\Stack;
use OCA\Deck\Db\StackMapper;
use OCA\Deck\Event\CardUpdatedEvent;
use OCA\Deck\Model\CardDetails;
use OCA\Deck\Model\OptionalNullableValue;
use OCA\Deck\Notification\NotificationHelper;
use OCA\Deck\StatusException;
use OCA\Deck\Validators\CardServiceValidator;
use OCP\Activity\IEvent;
use OCP\Collaboration\Reference\IReferenceManager;
use OCP\Comments\ICommentsManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Test\TestCase;

class CardServiceTest extends TestCase {

	/** @var CardService|MockObject */
	private $cardService;
	/** @var CardMapper|MockObject */
	private $cardMapper;
	/** @var StackMapper|MockObject */
	private $stackMapper;
	/** @var PermissionService|MockObject */
	private $permissionService;
	/** @var NotificationHelper */
	private $notificationHelper;
	/** @var AssignmentMapper|MockObject */
	private $assignedUsersMapper;
	/** @var BoardService|MockObject */
	private $boardService;
	/** @var LabelMapper|MockObject */
	private $labelMapper;
	/** @var LabelService|MockObject */
	private $labelService;
	private $boardMapper;
	/** @var AttachmentService|MockObject */
	private $attachmentService;
	/** @var ActivityManager|MockObject */
	private $activityManager;
	/** @var ICommentsManager|MockObject */
	private $commentsManager;
	/** @var ICommentsManager|MockObject */
	private $userManager;
	/** @var EventDispatcherInterface */
	private $eventDispatcher;
	/** @var ChangeHelper|MockObject */
	private $changeHelper;
	/** @var IURLGenerator|MockObject */
	private $urlGenerator;
	/** @var IRequest|MockObject */
	private $request;
	/** @var LoggerInterface|MockObject */
	private $logger;
	/** @var CardServiceValidator|MockObject */
	private $cardServiceValidator;
	/** @var IReferenceManager|MockObject */
	private $referenceManager;
	/** @var IDBConnection|MockObject */
	private $connection;

	/** @var AssignmentService|MockObject */
	private $assignmentService;

	public function setUp(): void {
		parent::setUp();
		$this->cardMapper = $this->createMock(CardMapper::class);
		$this->stackMapper = $this->createMock(StackMapper::class);
		$this->boardMapper = $this->createMock(BoardMapper::class);
		$this->labelMapper = $this->createMock(LabelMapper::class);
		$this->labelService = $this->createMock(LabelService::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->boardService = $this->createMock(BoardService::class);
		$this->notificationHelper = $this->createMock(NotificationHelper::class);
		$this->assignedUsersMapper = $this->createMock(AssignmentMapper::class);
		$this->attachmentService = $this->createMock(AttachmentService::class);
		$this->activityManager = $this->createMock(ActivityManager::class);
		$this->commentsManager = $this->createMock(ICommentsManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->changeHelper = $this->createMock(ChangeHelper::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->request = $this->createMock(IRequest::class);
		$this->cardServiceValidator = $this->createMock(CardServiceValidator::class);
		$this->assignmentService = $this->createMock(AssignmentService::class);
		$this->referenceManager = $this->createMock(IReferenceManager::class);
		$this->connection = $this->createMock(IDBConnection::class);

		$this->logger->expects($this->any())->method('error');

		$this->cardService = new CardService(
			$this->cardMapper,
			$this->stackMapper,
			$this->boardMapper,
			$this->labelMapper,
			$this->labelService,
			$this->permissionService,
			$this->boardService,
			$this->notificationHelper,
			$this->assignedUsersMapper,
			$this->attachmentService,
			$this->activityManager,
			$this->commentsManager,
			$this->userManager,
			$this->changeHelper,
			$this->eventDispatcher,
			$this->urlGenerator,
			$this->logger,
			$this->request,
			$this->cardServiceValidator,
			$this->assignmentService,
			$this->referenceManager,
			$this->connection,
			'user1'
		);
	}

	public function mockActivity($type, $object, $subject) {
		// ActivityManager::DECK_OBJECT_BOARD, $newAcl, ActivityManager::SUBJECT_BOARD_SHARE
		$event = $this->createMock(IEvent::class);
		$this->activityManager->expects($this->once())
			->method('createEvent')
			->with($type, $object, $subject)
			->willReturn($event);
		$this->activityManager->expects($this->once())
			->method('sendToUsers')
			->with($event);
	}

	public function testFind() {
		$user = $this->createMock(IUser::class);
		$this->userManager->expects($this->once())
			->method('get')
			->willReturn($user);
		$this->commentsManager->expects($this->any())
			->method('getNumberOfCommentsForObject')
			->willReturn(0);
		$boardMock = $this->createMock(Board::class);
		$stackMock = new Stack();
		$stackMock->setBoardId(1234);
		$this->stackMapper->expects($this->any())
			->method('find')
			->willReturn($stackMock);
		$this->boardService->expects($this->any())
			->method('find')
			->willReturn($boardMock);
		$card = new Card();
		$card->setId(1337);
		$card->setStackId(123);
		$this->cardMapper->expects($this->any())
			->method('find')
			->with(123)
			->willReturn($card);
		$a1 = new Assignment();
		$a1->setCardId(1337);
		$a1->setType(0);
		$a1->setParticipant('user1');
		$a2 = new Assignment();
		$a2->setCardId(1337);
		$a2->setType(0);
		$a2->setParticipant('user2');
		$this->assignedUsersMapper->expects($this->any())
			->method('findIn')
			->with([1337])
			->willReturn([$a1, $a2]);
		$cardExpected = new Card();
		$cardExpected->setStackId(123);
		$cardExpected->setId(1337);
		$cardExpected->setAssignedUsers([$a1, $a2]);
		$cardExpected->setRelatedBoard($boardMock);
		$cardExpected->setRelatedStack($stackMock);
		$cardExpected->setLabels([]);
		$cardExpected->setDependentCards([]);
		$expected = new CardDetails($cardExpected);

		$actual = $this->cardService->find(123);
		$this->assertEquals($expected->jsonSerialize(), $actual->jsonSerialize());
	}

	public function testFindWithoutSessionUser() {
		// Federated requests have no session user: the read-mark lookup must be
		// skipped instead of calling getReadMark() with a null user
		$cardService = new CardService(
			$this->cardMapper,
			$this->stackMapper,
			$this->boardMapper,
			$this->labelMapper,
			$this->labelService,
			$this->permissionService,
			$this->boardService,
			$this->notificationHelper,
			$this->assignedUsersMapper,
			$this->attachmentService,
			$this->activityManager,
			$this->commentsManager,
			$this->userManager,
			$this->changeHelper,
			$this->eventDispatcher,
			$this->urlGenerator,
			$this->logger,
			$this->request,
			$this->cardServiceValidator,
			$this->assignmentService,
			$this->referenceManager,
			$this->connection,
			null
		);
		$this->userManager->expects($this->once())
			->method('get')
			->willReturn(null);
		$this->commentsManager->expects($this->any())
			->method('getNumberOfCommentsForObject')
			->willReturn(2);
		$this->commentsManager->expects($this->never())
			->method('getReadMark');
		$boardMock = $this->createMock(Board::class);
		$stackMock = new Stack();
		$stackMock->setBoardId(1234);
		$this->stackMapper->expects($this->any())
			->method('find')
			->willReturn($stackMock);
		$this->boardService->expects($this->any())
			->method('find')
			->willReturn($boardMock);
		$card = new Card();
		$card->setId(1337);
		$card->setStackId(123);
		$this->cardMapper->expects($this->any())
			->method('find')
			->with(123)
			->willReturn($card);

		$actual = $cardService->find(123);
		$this->assertSame(2, $actual->getCommentsCount());
		$this->assertSame(0, $actual->getCommentsUnread());
	}

	public function testCreate() {
		$card = Card::fromParams([
			'title' => 'Card title',
			'owner' => 'admin',
			'stackId' => 123,
			'order' => 999,
			'type' => 'text',
			'id' => 0,
			'color' => '00ff00',
		]);
		$stack = Stack::fromParams([
			'id' => 123,
			'boardId' => 1337,
		]);
		$this->cardMapper->expects($this->once())
			->method('insert')
			->willReturn($card);
		$this->connection->expects($this->never())
			->method('beginTransaction');
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(123)
			->willReturn($stack);
		$auditEvents = $this->collectAuditEvents();
		$b = $this->cardService->create('Card title', 123, 'text', 999, 'admin', '', null, null, '00ff00');

		$this->assertSame(['deck.card.created'], $this->getAuditOperations($auditEvents));
		$this->assertSame(['cardId' => 0, 'stackId' => 123], $auditEvents[0]->getParameters());
		$this->assertEquals($b->getTitle(), 'Card title');
		$this->assertEquals($b->getOwner(), 'admin');
		$this->assertEquals($b->getType(), 'text');
		$this->assertEquals($b->getOrder(), 999);
		$this->assertEquals($b->getStackId(), 123);
		$this->assertEquals($b->getColor(), '00ff00');
	}

	public function testCreateAtTopReordersCardsInTransaction(): void {
		$newCard = Card::fromParams([
			'id' => 3,
			'title' => 'New card',
			'owner' => 'admin',
			'stackId' => 123,
			'order' => 0,
			'type' => 'plain',
		]);
		$firstCard = Card::fromParams(['id' => 1, 'stackId' => 123, 'order' => 0]);
		$secondCard = Card::fromParams(['id' => 2, 'stackId' => 123, 'order' => 1]);
		$stack = Stack::fromParams(['id' => 123, 'boardId' => 1337]);

		$this->connection->expects($this->once())->method('beginTransaction');
		$this->connection->expects($this->once())->method('commit');
		$this->connection->expects($this->never())->method('rollBack');
		$this->cardMapper->expects($this->once())
			->method('insert')
			->willReturn($newCard);
		$this->cardMapper->expects($this->once())
			->method('findAll')
			->with(123)
			->willReturn([$firstCard, $secondCard, $newCard]);
		$this->cardMapper->expects($this->exactly(3))
			->method('update')
			->willReturnArgument(0);
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(123)
			->willReturn($stack);

		$createdCard = $this->cardService->create('New card', 123, 'plain', 0, 'admin', insertAtPosition: true);

		$this->assertSame(0, $createdCard->getOrder());
		$this->assertSame(1, $firstCard->getOrder());
		$this->assertSame(2, $secondCard->getOrder());
	}

	public function testCreateAtTopRollsBackWhenReorderingFails(): void {
		$newCard = Card::fromParams([
			'id' => 3,
			'title' => 'New card',
			'owner' => 'admin',
			'stackId' => 123,
			'order' => 0,
			'type' => 'plain',
		]);

		$this->connection->expects($this->once())->method('beginTransaction');
		$this->connection->expects($this->never())->method('commit');
		$this->connection->expects($this->once())->method('rollBack');
		$this->cardMapper->expects($this->once())
			->method('insert')
			->willReturn($newCard);
		$this->cardMapper->expects($this->once())
			->method('findAll')
			->with(123)
			->willThrowException(new \RuntimeException('Could not reorder cards'));

		$this->expectException(\RuntimeException::class);
		$this->cardService->create('New card', 123, 'plain', 0, 'admin', insertAtPosition: true);
	}

	public function testClone() {
		$card = new Card();
		$card->setId(1);
		$card->setTitle('Card title');
		$card->setType('test');
		$card->setOrder(0);
		$card->setOwner('admin');
		$card->setStackId(12345);
		$card->setDescription('A test description');
		$card->setColor('FF0000');
		$card->setDuedate(new \DateTime('2026-12-24 12:00:00'));
		$card->setStartdate(new \DateTime('2026-12-20 09:00:00'));

		$clonedCard = clone $card;
		$clonedCard->setId(2);
		$clonedCard->setStackId(1234);

		$inserted = [];
		$this->cardMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(function (Card $entity) use (&$inserted, $card, $clonedCard) {
				$inserted[] = $entity;
				return count($inserted) === 1 ? $card : $clonedCard;
			});

		$this->cardMapper->expects($this->once())
			->method('update')->willReturn($clonedCard);

		$this->cardMapper->expects($this->exactly(3))
			->method('find')
			->willReturn($card, $clonedCard, $clonedCard);

		$this->cardMapper->expects($this->any())
			->method('findBoardId')
			->willReturn(1234);

		$this->labelMapper->expects($this->any())
			->method('find')
			->willReturn(Label::fromRow([
				'id' => 1,
				'boardId' => 1234,
			]));

		// check if users are assigned
		$this->assignmentService->expects($this->once())
			->method('assignUser')
			->with(2, 'admin');
		$a1 = new Assignment();
		$a1->setCardId(2);
		$a1->setType(0);
		$a1->setParticipant('admin');
		$this->assignedUsersMapper->expects($this->once())
			->method('findAll')
			->with(1)
			->willReturn([$a1]);

		$this->assignedUsersMapper->expects($this->any())
			->method('findIn')
			->willReturn([]);

		// check if labels get cloned
		$label = new Label();
		$label->setId(1);
		$this->labelMapper->expects($this->once())
			->method('findAssignedLabelsForCard')
			->willReturn([$label]);
		$this->cardMapper->expects($this->once())
			->method('assignLabel')
			->with($clonedCard->getId(), $label->getId());

		$labelForClone = Label::fromRow([
			'id' => 1,
			'boardId' => 1234,
			'cardId' => 2,
		]);
		$this->labelMapper->expects($this->any())
			->method('findAssignedLabelsForCards')
			->willReturn([$labelForClone]);

		$stackMock = new Stack();
		$stackMock->setBoardId(1234);
		$this->stackMapper->expects($this->any())
			->method('find')
			->willReturn($stackMock);

		$b = $this->cardService->create('Card title', 123, 'text', 999, 'admin');
		$c = $this->cardService->cloneCard($b->getId(), 1234);

		$this->assertEquals($b->getTitle(), $c->getTitle());
		$this->assertEquals($b->getOwner(), $c->getOwner());
		$this->assertNotEquals($b->getStackId(), $c->getStackId());

		$this->assertEquals('A test description', $c->getDescription());
		$this->assertEquals('FF0000', $inserted[1]->getColor());
		$this->assertEquals('A test description', $inserted[1]->getDescription());
		$this->assertEquals($card->getDuedate(), $inserted[1]->getDuedate());
		$this->assertEquals($card->getStartdate(), $inserted[1]->getStartdate());

		$this->assertCount(1, $c->getLabels());
		$this->assertEquals($label->getId(), $c->getLabels()[0]->getId());
	}

	public function testDelete() {
		$cardToBeDeleted = new Card();
		$this->cardMapper->expects($this->once())
			->method('find')
			->willReturn($cardToBeDeleted);
		$this->cardMapper->expects($this->once())
			->method('update')
			->willReturn($cardToBeDeleted);
		$auditEvents = $this->collectAuditEvents();
		$this->cardService->delete(123);
		$this->assertSame(['deck.card.deleted'], $this->getAuditOperations($auditEvents));
		$this->assertSame(['cardId' => 123, 'stackId' => null], $auditEvents[0]->getParameters());
		$this->assertTrue($cardToBeDeleted->getDeletedAt() <= time(), 'deletedAt is in the past');
	}

	public function testUpdate() {
		$card = Card::fromParams([
			'title' => 'Card title',
			'archived' => 'false',
			'stackId' => 234,
			'color' => '00ff00',
		]);
		$stack = Stack::fromParams([
			'id' => 234,
			'boardId' => 1337,
		]);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('update')->willReturnCallback(function ($c) {
			$c->setId(1);
			return $c;
		});
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(234)
			->willReturn($stack);
		$actual = $this->cardService->update(123, 'newtitle', 234, 'text', 'admin', 'foo', 999, '2017-01-01 00:00:00', null, null, null, null, new OptionalNullableValue('ffffff'));
		$this->assertEquals('newtitle', $actual->getTitle());
		$this->assertEquals(234, $actual->getStackId());
		$this->assertEquals('text', $actual->getType());
		$this->assertEquals(999, $actual->getOrder());
		$this->assertEquals('foo', $actual->getDescription());
		$this->assertEquals(new \DateTime('2017-01-01T00:00:00+00:00'), $actual->getDuedate());
		$this->assertEquals('ffffff', $actual->getColor());
	}

	public function testUpdateKeepsColorWhenOmitted() {
		$card = Card::fromParams([
			'title' => 'Card title',
			'archived' => 'false',
			'stackId' => 234,
			'color' => '00ff00',
		]);
		$card->setColor('ff0000');
		$stack = Stack::fromParams([
			'id' => 234,
			'boardId' => 1337,
		]);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('update')->willReturnCallback(function ($c) {
			$c->setId(1);
			return $c;
		});
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(234)
			->willReturn($stack);
		$actual = $this->cardService->update(123, 'newtitle', 234, 'text', 'admin', 'foo', 999, '2017-01-01 00:00:00', null, null, null, null, null);
		$this->assertSame('ff0000', $actual->getColor());
	}

	public function testUpdateKeepsDescriptionWhenOmitted() {
		$card = Card::fromParams([
			'title' => 'Card title',
			'archived' => 'false',
			'stackId' => 234,
		]);
		$card->setDescription('Saved by Text');
		$stack = Stack::fromParams([
			'id' => 234,
			'boardId' => 1337,
		]);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('update')->willReturnCallback(function ($c) {
			$c->setId(1);
			return $c;
		});
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(234)
			->willReturn($stack);
		$actual = $this->cardService->update(123, 'newtitle', 234, 'text', 'admin', null, 999);
		$this->assertSame('newtitle', $actual->getTitle());
		$this->assertSame('Saved by Text', $actual->getDescription());
		$this->assertNull($actual->getDescriptionPrev());
	}

	public function testUpdateClearsColorWhenNullProvided() {
		$card = Card::fromParams([
			'title' => 'Card title',
			'archived' => 'false',
			'stackId' => 234,
			'color' => '00ff00',
		]);
		$card->setColor('ff0000');
		$stack = Stack::fromParams([
			'id' => 234,
			'boardId' => 1337,
		]);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('update')->willReturnCallback(function ($c) {
			$c->setId(1);
			return $c;
		});
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(234)
			->willReturn($stack);
		$actual = $this->cardService->update(123, 'newtitle', 234, 'text', 'admin', 'foo', 999, '2017-01-01 00:00:00', null, null, null, null, new OptionalNullableValue(null));
		$this->assertNull($actual->getColor());
	}

	public function testUpdateClearsColorWhenEmptyStringProvided() {
		$card = Card::fromParams([
			'title' => 'Card title',
			'archived' => 'false',
			'stackId' => 234,
			'color' => '00ff00',
		]);
		$card->setColor('ff0000');
		$stack = Stack::fromParams([
			'id' => 234,
			'boardId' => 1337,
		]);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('update')->willReturnCallback(function ($c) {
			$c->setId(1);
			return $c;
		});
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(234)
			->willReturn($stack);
		$actual = $this->cardService->update(123, 'newtitle', 234, 'text', 'admin', 'foo', 999, '2017-01-01 00:00:00', null, null, null, null, new OptionalNullableValue(''));
		$this->assertNull($actual->getColor());
	}

	public function testUpdateSetsColor() {
		$card = Card::fromParams([
			'title' => 'Card title',
			'archived' => 'false',
			'stackId' => 234,
		]);
		$stack = Stack::fromParams([
			'id' => 234,
			'boardId' => 1337,
		]);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('update')->willReturnCallback(function ($c) {
			$c->setId(1);
			return $c;
		});
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(234)
			->willReturn($stack);
		$actual = $this->cardService->update(123, 'newtitle', 234, 'text', 'admin', 'foo', 999, '2017-01-01 00:00:00', null, null, null, null, new OptionalNullableValue('00ff00'));
		$this->assertSame('00ff00', $actual->getColor());
	}

	public function testUpdateWithStartdate() {
		$card = Card::fromParams([
			'title' => 'Card title',
			'archived' => 'false',
			'stackId' => 234,
		]);
		$stack = Stack::fromParams([
			'id' => 234,
			'boardId' => 1337,
		]);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('update')->willReturnCallback(function ($c) {
			$c->setId(1);
			return $c;
		});
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(234)
			->willReturn($stack);
		$actual = $this->cardService->update(123, 'newtitle', 234, 'text', 'admin', 'foo', 999, '2017-01-01 00:00:00', null, null, null, '2016-12-15 00:00:00');
		$this->assertEquals('newtitle', $actual->getTitle());
		$this->assertEquals(new \DateTime('2017-01-01T00:00:00+00:00'), $actual->getDuedate());
		$this->assertEquals(new \DateTime('2016-12-15T00:00:00+00:00'), $actual->getStartdate());
	}

	public function testUpdateArchived() {
		$card = new Card();
		$card->setTitle('title');
		$card->setArchived(true);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->never())->method('update');
		$this->expectException(StatusException::class);
		$this->cardService->update(123, 'newtitle', 234, 'text', 'admin', 'foo', 999, '2017-01-01 00:00:00', null, true);
	}

	public function testRename() {
		$card = new Card();
		$card->setTitle('title');
		$card->setArchived(false);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('update')->willReturnCallback(function ($c) {
			return $c;
		});
		$actual = $this->cardService->rename(123, 'newtitle');
		$this->assertEquals('newtitle', $actual->getTitle());
	}

	public function testRenameArchived() {
		$card = new Card();
		$card->setTitle('title');
		$card->setArchived(true);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->never())->method('update');
		$this->expectException(StatusException::class);
		$this->cardService->rename(123, 'newtitle');
	}

	public function testUpdateDescriptionKeepsOtherFields() {
		$duedate = new \DateTime('2017-01-01T00:00:00+00:00');
		$startdate = new \DateTime('2016-12-01T00:00:00+00:00');
		$done = new \DateTime('2017-01-02T00:00:00+00:00');
		$card = new Card();
		$card->setId(123);
		$card->setTitle('title');
		$card->setDescription('old');
		$card->setArchived(false);
		$card->setDuedate($duedate);
		$card->setStartdate($startdate);
		$card->setDone($done);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('update')->willReturnArgument(0);
		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')
			->with($this->isInstanceOf(CardUpdatedEvent::class));
		$actual = $this->cardService->updateDescription(123, 'new');
		$this->assertEquals('new', $actual->getDescription());
		$this->assertEquals('old', $actual->getDescriptionPrev());
		$this->assertEquals('title', $actual->getTitle());
		$this->assertEquals($duedate, $actual->getDuedate());
		$this->assertEquals($startdate, $actual->getStartdate());
		$this->assertEquals($done, $actual->getDone());
	}

	public function testUpdateDescriptionArchived() {
		$card = new Card();
		$card->setArchived(true);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->never())->method('update');
		$this->expectException(StatusException::class);
		$this->cardService->updateDescription(123, 'new');
	}

	public static function dataReorder() {
		return [
			[0, 0, [0, 1, 2, 3, 4, 5, 6, 7, 8, 9]],
			[0, 9, [1, 2, 3, 4, 5, 6, 7, 8, 9, 0]],
			[1, 3, [0, 2, 3, 1, 4, 5, 6, 7, 8, 9]]
		];
	}
	/** @dataProvider dataReorder */
	public function testReorder($cardId, $newPosition, $order) {
		$cards = $this->getCards();
		$cardsTmp = [];
		$this->cardMapper->expects($this->once())->method('findAll')->willReturn($cards);
		$card = new Card();
		$card->setStackId(123);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$result = $this->cardService->reorder($cardId, 123, $newPosition);
		foreach ($result as $card) {
			$actual[$card->getOrder()] = $card->getId();
		}
		$this->assertEquals($order, $actual);
	}

	private function getCards() {
		$cards = [];
		for ($i = 0; $i < 10; $i++) {
			$cards[$i] = new Card();
			$cards[$i]->setTitle($i);
			$cards[$i]->setOrder($i);
			$cards[$i]->setId($i);
		}
		return $cards;
	}

	public function testReorderArchived() {
		$card = new Card();
		$card->setTitle('title');
		$card->setArchived(true);
		$card->setStackId(123);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->never())->method('update')->willReturnCallback(function ($c) {
			return $c;
		});
		$this->expectException(StatusException::class);
		$actual = $this->cardService->reorder(123, 234, 1);
	}
	public function testArchive() {
		$card = new Card();
		$this->assertFalse($card->getArchived());
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('update')->willReturnCallback(function ($c) {
			return $c;
		});
		$auditEvents = $this->collectAuditEvents();
		$this->assertTrue($this->cardService->archive(123)->getArchived());
		$this->assertSame(['deck.card.archived'], $this->getAuditOperations($auditEvents));
	}
	public function testUnarchive() {
		$card = new Card();
		$card->setArchived(true);
		$this->assertTrue($card->getArchived());
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('update')->willReturnCallback(function ($c) {
			return $c;
		});
		$auditEvents = $this->collectAuditEvents();
		$this->assertFalse($this->cardService->unarchive(123)->getArchived());
		$this->assertSame(['deck.card.unarchived'], $this->getAuditOperations($auditEvents));
	}

	public function testAssignLabel() {
		$card = new Card();
		$card->setArchived(false);
		$card->setId(123);
		$label = new Label();
		$label->setBoardId(1);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('assignLabel');
		$this->cardMapper->expects($this->once())
			->method('findBoardId')
			->willReturn(1);
		$this->labelMapper->expects($this->once())
			->method('find')
			->willReturn($label);
		$this->cardService->assignLabel(123, 999);
	}

	public function testAssignLabelArchived() {
		$card = new Card();
		$card->setArchived(true);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->never())->method('assignLabel');
		$this->expectException(StatusException::class);
		$this->cardService->assignLabel(123, 999);
	}

	public function testRemoveLabel() {
		$card = new Card();
		$card->setArchived(false);
		$card->setId(123);
		$label = new Label();
		$label->setBoardId(1);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('removeLabel');
		$this->labelMapper->expects($this->once())
			->method('find')
			->willReturn($label);
		$this->cardService->removeLabel(123, 999);
	}

	public function testRemoveLabelArchived() {
		$card = new Card();
		$card->setArchived(true);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->never())->method('removeLabel');
		$this->expectException(StatusException::class);
		$this->cardService->removeLabel(123, 999);
	}

	public function testDoneMarksCardAsDone(): void {
		$card = new Card();
		$card->setId(42);
		$card->setStackId(10);
		$stack = new Stack();
		$stack->setId(10);
		$stack->setBoardId(1);
		$stack->setIsDoneColumn(false);
		$this->cardMapper->expects($this->once())
			->method('find')
			->with(42)
			->willReturn($card);
		$this->cardMapper->expects($this->once())
			->method('update')
			->willReturnCallback(fn (Card $c) => $c);
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(10)
			->willReturn($stack);
		$this->stackMapper->expects($this->once())
			->method('findDoneColumnForBoard')
			->with(1)
			->willReturn(null);
		$result = $this->cardService->done(42);
		$this->assertNotNull($result->getDone());
		$this->assertEquals(10, $result->getStackId());
	}

	public function testDoneAutoMovesToDoneColumn(): void {
		$card = new Card();
		$card->setId(42);
		$card->setStackId(10);
		$currentStack = new Stack();
		$currentStack->setId(10);
		$currentStack->setBoardId(1);
		$currentStack->setIsDoneColumn(false);
		$doneStack = new Stack();
		$doneStack->setId(20);
		$doneStack->setBoardId(1);
		$doneStack->setIsDoneColumn(true);
		$this->cardMapper->expects($this->once())
			->method('find')
			->with(42)
			->willReturn($card);
		$this->cardMapper->expects($this->exactly(2))
			->method('update')
			->willReturnCallback(fn (Card $c) => $c);
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(10)
			->willReturn($currentStack);
		$this->stackMapper->expects($this->once())
			->method('findDoneColumnForBoard')
			->with(1)
			->willReturn($doneStack);
		$result = $this->cardService->done(42);
		$this->assertNotNull($result->getDone());
		$this->assertEquals(20, $result->getStackId());
	}

	public function testDoneDoesNotMoveCardAlreadyInDoneColumn(): void {
		$card = new Card();
		$card->setId(42);
		$card->setStackId(20);
		$doneStack = new Stack();
		$doneStack->setId(20);
		$doneStack->setBoardId(1);
		$doneStack->setIsDoneColumn(true);
		$this->cardMapper->expects($this->once())
			->method('find')
			->with(42)
			->willReturn($card);
		$this->cardMapper->expects($this->once())
			->method('update')
			->willReturnCallback(fn (Card $c) => $c);
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(20)
			->willReturn($doneStack);
		$this->stackMapper->expects($this->never())
			->method('findDoneColumnForBoard');
		$result = $this->cardService->done(42);
		$this->assertNotNull($result->getDone());
		$this->assertEquals(20, $result->getStackId());
	}

	public function testAssignDependentCard() {
		$card = Card::fromParams([
			'id' => 42,
			'title' => 'Card title',
			'stackId' => 234,
		]);
		$stack = Stack::fromParams([
			'id' => 234,
			'boardId' => 1337,
		]);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('addDependency')->with(42, 43)->willReturn(true);
		$this->cardMapper->expects($this->once())->method('findDependenciesForCards')->with([42])->willReturn([42 => [44, 43]]);
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(234)
			->willReturn($stack);
		$result = $this->cardService->assignDependentCard(42, 43);
		$this->assertEquals([44, 43], $result->getDependentCards());
	}

	public function testRemoveDependentCard() {
		$card = Card::fromParams([
			'id' => 42,
			'title' => 'Card title',
			'stackId' => 234,
		]);
		$stack = Stack::fromParams([
			'id' => 234,
			'boardId' => 1337,
		]);
		$this->cardMapper->expects($this->once())->method('find')->willReturn($card);
		$this->cardMapper->expects($this->once())->method('removeDependency')->with(42, 43)->willReturn(true);
		$this->cardMapper->expects($this->once())->method('findDependenciesForCards')->with([42])->willReturn([42 => [44]]);
		$this->stackMapper->expects($this->once())
			->method('find')
			->with(234)
			->willReturn($stack);
		$result = $this->cardService->removeDependentCard(42, 43);
		$this->assertEquals([44], $result->getDependentCards());
	}

	/**
	 * @return \ArrayObject<int, CriticalActionPerformedEvent>
	 */
	private function collectAuditEvents(): \ArrayObject {
		$auditEvents = new \ArrayObject();
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use ($auditEvents): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					$auditEvents[] = $event;
				}
			});
		return $auditEvents;
	}

	/**
	 * @param \ArrayObject<int, CriticalActionPerformedEvent> $auditEvents
	 * @return list<?string>
	 */
	private function getAuditOperations(\ArrayObject $auditEvents): array {
		return array_map(static fn (CriticalActionPerformedEvent $event): ?string => $event->getOperation(), $auditEvents->getArrayCopy());
	}

	public function testUpdateRestoreAndArchiveLogCriticalAction(): void {
		$card = Card::fromParams([
			'title' => 'Card title',
			'stackId' => 234,
			'deletedAt' => 100,
			'archived' => false,
		]);
		$this->cardMapper->method('find')->willReturn($card);
		$this->cardMapper->method('update')->willReturnCallback(function ($c) {
			$c->setId(1);
			return $c;
		});
		$this->stackMapper->method('find')->willReturn(Stack::fromParams(['id' => 234, 'boardId' => 1337]));
		$this->stackMapper->method('findBoardId')->willReturn(1337);
		$this->cardMapper->method('findBoardId')->willReturn(1337);
		$auditEvents = $this->collectAuditEvents();

		$this->cardService->update(123, 'Card title', 234, 'text', 'admin', '', 0, null, 0, true);

		$this->assertSame(['deck.card.restored', 'deck.card.archived'], $this->getAuditOperations($auditEvents));
		$this->assertSame(['cardId' => 1, 'stackId' => 234], $auditEvents[0]->getParameters());
	}

	public function testReorderToAnotherBoardLogsCriticalAction(): void {
		$card = new Card();
		$card->setId(5);
		$card->setStackId(123);
		$this->cardMapper->method('find')->willReturn($card);
		$this->cardMapper->method('findAll')->willReturn([$card]);
		$this->stackMapper->method('find')->willReturnCallback(fn (int $id): Stack => Stack::fromParams(['id' => $id, 'boardId' => $id === 123 ? 1 : 2]));
		$auditEvents = $this->collectAuditEvents();

		$this->cardService->reorder(5, 234, 0);

		$this->assertSame(['deck.card.moved'], $this->getAuditOperations($auditEvents));
		$this->assertSame(['cardId' => 5, 'fromBoardId' => 1, 'toBoardId' => 2], $auditEvents[0]->getParameters());
	}
}
