/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from '@jest/globals'
import { cardDropPosition, cardInsertionIndex } from './virtualCards.js'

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
