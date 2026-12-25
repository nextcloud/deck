<?php

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Controller;

use OCA\Deck\Db\Acl;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\ResponseDefinitions;
use OCA\Deck\Service\ConfigService;
use OCA\Deck\Service\PermissionService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * @psalm-import-type DeckConfig from ResponseDefinitions
 */
class ConfigController extends OCSController {
	public function __construct(
		$AppName,
		IRequest $request,
		private ConfigService $configService,
		private PermissionService $permissionService,
		private BoardMapper $boardMapper,
	) {
		parent::__construct($AppName, $request);
	}

	/**
	 * Get the Deck settings of the current user
	 *
	 * Admins also get the app settings.
	 *
	 * @return DataResponse<Http::STATUS_OK, DeckConfig, array{}>
	 *
	 * 200: Settings returned
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function get(): DataResponse {
		return new DataResponse($this->configService->getAll());
	}

	/**
	 * Change a Deck setting
	 *
	 * @param string $key Key of the setting, such as calendar or board:<boardId>:notify-due
	 * @param mixed $value New value of the setting
	 * @return DataResponse<Http::STATUS_OK, mixed, array{}>|DataResponse<Http::STATUS_NOT_FOUND, null, array{}>
	 *
	 * 200: Setting changed, the new value returned
	 * 404: Setting not found
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function setValue(string $key, mixed $value): DataResponse {
		if (preg_match('/^board:(\d+):/', $key, $matches) === 1) {
			$this->permissionService->checkPermission(
				$this->boardMapper,
				(int)$matches[1],
				Acl::PERMISSION_EDIT,
			);
		}

		$result = $this->configService->set($key, $value);
		if ($result === null) {
			return new DataResponse(null, Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($result);
	}
}
