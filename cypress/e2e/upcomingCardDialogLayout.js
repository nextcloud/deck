/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { randUser } from '../utils/index.js'
import { sampleBoard } from '../utils/sampleBoard.js'

const user = randUser()
const board = sampleBoard('Board for the card creation dialog')

describe('Upcoming card creation dialog layout', function() {
	before(function() {
		cy.createUser(user)
		cy.login(user)
		cy.createExampleBoard({ user, board })
	})

	beforeEach(function() {
		cy.login(user)
		cy.visit('/apps/deck/#/upcoming')
		cy.get('[data-cy="action:add-card"]').click()
		cy.get('.multiselect-board input').type(board.title)
		cy.get('.vs__dropdown-menu').contains(board.title).click()
		cy.get('.multiselect-list input').type(board.stacks[0].title)
		cy.get('.vs__dropdown-menu').contains(board.stacks[0].title).click()
	})

	it('keeps the actions below the scrolling content on a short screen', function() {
		cy.viewport(1000, 500)
		cy.get('.card-selector .modal-scroller').should(($scroller) => {
			const scroller = $scroller[0]
			const content = scroller.getBoundingClientRect()
			const actions = scroller.ownerDocument.querySelector('.card-selector .modal-buttons').getBoundingClientRect()
			expect(scroller.scrollHeight).to.be.greaterThan(scroller.clientHeight)
			expect(scroller.scrollWidth).to.be.at.most(scroller.clientWidth)
			expect(content.bottom).to.be.at.most(actions.top)
			expect(actions.bottom).to.be.at.most(500)
		})
		cy.contains('.card-selector button', 'Create card').should('be.visible')
	})

	it('uses the full height of the modal on a narrow screen', function() {
		cy.viewport(375, 550)
		cy.get('.card-selector .modal-buttons').should(($actions) => {
			expect($actions[0].getBoundingClientRect().bottom).to.be.closeTo(550, 1)
		})
	})
})
