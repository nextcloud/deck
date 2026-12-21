/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { randUser } from '../utils/index.js'
import { sampleBoard } from '../utils/sampleBoard.js'

const user = randUser()
const board = sampleBoard('Due date')

describe('Setting a due date on an upcoming card', function() {
	before(function() {
		cy.createUser(user)
		cy.login(user)
		cy.createExampleBoard({ user, board })
	})

	beforeEach(function() {
		cy.login(user)
		cy.visit('/apps/deck/#/upcoming', {
			onBeforeLoad(win) {
				win.localStorage.removeItem('deck.selectedBoardId')
				win.localStorage.removeItem('deck.selectedStackId')
			},
		})
		cy.get('[data-cy="action:add-card"]').click()
		cy.get('.multiselect-board input').type(board.title)
		cy.get('.vs__dropdown-menu').contains(board.title).click()
		cy.get('.multiselect-list input').type(board.stacks[0].title)
		cy.get('.vs__dropdown-menu').contains(board.stacks[0].title).click()
	})

	it('keeps the changed due date when the native input emits change', function() {
		cy.get('.card-selector [data-cy-due-date-actions]').click()
		cy.get('[data-cy-due-date-shortcut="tomorrow"] button').click()
		cy.get('#card-duedate-picker').invoke('val', '2030-12-19T15:30')
		cy.get('#card-duedate-picker').trigger('input')
		cy.get('#card-duedate-picker').trigger('change')
		cy.get('#card-duedate-picker').should('have.value', '2030-12-19T15:30')

		cy.intercept('POST', '**/ocs/v2.php/apps/deck/api/v1.0/cards').as('createCard')
		cy.get('.card-selector .card-title').type('Card with changed due date')
		cy.contains('.card-selector button', 'Create card').click()
		cy.wait('@createCard').then(({ request }) => {
			expect(request.body.duedate).to.equal(new Date('2030-12-19T15:30').toISOString())
		})
	})
})
