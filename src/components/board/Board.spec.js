/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, jest } from '@jest/globals'
import { unsubscribe } from '@nextcloud/event-bus'
import { computed, reactive, watch } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import Board from './Board.vue'
import { showError } from '../../helpers/errors.js'
import logger from '../../logger.js'
import { createSession } from '../../sessions.js'

jest.mock('@nextcloud/event-bus', () => ({ subscribe: jest.fn(), unsubscribe: jest.fn() }))
jest.mock('@nextcloud/vue', () => ({}), { virtual: true })
jest.mock('pinia', () => ({ mapActions: () => ({}), mapState: () => ({}) }))
jest.mock('vue3-smooth-dnd', () => ({}))
// vue-router's diagnostics library is ESM only
jest.mock('nostics', () => ({
	createConsoleReporter: () => ({}),
	defineDiagnostics: () => new Proxy({}, { get: () => () => {} }),
}))
jest.mock('vue-material-design-icons/Check.vue', () => ({}))
jest.mock('../card/CardSidebar.vue', () => ({}))
jest.mock('../Controls.vue', () => ({}))
jest.mock('../icons/DeckIcon.vue', () => ({}))
jest.mock('../search/GlobalSearchResults.vue', () => ({}))
jest.mock('./GanttView.vue', () => ({}))
jest.mock('./Stack.vue', () => ({}))
jest.mock('../../helpers/errors.js', () => ({ showError: jest.fn() }))
jest.mock('../../logger.js', () => ({ __esModule: true, default: { error: jest.fn() } }))
jest.mock('../../sessions.js', () => ({ createSession: jest.fn() }))
jest.mock('../../stores/board.js', () => ({}))
jest.mock('../../stores/card.js', () => ({}))
jest.mock('../../stores/settings.js', () => ({}))
jest.mock('../../stores/stack.js', () => ({}))

function context() {
	return {
		id: 7,
		disposed: false,
		loadId: 0,
		sessionClosing: null,
		loadBoardById: jest.fn().mockResolvedValue(),
		loadStacks: jest.fn().mockResolvedValue(),
		loadArchivedStacks: jest.fn().mockResolvedValue(),
		session: { close: jest.fn().mockResolvedValue() },
		stopMouseDrag: jest.fn(),
		openCardModal: jest.fn(),
		closeSession() {
			return Board.methods.closeSession.call(this)
		},
		showRouteCard(...args) {
			return Board.methods.showRouteCard.apply(this, args)
		},
	}
}

function deferred() {
	let resolve
	let reject
	const promise = new Promise((resolvePromise, rejectPromise) => {
		resolve = resolvePromise
		reject = rejectPromise
	})
	return { promise, resolve, reject }
}

beforeEach(() => {
	jest.clearAllMocks()
	createSession.mockReturnValue({ close: jest.fn().mockResolvedValue() })
})

describe('board widget lifecycle', () => {
	it('closes the session and removes listeners on unmount', async () => {
		const board = context()
		const session = board.session
		Board.beforeUnmount.call(board)
		await Promise.resolve()
		expect(board.disposed).toBe(true)
		expect(session.close).toHaveBeenCalledTimes(1)
		expect(board.stopMouseDrag).toHaveBeenCalledTimes(1)
		expect(unsubscribe).toHaveBeenCalledWith('deck:card:open-modal', board.openCardModal)
	})

	it('reports session cleanup failures', async () => {
		const board = context()
		const error = new Error('Session close failed')
		board.session.close.mockRejectedValue(error)
		Board.beforeUnmount.call(board)
		await new Promise(setImmediate)
		expect(logger.error).toHaveBeenCalledWith('Failed to close board session', { error })
	})

	it('does not start a session after unmount during board loading', async () => {
		const board = context()
		const loading = Board.methods.fetchData.call(board)
		board.disposed = true
		await loading
		expect(createSession).not.toHaveBeenCalled()
	})

	it('does not start a session after unmount during stack loading', async () => {
		const board = context()
		board.loadStacks.mockImplementation(async () => {
			board.disposed = true
		})
		await Board.methods.fetchData.call(board)
		expect(createSession).not.toHaveBeenCalled()
	})

	it('does not restart a session after unmount while closing the previous session', async () => {
		const board = context()
		board.session.close.mockImplementation(async () => {
			board.disposed = true
		})
		await Board.methods.fetchData.call(board)
		expect(createSession).not.toHaveBeenCalled()
	})

	it('does not toggle archived content after unmount during archived-stack loading', async () => {
		const board = context()
		board.$route = { params: { cardId: '9' } }
		board.cardById = jest.fn()
		board.toggleShowArchived = jest.fn()
		board.loadArchivedStacks.mockImplementation(async () => {
			board.disposed = true
		})
		await Board.methods.fetchData.call(board)
		expect(board.toggleShowArchived).not.toHaveBeenCalled()
		expect(createSession).not.toHaveBeenCalled()
	})

	it('shows the archived stacks when the card of the URL is archived', async () => {
		const board = context()
		board.$route = { params: { cardId: '9' } }
		board.$router = { replace: jest.fn() }
		board.cardById = jest.fn().mockReturnValueOnce(undefined).mockReturnValue({ id: 9 })
		board.toggleShowArchived = jest.fn()
		await Board.methods.fetchData.call(board)
		expect(board.toggleShowArchived).toHaveBeenCalledWith(true)
		expect(board.loadStacks).toHaveBeenCalledTimes(1)
		expect(board.$router.replace).not.toHaveBeenCalled()
	})

	it('shows the board when the card of the URL is not on the board', async () => {
		const board = context()
		board.$route = { params: { cardId: '9' } }
		board.$router = { replace: jest.fn() }
		board.cardById = jest.fn()
		board.toggleShowArchived = jest.fn()
		await Board.methods.fetchData.call(board)
		// The archived lookup is told which card it looks for, so a miss keeps the loaded cards
		expect(board.loadArchivedStacks).toHaveBeenCalledWith(7, 9)
		expect(board.loadStacks).toHaveBeenCalledTimes(1)
		expect(board.toggleShowArchived).not.toHaveBeenCalled()
		// Leaving the card URL closes its sidebar or modal
		expect(board.$router.replace).toHaveBeenCalledWith({ name: 'board', params: { id: 7 } })
		expect(showError).not.toHaveBeenCalled()
		expect(createSession).toHaveBeenCalledWith(7)
	})

	it('still starts a session after a successful board load', async () => {
		const board = context()
		await Board.methods.fetchData.call(board)
		expect(createSession).toHaveBeenCalledWith(7)
		expect(showError).not.toHaveBeenCalled()
	})

	it('does not leak sessions when reloads overlap while closing the previous session', async () => {
		const board = context()
		const previousSession = board.session
		const closing = deferred()
		previousSession.close.mockReturnValue(closing.promise)
		const first = Board.methods.fetchData.call(board)
		await new Promise(setImmediate)
		const second = Board.methods.fetchData.call(board)
		await new Promise(setImmediate)
		expect(createSession).not.toHaveBeenCalled()
		closing.resolve()
		await Promise.all([first, second])

		expect(previousSession.close).toHaveBeenCalledTimes(1)
		expect(createSession).toHaveBeenCalledTimes(1)
		const currentSession = board.session
		Board.beforeUnmount.call(board)
		await new Promise(setImmediate)
		expect(currentSession.close).toHaveBeenCalledTimes(1)
		expect(board.session).toBeNull()
	})

	it('shares an in-flight close between a reload and unmount', async () => {
		const board = context()
		const previousSession = board.session
		const closing = deferred()
		previousSession.close.mockReturnValue(closing.promise)
		const loading = Board.methods.fetchData.call(board)
		await new Promise(setImmediate)
		Board.beforeUnmount.call(board)
		closing.resolve()
		await loading

		expect(previousSession.close).toHaveBeenCalledTimes(1)
		expect(createSession).not.toHaveBeenCalled()
	})

	it('does not continue a superseded load after the board changes', async () => {
		const board = context()
		const firstBoard = deferred()
		board.loadBoardById.mockReturnValueOnce(firstBoard.promise)
		const first = Board.methods.fetchData.call(board)
		board.id = 8
		await Board.methods.fetchData.call(board)
		firstBoard.resolve()
		await first

		expect(board.loadStacks).toHaveBeenLastCalledWith(8)
		expect(createSession).toHaveBeenCalledTimes(1)
		expect(createSession).toHaveBeenCalledWith(8)
	})

	it('keeps the loading indicator until the latest load finishes', async () => {
		const board = context()
		const firstBoard = deferred()
		const secondBoard = deferred()
		board.loadBoardById.mockReturnValueOnce(firstBoard.promise).mockReturnValueOnce(secondBoard.promise)
		const first = Board.methods.fetchData.call(board)
		const second = Board.methods.fetchData.call(board)
		firstBoard.resolve()
		await first
		expect(board.loading).toBe(true)
		secondBoard.resolve()
		await second
		expect(board.loading).toBe(false)
	})

	it('logs stale failures without interrupting the latest load', async () => {
		const board = context()
		const firstBoard = deferred()
		const secondBoard = deferred()
		const error = new Error('Previous board load failed')
		board.loadBoardById.mockReturnValueOnce(firstBoard.promise).mockReturnValueOnce(secondBoard.promise)
		const first = Board.methods.fetchData.call(board)
		const second = Board.methods.fetchData.call(board)
		firstBoard.reject(error)
		await first
		expect(logger.error).toHaveBeenCalledWith('Failed to load board', { error })
		expect(showError).not.toHaveBeenCalled()
		expect(board.loading).toBe(true)
		secondBoard.resolve()
		await second
	})

	it('reports close failures without starting a replacement session', async () => {
		const board = context()
		const error = new Error('Session close failed')
		board.session.close.mockRejectedValue(error)
		await Board.methods.fetchData.call(board)
		expect(showError).toHaveBeenCalledWith(error)
		expect(createSession).not.toHaveBeenCalled()
		expect(board.sessionClosing).toBeNull()
		expect(board.loading).toBe(false)
	})

	it('reports board loading failures', async () => {
		const board = context()
		const error = new Error('Board load failed')
		board.loadBoardById.mockRejectedValue(error)
		await Board.methods.fetchData.call(board)
		expect(showError).toHaveBeenCalledWith(error)
		expect(createSession).not.toHaveBeenCalled()
	})

	it('only opens cards belonging to this widget store', () => {
		const board = { cardById: (id) => id === 9 ? { id: 9 } : null, localModal: null }
		Board.methods.openCardModal.call(board, 8)
		expect(board.localModal).toBeNull()
		Board.methods.openCardModal.call(board, 9)
		expect(board.localModal).toBe(9)
	})
})

describe('card history of a board', () => {
	// Board 7 has loaded with card 6 in its list 2, and its route card is watched as in the component
	async function boardWithHistory(paths) {
		const router = createRouter({
			history: createMemoryHistory(),
			routes: [{ path: '/board/:id', name: 'board', component: {}, children: [{ path: 'card/:cardId', name: 'card', component: {} }] }],
		})
		for (const path of paths) {
			await router.push(path)
		}
		const stacks = [{ id: 2, boardId: 7 }]
		const board = reactive({
			...context(),
			loading: false,
			cards: [{ id: 6, stackId: 2 }],
			$router: router,
			$route: computed(() => router.currentRoute.value),
			routeCardId: computed(() => Board.computed.routeCardId.call(board)),
			cardById(id) {
				return this.cards.find((card) => card.id === id)
			},
			stackById: (id) => stacks.find((stack) => stack.id === id),
			toggleShowArchived: jest.fn(),
		})
		watch(() => board.routeCardId, (cardId) => Board.watch.routeCardId.call(board, cardId))
		return { board, router }
	}

	async function settle() {
		for (let i = 0; i < 5; i++) {
			await new Promise(setImmediate)
		}
	}

	// Card 5 was opened twice on board 7, then moved away, which replaced the last entry
	const movedCardHistory = ['/board/7/card/5', '/board/7', '/board/7/card/5']

	it('does not reopen a moved card that is still in the store', async () => {
		const { board, router } = await boardWithHistory(movedCardHistory)
		await router.replace('/board/7')
		// The store keeps the moved card for Upcoming cards, in list 3 of board 4
		board.cards.push({ id: 5, stackId: 3 })

		router.go(-2)
		await settle()
		expect(router.currentRoute.value.fullPath).toBe('/board/7')
		router.go(1)
		await settle()
		expect(router.currentRoute.value.fullPath).toBe('/board/7')
		router.go(-1)
		await settle()
		expect(router.currentRoute.value.fullPath).toBe('/board/7')
		expect(board.loadArchivedStacks).not.toHaveBeenCalled()
	})

	it('does not reopen a moved card after the cards of the board were reloaded', async () => {
		const { board, router } = await boardWithHistory(movedCardHistory)
		await router.replace('/board/7')

		router.go(-2)
		await settle()
		expect(board.loadArchivedStacks).toHaveBeenCalledWith(7, 5)
		expect(router.currentRoute.value.fullPath).toBe('/board/7')
	})

	it('does not reopen a moved card from a URL that writes the board ID differently', async () => {
		const { board, router } = await boardWithHistory(['/board/07/card/5', '/board/7'])

		router.go(-1)
		await settle()
		expect(board.loadArchivedStacks).toHaveBeenCalledWith(7, 5)
		expect(router.currentRoute.value.fullPath).toBe('/board/7')
	})

	it('does not reopen a moved card when going back while the board reloads', async () => {
		const { board, router } = await boardWithHistory(movedCardHistory)
		await router.replace('/board/7')
		board.loading = true

		router.go(-2)
		await settle()
		expect(board.loadArchivedStacks).not.toHaveBeenCalled()
		board.loading = false
		await settle()
		expect(board.loadArchivedStacks).toHaveBeenCalledWith(7, 5)
		expect(router.currentRoute.value.fullPath).toBe('/board/7')
	})

	it('keeps a card of the board open', async () => {
		const { board, router } = await boardWithHistory(['/board/7'])

		await router.push('/board/07/card/6')
		await settle()
		expect(router.currentRoute.value.fullPath).toBe('/board/07/card/6')
		expect(board.loadArchivedStacks).not.toHaveBeenCalled()
	})

	it('shows the archived cards for an archived card of the board', async () => {
		const { board, router } = await boardWithHistory(['/board/7'])
		board.loadArchivedStacks.mockImplementation(async () => {
			board.cards = [{ id: 9, stackId: 2 }]
		})

		await router.push('/board/7/card/9')
		await settle()
		expect(board.toggleShowArchived).toHaveBeenCalledWith(true)
		expect(router.currentRoute.value.fullPath).toBe('/board/7/card/9')
	})

	it('drops a card check that is still running when the board changes', async () => {
		const { board, router } = await boardWithHistory(movedCardHistory)
		await router.replace('/board/7')
		const archived = deferred()
		board.loadArchivedStacks.mockReturnValue(archived.promise)

		router.go(-2)
		await settle()
		expect(board.loadArchivedStacks).toHaveBeenCalledWith(7, 5)
		// Going to card 5 on board 4, where it was moved, starts a load of board 4
		board.id = 4
		board.loadId++
		board.loading = true
		await router.push('/board/4/card/5')
		board.cards.push({ id: 5, stackId: 3 })
		archived.resolve()
		await settle()
		expect(router.currentRoute.value.fullPath).toBe('/board/4/card/5')
		expect(board.toggleShowArchived).not.toHaveBeenCalled()
	})

	it('drops a failed card check after the board unmounts', async () => {
		const { board, router } = await boardWithHistory(movedCardHistory)
		await router.replace('/board/7')
		const archived = deferred()
		board.loadArchivedStacks.mockReturnValue(archived.promise)

		router.go(-2)
		await settle()
		board.disposed = true
		archived.reject(new Error('Archived stacks failed'))
		await settle()
		expect(showError).not.toHaveBeenCalled()
		expect(router.currentRoute.value.fullPath).toBe('/board/7/card/5')
	})

	it('leaves the card of another board to the board load', async () => {
		const { board, router } = await boardWithHistory(['/board/7'])

		await router.push('/board/4/card/5')
		await settle()
		expect(router.currentRoute.value.fullPath).toBe('/board/4/card/5')
		expect(board.loadArchivedStacks).not.toHaveBeenCalled()
	})
})
