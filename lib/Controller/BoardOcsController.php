<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Controller;

use OCA\Deck\ResponseDefinitions;
use OCA\Deck\Service\BoardService;
use OCA\Deck\Service\ExternalBoardService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type DeckBoard from ResponseDefinitions
 * @psalm-import-type DeckAcl from ResponseDefinitions
 */
class BoardOcsController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private BoardService $boardService,
		private ExternalBoardService $externalBoardService,
		private LoggerInterface $logger,
		private $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List the boards of the current user
	 *
	 * @return DataResponse<Http::STATUS_OK, list<DeckBoard>, array{}>
	 *
	 * 200: Boards returned
	 */
	#[NoAdminRequired]
	public function index(): DataResponse {
		$internalBoards = $this->boardService->findAll();
		return new DataResponse($internalBoards);
	}

	/**
	 * Get a board with its stacks, labels and sharing
	 *
	 * @param int $boardId ID of the board
	 * @return DataResponse<Http::STATUS_OK, DeckBoard, array{}>
	 *
	 * 200: Board returned
	 */
	#[NoAdminRequired]
	#[PublicPage]
	public function read(int $boardId): DataResponse {
		$localBoard = $this->boardService->find($boardId, true, true);
		if ($localBoard->getExternalId() !== null) {
			return $this->externalBoardService->getExternalBoardFromRemote($localBoard);
		}
		return new DataResponse($localBoard);
	}

	/**
	 * Create a board
	 *
	 * @param string $title Title of the board
	 * @param string $color Colour of the board as a hex value without the leading #
	 * @return DataResponse<Http::STATUS_OK, DeckBoard, array{}>
	 *
	 * 200: Board created
	 */
	#[NoAdminRequired]
	public function create(string $title, string $color): DataResponse {
		return new DataResponse($this->boardService->create($title, $this->userId, $color));
	}

	/**
	 * Create a board owned by a team
	 *
	 * @param string $title Title of the board
	 * @param string $teamId ID of the team
	 * @param string|null $color Colour of the board as a hex value without the leading #
	 * @return DataResponse<Http::STATUS_OK, DeckBoard, array{}>
	 *
	 * 200: Board created
	 */
	#[NoAdminRequired]
	public function createForTeam(string $title, string $teamId, ?string $color = null): DataResponse {
		return new DataResponse($this->boardService->createForTeam($title, $this->userId, $color, $teamId));
	}

	/**
	 * Share a board
	 *
	 * @param int $boardId ID of the board
	 * @param int $type Type of the participant: 0 user, 1 group, 6 federated user, 7 team
	 * @param string $participant ID of the participant
	 * @param bool $permissionEdit Whether the participant can edit
	 * @param bool $permissionShare Whether the participant can share
	 * @param bool $permissionManage Whether the participant can manage the board
	 * @param string|null $remote Server of a federated participant
	 * @return DataResponse<Http::STATUS_OK, DeckAcl, array{}>
	 *
	 * 200: Board shared
	 */
	#[NoAdminRequired]
	public function addAcl(int $boardId, int $type, string $participant, bool $permissionEdit, bool $permissionShare, bool $permissionManage, ?string $remote = null): DataResponse {
		return new DataResponse($this->boardService->addAcl($boardId, $type, $participant, $permissionEdit, $permissionShare, $permissionManage));
	}

	#[NoAdminRequired]
	public function updateAcl(int $id, bool $permissionEdit, bool $permissionShare, bool $permissionManage): DataResponse {
		return new DataResponse($this->boardService->updateAcl($id, $permissionEdit, $permissionShare, $permissionManage));
	}
}
