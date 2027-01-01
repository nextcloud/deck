<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Middleware;

use OCA\Deck\Service\DefaultBoardService;
use OCA\Deck\Service\PermissionService;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class DefaultBoardMiddlewareTest extends TestCase {
	private DefaultBoardService&MockObject $defaultBoardService;
	private PermissionService&MockObject $permissionService;
	private IAppConfig&MockObject $appConfig;

	public function setUp(): void {
		parent::setUp();
		$this->defaultBoardService = $this->createMock(DefaultBoardService::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
	}

	public static function dataBeforeController(): array {
		return [
			'first run, enabled' => [true, true, true, 1],
			'first run, disabled' => [true, false, true, 0],
			'first run, user cannot create boards' => [true, true, false, 0],
			'later run' => [false, true, true, 0],
		];
	}

	/** @dataProvider dataBeforeController */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataBeforeController')]
	public function testBeforeController(bool $firstRun, bool $enabled, bool $canCreate, int $boards): void {
		$this->defaultBoardService->expects($this->once())
			->method('checkFirstRun')
			->with('jane')
			->willReturn($firstRun);
		$this->appConfig->method('getValueBool')
			->with('deck', 'createDefaultBoard', true)
			->willReturn($enabled);
		$this->permissionService->method('canCreate')->willReturn($canCreate);
		$this->defaultBoardService->expects($this->exactly($boards))
			->method('createDefaultBoard');

		$middleware = new DefaultBoardMiddleware(
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			$this->defaultBoardService,
			$this->permissionService,
			$this->appConfig,
			'jane',
		);
		$middleware->beforeController(null, 'index');
	}
}
