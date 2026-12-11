/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, jest } from '@jest/globals'
import axios from '@nextcloud/axios'
import CardMoveDialog from './CardMoveDialog.vue'

jest.mock('@nextcloud/axios', () => ({ get: jest.fn() }), { virtual: true })
jest.mock('@nextcloud/event-bus', () => ({}))
jest.mock('@nextcloud/router', () => ({ generateOcsUrl: (path) => path }), { virtual: true })
jest.mock('@nextcloud/vue', () => ({}), { virtual: true })
jest.mock('pinia', () => ({
	mapActions: () => ({}),
	mapState: () => ({}),
}))
jest.mock('./stores/board.js', () => ({}))
jest.mock('./stores/card.js', () => ({}))
jest.mock('./stores/stack.js', () => ({}))

const { activeBoards, canMoveCard } = CardMoveDialog.computed

function context(permissions, card = { boardId: 1, stackId: 2 }) {
	return {
		card,
		boardById: (id) => (id === 1 ? { permissions } : undefined),
		stackById: (id) => (id === 2 ? { boardId: 1 } : undefined),
	}
}

describe('CardMoveDialog', () => {
	it('allows moving a card off a board the user can edit', () => {
		expect(canMoveCard.call(context({ PERMISSION_EDIT: true }))).toBe(true)
	})

	it('does not allow moving a card off a read-only board', () => {
		expect(canMoveCard.call(context({ PERMISSION_EDIT: false }))).toBe(false)
	})

	it('falls back to the stack when the card has no board id', () => {
		expect(canMoveCard.call(context({ PERMISSION_EDIT: true }, { stackId: 2 }))).toBe(true)
	})

	it('only offers boards the user can edit as a target', () => {
		const board = (id, canEdit) => ({ id, deletedAt: 0, archived: false, permissions: { PERMISSION_EDIT: canEdit } })
		const boards = [board(1, true), board(2, false)]

		expect(activeBoards.call({ boards }).map(({ id }) => id)).toEqual([1])
	})
})

describe('moving cards between boards', () => {
	const sourceBoard = { id: 1 }
	const targetBoard = { id: 3 }
	const sourceStack = { id: 2, boardId: 1 }
	const targetStack = { id: 4, boardId: 3, order: 1 }
	const card = { id: 5, stackId: 2 }
	let dialog

	beforeEach(() => {
		jest.clearAllMocks()
		dialog = {
			...CardMoveDialog.data(),
			card,
			currentBoard: sourceBoard,
			boardById: (id) => [sourceBoard, targetBoard].find((board) => board.id === id),
			stackById: (id) => id === sourceStack.id ? sourceStack : undefined,
			moveCardInStore: jest.fn().mockResolvedValue(),
			addNewCardInStore: jest.fn(),
			loadStacksFromBoard(board, selectFirstStack) {
				return CardMoveDialog.methods.loadStacksFromBoard.call(this, board, selectFirstStack)
			},
		}
		axios.get.mockResolvedValue({ data: { ocs: { data: [targetStack] } } })
	})

	it('preselects the first list in board order after a drop without moving the card', async () => {
		const laterStack = { id: 6, boardId: 3, order: 9 }
		axios.get.mockResolvedValue({ data: { ocs: { data: [laterStack, targetStack] } } })
		CardMoveDialog.methods.openModal.call(dialog, { card, targetBoardId: targetBoard.id })
		await Promise.resolve()
		expect(dialog.selectedBoard).toEqual(targetBoard)
		expect(dialog.stacksFromBoard).toEqual([targetStack, laterStack])
		expect(dialog.selectedStack).toEqual(targetStack)
		expect(dialog.modalShow).toBe(true)
		expect(card.stackId).toBe(sourceStack.id)
		expect(dialog.moveCardInStore).not.toHaveBeenCalled()
	})

	it('still selects the source board and list when opened from the card menu', async () => {
		const firstStack = { id: 6, boardId: 1, order: 0 }
		axios.get.mockResolvedValue({ data: { ocs: { data: [firstStack, { ...sourceStack, order: 1 }] } } })
		CardMoveDialog.methods.openModal.call(dialog, card)
		await Promise.resolve()
		expect(dialog.selectedBoard).toEqual(sourceBoard)
		expect(dialog.selectedStack.id).toBe(sourceStack.id)
	})

	it('clears the previous list immediately when selecting another board', async () => {
		dialog.selectedBoard = targetBoard
		dialog.selectedStack = sourceStack
		dialog.stacksFromBoard = [sourceStack]
		const loading = dialog.loadStacksFromBoard(targetBoard)
		expect(dialog.selectedStack).toBe('')
		expect(dialog.stacksFromBoard).toEqual([])
		await loading
	})

	it('ignores a late response from a previously selected board', async () => {
		let finishLoading
		axios.get.mockImplementationOnce(() => new Promise((resolve) => {
			finishLoading = resolve
		}))
		dialog.selectedBoard = sourceBoard
		const loading = dialog.loadStacksFromBoard(sourceBoard)
		dialog.selectedBoard = targetBoard
		await dialog.loadStacksFromBoard(targetBoard)
		finishLoading({ data: { ocs: { data: [sourceStack] } } })
		await loading
		expect(dialog.stacksFromBoard).toEqual([targetStack])
		expect(dialog.selectedStack).toBe('')
	})

	it('leaves movement disabled for an empty target board', async () => {
		axios.get.mockResolvedValue({ data: { ocs: { data: [] } } })
		dialog.selectedBoard = targetBoard
		await dialog.loadStacksFromBoard(targetBoard, true)
		expect(CardMoveDialog.computed.isBoardAndStackChoosen.call(dialog)).toBe(false)
	})

	it('uses the source board for the move and removes the card from the visible source', async () => {
		dialog.selectedBoard = targetBoard
		dialog.selectedStack = targetStack
		dialog.modalShow = true
		await CardMoveDialog.methods.moveCard.call(dialog)
		expect(dialog.moveCardInStore).toHaveBeenCalledWith({
			card: { ...card, stackId: targetStack.id },
			oldBoardId: sourceBoard.id,
		})
		expect(dialog.addNewCardInStore).not.toHaveBeenCalled()
		expect(card.stackId).toBe(sourceStack.id)
		expect(dialog.modalShow).toBe(false)
	})

	it('keeps a card visible when moving within the displayed board', async () => {
		dialog.selectedBoard = sourceBoard
		dialog.selectedStack = { id: 6, boardId: sourceBoard.id }
		await CardMoveDialog.methods.moveCard.call(dialog)
		expect(dialog.addNewCardInStore).toHaveBeenCalledWith({ ...card, stackId: 6 })
	})
})
