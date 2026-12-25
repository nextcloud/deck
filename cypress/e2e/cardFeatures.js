/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import moment from '@nextcloud/moment'
import { randUser } from '../utils/index.js'
import { sampleBoard } from '../utils/sampleBoard.js'

const user = randUser()
const boardData = sampleBoard()

const auth = {
	username: user.userId,
	password: user.password,
}

function useModal(useModal) {
	return cy.request({
		method: 'POST',
		url: `${Cypress.expose('baseUrl')}/ocs/v2.php/apps/deck/api/v1.0/config/cardDetailsInModal?format=json`,
		auth,
		body: { value: useModal },
	}).then((response) => {
		expect(response.status).to.eq(200)
	})
}

function addCardsAtTop(enabled) {
	return cy.request({
		method: 'POST',
		url: `${Cypress.expose('baseUrl')}/ocs/v2.php/apps/deck/api/v1.0/config/stackAddCardAtTop?format=json`,
		auth,
		body: { value: enabled },
	}).then((response) => {
		expect(response.status).to.eq(200)
	})
}

describe('Card', function() {
	let boardId
	before(function() {
		cy.createUser(user)
		cy.login(user)
		cy.createExampleBoard({
			user,
			board: boardData,
		}).then((board) => {
			boardId = board.id
		})
	})

	beforeEach(function() {
		cy.login(user)
	})

	it('Can add a card', function() {
		cy.visit(`/apps/deck/#/board/${boardId}`)
		const newCardTitle = 'Write some cypress tests'

		cy.getNavigationEntry(boardData.title)
			.first().click({ force: true })

		cy.get('.board .stack').eq(0).within(() => {
			cy.get('.card:contains("Hello world")').should('be.visible')

			cy.get('[data-cy="action:add-card"]')
				.first().click()

			cy.get('.stack__card-add form input#new-stack-input-main')
				.type(newCardTitle)
			cy.get('.stack__card-add form input[type=submit]')
				.first().click()
			cy.get(`.card:contains("${newCardTitle}")`).should('be.visible')
		})
	})

	describe('New card position', function() {
		afterEach(function() {
			addCardsAtTop(false)
		})

		it('Adds new cards to the configured side of the list', function() {
			const bottomCardTitle = 'Card added at bottom'
			const firstTopCardTitle = 'First card added at top'
			const secondTopCardTitle = 'Second card added at top'
			const finalBottomCardTitle = 'Card added at bottom again'

			addCardsAtTop(false)
			cy.intercept({ method: 'POST', url: '**/ocs/v2.php/apps/deck/api/v1.0/cards' }).as('createCard')
			cy.intercept({ method: 'PUT', url: '**/ocs/v2.php/apps/deck/api/v1.0/cards/*/reorder' }).as('reorderCard')
			cy.intercept({ method: 'POST', url: '**/ocs/v2.php/apps/deck/api/v1.0/config/stackAddCardAtTop' }).as('setCardPosition')
			cy.visit(`/apps/deck/#/board/${boardId}`)

			cy.get('.board .stack').eq(0).within(() => {
				cy.get('[data-cy="action:add-card"]').click()
				cy.get('.stack__card-add input[type="text"]').type(bottomCardTitle)
				cy.get('.stack__card-add input[type="submit"]').click()
				cy.wait('@createCard')
				cy.get('.card').last().should('contain', bottomCardTitle)
			})

			cy.get('[data-cy="navigation:settings"]').click()
			cy.get('[data-cy="setting:add-card-at-top"]').click({ force: true })
			cy.wait('@setCardPosition')
			cy.visit(`/apps/deck/#/board/${boardId}`)

			for (const title of [firstTopCardTitle, secondTopCardTitle]) {
				cy.get('.board .stack').eq(0).within(() => {
					cy.get('[data-cy="action:add-card"]').click()
					cy.get('.stack__card-add input[type="text"]').type(title)
					cy.get('.stack__card-add input[type="submit"]').click()
					cy.wait('@createCard')
				})
			}

			cy.get('.board .stack').eq(0).within(() => {
				cy.get('.card').eq(0).should('contain', secondTopCardTitle)
				cy.get('.card').eq(1).should('contain', firstTopCardTitle)
			})
			cy.get('@reorderCard.all').should('have.length', 0)

			cy.reload()
			cy.get('.board .stack').eq(0).within(() => {
				cy.get('.card').eq(0).should('contain', secondTopCardTitle)
				cy.get('.card').eq(1).should('contain', firstTopCardTitle)
			})

			cy.get('[data-cy="navigation:settings"]').click()
			cy.get('[data-cy="setting:add-card-at-top"]').click({ force: true })
			cy.wait('@setCardPosition')
			cy.visit(`/apps/deck/#/board/${boardId}`)
			cy.get('.board .stack').eq(0).within(() => {
				cy.get('[data-cy="action:add-card"]').click()
				cy.get('.stack__card-add input[type="text"]').type(finalBottomCardTitle)
				cy.get('.stack__card-add input[type="submit"]').click()
				cy.wait('@createCard')
				cy.get('.card').last().should('contain', finalBottomCardTitle)
			})
		})
	})

	it('Create card from overview', function() {
		cy.visit('/apps/deck/#/')
		const newCardTitle = 'Test create from overview'
		cy.intercept({ method: 'POST', url: '**/ocs/v2.php/apps/deck/api/v1.0/cards' }).as('save')
		cy.intercept({ method: 'GET', url: '**/apps/deck/boards/*' }).as('getBoard')

		cy.get('[data-cy="action:add-card"]')
			.first().click()

		// eslint-disable-next-line cypress/no-unnecessary-waiting -- somehow this avoids the electron crash
		cy.wait(2000)

		cy.get('.modal-mask.card-selector .card-title').should('be.visible').click()
		cy.get('.modal-mask.card-selector .card-title').type(newCardTitle)
		cy.get('.modal-mask.card-selector .multiselect-board').should('be.visible').click()
		cy.get('.vs__dropdown-menu [data-cy="board-select-title"]:contains("' + boardData.title + '")').should('be.visible').click()

		cy.wait('@getBoard', { timeout: 7000 })

		cy.get('.modal-mask.card-selector .multiselect-list').should('be.visible').click()
		cy.get('.vs__dropdown-menu span[title="TestList"]').should('be.visible').click()

		cy.get('.modal-mask.card-selector button.button-vue--primary').should('be.visible').click()
		cy.wait('@save', { timeout: 7000 })

		cy.reload()
		cy.visit(`/apps/deck/#/board/${boardId}`)
		cy.get('.board .stack').eq(0).within(() => {
			cy.get(`.card:contains("${newCardTitle}")`).should('be.visible')
		})
	})

	it('Card with link reference', () => {
		cy.visit(`/apps/deck/#/board/${boardId}`)
		const absoluteUrl = 'https://example.com'
		cy.get('.board .stack').eq(0).within(() => {
			cy.get('[data-cy="action:add-card"]')
				.first().click()

			cy.get('.stack__card-add form input#new-stack-input-main')
				.type(absoluteUrl)
			cy.get('.stack__card-add form input[type=submit]')
				.first().click()
			cy.get('.card:contains("Example Domain")')
				.should('be.visible')
				.click()
		})

		cy.get('.app-sidebar-header', { timeout: 10000 })
			.should('be.visible')
			.find('h2').contains('Example Domain').should('be.visible')
	})

	it('Rename card with link', () => {
		cy.visit(`/apps/deck/#/board/${boardId}`)
		const absoluteUrl = 'https://example.com'
		const plainTitle = 'New title'
		cy.get('.board .stack').eq(0).within(() => {
			cy.get('[data-cy="action:add-card"]')
				.first().click()

			cy.get('.stack__card-add form input#new-stack-input-main')
				.type(absoluteUrl)
			cy.get('.stack__card-add form input[type=submit]')
				.first().click()
			cy.get('.card:contains("Example Domain")')
				.should('be.visible')
		})

		// Rename link to plain title
		cy.get('.card:contains("Example Domain")')
			.last() // A duplicate card might be created in other test case, so we select the last one
			.find('.action-item__menutoggle')
			.click()
		cy.get('.v-popper__popper button:contains("Edit title")')
			.click()
		cy.get(`h4:contains("${absoluteUrl}") span[contenteditable="true"]`)
			.type(`{selectAll}${plainTitle}{enter}`)
		cy.get(`.card:contains("${plainTitle}")`)
			.should('be.visible')

		// Rename plain title to link
		cy.get('.card:contains("New title")')
			.find('.action-item__menutoggle')
			.click()
		cy.get('.v-popper__popper button:contains("Edit title")')
			.click()
		cy.get('h4:contains("New title") span[contenteditable="true"]')
			.type(`{selectAll}${absoluteUrl}{enter}`)
		cy.get('.board').click()
		cy.get('.card:contains("Example Domain")')
			.should('be.visible')
	})

	describe('Modal', () => {
		beforeEach(function() {
			cy.login(user)
			useModal(true).then(() => {
				cy.visit(`/apps/deck/#/board/${boardId}`)
			})
		})

		it('Can show card details modal', function() {
			cy.getNavigationEntry(boardData.title)
				.first().click({ force: true })

			cy.get('.board .stack').eq(0).within(() => {
				cy.get('.card:contains("Hello world")').should('be.visible').click()
			})

			cy.get('.modal__card').should('be.visible')
			cy.get('.app-sidebar-header__mainname').contains('Hello world')
		})

		it('Attachment from files app', () => {
			cy.get('.card:contains("Hello world")').should('be.visible').click()
			cy.get('.modal__card').should('be.visible')
			cy.get('#tab-button-attachments').click()
			cy.get('button.icon-upload').should('be.visible')
			cy.get('button.icon-folder').should('be.visible')
				.click()
			cy.get('.file-picker__main').should('be.visible')
			cy.get('.file-picker__main [data-filename="welcome.txt"]', { timeout: 30000 }).should('be.visible')
				.click()
			cy.get('.dialog__actions button.button-vue--primary').click()
			cy.get('.attachment-list .filename').contains('welcome')
			cy.get('.attachment-list .filename .extension').contains('txt')
		})

		it('Shows the modal with the editor', () => {
			cy.get('.card:contains("Hello world")').should('be.visible').click()
			cy.intercept({ method: 'POST', url: '**/apps/text/session/*/save' }).as('save')
			cy.get('.modal__card').should('be.visible')
			cy.get('.app-sidebar-header__mainname').contains('Hello world')
			cy.get('.modal__card .ProseMirror h1').contains('Hello world').should('be.visible')
			cy.get('.modal__card .ProseMirror h1').click()
			cy.get('.modal__card .ProseMirror h1')
				.type(' writing more text{enter}- List item{enter}with entries{enter}{enter}Paragraph')
			cy.wait('@save', { timeout: 7000 })

			cy.reload()
			cy.get('.modal__card').should('be.visible')

			// Scroll to the bottom to ensure all content is loaded and visible
			cy.get('.modal__card .app-sidebar-tabs, .modal__card .app-sidebar__tab--active').first().scrollTo('bottom', { ensureScrollable: false })
			cy.contains('.modal__card .ProseMirror p', 'Paragraph').scrollIntoView()
			cy.contains('.modal__card .ProseMirror p', 'Paragraph').should('be.visible')

			cy.get('.modal__card .ProseMirror h1').contains('Hello world writing more text').should('be.visible')
			cy.get('.modal__card .ProseMirror li').eq(0).contains('List item').should('be.visible')
			cy.get('.modal__card .ProseMirror li').eq(1).contains('with entries').should('be.visible')
		})

		it('Smart picker', () => {
			const newCardTitle = 'Test smart picker'
			cy.intercept({ method: 'POST', url: '**/ocs/v2.php/apps/deck/api/v1.0/cards' }).as('save')
			cy.intercept({ method: 'GET', url: '**/apps/deck/boards/*' }).as('getBoard')
			cy.get('.card:contains("Hello world")').should('be.visible').click()
			cy.get('.modal__card').should('be.visible')
			cy.get('.modal__card .ProseMirror h1').click()
			cy.get('.modal__card .ProseMirror h1').type('{enter}/create')
			cy.get('.suggestion-list__item.is-selected').should('be.visible').contains('Create a new deck card')
			cy.get('.suggestion-list__item.is-selected .link-picker__item').click()
			cy.get('.reference-picker-modal--content .reference-picker').should('be.visible')
			cy.get('.reference-picker-modal--content .reference-picker').contains('Create a new card')
			cy.get('.reference-picker-modal--content .reference-picker .card-title').should('be.visible').click()
			cy.get('.reference-picker-modal--content .reference-picker .card-title').type(newCardTitle)
			cy.get('.reference-picker-modal--content .reference-picker .multiselect-board').should('be.visible').contains(boardData.title)
			cy.get('.reference-picker-modal--content .reference-picker .multiselect-list').should('be.visible').contains(boardData.stacks[0].title)
			cy.get('.reference-picker-modal--content .reference-picker button.button-vue--primary').should('be.visible').click()
			cy.wait('@save', { timeout: 7000 })
			cy.get('.modal__card .ProseMirror').contains('/index.php/apps/deck/card/').should('have.length', 1)

			cy.visit(`/apps/deck/board/${boardId}`)
			cy.reload()
			cy.get('.board .stack').eq(0).within(() => {
				cy.get(`.card:contains("${newCardTitle}")`).scrollIntoView({ block: 'center' })
				cy.get(`.card:contains("${newCardTitle}")`).should('be.visible')
			})
		})
	})

	describe('Sidebar', () => {
		beforeEach(function() {
			cy.login(user)
			useModal(false).then(() => {
				cy.visit(`/apps/deck/#/board/${boardId}`)
			})
		})

		it('Show the sidebar', () => {
			cy.get('.card:contains("Hello world")').should('be.visible').click()
			cy.get('#app-sidebar-vue')
				.find('.ProseMirror h1').contains('Hello world writing more text').should('be.visible')
		})

		it('Shows the card title in the page title', () => {
			cy.title().should('match', new RegExp(`^${boardData.title} - Deck - `))
			cy.get('.card:contains("Hello world")').should('be.visible').click()
			cy.title().should('match', new RegExp(`^Hello world - ${boardData.title} - Deck - `))
			cy.go('back')
			cy.title().should('match', new RegExp(`^${boardData.title} - Deck - `))
		})

		it('Set a due date', function() {
			const newCardTitle = 'Card with a due date'

			cy.get('[data-cy="action:add-card"]')
				.first().click()
			cy.get('.stack__card-add form input#new-stack-input-main')
				.type(newCardTitle)
			cy.get('.stack__card-add form input[type=submit]')
				.first().click()
			cy.get(`.card:contains("${newCardTitle}")`).should('be.visible')

			cy.get('.card:contains("Card with a due date")').should('be.visible').click()

			const now = new Date().setHours(11, 0, 0, 0)
			cy.clock(now)
			cy.get('#app-sidebar-vue [data-cy-due-date-actions]').should('be.visible').click()
			cy.tick(1_000)
			// Set a due date through shortcut
			cy.get('[data-cy-due-date-shortcut="tomorrow"] button').should('be.visible').click()

			const tomorrow = moment().add(1, 'days').hour(8).minutes(0).seconds(0)
			cy.get('#card-duedate-picker').should('have.value', tomorrow.format('YYYY-MM-DDTHH:mm'))

			cy.get(`.card:contains("${newCardTitle}")`).find('[data-due-state="Now"]').should('be.visible').should('contain', '21 hr.')

			// Remove the due date again
			cy.get('#app-sidebar-vue [data-cy-due-date-actions]').should('be.visible').click()
			// tick needed to show the popover menu
			cy.tick(1_000)
			cy.get('[data-cy-due-date-remove] button').should('be.visible').click()

			cy.get(`.card:contains("${newCardTitle}")`).find('[data-due-state]').should('not.exist')
		})

		describe('Choose a due date', () => {
			const now = new Date().setHours(11, 0, 0, 0)
			const tomorrow = moment(now).add(1, 'days').hour(8).minutes(0)

			function createCardAndChooseDate(title) {
				cy.get('[data-cy="action:add-card"]')
					.first().click()
				cy.get('.stack__card-add form input#new-stack-input-main')
					.type(title)
				cy.get('.stack__card-add form input[type=submit]')
					.first().click()
				cy.get(`.card:contains("${title}")`).should('be.visible').click()

				cy.clock(now)
				cy.get('#app-sidebar-vue [data-cy-due-date-actions]').should('be.visible').click()
				// tick needed to show the popover menu
				cy.tick(1_000)
				cy.get('[data-cy-due-date-pick] button').should('be.visible').click()
			}

			it('Opens the date picker', function() {
				cy.window().then((win) => {
					cy.stub(win.HTMLInputElement.prototype, 'showPicker').as('showPicker')
				})

				createCardAndChooseDate('Card with a chosen due date')

				cy.get('@showPicker').should('have.been.calledOnce')
					.its('firstCall.thisValue.id').should('equal', 'card-duedate-picker')
				cy.get('#card-duedate-picker').should('have.value', tomorrow.format('YYYY-MM-DDTHH:mm'))
			})

			it('Focuses the date input when the picker cannot be opened', function() {
				cy.window().then((win) => {
					cy.stub(win.HTMLInputElement.prototype, 'showPicker')
						.throws(new win.DOMException('Not allowed', 'NotAllowedError'))
				})

				createCardAndChooseDate('Card with a focused due date')

				cy.focused().should('have.id', 'card-duedate-picker')
				cy.get('#card-duedate-picker').should('have.value', tomorrow.format('YYYY-MM-DDTHH:mm'))
			})
		})

		it('Add a label', function() {
			const newCardTitle = 'Card with labels'

			cy.get('[data-cy="action:add-card"]')
				.first().click()
			cy.get('.stack__card-add form input#new-stack-input-main')
				.type(newCardTitle)
			cy.get('.stack__card-add form input[type=submit]')
				.first().click()
			cy.get(`.card:contains("${newCardTitle}")`).should('be.visible').click()

			// eslint-disable-next-line cypress/no-unnecessary-waiting -- ensure the events are bound
			cy.wait(1000)

			cy.get('#app-sidebar-vue [data-test="tag-selector"]  .vs__dropdown-toggle').should('be.visible').click()
			cy.get('.vs__dropdown-menu .tag:contains("Action needed")').should('be.visible').click()
			cy.get('.vs__dropdown-menu .tag:contains("Later")').should('be.visible').click()

			cy.get('.vs__selected .tag:contains("Action needed")').should('be.visible')
			cy.get('.vs__selected .tag:contains("Later")').should('be.visible')
			cy.get('.vs__selected .tag:contains("Action needed")')
				.parent().find('button').click()

			cy.get(`.card:contains("${newCardTitle}")`).scrollIntoView({ block: 'center' })
			cy.get(`.card:contains("${newCardTitle}")`)
				.find('.labels li:contains("Later")')
				.should('be.visible')
			cy.get(`.card:contains("${newCardTitle}")`).find('.labels li:contains("Action needed")')
				.should('not.exist')
		})
	})
})
