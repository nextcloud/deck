<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Service;

use OCA\Deck\NoPermissionException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ConfigServiceTest extends TestCase {
	private IConfig&MockObject $config;
	private IGroupManager&MockObject $groupManager;
	private IEventDispatcher&MockObject $eventDispatcher;
	private ConfigService $service;

	public function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->service = new ConfigService(
			$this->config,
			$this->groupManager,
			$this->eventDispatcher,
		);
		self::invokePrivate($this->service, 'userId', ['admin']);
		$this->groupManager->method('isAdmin')->willReturn(true);
	}

	public function testSetGroupLimitLogsCriticalAction(): void {
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(fn (CriticalActionPerformedEvent $event): bool => $event->getOperation() === 'deck.config.group_limit_updated'
				&& $event->getParameters() === ['groups' => 'admin, staff']));

		$this->service->set('groupLimit', [['id' => 'admin'], ['id' => 'staff']]);
	}

	public function testSetFederationEnabledLogsCriticalAction(): void {
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->callback(fn (CriticalActionPerformedEvent $event): bool => $event->getOperation() === 'deck.config.federation_updated'
				&& $event->getParameters() === ['federation' => 'enabled']));

		$this->service->set('federationEnabled', true);
	}

	public function testPersonalSettingIsNotLogged(): void {
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->service->set('calendar', true);
	}

	public static function dataCardIdBadgeDefault(): array {
		return [
			'no admin default' => [null, true],
			'admin default on' => ['yes', true],
			'admin default off' => ['no', false],
		];
	}

	/** @dataProvider dataCardIdBadgeDefault */
	public function testCardIdBadgeFollowsAdminDefault(?string $appValue, bool $expected): void {
		$this->config->method('getAppValue')
			->with('deck', 'cardIdBadge', $this->anything())
			->willReturnCallback(fn (string $app, string $key, string $default): string => $appValue ?? $default);
		$this->config->method('getUserValue')
			->with('admin', 'deck', 'cardIdBadge', $this->anything())
			->willReturnCallback(fn (string $user, string $app, string $key, mixed $default): mixed => $default);

		$this->assertSame($expected, $this->service->isCardIdBadgeEnabled());
		$this->assertSame($expected, $this->service->get('cardIdBadge'));
	}

	public function testCardIdBadgeUserChoiceWinsOverAdminDefault(): void {
		$this->config->method('getAppValue')->willReturn('yes');
		$this->config->method('getUserValue')
			->with('admin', 'deck', 'cardIdBadge', true)
			->willReturn('');

		$this->assertFalse($this->service->isCardIdBadgeEnabled());
	}

	public function testAdminSetsCardIdBadgeDefault(): void {
		$this->config->expects($this->once())
			->method('setAppValue')
			->with('deck', 'cardIdBadge', 'no');
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->assertFalse($this->service->set('cardIdBadgeDefault', false));
	}

	public function testAdminReadsCardIdBadgeDefault(): void {
		$this->config->method('getAppValue')
			->with('deck', 'cardIdBadge', 'yes')
			->willReturn('no');

		$this->assertFalse($this->service->get('cardIdBadgeDefault'));
	}

	public function testNonAdminCannotSetCardIdBadgeDefault(): void {
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturn(false);
		$service = new ConfigService($this->config, $groupManager, $this->eventDispatcher);
		self::invokePrivate($service, 'userId', ['alice']);
		$this->config->expects($this->never())->method('setAppValue');

		$this->expectException(NoPermissionException::class);
		$service->set('cardIdBadgeDefault', true);
	}
}
