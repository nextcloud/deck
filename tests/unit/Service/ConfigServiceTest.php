<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Service;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IGroup;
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

		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->config = $this->createMock(IConfig::class);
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

	public function testGroupLimitIsAListWhenAGroupIsGone(): void {
		$this->config->method('getAppValue')->willReturnCallback(
			fn (string $app, string $key, string $default) => $key === 'groupLimit' ? 'admin,gone,staff' : $default
		);
		$this->groupManager->method('get')->willReturnCallback(function (string $gid): ?IGroup {
			if ($gid === 'gone') {
				return null;
			}
			$group = $this->createMock(IGroup::class);
			$group->method('getGID')->willReturn($gid);
			$group->method('getDisplayName')->willReturn(ucfirst($gid));
			return $group;
		});

		$this->assertSame([
			['id' => 'admin', 'displayname' => 'Admin'],
			['id' => 'staff', 'displayname' => 'Staff'],
		], self::invokePrivate($this->service, 'getGroupLimit'));
	}
}
