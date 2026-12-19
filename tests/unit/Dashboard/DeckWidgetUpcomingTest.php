<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Dashboard;

use DateTime;
use OCA\Deck\Service\OverviewService;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

class DeckWidgetUpcomingTest extends TestCase {
	private function createWidget(OverviewService $overviewService): DeckWidgetUpcoming {
		$l10n = $this->createMock(IL10N::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$dateTimeFormatter = $this->createMock(IDateTimeFormatter::class);

		$urlGenerator->method('linkToRoute')
			->willReturnCallback(static function (string $route, array $arguments = []): string {
				return '/' . $route . '/' . ($arguments['cardId'] ?? '');
			});
		$urlGenerator->method('imagePath')->willReturn('/img/deck-dark.svg');
		$urlGenerator->method('getAbsoluteURL')
			->willReturnCallback(static function (string $url): string {
				return 'https://cloud.example' . $url;
			});
		$dateTimeFormatter->method('formatDateTime')
			->willReturnCallback(static function (DateTime $dateTime): string {
				return 'formatted ' . $dateTime->format('Y-m-d');
			});

		return new DeckWidgetUpcoming(
			$l10n,
			$overviewService,
			$dateTimeFormatter,
			$urlGenerator
		);
	}

	private function card(int $id, string $title, string $dueDate): array {
		return [
			'id' => $id,
			'title' => $title,
			'duedate' => $dueDate,
			'labels' => [],
		];
	}

	public function testGetItemsFlattensGroupedUpcomingCards(): void {
		$tomorrow = (new DateTime('+1 day'))->format('Y-m-d H:i:s');
		$nextWeek = (new DateTime('+3 days'))->format('Y-m-d H:i:s');
		$overdue = (new DateTime('-1 day'))->format('Y-m-d H:i:s');

		$overviewService = $this->createMock(OverviewService::class);
		$overviewService->method('findUpcomingCards')->willReturn([
			'nodue' => [
				['id' => 1, 'title' => 'No due date', 'labels' => []],
			],
			'nextSevenDays' => [
				$this->card(2, 'Next week', $nextWeek),
			],
			'overdue' => [
				$this->card(3, 'Overdue', $overdue),
			],
			'tomorrow' => [
				$this->card(4, 'Tomorrow', $tomorrow),
			],
		]);

		$items = $this->createWidget($overviewService)->getItems('user');

		self::assertCount(2, $items);
		self::assertSame(
			[
				'Tomorrow (formatted ' . (new DateTime($tomorrow))->format('Y-m-d') . ')',
				'Next week (formatted ' . (new DateTime($nextWeek))->format('Y-m-d') . ')',
			],
			array_map(static function ($item): string {
				return $item->getTitle();
			}, $items)
		);
	}

	public function testGetItemsHandlesEmptyOverviewGroups(): void {
		$overviewService = $this->createMock(OverviewService::class);
		$overviewService->method('findUpcomingCards')->willReturn([
			'nodue' => [],
			'tomorrow' => [],
		]);

		self::assertSame([], $this->createWidget($overviewService)->getItems('user'));
	}
}
