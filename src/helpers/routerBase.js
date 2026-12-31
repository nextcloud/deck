/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Build the base path for the Deck router from the Nextcloud web root and the
 * current browser pathname. Keep /index.php when the opened URL contains it,
 * regardless of whether pretty URLs are enabled on the server.
 *
 * @param {string} webRoot Nextcloud web root path, for example '' or '/nextcloud'
 * @param {string} pathname current window location pathname
 * @return {string} router base path
 */
export function getRouterBase(webRoot, pathname) {
	const hasIndexPHP = pathname.startsWith(`${webRoot}/index.php/`)
	return `${webRoot}${hasIndexPHP ? '/index.php' : ''}/apps/deck/`
}
