<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Controller;

use OCA\Deck\ResponseDefinitions;
use OCA\Deck\Service\BoardService;
use OCA\Deck\Service\ExternalBoardService;
use OCA\Deck\Service\StackService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * @psalm-import-type DeckStack from ResponseDefinitions
 */
class StackOcsController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ExternalBoardService $externalBoardService,
		private BoardService $boardService,
		private StackService $stackService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the stacks of a board with their cards
	 *
	 * @param int $boardId ID of the board
	 * @return DataResponse<Http::STATUS_OK, list<DeckStack>, array{}>
	 *
	 * 200: Stacks returned
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function index(int $boardId): DataResponse {
		$localBoard = $this->boardService->find($boardId, true, true);
		if ($localBoard->getExternalId() !== null) {
			return $this->externalBoardService->getExternalStacksFromRemote($localBoard);
		} else {
			return new DataResponse($this->stackService->findAll($boardId));
		}
	}

	/**
	 * Create a stack
	 *
	 * @param string $title Title of the stack
	 * @param int $boardId ID of the board
	 * @param int $order Position of the stack on the board
	 * @return DataResponse<Http::STATUS_OK, DeckStack, array{}>
	 *
	 * 200: Stack created
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function create(string $title, int $boardId, int $order = 0):DataResponse {
		$board = $this->boardService->find($boardId, false);
		if ($board->getExternalId()) {
			$stack = $this->externalBoardService->createStackOnRemote($board, $title, $order);
			return new DataResponse($stack);
		} else {
			$stack = $this->stackService->create($title, $boardId, $order);
			return new DataResponse($stack);
		};
	}

	/**
	 * Set or unset the done column of a board
	 *
	 * Cards moved into the done column are marked as done.
	 *
	 * @param int $stackId ID of the stack
	 * @param int $boardId ID of the board
	 * @param bool $isDone Whether the stack is the done column
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 *
	 * 200: Done column updated
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function setDoneStack(int $stackId, int $boardId, bool $isDone): DataResponse {
		$board = $this->boardService->find($boardId, false);
		if ($board->getExternalId()) {
			$result = $this->externalBoardService->setDoneStackOnRemote($board, $stackId, $isDone);
			return new DataResponse($result);
		}
		$this->stackService->setDoneStack($stackId, $boardId, $isDone);
		return new DataResponse();
	}

	/**
	 * Delete a stack
	 *
	 * @param int $stackId ID of the stack
	 * @param int|null $boardId ID of the board, needed when the board is federated from another server
	 * @return DataResponse<Http::STATUS_OK, DeckStack, array{}>
	 *
	 * 200: Stack deleted
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function delete(int $stackId, ?int $boardId = null):DataResponse {
		if ($boardId) {
			$board = $this->boardService->find($boardId, false);
			if ($board->getExternalId()) {
				$result = $this->externalBoardService->deleteStackOnRemote($board, $stackId);
				return new DataResponse($result);
			}
		}
		$result = $this->stackService->delete($stackId);
		return new DataResponse($result);
	}

	/**
	 * Move a stack to another position
	 *
	 * @param int $stackId ID of the stack
	 * @param int $order New position of the stack
	 * @param int|null $boardId ID of the board, needed when the board is federated from another server
	 * @return DataResponse<Http::STATUS_OK, array<string, DeckStack>|list<DeckStack>, array{}>
	 *
	 * 200: Stacks of the board returned, keyed by their position
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function reorder(int $stackId, int $order, ?int $boardId):DataResponse {
		if ($boardId !== null) {
			$board = $this->boardService->find($boardId, false);
			if ($board->getExternalId()) {
				$stacks = $this->externalBoardService->reorderStackOnRemote($board, $stackId, $order);
				return new DataResponse($stacks);
			}
		}
		$stacks = $this->stackService->reorder($stackId, $order);
		return new DataResponse($stacks);
	}

}
