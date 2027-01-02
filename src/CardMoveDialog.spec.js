/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, jest } from '@jest/globals'
import { createMemoryHistory, createRouter } from 'vue-router'
import CardMoveDialog from './CardMoveDialog.vue'

jest.mock('@nextcloud/axios', () => ({}), { virtual: true })
jest.mock('@nextcloud/event-bus', () => ({}))
jest.mock('@nextcloud/router', () => ({}), { virtual: true })
jest.mock('@nextcloud/vue', () => ({}), { virtual: true })
// vue-router's diagnostics library is ESM only
jest.mock('nostics', () => ({
	createConsoleReporter: () => ({}),
	defineDiagnostics: () => new Proxy({}, { get: () => () => {} }),
}))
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

	describe('moving a card', () => {
		const { moveCard } = CardMoveDialog.methods

		function moveContext({ targetBoardId, routeName = 'card', routeCardId = '5' }) {
			return {
				card: { id: 5, boardId: 1, stackId: 2 },
				selectedBoard: { id: targetBoardId },
				selectedStack: { id: 3, boardId: targetBoardId },
				modalShow: true,
				stackById: () => ({ boardId: 1 }),
				moveCardInStore: jest.fn().mockResolvedValue(),
				addNewCardInStore: jest.fn(),
				$route: { name: routeName, params: { id: '1', cardId: routeCardId } },
				$router: { replace: jest.fn() },
			}
		}

		it('leaves the URL of the moved card when it moves to another board', async () => {
			const dialog = moveContext({ targetBoardId: 4 })
			await moveCard.call(dialog)
			expect(dialog.$router.replace).toHaveBeenCalledWith({ name: 'board' })
			expect(dialog.modalShow).toBe(false)
		})

		it('keeps the moved card for Upcoming cards, on its new board', async () => {
			const dialog = moveContext({ targetBoardId: 4, routeName: 'upcoming' })
			await moveCard.call(dialog)
			expect(dialog.addNewCardInStore).toHaveBeenCalledWith({ id: 5, boardId: 4, stackId: 3 })
			expect(dialog.$router.replace).not.toHaveBeenCalled()
		})

		it('does not reopen the moved card when going back', async () => {
			const router = createRouter({
				history: createMemoryHistory(),
				routes: [{ path: '/board/:id', name: 'board', component: {}, children: [{ path: 'card/:cardId', name: 'card', component: {} }] }],
			})
			await router.push('/board/1')
			await router.push('/board/1/card/5')
			const dialog = moveContext({ targetBoardId: 4 })
			dialog.$route = router.currentRoute.value
			dialog.$router = router
			const navigated = () => new Promise((resolve) => {
				const remove = router.afterEach(() => {
					remove()
					resolve()
				})
			})

			let done = navigated()
			await moveCard.call(dialog)
			await done
			expect(router.currentRoute.value.fullPath).toBe('/board/1')

			done = navigated()
			router.back()
			await done
			expect(router.currentRoute.value.fullPath).toBe('/board/1')
		})

		it('keeps the card open when it moves to another list of the same board', async () => {
			const dialog = moveContext({ targetBoardId: 1 })
			await moveCard.call(dialog)
			expect(dialog.$router.replace).not.toHaveBeenCalled()
			expect(dialog.addNewCardInStore).toHaveBeenCalledWith({ id: 5, boardId: 1, stackId: 3 })
		})

		it('keeps another open card open', async () => {
			const dialog = moveContext({ targetBoardId: 4, routeCardId: '6' })
			await moveCard.call(dialog)
			expect(dialog.$router.replace).not.toHaveBeenCalled()
		})

		it('does not navigate when no card is open', async () => {
			const dialog = moveContext({ targetBoardId: 4, routeName: 'board' })
			await moveCard.call(dialog)
			expect(dialog.$router.replace).not.toHaveBeenCalled()
		})
	})

	it('only offers boards the user can edit as a target', () => {
		const board = (id, canEdit) => ({ id, deletedAt: 0, archived: false, permissions: { PERMISSION_EDIT: canEdit } })
		const boards = [board(1, true), board(2, false)]

		expect(activeBoards.call({ boards }).map(({ id }) => id)).toEqual([1])
	})
})
