/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, jest } from '@jest/globals'
import { createPinia, setActivePinia } from 'pinia'
import { cardDropPosition } from '../helpers/virtualCards.js'
import { CardApi } from '../services/CardApi.js'
import { useCardStore } from './card.js'

jest.mock('../services/CardApi.js', () => ({
	CardApi: jest.fn(() => ({ reorderCard: jest.fn(async () => []) })),
}))
jest.mock('./board.js', () => ({}))
jest.mock('./settings.js', () => ({}))
jest.mock('./stack.js', () => ({
	useStackStore: () => ({ stackById: () => ({ boardId: 7 }) }),
}))
jest.mock('./trashbin.js', () => ({}))

const reorderRequest = CardApi.mock.results[0].value.reorderCard

beforeEach(() => {
	setActivePinia(createPinia())
	jest.clearAllMocks()
})

describe('indexed card lookup', () => {
	it('reflects card edits, replacements, additions and removals', () => {
		const store = useCardStore()
		store.cards = [{ id: 1, title: 'First' }]
		expect(store.cardById(1).title).toBe('First')
		store.cards[0].title = 'Edited'
		expect(store.cardById(1).title).toBe('Edited')
		store.cards[0] = { id: 1, title: 'Replaced' }
		expect(store.cardById(1).title).toBe('Replaced')
		store.cards.push({ id: 2, title: 'Added' })
		expect(store.cardById(2).title).toBe('Added')
		store.cards.splice(0, 1)
		expect(store.cardById(1)).toBeUndefined()
		expect(store.cardById('2')).toBeUndefined()
	})
})

describe('full-stack card ordering', () => {
	function fixture() {
		const store = useCardStore()
		store.cards = [10, 20, 30, 40, 50].map((id, order) => ({
			id,
			order,
			stackId: 2,
			archived: false,
			createdAt: id,
			done: null,
		}))
		return store
	}

	function orderedIds(store) {
		return store.cards.filter((card) => card.stackId === 2)
			.sort((a, b) => a.order - b.order).map((card) => card.id)
	}

	it('reorders filtered results without renumbering only the matching cards', async () => {
		const store = fixture()
		const visible = store.cards.filter((card) => [10, 30, 50].includes(card.id))
		await store.reorderCard({ ...store.cards[0] }, cardDropPosition(visible, 10, 1))
		expect(orderedIds(store)).toEqual([20, 30, 40, 10, 50])
		const expectedCard = expect.objectContaining({ id: 10, order: 3, stackId: 2 })
		expect(reorderRequest).toHaveBeenCalledWith(expectedCard, 7)
	})

	it('transfers a card between stacks using the full target index', async () => {
		const store = fixture()
		const moved = { id: 99, order: 0, stackId: 1, archived: false, done: null }
		store.cards.push(moved)
		const visible = store.cards.filter((card) => [10, 30].includes(card.id))
		await store.reorderCard({ ...moved, stackId: 2 }, cardDropPosition(visible, 99, 2))
		expect(orderedIds(store)).toEqual([10, 20, 30, 99, 40, 50])
		expect(store.cardById(99).stackId).toBe(2)
	})

	it('keeps archived cards outside the active card order', async () => {
		const store = fixture()
		store.cards.push({ id: 60, order: 123, stackId: 2, archived: true })
		await store.reorderCard({ ...store.cards[4], order: 0 })
		expect(store.cardById(60).order).toBe(123)
		expect(store.cardById(50).order).toBe(0)
	})
})
