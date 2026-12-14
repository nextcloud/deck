/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, jest } from '@jest/globals'
import axios from '@nextcloud/axios'
import { CardApi } from './CardApi.js'

jest.mock('@nextcloud/axios', () => ({ __esModule: true, default: { put: jest.fn() } }), { virtual: true })
jest.mock('@nextcloud/router', () => ({
	generateOcsUrl: (url) => `/ocs${url}`,
	generateUrl: (url) => url,
}), { virtual: true })

const card = { id: 20, title: 'Title', stackId: 3, description: 'Stale description' }

describe('CardApi card updates', () => {
	beforeEach(() => {
		axios.put.mockReset()
		axios.put.mockResolvedValue({ data: { ocs: { data: { id: 20 } } } })
	})

	it('does not send the description on generic updates', async () => {
		await new CardApi().updateCard(card, 1)
		expect(axios.put).toHaveBeenCalledWith('/ocs/apps/deck/api/v1.0/cards/20', {
			id: 20,
			title: 'Title',
			stackId: 3,
			boardId: 1,
		})
	})

	it('sends the description when saving it', async () => {
		await expect(new CardApi().updateCardDescription(card, 1)).resolves.toEqual({ id: 20 })
		expect(axios.put).toHaveBeenCalledWith('/ocs/apps/deck/api/v1.0/cards/20', { ...card, boardId: 1 })
	})
})
