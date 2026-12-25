/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, jest } from '@jest/globals'
import CardSidebarTabDetails from './CardSidebarTabDetails.vue'

jest.mock('@nextcloud/initial-state', () => ({ loadState: jest.fn() }), { virtual: true })
jest.mock('@nextcloud/l10n', () => ({ getLocale: jest.fn(() => 'en') }), { virtual: true })
jest.mock('@nextcloud/moment', () => ({}), { virtual: true })
jest.mock('@nextcloud/vue', () => ({ NcCollectionList: {} }), { virtual: true })
jest.mock('pinia', () => ({ mapActions: () => ({}), mapState: () => ({}) }))
jest.mock('./AssignmentSelector.vue', () => ({}))
jest.mock('./DependentCardsSelector.vue', () => ({}))
jest.mock('./Description.vue', () => ({}))
jest.mock('./DueDateSelector.vue', () => ({}))
jest.mock('./StartDateSelector.vue', () => ({}))
jest.mock('./TagSelector.vue', () => ({}))
jest.mock('../../mixins/color.js', () => ({}))
jest.mock('../../stores/board.js', () => ({}))
jest.mock('../../stores/card.js', () => ({}))
jest.mock('../../stores/settings.js', () => ({}))

/**
 * The sidebar keeps a copy of the card taken when it is opened. The store
 * updates the card in place afterwards (e.g. a title change through the
 * sidebar header), so that copy goes stale until the board is reloaded.
 */
function context() {
	const opened = { id: 42, stackId: 1, title: 'Old title', description: 'Old description', duedate: null, startdate: null }
	return {
		copiedCard: { ...opened },
		card: { ...opened, title: 'New title', description: 'New description' },
		updateCardDueInStore: jest.fn(),
		updateCardStartDateInStore: jest.fn(),
	}
}

beforeEach(() => {
	jest.clearAllMocks()
})

describe('date updates from the card sidebar', () => {
	it('keeps the current title and description when setting a due date', () => {
		const ctx = context()
		CardSidebarTabDetails.methods.updateCardDue.call(ctx, '2026-12-18T08:00:00Z')

		expect(ctx.updateCardDueInStore).toHaveBeenCalledWith(expect.objectContaining({
			id: 42,
			title: 'New title',
			description: 'New description',
			duedate: '2026-12-18T08:00:00.000Z',
		}))
	})

	it('keeps the current title and description when setting a start date', () => {
		const ctx = context()
		CardSidebarTabDetails.methods.updateCardStartDate.call(ctx, '2026-12-18T08:00:00Z')

		expect(ctx.updateCardStartDateInStore).toHaveBeenCalledWith(expect.objectContaining({
			id: 42,
			title: 'New title',
			description: 'New description',
			startdate: '2026-12-18T08:00:00.000Z',
		}))
	})

	it('clears the due date without touching other fields', () => {
		const ctx = context()
		CardSidebarTabDetails.methods.updateCardDue.call(ctx, null)

		expect(ctx.updateCardDueInStore).toHaveBeenCalledWith(expect.objectContaining({
			title: 'New title',
			duedate: null,
		}))
	})
})
