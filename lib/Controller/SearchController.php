<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Deck\Controller;

use OCA\Deck\Db\Card;
use OCA\Deck\Model\CardDetails;
use OCA\Deck\ResponseDefinitions;
use OCA\Deck\Service\SearchService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * @psalm-import-type DeckSearchResult from ResponseDefinitions
 */
class SearchController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private SearchService $searchService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Search cards
	 *
	 * @param string $term Search term, which may use filters such as board:, list:, tag:, date: and assigned:
	 * @param int|null $limit Maximum number of cards to return
	 * @param int|null $cursor ID of the last card of the previous page
	 * @return DataResponse<Http::STATUS_OK, list<DeckSearchResult>, array{}>
	 *
	 * 200: Cards returned
	 */
	#[NoAdminRequired]
	public function search(string $term, ?int $limit = null, ?int $cursor = null): DataResponse {
		$cards = $this->searchService->searchCards($term, $limit, $cursor);
		return new DataResponse(array_map(function (Card $card) {
			$board = $card->getRelatedBoard();
			$json = (new CardDetails($card, $board))->jsonSerialize();

			$json['relatedBoard'] = $board;
			$json['relatedStack'] = $card->getRelatedStack();

			return $json;
		}, $cards));
	}
}
