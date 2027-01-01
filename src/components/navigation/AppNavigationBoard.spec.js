/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, jest } from '@jest/globals'
import { emit } from '@nextcloud/event-bus'
import AppNavigationBoard from './AppNavigationBoard.vue'

jest.mock('@nextcloud/auth', () => ({}))
jest.mock('@nextcloud/dialogs', () => ({}), { virtual: true })
jest.mock('@nextcloud/event-bus', () => ({ emit: jest.fn() }))
jest.mock('@nextcloud/initial-state', () => ({ loadState: jest.fn() }))
jest.mock('@nextcloud/vue', () => ({}), { virtual: true })
jest.mock('@vueuse/components', () => ({}))
jest.mock('pinia', () => ({ mapActions: () => ({}), mapState: () => ({}) }))
jest.mock('vue3-smooth-dnd', () => ({}))
jest.mock('./BoardCloneModal.vue', () => ({}))
jest.mock('./BoardExportModal.vue', () => ({}))
jest.mock('../../logger.js', () => ({}))
jest.mock('../../mixins/isTouchDevice.js', () => ({}))
jest.mock('../../stores/board.js', () => ({}))
jest.mock('../../stores/settings.js', () => ({}))
jest.mock('../../stores/stack.js', () => ({}))
jest.mock('vue-material-design-icons/AccountOutline.vue', () => ({}))
jest.mock('vue-material-design-icons/ArchiveOutline.vue', () => ({}))
jest.mock('vue-material-design-icons/BellOffOutline.vue', () => ({}))
jest.mock('vue-material-design-icons/BellOutline.vue', () => ({}))
jest.mock('vue-material-design-icons/Check.vue', () => ({}))
jest.mock('vue-material-design-icons/ChevronLeft.vue', () => ({}))
jest.mock('vue-material-design-icons/Close.vue', () => ({}))
jest.mock('vue-material-design-icons/ContentDuplicate.vue', () => ({}))
jest.mock('vue-material-design-icons/Delete.vue', () => ({}))
jest.mock('vue-material-design-icons/Download.vue', () => ({}))
jest.mock('vue-material-design-icons/ExitRun.vue', () => ({}))
jest.mock('vue-material-design-icons/InformationOutline.vue', () => ({}))
jest.mock('vue-material-design-icons/PencilOutline.vue', () => ({}))
jest.mock('vue-material-design-icons/Pin.vue', () => ({}))
jest.mock('vue-material-design-icons/PinOff.vue', () => ({}))

const card = { id: 5, stackId: 2, archived: false, deletedAt: 0 }
const source = { groupName: 'stack' }
let navigation
let sourceBoard

beforeEach(() => {
	jest.clearAllMocks()
	sourceBoard = { id: 1, permissions: { PERMISSION_EDIT: true } }
	navigation = {
		board: { id: 3, permissions: { PERMISSION_EDIT: true }, archived: false, deletedAt: 0 },
		deleted: false,
		editing: false,
		stackById: (id) => id === 2 ? { id, boardId: 1 } : undefined,
		boardById: (id) => id === 1 ? sourceBoard : undefined,
		shouldAcceptCard(options, payload) {
			return AppNavigationBoard.methods.shouldAcceptCard.call(this, options, payload)
		},
	}
})

describe('sidebar board card drops', () => {
	it('accepts a card from another editable board', () => {
		expect(navigation.shouldAcceptCard(source, card)).toBe(true)
	})

	it.each([
		['read-only', { permissions: { PERMISSION_EDIT: false } }],
		['archived', { archived: true }],
		['deleted', { deletedAt: 123 }],
		['the source board', { id: 1 }],
	])('rejects a target that is %s', (_name, properties) => {
		Object.assign(navigation.board, properties)
		expect(navigation.shouldAcceptCard(source, card)).toBe(false)
	})

	it('rejects a card from a read-only source board', () => {
		sourceBoard.permissions.PERMISSION_EDIT = false
		expect(navigation.shouldAcceptCard(source, card)).toBe(false)
	})

	it('rejects an archived source board', () => {
		sourceBoard.archived = true
		expect(navigation.shouldAcceptCard(source, card)).toBe(false)
	})

	it.each([{ archived: true }, { deletedAt: 123 }, { stackId: 99 }])('rejects an unavailable card: %p', (properties) => {
		expect(navigation.shouldAcceptCard(source, { ...card, ...properties })).toBe(false)
	})

	it('rejects dragging a list instead of a card', () => {
		expect(navigation.shouldAcceptCard({ groupName: 'board' }, card)).toBe(false)
	})

	it.each(['editing', 'deleted'])('rejects the target while it is %s', (property) => {
		navigation[property] = true
		expect(navigation.shouldAcceptCard(source, card)).toBe(false)
	})

	it('opens the move dialog with the destination without mutating the card', () => {
		AppNavigationBoard.methods.onDropCard.call(navigation, { addedIndex: 0, payload: card })
		expect(emit).toHaveBeenCalledWith('deck:card:show-move-dialog', { card, targetBoardId: 3 })
		expect(card.stackId).toBe(2)
	})

	it('does not open a dialog when the card leaves the drop zone', () => {
		AppNavigationBoard.methods.onDropCard.call(navigation, { addedIndex: null, payload: card })
		expect(emit).not.toHaveBeenCalled()
	})

	it('rechecks permissions when dropping', () => {
		navigation.board.permissions.PERMISSION_EDIT = false
		AppNavigationBoard.methods.onDropCard.call(navigation, { addedIndex: 0, payload: card })
		expect(emit).not.toHaveBeenCalled()
	})
})
