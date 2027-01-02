/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, jest } from '@jest/globals'
import { useStackStore } from './stack.js'

const mockApi = { loadArchivedStacks: jest.fn() }
const mockCardStore = { setCards: jest.fn() }

jest.mock('pinia', () => ({ defineStore: (id, options) => options }))
jest.mock('../services/StackApi.js', () => ({
	StackApi: class {
		loadArchivedStacks(boardId) {
			return mockApi.loadArchivedStacks(boardId)
		}
	},
}))
jest.mock('../logger.js', () => ({ __esModule: true, default: { error: jest.fn() } }))
jest.mock('./board.js', () => ({}))
jest.mock('./card.js', () => ({ useCardStore: () => mockCardStore }))
jest.mock('./trashbin.js', () => ({}))

const { loadArchivedStacks } = useStackStore.actions

function store() {
	return { stackById: () => undefined, addStack: jest.fn() }
}

beforeEach(() => {
	jest.clearAllMocks()
	mockApi.loadArchivedStacks.mockResolvedValue([{ id: 3, boardId: 7, order: 0, cards: [{ id: 9, stackId: 3 }] }])
})

describe('loadArchivedStacks', () => {
	it('shows the archived cards when the card looked for is archived', async () => {
		await loadArchivedStacks.call(store(), 7, 9)
		expect(mockCardStore.setCards).toHaveBeenCalledWith([{ id: 9, stackId: 3 }])
	})

	it('keeps the loaded cards when the card looked for is not archived either', async () => {
		await loadArchivedStacks.call(store(), 7, 5)
		expect(mockApi.loadArchivedStacks).toHaveBeenCalledTimes(1)
		expect(mockCardStore.setCards).not.toHaveBeenCalled()
	})
})
