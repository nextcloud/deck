<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Import;

use OCA\Deck\AuditLog\Operation;
use OCA\Deck\Db\Acl;
use OCA\Deck\Db\AclMapper;
use OCA\Deck\Db\Assignment;
use OCA\Deck\Db\AssignmentMapper;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\Db\ChangeHelper;
use OCA\Deck\Db\ImportRef;
use OCA\Deck\Db\ImportRefMapper;
use OCA\Deck\Db\Label;
use OCA\Deck\Db\LabelMapper;
use OCA\Deck\Db\Stack;
use OCA\Deck\Db\StackMapper;
use OCA\Deck\Event\AclCreatedEvent;
use OCA\Deck\Event\AclDeletedEvent;
use OCA\Deck\Event\AclUpdatedEvent;
use OCA\Deck\Event\CardCreatedEvent;
use OCA\Deck\Event\CardDeletedEvent;
use OCA\Deck\Event\CardUpdatedEvent;
use OCA\Deck\Listeners\AclCreatedRemovedListener;
use OCA\Deck\Listeners\FullTextSearchEventListener;
use OCA\Deck\Listeners\ResourceListener;
use OCA\Deck\Notification\NotificationHelper;
use OCA\Deck\Service\PermissionService;
use OCA\Deck\Sharing\DeckShareProvider;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Constants;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * The board import API, written on Deck's mappers
 *
 * Deck's services announce every change through activities, notifications
 * and events (which reach notify_push and other apps), so the importer
 * writes through the mappers and only runs the side effects that keep
 * derived state right: full-text search, collaboration resources, share
 * access, change etags and the admin audit log.
 */
class BoardImporter implements IBoardImporter {
	use TTransactional;

	private const MAX_REF_BYTES = 255;
	private const MAX_BOARD_TITLE = 100;
	private const MAX_STACK_TITLE = 100;
	private const MAX_LABEL_TITLE = 100;
	private const MAX_LIST_LIMIT = 1000;
	/** Deck's IDs are 32-bit integers */
	private const MAX_DECK_ID = 2147483647;
	/** Source hash of a card whose attachments could not all be written */
	private const UNFINISHED = 'unfinished';

	public function __construct(
		private IDBConnection $db,
		private ImportRefMapper $refMapper,
		private BoardMapper $boardMapper,
		private StackMapper $stackMapper,
		private LabelMapper $labelMapper,
		private CardMapper $cardMapper,
		private AssignmentMapper $assignmentMapper,
		private AclMapper $aclMapper,
		private ChangeHelper $changeHelper,
		private PermissionService $permissionService,
		private NotificationHelper $notificationHelper,
		private DeckShareProvider $shareProvider,
		private IShareManager $shareManager,
		private IRootFolder $rootFolder,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private FullTextSearchEventListener $fullTextSearch,
		private AclCreatedRemovedListener $shareAccess,
		private ResourceListener $resources,
		private IEventDispatcher $eventDispatcher,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function ensureBoard(string $app, string $ref, string $ownerUid, string $title, string $color,
		\DateTimeImmutable $created, array $labels, array $stacks): array {
		try {
			$this->checkApp($app);
			$this->checkRef('ref', $ref);
			$this->checkTitle('title', $title, self::MAX_BOARD_TITLE);
			$this->checkColor('color', $color);
			$this->checkLabels($labels);
			$this->checkStacks($stacks);

			$result = $this->retryOnUniqueViolation(fn () => $this->atomic(
				fn () => $this->writeBoard($app, $ref, $ownerUid, $title, $color, $labels, $stacks),
				$this->db,
			));
		} catch (EntryException $e) {
			return [
				'status' => ImportResult::STATUS_ERROR,
				'board_id' => 0,
				'created' => false,
				'labels' => [],
				'stacks' => [],
				'changed' => [],
				'error' => ['code' => (string)$e->result->errorCode, 'message' => $e->getMessage()],
			];
		}

		if ($result['created']) {
			$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
				'Board %s of "%s" was imported by %s',
				[
					'boardId' => $result['board_id'],
					'owner' => $ownerUid,
					'importSystem' => $app,
				],
				false,
				Operation::BoardImported->value,
			));
		}
		return $result;
	}

	/**
	 * @param list<ImportLabel> $labels
	 * @param list<ImportStack> $stacks
	 * @return array{status: string, board_id: int, created: bool, labels: array<string, int>, stacks: array<string, int>, changed: list<string>, error?: array{code: string, message: string}}
	 * @throws EntryException when the owner of a new board is not a user
	 */
	private function writeBoard(string $app, string $ref, string $ownerUid, string $title, string $color, array $labels, array $stacks): array {
		$now = $this->timeFactory->getTime();
		$changed = [];
		$created = false;
		$wrote = false;
		$boardRef = $this->refMapper->findByRef($app, ImportRef::KIND_BOARD, 0, $ref);
		if ($boardRef === null) {
			if (!$this->isUser($ownerUid)) {
				throw EntryException::error(ImportResult::ERROR_UNKNOWN_USER, 'The owner is not a user');
			}
			$board = new Board();
			$board->setTitle($title);
			$board->setOwner($ownerUid);
			$board->setColor($color);
			$board->setArchived(false);
			$board->setDeletedAt(0);
			$board->setLastModified($now);
			$board = $this->boardMapper->insert($board);
			$this->insertRef($app, ImportRef::KIND_BOARD, 0, $ref, $board->getId(), self::valuesHash($title, $color));
			$created = true;
			$wrote = true;
		} else {
			$this->boardMapper->flushCache($boardRef->getObjectId());
			try {
				$board = $this->boardMapper->find($boardRef->getObjectId(), false, false, true);
			} catch (DoesNotExistException) {
				$board = null;
			}
			if ($board === null || $board->getDeletedAt() > 0) {
				return [
					'status' => ImportResult::STATUS_CONFLICT,
					'board_id' => $boardRef->getObjectId(),
					'created' => false,
					'labels' => [],
					'stacks' => [],
					'changed' => [$ref],
					'error' => ['code' => ImportResult::ERROR_CHANGED, 'message' => 'The board was deleted in Deck'],
				];
			}
			$current = self::valuesHash($board->getTitle(), $board->getColor());
			if ($current !== $boardRef->getStoredHash()) {
				$changed[] = $ref;
			} elseif ($current !== self::valuesHash($title, $color)) {
				$board->setTitle($title);
				$board->setColor($color);
				$board->setLastModified($now);
				$this->boardMapper->update($board);
				$this->updateRef($boardRef, self::valuesHash($title, $color));
				$wrote = true;
			}
		}
		$boardId = $board->getId();

		[$labelIds, $labelsChanged, $labelsWritten] = $this->ensureLabels($app, $boardId, $labels);
		[$stackIds, $stacksChanged, $stacksWritten] = $this->ensureStacks($app, $boardId, $stacks);

		if ($wrote || $labelsWritten || $stacksWritten) {
			$this->boardMapper->flushCache($boardId);
			$this->changeHelper->boardChanged($boardId);
		}

		return [
			'status' => ImportResult::STATUS_OK,
			'board_id' => $boardId,
			'created' => $created,
			'labels' => $labelIds,
			'stacks' => $stackIds,
			'changed' => array_merge($changed, $labelsChanged, $stacksChanged),
		];
	}

	/**
	 * @param list<ImportLabel> $labels
	 * @return array{0: array<string, int>, 1: list<string>, 2: bool} the label IDs by ref, the refs whose Deck version was kept and whether a label was written
	 */
	private function ensureLabels(string $app, int $boardId, array $labels): array {
		$refs = [];
		$referenced = [];
		foreach ($this->refMapper->findAllOfKind($app, ImportRef::KIND_LABEL, $boardId) as $labelRef) {
			$refs[$labelRef->getRef()] = $labelRef;
			$referenced[$labelRef->getObjectId()] = true;
		}
		$existing = [];
		foreach ($this->labelMapper->findAll($boardId) as $label) {
			$existing[$label->getId()] = $label;
		}
		$renames = $this->labelRenames($labels, $refs, $existing);

		$ids = [];
		$changed = [];
		$wrote = false;
		foreach ($labels as $wanted) {
			$labelRef = $refs[$wanted->ref] ?? null;
			if ($labelRef === null) {
				$adopted = null;
				foreach ($existing as $label) {
					if ($label->getTitle() === $wanted->title && !isset($referenced[$label->getId()])) {
						$adopted = $label;
						break;
					}
				}
				if ($adopted !== null) {
					// A label somebody made with the same title is used as it is
					$this->insertRef($app, ImportRef::KIND_LABEL, $boardId, $wanted->ref, $adopted->getId(), '');
					$ids[$wanted->ref] = $adopted->getId();
					$changed[] = $wanted->ref;
					$wrote = true;
					continue;
				}
				$label = new Label();
				$label->setTitle($wanted->title);
				$label->setColor($wanted->color);
				$label->setBoardId($boardId);
				$label = $this->labelMapper->insert($label);
				$existing[$label->getId()] = $label;
				$this->insertRef($app, ImportRef::KIND_LABEL, $boardId, $wanted->ref, $label->getId(), self::valuesHash($wanted->title, $wanted->color));
				$ids[$wanted->ref] = $label->getId();
				$wrote = true;
				continue;
			}

			$label = $existing[$labelRef->getObjectId()] ?? null;
			if ($label === null) {
				$changed[] = $wanted->ref;
				continue;
			}
			$ids[$wanted->ref] = $label->getId();
			$current = self::valuesHash($label->getTitle(), $label->getColor());
			$next = self::valuesHash($wanted->title, $wanted->color);
			if ($current !== $labelRef->getStoredHash()
				|| ($label->getTitle() !== $wanted->title && !isset($renames[$label->getId()]))) {
				$changed[] = $wanted->ref;
			} elseif ($current !== $next) {
				$label->setTitle($wanted->title);
				$label->setColor($wanted->color);
				$this->labelMapper->update($label);
				$this->updateRef($labelRef, $next);
				$wrote = true;
			}
		}
		return [$ids, $changed, $wrote];
	}

	/**
	 * The labels that get another title, without those whose title another
	 * label of the board still has once all of them are renamed
	 *
	 * @param list<ImportLabel> $labels
	 * @param array<string, ImportRef> $refs by ref
	 * @param array<int, Label> $existing by ID
	 * @return array<int, string> the new titles by label ID
	 */
	private function labelRenames(array $labels, array $refs, array $existing): array {
		$titles = array_map(fn (Label $label) => $label->getTitle(), $existing);
		$renames = [];
		foreach ($labels as $wanted) {
			$labelRef = $refs[$wanted->ref] ?? null;
			$label = $labelRef === null ? null : $existing[$labelRef->getObjectId()] ?? null;
			if ($label !== null && $label->getTitle() !== $wanted->title
				&& self::valuesHash($label->getTitle(), $label->getColor()) === $labelRef->getStoredHash()) {
				$renames[$label->getId()] = $wanted->title;
			}
		}
		do {
			$final = array_replace($titles, $renames);
			$blocked = array_filter($renames, fn (string $title, int $id) => in_array($title, array_diff_key($final, [$id => true]), true), ARRAY_FILTER_USE_BOTH);
			$renames = array_diff_key($renames, $blocked);
		} while ($blocked !== []);
		return $renames;
	}

	/**
	 * @param list<ImportStack> $stacks
	 * @return array{0: array<string, int>, 1: list<string>, 2: bool} the stack IDs by ref, the refs whose Deck version was kept and whether a stack was written
	 */
	private function ensureStacks(string $app, int $boardId, array $stacks): array {
		$refs = $this->refMapper->findByRefs($app, ImportRef::KIND_STACK, $boardId, array_map(fn (ImportStack $stack) => $stack->ref, $stacks));
		$existing = [];
		foreach ($this->stackMapper->findAll($boardId) as $stack) {
			$existing[$stack->getId()] = $stack;
		}

		$ids = [];
		$changed = [];
		$wrote = false;
		foreach ($stacks as $wanted) {
			$stackRef = $refs[$wanted->ref] ?? null;
			if ($stackRef === null) {
				$stack = new Stack();
				$stack->setTitle($wanted->title);
				$stack->setBoardId($boardId);
				$stack->setOrder($wanted->order);
				$stack->setLastModified($this->timeFactory->getTime());
				$stack = $this->stackMapper->insert($stack);
				$this->insertRef($app, ImportRef::KIND_STACK, $boardId, $wanted->ref, $stack->getId(), self::valuesHash($wanted->title), self::valuesHash($wanted->title, $wanted->order));
				$ids[$wanted->ref] = $stack->getId();
				$wrote = true;
				continue;
			}

			$stack = $existing[$stackRef->getObjectId()] ?? null;
			if ($stack === null) {
				$changed[] = $wanted->ref;
				continue;
			}
			$ids[$wanted->ref] = $stack->getId();
			$source = self::valuesHash($wanted->title, $wanted->order);
			if (self::valuesHash($stack->getTitle()) !== $stackRef->getStoredHash()) {
				$changed[] = $wanted->ref;
			} elseif ($stackRef->getSourceHash() !== $source) {
				$stack->setTitle($wanted->title);
				$stack->setOrder($wanted->order);
				$stack->setLastModified($this->timeFactory->getTime());
				$this->stackMapper->update($stack);
				$this->updateRef($stackRef, self::valuesHash($wanted->title), $source);
				$wrote = true;
			}
		}
		return [$ids, $changed, $wrote];
	}

	#[\Override]
	public function importCards(string $app, int $boardId, array $cards): array {
		$context = $this->context($app, $boardId);
		$refs = array_map(fn (ImportCard $card) => $card->ref, array_filter($cards, fn ($card) => $card instanceof ImportCard));
		$stored = $this->storedCards($app, $context, array_values($refs));
		$seen = [];
		$stackIds = [];
		$results = [];
		foreach ($cards as $card) {
			$results[] = $this->answer(function () use ($app, $context, $card, $stored, &$seen, &$stackIds): ImportResult {
				if (!$card instanceof ImportCard) {
					throw EntryException::error(ImportResult::ERROR_INVALID, 'Not a card');
				}
				$this->checkCard($card, $context, $seen);
				$held = $stored[$card->ref] ?? null;
				return $this->unchangedCard($context, $card, $held) ?? $this->importCard($app, $context, $card, $held, $stackIds);
			});
		}
		if ($stackIds !== []) {
			$this->changeHelper->boardChanged($boardId);
			foreach (array_keys($stackIds) as $stackId) {
				$this->changeHelper->stackChanged($stackId);
			}
		}
		return $results;
	}

	/**
	 * Answers one entry of a call, so that its failure doesn't keep the
	 * other entries from being written
	 *
	 * @param callable(): ImportResult $write
	 */
	private function answer(callable $write): ImportResult {
		try {
			return $write();
		} catch (EntryException $e) {
			return $e->result;
		} catch (\Throwable $e) {
			$this->logger->error('An entry of a board import failed', ['exception' => $e]);
			return ImportResult::error(ImportResult::ERROR_INTERNAL, 'The entry failed, the server log has the details');
		}
	}

	/**
	 * The answer for a card that Deck already holds in the given version
	 *
	 * @param ?array{ref: ImportRef, card: ?Card, relations: array{labels: list<string>, assignees: list<string>, files: array<int, int>}} $held
	 */
	private function unchangedCard(BoardContext $context, ImportCard $card, ?array $held): ?ImportResult {
		if ($held === null || $held['card'] === null
			|| $held['ref']->getState() !== ImportRef::STATE_ACTIVE
			|| $held['ref']->getSourceHash() !== $card->sha256
			|| $this->changedInDeck($context, $held['card'], $held['relations'], $held['ref'])) {
			return null;
		}
		return ImportResult::ok($held['card']->getId(), $this->canonicalHash($context, $card->ref, $held['card'], $held['relations']));
	}

	/**
	 * Writes the card with its labels and assignments in one transaction,
	 * then its attachments: sharing a file runs the server's share and
	 * mount listeners, which must not run inside a transaction (a failed
	 * statement they recover from aborts it on PostgreSQL). Until all
	 * attachments are written the reference doesn't hold the source's hash,
	 * so a repeat completes the card.
	 *
	 * @param ?array{ref: ImportRef, card: ?Card, relations: array{labels: list<string>, assignees: list<string>, files: array<int, int>}} $held
	 * @param array<int, true> $stackIds the stacks the call wrote to
	 * @throws EntryException
	 */
	private function importCard(string $app, BoardContext $context, ImportCard $card, ?array $held, array &$stackIds): ImportResult {
		$attached = $held === null ? [] : $held['relations']['files'];
		$files = $this->resolveFiles($context->board, array_values(array_diff($card->files, array_keys($attached))));

		$write = $this->retryOnUniqueViolation(fn () => $this->atomic(
			fn () => $this->writeCard($app, $context, $card),
			$this->db,
		));
		if ($write instanceof ImportResult) {
			return $write;
		}
		[$entity, $cardRef, $unindexed, $restored] = $write;
		$cardId = $entity->getId();
		$stackIds[$entity->getStackId()] = true;
		$this->fullTextSearch->handle($unindexed ? new CardCreatedEvent($entity) : new CardUpdatedEvent($entity));
		if ($restored) {
			$this->auditCard('Card %s of stack %s was restored from the trash', $entity, Operation::CardRestored);
		}

		$failure = null;
		try {
			$this->writeFiles($context->board, $cardId, $card->files, $files);
		} catch (\Throwable $e) {
			$failure = $e;
		}

		$stored = $this->cardMapper->find($cardId, false);
		$relations = $this->relations($context, [$cardId])[$cardId];
		$hash = $this->canonicalHash($context, $card->ref, $stored, $relations);
		$written = ['labels' => $card->labels, 'assignees' => $card->assignees, 'files' => array_fill_keys($card->files, 0)];
		if ($failure !== null) {
			$written['files'] = $relations['files'];
			$this->updateRef($cardRef, $this->fingerprint($context, $card->ref, $entity, $written, true), self::UNFINISHED);
			if (!$failure instanceof EntryException) {
				throw $failure;
			}
			return new ImportResult(ImportResult::STATUS_ERROR, $cardId, $hash, $failure->result->errorCode, $failure->result->errorMessage);
		}
		$this->updateRef($cardRef, $this->fingerprint($context, $card->ref, $entity, $written, true), $card->sha256);
		return ImportResult::ok($cardId, $hash);
	}

	/**
	 * @param array<string, true> $seen the refs of the call so far
	 * @throws EntryException
	 */
	private function checkCard(ImportCard $card, BoardContext $context, array &$seen): void {
		$this->checkRef('ref', $card->ref);
		if (isset($seen[$card->ref])) {
			throw EntryException::error(ImportResult::ERROR_INVALID, 'The ref appears twice');
		}
		$seen[$card->ref] = true;
		if (!isset($context->stackIds[$card->stackRef])) {
			throw EntryException::error(ImportResult::ERROR_UNKNOWN_STACK, 'The stack is not on the board');
		}
		$this->checkTitle('title', $card->title, Card::TITLE_MAX_LENGTH);
		if (!self::isText($card->description)) {
			throw EntryException::error(ImportResult::ERROR_INVALID, 'The description must be UTF-8 without NUL characters');
		}
		if ($card->mode !== ImportCard::MODE_CREATE && $card->mode !== ImportCard::MODE_NEW_VERSION) {
			throw EntryException::error(ImportResult::ERROR_INVALID, 'The mode is invalid');
		}
		if (preg_match('/^[0-9a-f]{64}$/D', $card->sha256) !== 1) {
			throw EntryException::error(ImportResult::ERROR_INVALID, 'The sha256 is not a lowercase hex SHA-256');
		}
		if ($card->createdBy !== '' && !$this->isUser($card->createdBy)) {
			throw EntryException::error(ImportResult::ERROR_UNKNOWN_USER, 'The creator is not a user');
		}
		$this->checkList('assignees', $card->assignees, 'is_string');
		foreach ($card->assignees as $uid) {
			if (!$this->isUser($uid)) {
				throw EntryException::error(ImportResult::ERROR_UNKNOWN_USER, 'An assignee is not a user');
			}
		}
		$this->checkList('labels', $card->labels, 'is_string');
		foreach ($card->labels as $labelRef) {
			if (!isset($context->labelIds[$labelRef])) {
				throw EntryException::error(ImportResult::ERROR_UNKNOWN_LABEL, 'A label is not on the board');
			}
		}
		$this->checkList('files', $card->files, fn ($id) => is_int($id) && $id > 0);
	}

	/**
	 * Writes the card, its labels and assignments, or answers without a write
	 *
	 * @return ImportResult|array{0: Card, 1: ImportRef, 2: bool, 3: bool} the result, or the written card, its reference, whether the search index doesn't know it and whether it was restored
	 * @throws EntryException
	 */
	private function writeCard(string $app, BoardContext $context, ImportCard $card): ImportResult|array {
		$boardId = $context->board->getId();
		$cardRef = $this->refMapper->findByRef($app, ImportRef::KIND_CARD, $boardId, $card->ref);
		$written = ['labels' => $card->labels, 'assignees' => $card->assignees, 'files' => []];
		$entity = $cardRef === null ? null : $this->findCard($cardRef->getObjectId());
		$removed = $cardRef?->getState() === ImportRef::STATE_REMOVED;
		if ($cardRef === null || ($entity === null && $removed)) {
			if ($cardRef === null && $card->mode === ImportCard::MODE_NEW_VERSION) {
				throw EntryException::error(ImportResult::ERROR_NOT_FOUND, 'The card was not imported');
			}
			$entity = $this->insertCard($context, $card);
			$this->writeLabelsAndAssignees($context, $entity->getId(), $card);
			$fingerprint = $this->fingerprint($context, $card->ref, $entity, $written, false);
			if ($cardRef === null) {
				$cardRef = $this->insertRef($app, ImportRef::KIND_CARD, $boardId, $card->ref, $entity->getId(), $fingerprint);
			} else {
				$cardRef->setObjectId($entity->getId());
				$cardRef->setState(ImportRef::STATE_ACTIVE);
				$cardRef->setSourceHash(null);
				$this->updateRef($cardRef, $fingerprint);
			}
			return [$entity, $cardRef, true, false];
		}

		if ($entity === null) {
			throw EntryException::conflict(ImportResult::ERROR_CHANGED, 'The card was deleted in Deck', $cardRef->getObjectId());
		}
		$relations = $this->relations($context, [$entity->getId()])[$entity->getId()];
		$current = $this->canonicalHash($context, $card->ref, $entity, $relations);
		if ($this->changedInDeck($context, $entity, $relations, $cardRef)) {
			throw EntryException::conflict(ImportResult::ERROR_CHANGED, 'The card was changed in Deck', $entity->getId(), $current);
		}
		if ($removed) {
			$entity->setDeletedAt(0);
		} elseif ($card->sha256 === $cardRef->getSourceHash()) {
			return ImportResult::ok($entity->getId(), $current);
		} elseif ($card->mode === ImportCard::MODE_CREATE && !in_array($cardRef->getSourceHash(), [null, self::UNFINISHED], true)) {
			throw EntryException::conflict(ImportResult::ERROR_EXISTS, 'The card exists with other content', $entity->getId(), $current);
		}

		$this->updateCard($context, $entity, $card, $removed);
		$this->writeLabelsAndAssignees($context, $entity->getId(), $card);
		$cardRef->setState(ImportRef::STATE_ACTIVE);
		$cardRef->setSourceHash(null);
		$this->updateRef($cardRef, $this->fingerprint($context, $card->ref, $entity, $written, false));
		return [$entity, $cardRef, $removed, $removed];
	}

	private function insertCard(BoardContext $context, ImportCard $card): Card {
		$entity = new Card();
		$entity->setTitle($card->title);
		$entity->setDescription($card->description);
		$entity->setStackId($context->stackIds[$card->stackRef]);
		$entity->setType('plain');
		$entity->setOrder($card->order);
		$entity->setOwner($card->createdBy !== '' ? $card->createdBy : $context->board->getOwner());
		$entity->setStartdate(self::mutable($card->start));
		$entity->setDuedate(self::mutable($card->due));
		$entity->setDone(self::mutable($card->done));
		$entity->setArchived(false);
		$entity->setDeletedAt(0);
		$entity->setNotified($this->isPast($card->due));
		$entity = $this->cardMapper->insert($entity);

		// The mapper stamps the insert time, the import keeps the source's
		$entity->resetUpdatedFields();
		$entity->setCreatedAt($card->created->getTimestamp());
		$this->cardMapper->update($entity, false);
		return $entity;
	}

	private function updateCard(BoardContext $context, Card $entity, ImportCard $card, bool $restored): void {
		$entity->setTitle($card->title);
		$entity->setDescription($card->description);
		$entity->setStackId($context->stackIds[$card->stackRef]);
		$entity->setOrder($card->order);
		$entity->setOwner($card->createdBy !== '' ? $card->createdBy : $context->board->getOwner());
		$entity->setCreatedAt($card->created->getTimestamp());
		// Only differing times are set: the mapper resets the due notification when the due date is set
		if (self::time($entity->getStartdate()) !== self::time($card->start)) {
			$entity->setStartdate(self::mutable($card->start));
		}
		$dueChanged = self::time($entity->getDuedate()) !== self::time($card->due);
		if ($dueChanged) {
			$entity->setDuedate(self::mutable($card->due));
		}
		if (self::time($entity->getDone()) !== self::time($card->done)) {
			$entity->setDone(self::mutable($card->done));
		}
		$this->cardMapper->update($entity);
		if (($dueChanged || $restored) && $this->isPast($card->due)) {
			$this->cardMapper->markNotified($entity);
		}
		if ($card->done !== null) {
			$this->notificationHelper->markDuedateAsRead($entity);
		}
	}

	private function writeLabelsAndAssignees(BoardContext $context, int $cardId, ImportCard $card): void {
		$wantedLabels = array_map(fn (string $ref) => $context->labelIds[$ref], $card->labels);
		$currentLabels = array_map(fn (Label $label) => $label->getId(), $this->labelMapper->findAssignedLabelsForCard($cardId));
		foreach (array_diff($wantedLabels, $currentLabels) as $labelId) {
			$this->cardMapper->assignLabel($cardId, $labelId);
		}
		foreach (array_diff($currentLabels, $wantedLabels) as $labelId) {
			$this->cardMapper->removeLabel($cardId, $labelId);
		}

		$currentAssignments = [];
		foreach ($this->assignmentMapper->findAll($cardId) as $assignment) {
			$currentAssignments[self::assigneeKey($assignment)] = $assignment;
		}
		foreach ($card->assignees as $uid) {
			if (isset($currentAssignments[$uid])) {
				unset($currentAssignments[$uid]);
				continue;
			}
			$assignment = new Assignment();
			$assignment->setCardId($cardId);
			$assignment->setParticipant($uid);
			$assignment->setType(Assignment::TYPE_USER);
			$this->assignmentMapper->insert($assignment);
		}
		foreach ($currentAssignments as $assignment) {
			$this->assignmentMapper->delete($assignment);
		}
	}

	/**
	 * Finds each file and the user who shares it with a card: its owner,
	 * or the board owner for a file without one when they can see it
	 *
	 * @param list<int> $fileIds
	 * @return array<int, array{0: Node, 1: string}> the file in the sharer's view and the sharer, by file ID
	 * @throws EntryException
	 */
	private function resolveFiles(Board $board, array $fileIds): array {
		$files = [];
		foreach ($fileIds as $fileId) {
			$sharer = null;
			$node = null;
			try {
				$sharer = $this->rootFolder->getFirstNodeById($fileId)?->getOwner()?->getUID();
				$node = $sharer === null ? null : $this->rootFolder->getUserFolder($sharer)->getFirstNodeById($fileId);
				if ($node === null) {
					$sharer = $board->getOwner();
					$node = $this->rootFolder->getUserFolder($sharer)->getFirstNodeById($fileId);
				}
			} catch (\Exception) {
				$node = null;
			}
			if ($node === null || $sharer === null) {
				throw EntryException::error(ImportResult::ERROR_FILE_UNAVAILABLE, 'File ' . $fileId . ' was not found');
			}
			if (!$node->isShareable()) {
				throw EntryException::error(ImportResult::ERROR_FILE_UNAVAILABLE, 'File ' . $fileId . ' may not be shared');
			}
			$files[$fileId] = [$node, $sharer];
		}
		return $files;
	}

	/**
	 * Makes $fileIds the card's file attachments. A file that fails doesn't
	 * keep the others from being attached or detached.
	 *
	 * @param list<int> $fileIds
	 * @param array<int, array{0: Node, 1: string}> $resolved the files that weren't attached yet
	 * @throws \Throwable the first failure, an EntryException for a file that is unavailable
	 */
	private function writeFiles(Board $board, int $cardId, array $fileIds, array $resolved): void {
		$attached = $this->cardFiles([$cardId])[$cardId] ?? [];
		$added = array_diff($fileIds, array_keys($attached));
		$dropped = array_diff_key($attached, array_flip($fileIds));
		if ($added === [] && $dropped === []) {
			return;
		}
		$this->permissionService->findUsers($board->getId(), true);
		$failure = null;
		foreach ($added as $fileId) {
			try {
				[$node, $sharer] = $resolved[$fileId] ?? $this->resolveFiles($board, [$fileId])[$fileId];
				$this->attachFile($board, $cardId, $fileId, $node, $sharer);
			} catch (\Throwable $e) {
				$failure ??= $e;
			}
		}
		foreach ($dropped as $fileId => $shareId) {
			try {
				$this->shareManager->deleteShare($this->shareProvider->getShareById((string)$shareId));
			} catch (\Throwable $e) {
				$this->logger->info('Imported file attachment could not be removed', ['exception' => $e, 'fileId' => $fileId, 'cardId' => $cardId]);
				$failure ??= EntryException::error(ImportResult::ERROR_FILE_UNAVAILABLE, 'File ' . $fileId . ' could not be detached');
			}
		}
		$this->changeHelper->cardChanged($cardId);
		if ($failure !== null) {
			throw $failure;
		}
	}

	/**
	 * Shares an existing file with the card, which makes it a Deck
	 * attachment of type `file`
	 *
	 * @throws EntryException
	 */
	private function attachFile(Board $board, int $cardId, int $fileId, Node $node, string $sharer): void {
		$share = $this->shareManager->newShare();
		$share->setNode($node);
		$share->setShareType(IShare::TYPE_DECK);
		$share->setSharedWith((string)$cardId);
		$share->setPermissions(Constants::PERMISSION_READ);
		$share->setSharedBy($sharer);
		$share->setMailSend(false);

		// The Deck share provider checks that its user may edit the card's board
		$previousUser = $this->permissionService->getUserId();
		$this->permissionService->setUserId($board->getOwner());
		try {
			$this->shareManager->createShare($share);
		} catch (\Exception $e) {
			$this->logger->info('Imported file attachment could not be shared', ['exception' => $e, 'fileId' => $fileId, 'cardId' => $cardId]);
			throw EntryException::error(ImportResult::ERROR_FILE_UNAVAILABLE, 'File ' . $fileId . ' could not be shared');
		} finally {
			$this->permissionService->setUserId($previousUser);
		}
	}

	/**
	 * The files attached to cards as Deck shares
	 *
	 * @param list<int> $cardIds
	 * @return array<int, array<int, int>> share IDs by file ID by card ID
	 */
	private function cardFiles(array $cardIds): array {
		$files = [];
		foreach (array_chunk($cardIds, 1000) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('s.id', 's.share_with', 's.file_source', 'f.fileid', 'f.path')
				->selectAlias('st.id', 'storage_string_id')
				->from('share', 's')
				->leftJoin('s', 'filecache', 'f', $qb->expr()->eq('s.file_source', 'f.fileid'))
				->leftJoin('f', 'storages', 'st', $qb->expr()->eq('f.storage', 'st.numeric_id'))
				->where($qb->expr()->eq('s.share_type', $qb->createNamedParameter(IShare::TYPE_DECK, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('s.share_with', $qb->createNamedParameter(array_map(strval(...), $chunk), IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($qb->expr()->isNull('s.parent'))
				->andWhere($qb->expr()->in('s.item_type', $qb->createNamedParameter(['file', 'folder'], IQueryBuilder::PARAM_STR_ARRAY)));
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				if ($this->shareProvider->isAccessibleResult($row)) {
					$files[(int)$row['share_with']][(int)$row['file_source']] = (int)$row['id'];
				}
			}
			$result->closeCursor();
		}
		return $files;
	}

	/**
	 * What Deck holds for references of a board, without those that were never imported
	 *
	 * @param list<string> $refs
	 * @return array<string, array{ref: ImportRef, card: ?Card, relations: array{labels: list<string>, assignees: list<string>, files: array<int, int>}}> by ref
	 */
	private function storedCards(string $app, BoardContext $context, array $refs): array {
		$cardRefs = $this->refMapper->findByRefs($app, ImportRef::KIND_CARD, $context->board->getId(), $refs);
		$cardIds = array_values(array_map(fn (ImportRef $cardRef) => $cardRef->getObjectId(), $cardRefs));
		$cards = $this->cardMapper->findByIds($cardIds);
		$relations = $this->relations($context, $cardIds);
		return array_map(fn (ImportRef $cardRef) => [
			'ref' => $cardRef,
			'card' => $cards[$cardRef->getObjectId()] ?? null,
			'relations' => $relations[$cardRef->getObjectId()],
		], $cardRefs);
	}

	/**
	 * The label refs, assignees and attached files of cards
	 *
	 * @param list<int> $cardIds
	 * @return array<int, array{labels: list<string>, assignees: list<string>, files: array<int, int>}> by card ID, the files as share IDs by file ID
	 */
	private function relations(BoardContext $context, array $cardIds): array {
		$labels = [];
		foreach (array_chunk($cardIds, 1000) as $chunk) {
			foreach ($this->labelMapper->findAssignedLabelsForCards($chunk) as $label) {
				$labels[$label->getCardId()][] = $context->labelRef($label->getId());
			}
		}
		$assignees = [];
		foreach ($this->assignmentMapper->findIn($cardIds) as $assignment) {
			$assignees[$assignment->getCardId()][] = self::assigneeKey($assignment);
		}
		$files = $this->cardFiles($cardIds);
		$relations = [];
		foreach ($cardIds as $cardId) {
			$relations[$cardId] = [
				'labels' => $labels[$cardId] ?? [],
				'assignees' => $assignees[$cardId] ?? [],
				'files' => $files[$cardId] ?? [],
			];
		}
		return $relations;
	}

	/**
	 * The SHA-256 of the card's canonical form as Deck holds it
	 *
	 * @param array{labels: list<string>, assignees: list<string>, files: array<int, int>} $relations
	 */
	private function canonicalHash(BoardContext $context, string $ref, Card $card, array $relations): string {
		return $this->hashCard($context, $ref, $card, $relations, (int)$card->getOrder(), array_keys($relations['files']));
	}

	/**
	 * Fingerprint of a card, to tell whether somebody changed it in Deck:
	 * the canonical form without the order, which Deck renumbers for the
	 * whole stack when one card moves, and without the files as long as
	 * the import has not tried to attach them
	 *
	 * @param array{labels: list<string>, assignees: list<string>, files: array<int, int>} $relations
	 */
	private function fingerprint(BoardContext $context, string $ref, Card $card, array $relations, bool $withFiles): string {
		return $this->hashCard($context, $ref, $card, $relations, 0, $withFiles ? array_keys($relations['files']) : []);
	}

	/**
	 * @param array{labels: list<string>, assignees: list<string>, files: array<int, int>} $relations
	 * @param list<int> $fileIds
	 */
	private function hashCard(BoardContext $context, string $ref, Card $card, array $relations, int $order, array $fileIds): string {
		return CardCanonicalForm::hash(
			$ref,
			$context->stackRef($card->getStackId()),
			$card->getTitle(),
			(string)$card->getDescription(),
			$order,
			$card->getStartdate(),
			$card->getDuedate(),
			$card->getDone(),
			$relations['assignees'],
			$relations['labels'],
			$fileIds,
		);
	}

	/**
	 * Whether somebody changed, archived, deleted or restored a card since
	 * the importer wrote or removed it
	 *
	 * @param array{labels: list<string>, assignees: list<string>, files: array<int, int>} $relations
	 */
	private function changedInDeck(BoardContext $context, Card $card, array $relations, ImportRef $cardRef): bool {
		$removed = $cardRef->getState() === ImportRef::STATE_REMOVED;
		if ($card->getArchived() || ($card->getDeletedAt() > 0) !== $removed) {
			return true;
		}
		return $this->fingerprint($context, $cardRef->getRef(), $card, $relations, $cardRef->getSourceHash() !== null) !== $cardRef->getStoredHash();
	}

	#[\Override]
	public function statCards(string $app, int $boardId, array $refs, bool $hash): array {
		$context = $this->context($app, $boardId);
		$stored = $this->storedCards($app, $context, $refs);
		$stats = [];
		foreach ($refs as $ref) {
			$held = $stored[$ref] ?? null;
			if ($held === null) {
				$stats[] = new ImportCardStat($ref, false);
				continue;
			}
			$card = $held['card'];
			$removed = $held['ref']->getState() === ImportRef::STATE_REMOVED;
			if ($card === null) {
				$stats[] = new ImportCardStat($ref, false, null, null, !$removed);
				continue;
			}
			$stats[] = new ImportCardStat($ref, !$removed, $card->getId(),
				$hash ? $this->canonicalHash($context, $ref, $card, $held['relations']) : null,
				$this->changedInDeck($context, $card, $held['relations'], $held['ref']));
		}
		return $stats;
	}

	#[\Override]
	public function listCards(string $app, int $boardId, string $cursor, int $limit): array {
		$this->context($app, $boardId);
		if ($cursor !== '' && preg_match('/^[1-9][0-9]{0,18}$/D', $cursor) !== 1) {
			throw new ImportException(ImportException::INVALID, 'The cursor is invalid');
		}
		if ($limit < 1 || $limit > self::MAX_LIST_LIMIT) {
			throw new ImportException(ImportException::INVALID, 'The limit must be between 1 and ' . self::MAX_LIST_LIMIT);
		}
		$page = $this->refMapper->findCardPage($app, $boardId, $cursor === '' ? 0 : (int)$cursor, $limit + 1);
		$next = '';
		if (count($page) > $limit) {
			array_pop($page);
			$next = (string)$page[$limit - 1]->getId();
		}
		return [
			'entries' => array_map(fn (ImportRef $ref) => $ref->getRef(), $page),
			'next_cursor' => $next,
		];
	}

	#[\Override]
	public function removeCards(string $app, int $boardId, array $refs): array {
		$context = $this->context($app, $boardId);
		$results = [];
		foreach ($refs as $ref) {
			$results[] = $this->answer(function () use ($app, $context, $ref): ImportResult {
				[$result, $removed] = $this->atomic(fn () => $this->removeCard($app, $context, $ref), $this->db);
				if ($removed !== null) {
					$this->fullTextSearch->handle(new CardDeletedEvent($removed));
					$this->auditCard('Card %s of stack %s was moved to the trash', $removed, Operation::CardDeleted);
				}
				return $result;
			});
		}
		return $results;
	}

	private function auditCard(string $message, Card $card, Operation $operation): void {
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			$message,
			['cardId' => $card->getId(), 'stackId' => $card->getStackId()],
			false,
			$operation->value,
		));
	}

	/**
	 * @return array{0: ImportResult, 1: ?Card} the result and the card this call removed
	 * @throws EntryException
	 */
	private function removeCard(string $app, BoardContext $context, string $ref): array {
		$cardRef = $this->refMapper->findByRef($app, ImportRef::KIND_CARD, $context->board->getId(), $ref);
		if ($cardRef === null) {
			throw EntryException::error(ImportResult::ERROR_NOT_FOUND, 'The card was not imported');
		}
		$card = $this->findCard($cardRef->getObjectId());
		if ($cardRef->getState() === ImportRef::STATE_REMOVED && ($card === null || $card->getDeletedAt() > 0)) {
			return [ImportResult::ok($cardRef->getObjectId()), null];
		}
		if ($card === null) {
			throw EntryException::conflict(ImportResult::ERROR_CHANGED, 'The card was deleted in Deck', $cardRef->getObjectId());
		}
		$relations = $this->relations($context, [$card->getId()])[$card->getId()];
		if ($this->changedInDeck($context, $card, $relations, $cardRef)) {
			throw EntryException::conflict(ImportResult::ERROR_CHANGED, 'The card was changed in Deck', $card->getId(), $this->canonicalHash($context, $ref, $card, $relations));
		}

		$card->setDeletedAt($this->timeFactory->getTime());
		$this->cardMapper->update($card);
		$this->notificationHelper->markDuedateAsRead($card);
		$cardRef->setState(ImportRef::STATE_REMOVED);
		$cardRef->setUpdatedAt($this->timeFactory->getTime());
		$this->refMapper->update($cardRef);
		$this->changeHelper->cardChanged($card->getId(), false);
		return [ImportResult::ok($card->getId()), $card];
	}

	#[\Override]
	public function setAccess(string $app, int $boardId, array $acl): array {
		$context = $this->context($app, $boardId);
		$board = $context->board;
		$managed = [];
		foreach ($this->refMapper->findAllOfKind($app, ImportRef::KIND_ACL, $boardId) as $aclRef) {
			$managed[$aclRef->getRef()] = $aclRef;
		}

		$results = [];
		$wanted = [];
		$changed = false;
		foreach ($acl as $access) {
			$results[] = $this->answer(function () use ($app, $board, $access, $managed, &$wanted, &$changed): ImportResult {
				if (!$access instanceof ImportAccess) {
					throw EntryException::error(ImportResult::ERROR_INVALID, 'Not a share');
				}
				if (isset($wanted[$access->ref()])) {
					throw EntryException::error(ImportResult::ERROR_INVALID, 'The share appears twice');
				}
				$wanted[$access->ref()] = true;
				[$result, $change] = $this->atomic(fn () => $this->writeAccess($app, $board, $access, $managed[$access->ref()] ?? null), $this->db);
				if ($change !== null) {
					$changed = true;
					$this->accessChanged($change[0], $change[1]);
				}
				return $result;
			});
		}

		$failure = null;
		foreach (array_diff_key($managed, $wanted) as $aclRef) {
			try {
				$change = $this->atomic(fn () => $this->removeAccess($aclRef), $this->db);
				if ($change !== null) {
					$changed = true;
					$this->accessChanged($change[0], $change[1]);
				}
			} catch (\Throwable $e) {
				$failure ??= $e;
			}
		}

		if ($changed) {
			$this->boardMapper->flushCache($boardId);
			$this->changeHelper->boardChanged($boardId);
		}
		if ($failure !== null) {
			throw $failure;
		}
		return $results;
	}

	/**
	 * @return array{0: ImportResult, 1: ?array{0: AclCreatedEvent|AclUpdatedEvent, 1: Operation}} the result and the change to announce
	 * @throws EntryException
	 */
	private function writeAccess(string $app, Board $board, ImportAccess $access, ?ImportRef $aclRef): array {
		if ($access->type === ImportAccess::TYPE_USER) {
			$type = Acl::PERMISSION_TYPE_USER;
			if (!$this->isUser($access->id)) {
				throw EntryException::error(ImportResult::ERROR_UNKNOWN_USER, 'The user does not exist');
			}
			if ($access->id === $board->getOwner()) {
				return [ImportResult::ok(), null];
			}
		} elseif ($access->type === ImportAccess::TYPE_GROUP) {
			$type = Acl::PERMISSION_TYPE_GROUP;
			if (!$this->groupManager->groupExists($access->id)) {
				throw EntryException::error(ImportResult::ERROR_UNKNOWN_GROUP, 'The group does not exist');
			}
		} else {
			throw EntryException::error(ImportResult::ERROR_INVALID, 'The type must be user or group');
		}

		$next = self::valuesHash($access->edit, $access->share, $access->manage);
		$existing = null;
		foreach ($this->aclMapper->findAll($board->getId()) as $acl) {
			if ($acl->getType() === $type && $acl->getParticipant() === $access->id) {
				$existing = $acl;
			}
		}
		if ($existing === null && $aclRef !== null) {
			throw EntryException::conflict(ImportResult::ERROR_CHANGED, 'The share was removed in Deck');
		}
		if ($existing === null) {
			$this->markPastDueNotified($app, $board->getId());
			$entity = new Acl();
			$entity->setBoardId($board->getId());
			$entity->setType($type);
			$entity->setParticipant($access->id);
			$entity->setPermissionEdit($access->edit);
			$entity->setPermissionShare($access->share);
			$entity->setPermissionManage($access->manage);
			$entity = $this->aclMapper->insert($entity);
			$this->insertRef($app, ImportRef::KIND_ACL, $board->getId(), $access->ref(), $entity->getId(), $next);
			return [ImportResult::ok(), [new AclCreatedEvent($entity), Operation::BoardShareCreated]];
		}

		if ($aclRef === null || $aclRef->getObjectId() !== $existing->getId()) {
			throw EntryException::conflict(ImportResult::ERROR_EXISTS, 'The board is already shared with them in Deck');
		}
		$current = self::valuesHash($existing->getPermissionEdit(), $existing->getPermissionShare(), $existing->getPermissionManage());
		if ($current !== $aclRef->getStoredHash()) {
			throw EntryException::conflict(ImportResult::ERROR_CHANGED, 'The share was changed in Deck');
		}
		if ($current !== $next) {
			$existing->setPermissionEdit($access->edit);
			$existing->setPermissionShare($access->share);
			$existing->setPermissionManage($access->manage);
			$this->aclMapper->update($existing);
			$this->updateRef($aclRef, $next);
			return [ImportResult::ok(), [new AclUpdatedEvent($existing), Operation::BoardShareUpdated]];
		}
		return [ImportResult::ok(), null];
	}

	/**
	 * Removes a share the importer made unless somebody changed it in Deck
	 *
	 * @return ?array{0: AclDeletedEvent, 1: Operation} the change to announce
	 */
	private function removeAccess(ImportRef $aclRef): ?array {
		try {
			/** @var Acl $existing */
			$existing = $this->aclMapper->find($aclRef->getObjectId());
		} catch (DoesNotExistException) {
			$this->refMapper->delete($aclRef);
			return null;
		}
		$current = self::valuesHash($existing->getPermissionEdit(), $existing->getPermissionShare(), $existing->getPermissionManage());
		if ($current !== $aclRef->getStoredHash()) {
			return null;
		}
		$this->aclMapper->delete($existing);
		$this->refMapper->delete($aclRef);
		return [new AclDeletedEvent($existing), Operation::BoardShareDeleted];
	}

	/**
	 * Updates share access, collaboration resources, full-text search and
	 * the audit log through Deck's own listeners, without dispatching the
	 * event: its live update listener would push to open sessions. A
	 * listener of another app that fails ends only the update of share access.
	 */
	private function accessChanged(AclCreatedEvent|AclUpdatedEvent|AclDeletedEvent $event, Operation $operation): void {
		$this->resources->handle($event);
		$this->fullTextSearch->handle($event);

		$acl = $event->getAcl();
		$permissions = ['read'];
		if ($acl->getPermissionEdit()) {
			$permissions[] = 'edit';
		}
		if ($acl->getPermissionShare()) {
			$permissions[] = 'share';
		}
		if ($acl->getPermissionManage()) {
			$permissions[] = 'manage';
		}
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Share %s of board %s with %s "%s" was set by an import (permissions: %s)',
			[
				'aclId' => $acl->getId(),
				'boardId' => $acl->getBoardId(),
				'shareType' => $acl->getType() === Acl::PERMISSION_TYPE_USER ? 'user' : 'group',
				'sharedWith' => $acl->getParticipant(),
				'permissions' => implode(', ', $permissions),
			],
			false,
			$operation->value,
		));
		$this->shareAccess->handle($event);
	}

	/**
	 * Imported cards that are already due when the board is shared don't
	 * announce themselves as overdue to the people who get it
	 */
	private function markPastDueNotified(string $app, int $boardId): void {
		$qb = $this->db->getQueryBuilder();
		$imported = $this->db->getQueryBuilder();
		$imported->select('object_id')
			->from('deck_import_refs')
			->where($imported->expr()->eq('app', $qb->createNamedParameter($app)))
			->andWhere($imported->expr()->eq('kind', $qb->createNamedParameter(ImportRef::KIND_CARD)))
			->andWhere($imported->expr()->eq('board_id', $qb->createNamedParameter($boardId, IQueryBuilder::PARAM_INT)));
		$qb->update('deck_cards')
			->set('notified', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->in('id', $qb->createFunction($imported->getSQL())))
			->andWhere($qb->expr()->lte('duedate', $qb->createNamedParameter($this->timeFactory->now(), IQueryBuilder::PARAM_DATETIME_IMMUTABLE)))
			->andWhere($qb->expr()->eq('notified', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)));
		$qb->executeStatement();
	}

	/**
	 * The board with the imported stacks and labels that still exist
	 *
	 * @throws ImportException
	 */
	private function context(string $app, int $boardId): BoardContext {
		try {
			$this->checkApp($app);
		} catch (EntryException $e) {
			throw new ImportException(ImportException::INVALID, $e->getMessage());
		}
		if ($boardId < 1 || $boardId > self::MAX_DECK_ID) {
			throw new ImportException(ImportException::NOT_FOUND, 'The board does not exist');
		}
		$boardRef = $this->refMapper->findBoard($boardId);
		$this->boardMapper->flushCache($boardId);
		try {
			$board = $this->boardMapper->find($boardId);
		} catch (DoesNotExistException) {
			throw new ImportException(ImportException::NOT_FOUND, 'The board does not exist');
		}
		if ($board->getDeletedAt() > 0) {
			throw new ImportException(ImportException::NOT_FOUND, 'The board was deleted in Deck');
		}
		if ($boardRef === null || $boardRef->getApp() !== $app) {
			throw new ImportException(ImportException::NOT_IMPORTER, 'The board was not imported by ' . $app);
		}

		$stackIds = [];
		$stacks = [];
		foreach ($this->stackMapper->findAll($boardId) as $stack) {
			$stacks[$stack->getId()] = true;
		}
		foreach ($this->refMapper->findAllOfKind($app, ImportRef::KIND_STACK, $boardId) as $stackRef) {
			if (isset($stacks[$stackRef->getObjectId()])) {
				$stackIds[$stackRef->getRef()] = $stackRef->getObjectId();
			}
		}
		$labelIds = [];
		$labels = [];
		foreach ($this->labelMapper->findAll($boardId) as $label) {
			$labels[$label->getId()] = true;
		}
		foreach ($this->refMapper->findAllOfKind($app, ImportRef::KIND_LABEL, $boardId) as $labelRef) {
			if (isset($labels[$labelRef->getObjectId()])) {
				$labelIds[$labelRef->getRef()] = $labelRef->getObjectId();
			}
		}
		return new BoardContext($board, $stackIds, $labelIds);
	}

	private function findCard(int $cardId): ?Card {
		try {
			return $this->cardMapper->find($cardId, false);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	private function insertRef(string $app, string $kind, int $boardId, string $ref, int $objectId, string $storedHash, ?string $sourceHash = null): ImportRef {
		$now = $this->timeFactory->getTime();
		$importRef = new ImportRef();
		$importRef->setApp($app);
		$importRef->setKind($kind);
		$importRef->setBoardId($boardId);
		$importRef->setRef($ref);
		$importRef->setRefHash(ImportRef::hashRef($ref));
		$importRef->setObjectId($objectId);
		$importRef->setStoredHash($storedHash);
		$importRef->setSourceHash($sourceHash);
		$importRef->setState(ImportRef::STATE_ACTIVE);
		$importRef->setCreatedAt($now);
		$importRef->setUpdatedAt($now);
		return $this->refMapper->insert($importRef);
	}

	private function updateRef(ImportRef $importRef, string $storedHash, ?string $sourceHash = null): void {
		$importRef->setStoredHash($storedHash);
		if ($sourceHash !== null) {
			$importRef->setSourceHash($sourceHash);
		}
		$importRef->setUpdatedAt($this->timeFactory->getTime());
		$this->refMapper->update($importRef);
	}

	/**
	 * Runs a write once more when a concurrent import of the same reference
	 * won the race; the second run finds its rows
	 *
	 * @template T
	 * @param callable(): T $write
	 * @return T
	 */
	private function retryOnUniqueViolation(callable $write): mixed {
		try {
			return $write();
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			return $write();
		}
	}

	/**
	 * @throws EntryException
	 */
	private function checkApp(string $app): void {
		if (preg_match('/^[a-z0-9_]{1,32}$/D', $app) !== 1) {
			throw EntryException::error(ImportResult::ERROR_INVALID, 'The app must match [a-z0-9_]{1,32}');
		}
	}

	/**
	 * @throws EntryException
	 */
	private function checkRef(string $field, string $ref): void {
		if ($ref === '' || strlen($ref) > self::MAX_REF_BYTES || !self::isText($ref)) {
			throw EntryException::error(ImportResult::ERROR_INVALID, 'The ' . $field . ' must have 1 to ' . self::MAX_REF_BYTES . ' bytes of UTF-8 without NUL characters');
		}
	}

	/**
	 * Whether every database stores $value as it is; PostgreSQL ends a text at a NUL character
	 */
	private static function isText(string $value): bool {
		return mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0");
	}

	/**
	 * @throws EntryException
	 */
	private function checkTitle(string $field, string $title, int $max): void {
		$length = mb_strlen($title, 'UTF-8');
		if ($length === 0 || $length > $max || !self::isText($title)) {
			throw EntryException::error(ImportResult::ERROR_INVALID, 'The ' . $field . ' must have 1 to ' . $max . ' UTF-8 characters other than NUL');
		}
	}

	/**
	 * @throws EntryException
	 */
	private function checkColor(string $field, string $color): void {
		if (preg_match('/^[0-9a-fA-F]{6}$/D', $color) !== 1) {
			throw EntryException::error(ImportResult::ERROR_INVALID, 'The ' . $field . ' must be rrggbb');
		}
	}

	/**
	 * Lists of distinct values that each pass $valid
	 *
	 * @throws EntryException
	 */
	private function checkList(string $field, array $values, callable $valid): void {
		foreach ($values as $value) {
			if (!$valid($value)) {
				throw EntryException::error(ImportResult::ERROR_INVALID, 'The ' . $field . ' hold an invalid value');
			}
		}
		if (!array_is_list($values) || count($values) !== count(array_unique($values, SORT_STRING))) {
			throw EntryException::error(ImportResult::ERROR_INVALID, 'The ' . $field . ' must be a list of distinct values');
		}
	}

	/**
	 * @throws EntryException
	 */
	private function checkLabels(array $labels): void {
		$refs = [];
		$titles = [];
		foreach ($labels as $label) {
			if (!$label instanceof ImportLabel) {
				throw EntryException::error(ImportResult::ERROR_INVALID, 'The labels must be ImportLabel objects');
			}
			$this->checkRef('label ref', $label->ref);
			$this->checkTitle('label title', $label->title, self::MAX_LABEL_TITLE);
			$this->checkColor('label color', $label->color);
			if (isset($refs[$label->ref]) || isset($titles[$label->title])) {
				throw EntryException::error(ImportResult::ERROR_INVALID, 'Label refs and titles must be distinct');
			}
			$refs[$label->ref] = true;
			$titles[$label->title] = true;
		}
	}

	/**
	 * @throws EntryException
	 */
	private function checkStacks(array $stacks): void {
		$refs = [];
		foreach ($stacks as $stack) {
			if (!$stack instanceof ImportStack) {
				throw EntryException::error(ImportResult::ERROR_INVALID, 'The stacks must be ImportStack objects');
			}
			$this->checkRef('stack ref', $stack->ref);
			$this->checkTitle('stack title', $stack->title, self::MAX_STACK_TITLE);
			if (isset($refs[$stack->ref])) {
				throw EntryException::error(ImportResult::ERROR_INVALID, 'Stack refs must be distinct');
			}
			$refs[$stack->ref] = true;
		}
	}

	/**
	 * Whether $uid is the ID of a user, spelled as the user backend holds it
	 */
	private function isUser(string $uid): bool {
		return $this->userManager->get($uid)?->getUID() === $uid;
	}

	private function isPast(?\DateTimeImmutable $time): bool {
		return $time !== null && $time <= $this->timeFactory->now();
	}

	private static function assigneeKey(Assignment $assignment): string {
		return $assignment->getType() === Assignment::TYPE_USER
			? $assignment->getParticipant()
			: $assignment->getType() . ':' . $assignment->getParticipant();
	}

	/**
	 * Fingerprint of the values the importer last wrote to a board, label,
	 * stack or share, to tell whether somebody changed them since
	 */
	private static function valuesHash(string|int|bool ...$values): string {
		return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
	}

	private static function time(?\DateTimeInterface $time): ?string {
		return CardCanonicalForm::time($time);
	}

	private static function mutable(?\DateTimeImmutable $time): ?\DateTime {
		return $time === null ? null : \DateTime::createFromImmutable($time->setTimezone(new \DateTimeZone('UTC')));
	}
}
