/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { randUser } from '../utils/index.js'
import { sampleBoard } from '../utils/sampleBoard.js'

const user = randUser()
const board = sampleBoard('A very long board title for the card creation selector')

describe('Creating an upcoming card', function() {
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

	it('lets a draft be marked done, undone, and created as done', function() {
		cy.intercept('POST', '**/ocs/v2.php/apps/deck/api/v1.0/cards').as('createCard')
		cy.intercept('PUT', '**/apps/deck/cards/*/done').as('markDone')
		cy.contains('.card-selector button', 'Mark as done').click()
		cy.get('[data-test="due-date-selector"] .done-info--done').should('be.visible')
		cy.get('@markDone.all').should('have.length', 0)
		cy.get('[data-test="due-date-selector"] button[aria-label="Not done"]').click()
		cy.contains('.card-selector button', 'Mark as done').click()

		cy.get('.card-selector .card-title').type('Completed card')
		cy.contains('.card-selector button', 'Create card').click()
		cy.wait('@createCard').then(({ response }) => {
			const cardId = response.body.ocs.data.id
			cy.wait('@markDone').then(({ request, response }) => {
				expect(request.url).to.include(`/cards/${cardId}/done`)
				expect(response.body.done).to.be.a('string')
			})
		})
		cy.contains('.card-selector', 'Completed card').should('be.visible')
	})

	it('reports a completion failure without offering to create the card again', function() {
		cy.intercept('PUT', '**/apps/deck/cards/*/done', { statusCode: 500 }).as('markDone')
		cy.contains('.card-selector button', 'Mark as done').click()
		cy.get('.card-selector .card-title').type('Card with failed completion')
		cy.contains('.card-selector button', 'Create card').click()
		cy.wait('@markDone')
		cy.contains('The card was created, but could not be marked as done.').should('be.visible')
		cy.contains('.card-selector button', 'Create card').should('not.exist')
		cy.contains('.card-selector', 'Card with failed completion').should('be.visible')
	})

	it('shows the full board name on the selection and dropdown option', function() {
		cy.get('.multiselect-board .vs__selected .board-option').should('have.attr', 'title', board.title)
		cy.get('.multiselect-board input').click()
		cy.contains('.vs__dropdown-menu .board-option', board.title)
			.should('have.attr', 'title', board.title)
	})
})
