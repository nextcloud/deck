<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Tests\Teams;

use OCA\Deck\AppInfo\Application;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Service\BoardService;
use OCA\Deck\Teams\DeckTeamResourceProvider;
use OCA\Deck\Teams\DeckTeamResourceProvider35;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IURLGenerator;
use OCP\Teams\ITeamManager;
use OCP\Teams\ITeamOwnedResourceProvider;
use PHPUnit\Framework\TestCase;

final class DeckTeamResourceProvider35Test extends TestCase {
	public function testApplicationRegistersCompatibleResourceProvider(): void {
		$providerClass = interface_exists(ITeamOwnedResourceProvider::class)
			? DeckTeamResourceProvider::class
			: DeckTeamResourceProvider35::class;
		$context = $this->createMock(IRegistrationContext::class);
		$context->expects($this->once())->method('registerTeamResourceProvider')->with($providerClass);
		$app = $this->getMockBuilder(Application::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
		$app->register($context);
	}

	public static function providerClasses(): array {
		$providers = [[DeckTeamResourceProvider35::class]];
		if (interface_exists(ITeamOwnedResourceProvider::class)) {
			$providers[] = [DeckTeamResourceProvider::class];
		}
		return $providers;
	}

	/**
	 * @dataProvider providerClasses
	 */
	public function testResourceProviderOperationsUseExistingBoardBehavior(string $providerClass): void {
		$board = new Board();
		$board->setId(33);
		$board->setTitle('Board');
		$board->setColor('0082c9');
		$mapper = $this->createMock(BoardMapper::class);
		$mapper->expects($this->once())->method('findAllByTeam')->with('team')->willReturn([$board]);
		$mapper->expects($this->once())->method('isSharedWithTeam')->with(33, 'team')->willReturn(true);
		$mapper->expects($this->once())->method('findTeamsForBoard')->with(33)->willReturn(['team']);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->with('deck.page.indexBoard', ['boardId' => 33])->willReturn('/deck/33');
		$urls->method('imagePath')->with('deck', 'deck-current.svg')->willReturn('/deck.svg');
		$urls->method('getAbsoluteURL')->with('/deck.svg')->willReturn('https://example.test/deck.svg');
		$provider = $providerClass === DeckTeamResourceProvider35::class
			? new DeckTeamResourceProvider35($mapper, $urls)
			: new DeckTeamResourceProvider($this->createMock(BoardService::class), $mapper, $this->createMock(ITeamManager::class), $urls);

		$this->assertSame('deck', $provider->getId());
		$this->assertSame('Deck', $provider->getName());
		$this->assertNotEmpty($provider->getIconSvg());
		$resources = $provider->getSharedWith('team');
		$this->assertCount(1, $resources);
		$this->assertSame($provider, $resources[0]->getProvider());
		$this->assertSame('33', $resources[0]->getId());
		$this->assertSame('/deck/33', $resources[0]->getUrl());
		$this->assertStringContainsString('#0082c9', $resources[0]->getIconSvg());
		$this->assertTrue($provider->isSharedWithTeam('team', '33'));
		$this->assertSame(['team'], $provider->getTeamsForResource('33'));
	}
}
