<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Controller;

use OCA\Deck\Model\OptionalNullableValue;
use OCA\Deck\NotImplementedException;
use OCA\Deck\ResponseDefinitions;
use OCA\Deck\Service\AssignmentService;
use OCA\Deck\Service\BoardService;
use OCA\Deck\Service\CardService;
use OCA\Deck\Service\ExternalBoardService;
use OCA\Deck\Service\StackService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * @psalm-import-type DeckCard from ResponseDefinitions
 * @psalm-import-type DeckAssignment from ResponseDefinitions
 */
class CardOcsController extends OCSController {
	/**
	 * Sentinel order used when the client does not request a specific position.
	 * Cards created with this order are appended to the end of the stack.
	 */
	private const DEFAULT_ORDER = 999;

	public function __construct(
		string $appName,
		IRequest $request,
		private CardService $cardService,
		private AssignmentService $assignmentService,
		private StackService $stackService,
		private BoardService $boardService,
		private ExternalBoardService $externalBoardService,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Create a card
	 *
	 * @param string $title Title of the card
	 * @param int $stackId ID of the stack
	 * @param int|null $boardId ID of the board, needed when the board is federated from another server
	 * @param string|null $type Type of the card
	 * @param string|null $owner User ID of the owner, the current user if not given
	 * @param int|null $order Position in the stack, the end of the stack if not given
	 * @param string|null $description Description in Markdown
	 * @param string|null $duedate Due date in ISO 8601
	 * @param string|null $startdate Start date in ISO 8601
	 * @param list<int>|null $labels IDs of the labels to assign
	 * @param list<array{id: string, type: int}>|null $users Users to assign
	 * @param string|null $color Colour of the card as a hex value without the leading #
	 * @return DataResponse<Http::STATUS_OK, DeckCard, array{}>
	 *
	 * 200: Card created
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function create(string $title, int $stackId, ?int $boardId = null, ?string $type = 'plain', ?string $owner = null, ?int $order = self::DEFAULT_ORDER, ?string $description = '', $duedate = null, $startdate = null, ?array $labels = [], ?array $users = [], ?string $color = null) {
		if ($boardId) {
			$board = $this->boardService->find($boardId, false);
			if ($board->getExternalId()) {
				$card = $this->externalBoardService->createCardOnRemote($board, $title, $stackId, $type, $order, $description, $duedate, $users);
				return new DataResponse($card);
			}
		}

		if (!$owner) {
			$owner = $this->userId;
		}
		// An explicit order means the client wants the card at that position, so shift the surrounding cards
		$card = $this->cardService->create($title, $stackId, $type, $order, $owner, $description, $duedate, $startdate, $color, insertAtPosition: $order !== self::DEFAULT_ORDER);

		foreach ($labels ?? [] as $label) {
			$this->assignLabel($boardId, $card->getId(), $label);
		}

		foreach ($users ?? [] as $user) {
			$this->assignmentService->assignUser($card->getId(), $user['id'], $user['type']);
		}

		return new DataResponse($card);
	}

	/**
	 * Assign a label to a card
	 *
	 * @param int|null $boardId ID of the board, needed when the board is federated from another server
	 * @param int $cardId ID of the card
	 * @param int $labelId ID of the label
	 * @return DataResponse<Http::STATUS_OK, DeckCard, array{}>
	 *
	 * 200: Label assigned
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function assignLabel(?int $boardId, int $cardId, int $labelId): DataResponse {
		if ($boardId) {
			$board = $this->boardService->find($boardId, false);
			if ($board->getExternalId()) {
				return new DataResponse($this->externalBoardService->assignLabelOnRemote($board, $cardId, $labelId));
			}
		}

		return new DataResponse($this->cardService->assignLabel($cardId, $labelId));
	}

	/**
	 * Assign a user, group or team to a card
	 *
	 * @param int|null $boardId ID of the board, needed when the board is federated from another server
	 * @param int $cardId ID of the card
	 * @param string $userId ID of the participant
	 * @param int $type Type of the participant: 0 user, 1 group, 7 team
	 * @return DataResponse<Http::STATUS_OK, DeckAssignment, array{}>
	 *
	 * 200: Participant assigned
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function assignUser(?int $boardId, int $cardId, string $userId, int $type = 0): DataResponse {
		if ($boardId) {
			$localBoard = $this->boardService->find($boardId, false);
			if ($localBoard->getExternalId()) {
				return new DataResponse($this->externalBoardService->assignUserOnRemote($localBoard, $cardId, $userId, $type));
			}
		}
		return new DataResponse($this->assignmentService->assignUser($cardId, $userId, $type));
	}

	/**
	 * Remove an assigned user, group or team from a card
	 *
	 * @param int|null $boardId ID of the board, needed when the board is federated from another server
	 * @param int $cardId ID of the card
	 * @param string $userId ID of the participant
	 * @param int $type Type of the participant: 0 user, 1 group, 7 team
	 * @return DataResponse<Http::STATUS_OK, DeckAssignment, array{}>
	 *
	 * 200: Participant removed
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function unAssignUser(?int $boardId, int $cardId, string $userId, int $type = 0): DataResponse {
		if ($boardId) {
			$localBoard = $this->boardService->find($boardId, false);
			if ($localBoard->getExternalId()) {
				return new DataResponse($this->externalBoardService->unAssignUserOnRemote($localBoard, $cardId, $userId, $type));
			}
		}
		return new DataResponse($this->assignmentService->unAssignUser($cardId, $userId, $type));
	}

	/**
	 * Remove a label from a card
	 *
	 * @param int|null $boardId ID of the board, needed when the board is federated from another server
	 * @param int $cardId ID of the card
	 * @param int $labelId ID of the label
	 * @return DataResponse<Http::STATUS_OK, DeckCard, array{}>
	 *
	 * 200: Label removed
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function removeLabel(?int $boardId, int $cardId, int $labelId): DataResponse {
		if ($boardId) {
			$board = $this->boardService->find($boardId, false);
			if ($board->getExternalId()) {
				return new DataResponse($this->externalBoardService->removeLabelOnRemote($board, $cardId, $labelId));
			}
		}

		return new DataResponse($this->cardService->removeLabel($cardId, $labelId));
	}

	/**
	 * Update a card
	 *
	 * The card is replaced: due date, start date and done are cleared when left out. Leaving out color keeps it, null clears it.
	 *
	 * @param int $id ID of the card
	 * @param string $title Title of the card
	 * @param int $stackId ID of the stack
	 * @param string $type Type of the card
	 * @param int $order Position in the stack
	 * @param string|null $duedate Due date in ISO 8601
	 * @param int|null $deletedAt Time the card was deleted, 0 if it is not
	 * @param int|null $boardId ID of the board, needed when the board is federated from another server
	 * @param array{uid: string}|string|null $owner Owner of the card
	 * @param bool|null $archived Whether the card is archived
	 * @param string|null $startdate Start date in ISO 8601
	 * @param string|null $description Description in Markdown, unchanged if not given
	 * @param string|null $done Time the card was marked done in ISO 8601, null or left out to mark it not done
	 * @param string|null $color Colour of the card as a hex value without the leading #, null to clear it
	 * @return DataResponse<Http::STATUS_OK, DeckCard, array{}>
	 *
	 * 200: Card updated
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function update(int $id, string $title, int $stackId, string $type, int $order, $duedate, $deletedAt, ?int $boardId, array|string|null $owner = null, $archived = null, $startdate = null, ?string $description = null, ?string $done = null, ?string $color = null): DataResponse {
		// Keep the difference between left out and null: CardService treats them differently for color
		$params = $this->request->getParams();
		$doneValue = array_key_exists('done', $params) ? new OptionalNullableValue($done) : null;
		$colorValue = array_key_exists('color', $params) ? new OptionalNullableValue($color) : null;
		if (!$owner) {
			$owner = $this->userId;
		} else {
			if (!is_string($owner)) {
				$owner = $owner['uid'];
			}
		}

		if ($boardId) {
			$localBoard = $this->boardService->find($boardId, false);
			if ($localBoard->getExternalId()) {
				return new DataResponse($this->externalBoardService->updateCardOnRemote(
					$localBoard,
					$id,
					$title,
					$stackId,
					$type,
					$owner,
					$description,
					$order,
					$duedate,
					$deletedAt,
					$archived,
					$doneValue
				));
			}
		}

		return new DataResponse($this->cardService->update($id,
			$title,
			$stackId,
			$type,
			$owner,
			$description,
			$order,
			$duedate,
			$deletedAt,
			$archived,
			$doneValue,
			$startdate,
			$colorValue
		));
	}

	/**
	 * Move a card to another position or stack
	 *
	 * @param int $cardId ID of the card
	 * @param int $stackId ID of the target stack
	 * @param int $order New position in the stack
	 * @param int|null $boardId ID of the board, needed when the board is federated from another server
	 * @return DataResponse<Http::STATUS_OK, list<DeckCard>, array{}>
	 *
	 * 200: Cards of the target stack returned
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function reorder(int $cardId, int $stackId, int $order, ?int $boardId): DataResponse {
		if ($boardId) {
			$board = $this->boardService->find($boardId, false);
			if ($board->getExternalId()) {
				return new DataResponse($this->externalBoardService->reorderCardOnRemote($board, $cardId, $stackId, $order));
			}
		}
		return new DataResponse($this->cardService->reorder($cardId, $stackId, $order));
	}

	/**
	 * Make a card depend on another card
	 *
	 * @param int $cardId ID of the card
	 * @param int $dependentCardId ID of the card it depends on
	 * @param int|null $boardId ID of the board. Dependencies are not supported on federated boards.
	 * @return DataResponse<Http::STATUS_OK, DeckCard, array{}>
	 *
	 * 200: Dependency added
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function assignDependentCard(int $cardId, int $dependentCardId, ?int $boardId = null): DataResponse {
		if ($boardId) {
			$board = $this->boardService->find($boardId, false);
			if ($board->getExternalId()) {
				throw new NotImplementedException('Dependent cards are not supported for external boards');
			}
		}
		return new DataResponse($this->cardService->assignDependentCard($cardId, $dependentCardId));
	}

	/**
	 * Remove a dependency between two cards
	 *
	 * @param int $cardId ID of the card
	 * @param int $dependentCardId ID of the card it depends on
	 * @param int|null $boardId ID of the board. Dependencies are not supported on federated boards.
	 * @return DataResponse<Http::STATUS_OK, DeckCard, array{}>
	 *
	 * 200: Dependency removed
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function removeDependentCard(int $cardId, int $dependentCardId, ?int $boardId = null): DataResponse {
		if ($boardId) {
			$board = $this->boardService->find($boardId, false);
			if ($board->getExternalId()) {
				throw new NotImplementedException('Dependent cards are not supported for external boards');
			}
		}
		return new DataResponse($this->cardService->removeDependentCard($cardId, $dependentCardId));
	}
}
