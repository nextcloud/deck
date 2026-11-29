/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, jest } from '@jest/globals'
import axios from '@nextcloud/axios'
import { CardApi } from './CardApi.js'

jest.mock('@nextcloud/axios', () => ({ put: jest.fn() }), { virtual: true })
jest.mock('@nextcloud/router', () => ({
	generateOcsUrl: (url) => `/ocs/v2.php${url}`,
	generateUrl: (url) => url,
}), { virtual: true })

const card = {
	id: 42,
	title: 'New title',
	stackId: 3,
	type: 'plain',
	description: 'stale description',
}

describe('CardApi.updateCard', () => {
	beforeEach(() => {
		axios.put.mockReset()
		axios.put.mockResolvedValue({ data: { ocs: { data: { id: 42 } } } })
	})

	it('does not send the description by default', async () => {
		await new CardApi().updateCard(card, 7)

		expect(axios.put).toHaveBeenCalledTimes(1)
		const [url, payload] = axios.put.mock.calls[0]
		expect(url).toBe('/ocs/v2.php/apps/deck/api/v1.0/cards/42')
		expect(payload).not.toHaveProperty('description')
		expect(payload).toMatchObject({ id: 42, title: 'New title', stackId: 3, boardId: 7 })
	})

	it('sends the description when requested', async () => {
		await new CardApi().updateCard(card, 7, { withDescription: true })

		const [, payload] = axios.put.mock.calls[0]
		expect(payload).toMatchObject({ id: 42, description: 'stale description', boardId: 7 })
	})

	it('does not mutate the passed card', async () => {
		const input = { ...card }
		await new CardApi().updateCard(input, 7)

		expect(input).toEqual(card)
	})
})
