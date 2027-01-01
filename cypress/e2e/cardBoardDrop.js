/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { randUser } from '../utils/index.js'
import { sampleBoard } from '../utils/sampleBoard.js'

const user = randUser()
const owner = randUser()
const sourceTitle = 'Drag source'
const targetTitle = 'Drag destination'

function dropCard(boardTitle, acceptsDrop = true) {
	cy.getNavigationEntry(boardTitle).should('be.visible').then(($target) => {
		const target = $target[0].getBoundingClientRect()
		const destination = { clientX: target.x + target.width / 2, clientY: target.y + target.height / 2 }
		cy.get('.board .card').contains('Hello world').closest('.smooth-dnd-draggable-wrapper').then(($card) => {
			const card = $card[0].getBoundingClientRect()
			const start = { clientX: card.x + card.width / 2, clientY: card.y + card.height / 2 }
			cy.wrap($card).trigger('mousedown', { ...start, button: 0, buttons: 1 })
			cy.get('body').trigger('mousemove', { clientX: start.clientX + 10, clientY: start.clientY, buttons: 1 })
			cy.get('body').should('have.class', 'smooth-dnd-dragging')
			cy.get('body').trigger('mousemove', { ...destination, buttons: 1 })
			if (acceptsDrop) {
				cy.wrap($target).closest('.board-drop-target').should('have.class', 'board-drop-target--active')
			}
			cy.get('body').trigger('mouseup', { ...destination, button: 0 })
			cy.get('body').should('not.have.class', 'smooth-dnd-dragging')
		})
	})
}

describe('Drag cards to another board', () => {
	let sourceBoard
	let targetBoard

	before(() => {
		cy.createUser(user)
		cy.createUser(owner)
	})

	beforeEach(() => {
		cy.login(user)
		cy.createExampleBoard({ user, board: sampleBoard(sourceTitle) }).then((board) => {
			sourceBoard = board
		})
		cy.createExampleBoard({ user, board: { ...sampleBoard(targetTitle), stacks: [{ title: 'Target list', cards: [] }, { title: 'Another list', cards: [] }] } })
			.then((board) => { targetBoard = board })
		cy.then(() => {
			cy.visit(`/apps/deck/board/${sourceBoard.id}`)
		})
		cy.get('.board .card').contains('Hello world').should('be.visible')
	})

	afterEach(() => {
		cy.login(user)
		for (const board of [sourceBoard, targetBoard]) {
			cy.request({
				method: 'DELETE',
				url: `${Cypress.expose('baseUrl')}/index.php/apps/deck/api/v1.0/boards/${board.id}`,
				auth: { username: user.userId, password: user.password },
			})
		}
	})

	it('preselects the destination and first list and moves only after confirmation', () => {
		cy.intercept('PUT', '**/ocs/v2.php/apps/deck/api/v1.0/cards/*').as('moveCard')
		dropCard(targetTitle)
		cy.get('[role="dialog"]').should('be.visible')
		cy.get('[data-cy="select-board"]').should('contain', targetTitle)
		cy.get('[data-cy="select-stack"]').should('contain', 'Target list')
		cy.contains('button', 'Move card').should('be.enabled')
		cy.location('pathname').should('contain', `/board/${sourceBoard.id}`)
		cy.get('.board .card').contains('Hello world').should('be.visible')
		cy.contains('button', 'Move card').click()
		cy.wait('@moveCard').its('response.statusCode').should('equal', 200)
		cy.get('[role="dialog"]').should('not.exist')
		cy.get('.board .card').should('not.exist')
		cy.reload()
		cy.get('.board-title').should('contain', sourceTitle)
		cy.get('.board .card').should('not.exist')
		cy.visit(`/apps/deck/board/${targetBoard.id}`)
		cy.get('[data-cy-stack="Target list"]').contains('Hello world').should('be.visible')
		cy.reload()
		cy.get('[data-cy-stack="Target list"]').contains('Hello world').should('be.visible')
	})

	it('allows choosing a different list before confirming the move', () => {
		dropCard(targetTitle)
		cy.get('[data-cy="select-stack"]').should('contain', 'Target list')
		cy.get('[data-cy="select-stack"] .vs__dropdown-toggle').click()
		cy.get('.vs__dropdown-menu').contains('Another list').click()
		cy.contains('button', 'Move card').click()
		cy.get('[role="dialog"]').should('not.exist')
		cy.get('.board .card').should('not.exist')
		cy.visit(`/apps/deck/board/${targetBoard.id}`)
		cy.get('[data-cy-stack="Another list"]').contains('Hello world').should('be.visible')
		cy.get('[data-cy-stack="Target list"] .card').should('not.exist')
	})

	it('keeps the card on the source board when the dialog is cancelled', () => {
		dropCard(targetTitle)
		cy.get('[data-cy="select-board"]').should('contain', targetTitle)
		cy.get('body').type('{esc}')
		cy.get('[role="dialog"]').should('not.exist')
		cy.get('.board .card').contains('Hello world').should('be.visible')
		cy.reload()
		cy.get('.board .card').contains('Hello world').should('be.visible')
		cy.visit(`/apps/deck/board/${targetBoard.id}`)
		cy.get('.board-title').should('contain', targetTitle)
		cy.get('.board .card').should('not.exist')
	})

	it('does not open a dialog when dropping onto the source board', () => {
		dropCard(sourceTitle, false)
		cy.get('[role="dialog"]').should('not.exist')
		cy.get('.board .card').contains('Hello world').should('be.visible')
	})

	it('still preselects the current board and list when opened from the card menu', () => {
		cy.get('.board .card .action-item__menutoggle').click()
		cy.contains('button', 'Move/copy card').click()
		cy.get('[data-cy="select-board"]').should('contain', sourceTitle)
		cy.get('[data-cy="select-stack"]').should('contain', 'TestList')
		cy.contains('button', 'Move card').should('be.enabled')
		cy.get('body').type('{esc}')
		cy.get('.board .card').contains('Hello world').should('be.visible')
	})

	it('does not accept a read-only destination', () => {
		cy.login(owner)
		cy.createExampleBoard({ user: owner, board: sampleBoard('Read-only destination') }).then((board) => {
			cy.request({
				method: 'POST',
				url: `${Cypress.expose('baseUrl')}/index.php/apps/deck/api/v1.0/boards/${board.id}/acl`,
				auth: { username: owner.userId, password: owner.password },
				body: { type: 0, participant: user.userId, permissionEdit: false, permissionShare: false, permissionManage: false },
			})
		})
		cy.login(user)
		cy.visit(`/apps/deck/board/${sourceBoard.id}`)
		cy.get('.board .card').contains('Hello world').should('be.visible')
		dropCard('Read-only destination', false)
		cy.get('[role="dialog"]').should('not.exist')
		cy.get('.board .card').contains('Hello world').should('be.visible')
	})
})
