/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from '@jest/globals'
import { cardDropPosition, cardInsertionIndex, cardOffsets, visibleCardRange } from './virtualCards.js'

const cards = Array.from({ length: 300 }, (_, id) => ({ id, title: `Card ${id}` }))

describe('virtual card geometry', () => {
	it('includes partially visible cards of different measured heights', () => {
		const offsets = cardOffsets(cards.slice(0, 4), { 0: 50, 1: 300, 2: 100, 3: 80 }, 12)
		expect(offsets).toEqual([0, 62, 374, 486, 578])
		expect(visibleCardRange(offsets, 350, 100, 0)).toEqual({ start: 1, end: 3 })
	})

	it('keeps the rendered range bounded throughout a whole column', () => {
		const offsets = cardOffsets(cards, {}, 12)
		for (let top = 0; top < offsets.at(-1); top += 100) {
			const { start, end } = visibleCardRange(offsets, top, 800)
			expect(end - start).toBeLessThanOrEqual(11)
			expect(start).toBeGreaterThanOrEqual(0)
			expect(end).toBeLessThanOrEqual(cards.length)
		}
		expect(visibleCardRange(offsets, offsets.at(-1) - 800, 800).end).toBe(300)
	})

	it('reuses measured heights by ID after filtering or reordering', () => {
		expect(cardOffsets([cards[2], cards[0]], { 0: 50, 2: 200 }, 12)).toEqual([0, 212, 274])
	})

	it('handles empty columns and stale scroll positions after filtering', () => {
		expect(visibleCardRange([0], 5000, 800)).toEqual({ start: 0, end: 0 })
		expect(visibleCardRange([0, 100], 5000, 800)).toEqual({ start: 1, end: 1 })
	})
})

describe('drop positions in filtered columns', () => {
	const full = [10, 20, 30, 40, 50].map((id) => ({ id }))
	const filtered = [full[0], full[2], full[4]]

	it('moves down relative to the remaining visible neighbors', () => {
		const position = cardDropPosition(filtered, 10, 1)
		expect(position).toEqual({ beforeId: 50, afterId: 30 })
		const remaining = full.filter((card) => card.id !== 10)
		expect(cardInsertionIndex(remaining, position)).toBe(3)
	})

	it('moves up without moving a hidden preceding card', () => {
		const visible = [full[2], full[4]]
		const position = cardDropPosition(visible, 50, 0)
		expect(cardInsertionIndex(full.filter((card) => card.id !== 50), position)).toBe(2)
	})

	it('transfers into a scrolled, filtered column using full filtered indexes', () => {
		const position = cardDropPosition(filtered, 99, 2)
		expect(cardInsertionIndex(full, position)).toBe(4)
	})

	it('inserts after the last visible neighbor, before hidden trailing cards', () => {
		const position = cardDropPosition(filtered.slice(0, 2), 99, 2)
		expect(cardInsertionIndex(full, position)).toBe(3)
	})

	it('appends when no filtered cards match, including an empty stack', () => {
		const position = cardDropPosition([], 99, 0)
		expect(cardInsertionIndex(full, position)).toBe(5)
		expect(cardInsertionIndex([], position)).toBe(0)
	})

	it('uses the surviving neighbor if another card was removed concurrently', () => {
		expect(cardInsertionIndex(full, { beforeId: 99, afterId: 30 })).toBe(3)
	})
})
