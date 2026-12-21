<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Controller;

use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Service\ConfigService;
use OCA\Deck\Service\PermissionService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ConfigControllerTest extends TestCase {
	private ConfigService&MockObject $configService;
	private ConfigController $controller;

	public function setUp(): void {
		parent::setUp();

		$this->configService = $this->createMock(ConfigService::class);
		$this->controller = new ConfigController(
			'deck',
			$this->createMock(IRequest::class),
			$this->configService,
			$this->createMock(PermissionService::class),
			$this->createMock(BoardMapper::class),
		);
	}

	public function testSetValueReturnsTheNewValue(): void {
		$this->configService->method('set')->with('calendar', true)->willReturn(true);

		$response = $this->controller->setValue('calendar', true);

		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($response->getData());
	}

	public function testSetValueOfAnUnknownKeyIsNotFound(): void {
		$this->configService->method('set')->willReturn(null);

		$response = $this->controller->setValue('unknown', true);

		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertNull($response->getData());
	}
}
