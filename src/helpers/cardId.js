/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Format a card id the way it is shown in the interface, for example `#123`.
 *
 * @param {number|string} id The card id
 * @return {string}
 */
export function formatCardId(id) {
	return `#${id}`
}

/**
 * Copy the formatted card id to the clipboard.
 *
 * @param {number|string} id The card id
 * @param {object} [clipboard] Clipboard implementation, defaults to navigator.clipboard
 * @return {Promise<string>} The copied text
 */
export async function copyCardId(id, clipboard = globalThis.navigator?.clipboard) {
	if (!clipboard?.writeText) {
		throw new Error('Clipboard is not available')
	}
	const text = formatCardId(id)
	await clipboard.writeText(text)
	return text
}
