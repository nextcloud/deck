<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Controller;

use OCA\Deck\ResponseDefinitions;
use OCA\Deck\Service\CommentService;
use OCA\Deck\StatusException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * @psalm-api
 *
 * @psalm-import-type DeckComment from ResponseDefinitions
 */
class CommentsApiController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private CommentService $commentService,
		string $corsMethods = 'PUT, POST, GET, DELETE, PATCH',
		string $corsAllowedHeaders = 'Authorization, Content-Type, Accept',
		int $corsMaxAge = 1728000,
	) {
		parent::__construct($appName, $request, $corsMethods, $corsAllowedHeaders, $corsMaxAge);
	}

	/**
	 * List the comments of a card
	 *
	 * @param int $cardId ID of the card
	 * @param int $limit Maximum number of comments to return
	 * @param int $offset Number of comments to skip
	 * @return DataResponse<Http::STATUS_OK, list<DeckComment>, array{}>
	 * @throws StatusException
	 *
	 * 200: Comments returned
	 */
	#[NoAdminRequired]
	public function list(int $cardId, int $limit = 20, int $offset = 0): DataResponse {
		return $this->commentService->list($cardId, $limit, $offset);
	}

	/**
	 * Comment on a card
	 *
	 * @param int $cardId ID of the card
	 * @param string $message Text of the comment
	 * @param int $parentId ID of the comment this one replies to, 0 for none
	 * @return DataResponse<Http::STATUS_OK, DeckComment, array{}>
	 * @throws StatusException
	 *
	 * 200: Comment created
	 */
	#[NoAdminRequired]
	public function create(int $cardId, string $message, int $parentId = 0): DataResponse {
		return $this->commentService->create($cardId, $message, $parentId);
	}

	/**
	 * Edit a comment
	 *
	 * @param int $cardId ID of the card
	 * @param int $commentId ID of the comment
	 * @param string $message New text of the comment
	 * @return DataResponse<Http::STATUS_OK, DeckComment, array{}>
	 * @throws StatusException
	 *
	 * 200: Comment edited
	 */
	#[NoAdminRequired]
	public function update(int $cardId, int $commentId, string $message): DataResponse {
		return $this->commentService->update($cardId, $commentId, $message);
	}

	/**
	 * Delete a comment
	 *
	 * @param int $cardId ID of the card
	 * @param int $commentId ID of the comment
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws StatusException
	 *
	 * 200: Comment deleted
	 */
	#[NoAdminRequired]
	public function delete(int $cardId, int $commentId): DataResponse {
		return $this->commentService->delete($cardId, $commentId);
	}
}
