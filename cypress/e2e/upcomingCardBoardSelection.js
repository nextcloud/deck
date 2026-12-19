/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { randUser } from '../utils/index.js'
import { sampleBoard } from '../utils/sampleBoard.js'

const user = randUser()
const board = sampleBoard('Board selection')

describe('Selecting a board for an upcoming card', function() {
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

	it('clears the list and disables creation when the board is cleared', function() {
		cy.contains('.card-selector button', 'Create card').should('not.be.disabled')
		cy.get('.multiselect-board .vs__clear').click()
		cy.get('.multiselect-list .vs__selected').should('not.exist')
		cy.get('.multiselect-list input').should('be.disabled')
		cy.contains('.card-selector button', 'Create card').should('be.disabled')
	})

	it('disables creation when only the list is cleared', function() {
		cy.get('.multiselect-list .vs__clear').click()
		cy.contains('.card-selector button', 'Create card').should('be.disabled')
	})

	it('does not restore a list from a board cleared while its details are loading', function() {
		cy.get('.multiselect-board .vs__clear').click()
		let releaseResponse
		cy.intercept('GET', '**/apps/deck/boards/*', (req) => {
			req.on('response', () => new Cypress.Promise((resolve) => {
				releaseResponse = resolve
			}))
		}).as('boardDetails')
		cy.get('.multiselect-board input').type(board.title)
		cy.get('.vs__dropdown-menu').contains(board.title).click()
		cy.wrap(null).should(() => expect(releaseResponse).to.be.a('function'))
		cy.get('.multiselect-board .vs__clear').click()
		cy.then(() => releaseResponse())
		cy.wait('@boardDetails')
		cy.get('.multiselect-list .vs__selected').should('not.exist')
		cy.get('.multiselect-list input').should('be.disabled')
		cy.contains('.card-selector button', 'Create card').should('be.disabled')
	})
})
