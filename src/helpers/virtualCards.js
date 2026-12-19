/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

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
