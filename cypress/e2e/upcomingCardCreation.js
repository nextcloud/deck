/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { randUser } from '../utils/index.js'
import { sampleBoard } from '../utils/sampleBoard.js'

const user = randUser()
const board = sampleBoard('A very long board title for the card creation selector')
board.stacks[0].title = 'A very long list title for the card creation selector'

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

	it('keeps long selection labels clear of the controls and aligns their icons', function() {
		cy.get('.row .selector-wrapper').each(($wrapper) => {
			const icon = $wrapper.find('.selector-wrapper--icon')[0].getBoundingClientRect()
			const selected = $wrapper.find('.vs__selected')[0].getBoundingClientRect()
			const label = $wrapper.find('.vs__selected [data-cy="board-select-title"], .vs__selected .name-parts')[0].getBoundingClientRect()
			const actions = $wrapper.find('.vs__actions')[0].getBoundingClientRect()

			expect(Math.abs((icon.top + icon.bottom) / 2 - (selected.top + selected.bottom) / 2)).to.be.lessThan(2)
			expect(label.right).to.be.at.most(actions.left)
		})
	})

	it('shows the full board name on the selection and dropdown option', function() {
		cy.get('.multiselect-board .vs__selected .board-option').should('have.attr', 'title', board.title)
		cy.get('.multiselect-board input').click()
		cy.contains('.vs__dropdown-menu .board-option', board.title)
			.should('have.attr', 'title', board.title)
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
		cy.intercept('GET', '**/apps/deck/boards/*', (req) => {
			req.on('response', (res) => res.setDelay(1000))
		}).as('boardDetails')
		cy.get('.multiselect-board input').type(board.title)
		cy.get('.vs__dropdown-menu').contains(board.title).click()
		cy.get('.multiselect-board .vs__clear').click()
		cy.wait('@boardDetails')
		cy.get('.multiselect-list .vs__selected').should('not.exist')
		cy.get('.multiselect-list input').should('be.disabled')
		cy.contains('.card-selector button', 'Create card').should('be.disabled')
	})
})
