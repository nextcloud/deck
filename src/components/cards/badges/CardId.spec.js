/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, jest } from '@jest/globals'
import { showError, showSuccess } from '@nextcloud/dialogs'
import CardId from './CardId.vue'

jest.mock('@nextcloud/dialogs', () => ({ showSuccess: jest.fn(), showError: jest.fn() }), { virtual: true })

global.t = (app, text, vars = {}) => text.replace(/{(\w+)}/g, (_, key) => vars[key])

describe('CardId', () => {
	beforeEach(() => {
		showSuccess.mockClear()
		showError.mockClear()
	})

	it('shows the id with a hash', () => {
		expect(CardId.computed.label.call({ card: { id: 414 } })).toBe('#414')
	})

	it('describes the copy action', () => {
		expect(CardId.computed.copyHint.call({ label: '#414' })).toBe('Copy card ID #414')
	})

	it('copies the id and confirms it', async () => {
		const writeText = jest.fn(() => Promise.resolve())
		Object.defineProperty(global.navigator, 'clipboard', { value: { writeText }, configurable: true })
		await CardId.methods.copy.call({ card: { id: 414 } })
		expect(writeText).toHaveBeenCalledWith('#414')
		expect(showSuccess).toHaveBeenCalledWith('Card ID #414 copied')
		expect(showError).not.toHaveBeenCalled()
	})

	it('shows an error when the clipboard refuses', async () => {
		const writeText = jest.fn(() => Promise.reject(new Error('denied')))
		Object.defineProperty(global.navigator, 'clipboard', { value: { writeText }, configurable: true })
		await CardId.methods.copy.call({ card: { id: 414 } })
		expect(showSuccess).not.toHaveBeenCalled()
		expect(showError).toHaveBeenCalledWith('Could not copy the card ID')
	})
})
