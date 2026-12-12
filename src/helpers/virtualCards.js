/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export const ESTIMATED_CARD_HEIGHT = 160

export function cardOffsets(cards, heights, gap) {
	const offsets = [0]
	for (const card of cards) {
		offsets.push(offsets.at(-1) + (heights[card.id] ?? ESTIMATED_CARD_HEIGHT) + gap)
	}
	return offsets
}

export function visibleCardRange(offsets, scrollTop, viewportHeight, overscan = 400) {
	const count = offsets.length - 1
	const startAt = Math.max(0, scrollTop - overscan)
	const endAt = scrollTop + viewportHeight + overscan
	let start = 0
	while (start < count && offsets[start + 1] <= startAt) {
		start++
	}
	let end = start
	while (end < count && offsets[end] < endAt) {
		end++
	}
	return { start, end }
}

export function cardDropPosition(cards, cardId, addedIndex) {
	const remaining = cards.filter((card) => card.id !== cardId)
	return {
		beforeId: remaining[addedIndex]?.id,
		afterId: remaining[addedIndex - 1]?.id,
	}
}

export function cardInsertionIndex(cards, position) {
	const before = cards.findIndex((card) => card.id === position.beforeId)
	if (before !== -1) {
		return before
	}
	const after = cards.findIndex((card) => card.id === position.afterId)
	return after === -1 ? cards.length : after + 1
}
