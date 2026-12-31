<?php

/**
 * @copyright Copyright (c) 2016 Julius Härtl <jus@bitgrid.net>
 *
 * @author Julius Härtl <jus@bitgrid.net>
 * @author Ryan Fletcher <ryan.fletcher@codepassion.ca>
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

namespace OCA\Deck\Controller;

use OCA\Deck\Db\CardMapper;
use OCA\Deck\Service\BoardService;
use OCA\Deck\Service\CardService;
use OCA\Deck\Service\ConfigService;
use OCA\Deck\Service\ExternalBoardService;
use OCA\Deck\Service\PermissionService;
use OCP\AppFramework\Services\IInitialState;
use OCP\Collaboration\Reference\RenderReferenceEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

class PageControllerTest extends TestCase {
	private $controller;
	private $request;
	private $permissionService;
	private $initialState;
	private $boardService;
	private $configService;
	private $eventDispatcher;
	/**
	 * @var mixed|CardMapper|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $cardMapper;
	/**
	 * @var mixed|IURLGenerator|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $urlGenerator;
	/**
	 * @var mixed|CardService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $cardService;
	/**
	 * @var mixed|ExternalBoardService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $externalBoardService;
	/** @var IConfig|\PHPUnit\Framework\MockObject\MockObject */
	private $config;

	public function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->permissionService = $this->createMock(PermissionService::class);
		$this->externalBoardService = $this->createMock(ExternalBoardService::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->initialState = $this->createMock(IInitialState::class);
		$this->boardService = $this->createMock(BoardService::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->cardMapper = $this->createMock(CardMapper::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->cardService = $this->createMock(CardService::class);
		$this->config = $this->createMock(IConfig::class);

		$this->controller = new PageController(
			'deck',
			$this->request,
			$this->permissionService,
			$this->initialState,
			$this->boardService,
			$this->externalBoardService,
			$this->configService,
			$this->eventDispatcher,
			$this->cardMapper,
			$this->urlGenerator,
			$this->cardService,
			$this->config
		);
	}

	public function testIndex() {
		$this->permissionService->expects($this->any())
			->method('canCreate')
			->willReturn(true);

		$response = $this->controller->index();
		$this->assertEquals('main', $response->getTemplateName());
	}

	public function testIndexLoadsLinkPreviews(): void {
		$events = [];
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use (&$events): void {
				$events[] = $event::class;
			});

		$this->controller->index();

		$this->assertContains(RenderReferenceEvent::class, $events);
	}
}
