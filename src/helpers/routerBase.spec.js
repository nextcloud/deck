/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from '@jest/globals'
import { getRouterBase } from './routerBase.js'

describe('getRouterBase', () => {
	it('keeps /index.php for root installs when the URL contains it', () => {
		expect(getRouterBase('', '/index.php/apps/deck/board/5/card/1589'))
			.toBe('/index.php/apps/deck/')
	})

	it('omits /index.php for root installs when the URL does not contain it', () => {
		expect(getRouterBase('', '/apps/deck/board/5/card/1589'))
			.toBe('/apps/deck/')
	})

	it('keeps /index.php under a subdirectory install', () => {
		expect(getRouterBase('/nextcloud', '/nextcloud/index.php/apps/deck/board/5'))
			.toBe('/nextcloud/index.php/apps/deck/')
	})

	it('omits /index.php under a subdirectory install when the URL does not contain it', () => {
		expect(getRouterBase('/nextcloud', '/nextcloud/apps/deck/board/5'))
			.toBe('/nextcloud/apps/deck/')
	})

	it('does not treat a similar path segment as /index.php', () => {
		expect(getRouterBase('/nextcloud', '/nextcloud/index.php-other/apps/deck'))
			.toBe('/nextcloud/apps/deck/')
	})
})
