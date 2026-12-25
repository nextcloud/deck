/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, jest } from '@jest/globals'
import { copyCardId, formatCardId } from './cardId.js'

describe('formatCardId', () => {
	it('prefixes the id with a hash', () => {
		expect(formatCardId(414)).toBe('#414')
		expect(formatCardId('7')).toBe('#7')
	})
})

describe('copyCardId', () => {
	it('writes the formatted id to the clipboard', async () => {
		const clipboard = { writeText: jest.fn(() => Promise.resolve()) }
		await expect(copyCardId(414, clipboard)).resolves.toBe('#414')
		expect(clipboard.writeText).toHaveBeenCalledWith('#414')
	})

	it('rejects when no clipboard is available', async () => {
		await expect(copyCardId(414, null)).rejects.toThrow('Clipboard is not available')
	})

	it('passes on clipboard errors', async () => {
		const clipboard = { writeText: jest.fn(() => Promise.reject(new Error('denied'))) }
		await expect(copyCardId(414, clipboard)).rejects.toThrow('denied')
	})
})
