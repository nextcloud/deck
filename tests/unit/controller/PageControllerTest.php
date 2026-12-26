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

	public function testRedirectTrailingSlash() {
		$this->urlGenerator->expects($this->once())
			->method('linkToRoute')
			->with('deck.page.index')
			->willReturn('/index.php/apps/deck/');

		$this->request->method('getRequestUri')->willReturn('/index.php/apps/deck/board/1/');

		$response = $this->controller->redirectTrailingSlash('board/1');
		$this->assertEquals('/index.php/apps/deck/board/1', $response->getRedirectURL());
	}

	public function testRedirectTrailingSlashKeepsQuery() {
		$this->urlGenerator->method('linkToRoute')
			->with('deck.page.index')
			->willReturn('/index.php/apps/deck/');
		$this->request->method('getRequestUri')->willReturn('/index.php/apps/deck/board/1/card/5/?view=list');

		$response = $this->controller->redirectTrailingSlash('board/1/card/5');
		$this->assertEquals('/index.php/apps/deck/board/1/card/5?view=list', $response->getRedirectURL());
	}

	public function testRedirectTrailingSlashKeepsQueryZero() {
		$this->urlGenerator->method('linkToRoute')
			->with('deck.page.index')
			->willReturn('/index.php/apps/deck/');
		$this->request->method('getRequestUri')->willReturn('/index.php/apps/deck/board/1/?0');

		$response = $this->controller->redirectTrailingSlash('board/1');
		$this->assertEquals('/index.php/apps/deck/board/1?0', $response->getRedirectURL());
	}

	public function testRedirectTrailingSlashKeepsEncodedPath() {
		$this->urlGenerator->method('linkToRoute')
			->with('deck.page.index')
			->willReturn('/index.php/apps/deck/');
		$this->request->method('getRequestUri')->willReturn('/index.php/apps/deck/board/1%3F/card/5/?view=list');

		// The router passes the decoded path
		$response = $this->controller->redirectTrailingSlash('board/1?/card/5');
		$this->assertEquals('/index.php/apps/deck/board/1%3F/card/5?view=list', $response->getRedirectURL());
	}

	public static function dataTrailingSlashRoute(): array {
		return [
			['upcoming', true],
			['board', true],
			['board/1', true],
			['board/1/details', true],
			['board/1/card/5', true],
			['card/5', true],
			// Not Deck pages: Nextcloud retries a miss with a slash appended,
			// so matching these would redirect to the same URL again
			['missing', false],
			['overview/x', false],
			['board/1/card/5/extra', false],
			['boards', false],
			['api/v1.0/boards', false],
		];
	}

	/**
	 * @dataProvider dataTrailingSlashRoute
	 */
	public function testTrailingSlashRouteOnlyMatchesPages(string $path, bool $matches) {
		$routes = require __DIR__ . '/../../../appinfo/routes.php';
		$route = current(array_filter($routes['routes'], fn ($route) => $route['name'] === 'page#redirectTrailingSlash'));
		$this->assertEquals('/{path}/', $route['url']);
		$this->assertSame($matches, preg_match('#^(?:' . $route['requirements']['path'] . ')$#', $path) === 1);
	}
}
