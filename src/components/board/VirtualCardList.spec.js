/**
 * @jest-environment jsdom
 * @jest-environment-options {"customExportConditions":["node","node-addons"]}
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals'
import { mount } from '@vue/test-utils'
import { h, nextTick, reactive } from 'vue'
import { smoothDnD } from 'vue3-smooth-dnd'
import VirtualCardList from './VirtualCardList.vue'

const observers = new Set()
let root

class ResizeObserverMock {
	constructor(callback) {
		this.callback = callback
		this.elements = new Set()
		observers.add(this)
	}

	observe(element) {
		this.elements.add(element)
	}

	unobserve(element) {
		this.elements.delete(element)
	}

	disconnect() {
		observers.delete(this)
	}

	flush() {
		this.callback([...this.elements].map((target) => {
			const height = target.classList.contains('dnd-container')
				? 500
				: Number(target.querySelector('.card')?.dataset.height) || 100
			return {
				target,
				contentRect: { height, width: 300 },
				borderBoxSize: [{ blockSize: height, inlineSize: 300 }],
			}
		}))
	}
}

async function settle() {
	for (let pass = 0; pass < 4; pass++) {
		for (const observer of [...observers]) {
			observer.flush()
		}
		await nextTick()
		jest.advanceTimersByTime(20)
		await nextTick()
	}
}

async function renderLists(lists, props = {}) {
	const state = reactive({ lists, props })
	const drops = jest.fn()
	root = mount({
		render: () => h('div', state.lists.map((cards, stack) => h('section', { 'data-stack': stack }, [
			h(VirtualCardList, {
				cards,
				groupName: 'stack',
				...state.props,
				onDrop: (event) => drops(stack, event),
			}, {
				default: ({ card }) => h('article', { class: 'card', tabindex: 0, 'data-height': card.height || 100 }, [
					card.title,
					h('button', { class: 'dragDisabled' }, 'Actions'),
				]),
			}),
		]))),
	}, { attachTo: document.body })
	await settle()
	return { lists: root.findAllComponents(VirtualCardList), state, drops }
}

function mouse(target, type, x, y) {
	target.dispatchEvent(new MouseEvent(type, { bubbles: true, cancelable: true, button: 0, clientX: x, clientY: y }))
}

beforeEach(() => {
	jest.useFakeTimers()
	global.ResizeObserver = ResizeObserverMock
	global.OCP = { Accessibility: { disableKeyboardShortcuts: () => false } }
	HTMLElement.prototype.scrollTo = function({ top }) {
		this.scrollTop = top
		this.dispatchEvent(new Event('scroll'))
	}
	HTMLElement.prototype.scrollBy = function({ top = 0 }) {
		this.scrollTo({ top: this.scrollTop + top })
	}
	jest.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockImplementation(function() {
		return this.classList.contains('dnd-container') ? 500 : this.offsetHeight
	})
	jest.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockImplementation(function() {
		if (this.classList.contains('dnd-container')) {
			return 500
		}
		return parseFloat(this.style.height) || 100
	})
	jest.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(300)
	jest.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(300)
	jest.spyOn(HTMLElement.prototype, 'offsetTop', 'get').mockImplementation(function() {
		return parseFloat(this.style.top) || 0
	})
	jest.spyOn(HTMLElement.prototype, 'offsetLeft', 'get').mockReturnValue(0)
	jest.spyOn(HTMLElement.prototype, 'offsetParent', 'get').mockImplementation(function() {
		return this.parentElement
	})
	jest.spyOn(HTMLElement.prototype, 'scrollHeight', 'get').mockImplementation(function() {
		return parseFloat(this.firstElementChild?.style.height) || this.offsetHeight
	})
	jest.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function() {
		const stack = Number(this.closest('[data-stack]')?.dataset.stack || 0)
		const left = stack * 320
		const viewport = this.closest('.dnd-container')
		let top = 0
		if (viewport && this !== viewport) {
			top = (parseFloat(this.closest('[data-card-id]')?.style.top) || 0) - viewport.scrollTop
		}
		const height = this.classList.contains('smooth-dnd-container')
			? Math.max(500, parseFloat(this.style.height) || 0)
			: this.offsetHeight
		return { x: left, y: top, top, left, right: left + 300, bottom: top + height, width: 300, height }
	})
	jest.spyOn(HTMLElement.prototype, 'getClientRects').mockImplementation(function() {
		return [this.getBoundingClientRect()]
	})
	document.elementFromPoint = (x, y) => {
		const stack = document.querySelector(`[data-stack="${Math.floor(x / 320)}"]`)
		const viewport = stack?.querySelector('.dnd-container')
		if (!viewport || x % 320 > 300 || y < 0 || y > 500) {
			return document.body
		}
		return [...viewport.querySelectorAll('[data-card-id]')].find((element) => {
			const rect = element.getBoundingClientRect()
			return y >= rect.top && y < rect.bottom
		}) ?? viewport.firstElementChild
	}
})

afterEach(() => {
	root?.unmount()
	root = null
	observers.clear()
	delete global.ResizeObserver
	delete global.OCP
	delete HTMLElement.prototype.scrollTo
	delete HTMLElement.prototype.scrollBy
	delete document.elementFromPoint
	jest.restoreAllMocks()
	jest.clearAllTimers()
	jest.useRealTimers()
})

describe('virtual card lists', () => {
	const cards = Array.from({ length: 300 }, (_, id) => ({ id: id + 1, title: `Card ${id + 1}` }))

	it('keeps drag wrappers bounded while scrolling and retains the selected card', async () => {
		const { lists } = await renderLists([cards], { targetCardId: 1 })
		const list = lists[0]
		list.element.scrollTop = 15000
		await list.trigger('scroll')
		await settle()
		expect(list.find('[data-card-id="1"]').exists()).toBe(true)
		expect(list.findAll('[data-card-id]').length).toBeLessThan(25)
		expect(list.findAll('.card')).toHaveLength(list.findAll('[data-card-id]').length)
	})

	it('reveals an off-screen card and navigates beyond the mounted range', async () => {
		const { lists } = await renderLists([cards])
		const list = lists[0]
		await list.vm.revealCard(300, true)
		await settle()
		expect(document.activeElement.textContent).toContain('Card 300')
		expect(list.findAll('[data-card-id]').length).toBeLessThan(25)
	})

	it('continues tab navigation beyond the mounted range without skipping card controls', async () => {
		const { lists } = await renderLists([cards])
		const last = lists[0].findAll('.card').at(-1)
		const id = Number(last.element.closest('[data-card-id]').dataset.cardId)
		const withinCard = new KeyboardEvent('keydown', { code: 'Tab', bubbles: true, cancelable: true })
		last.element.dispatchEvent(withinCard)
		expect(withinCard.defaultPrevented).toBe(false)

		const nextCard = new KeyboardEvent('keydown', { code: 'Tab', bubbles: true, cancelable: true })
		last.find('button').element.dispatchEvent(nextCard)
		await settle()
		expect(nextCard.defaultPrevented).toBe(true)
		expect(document.activeElement.closest('[data-card-id]').dataset.cardId).toBe(String(id + 1))
	})

	it('does not scroll back to a selected card after another card is removed', async () => {
		const { lists, state } = await renderLists([cards])
		state.props.targetCardId = 300
		await nextTick()
		await settle()
		jest.advanceTimersByTime(200)
		await nextTick()
		lists[0].element.scrollTop = 0
		await lists[0].trigger('scroll')
		await settle()
		expect(lists[0].element.scrollTop).toBe(0)
		state.lists[0] = cards.slice(1)
		await settle()
		expect(lists[0].element.scrollTop).toBe(0)
	})

	it('moves a card into a scrolled column using the full list position', async () => {
		const target = Array.from({ length: 300 }, (_, id) => ({ id: id + 301, title: `Card ${id + 301}` }))
		const { lists, drops } = await renderLists([cards, target])
		mouse(lists[0].find('[data-card-id="1"] .card').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 60, 50)
		await settle()
		lists[1].element.scrollTop = 10000
		await lists[1].trigger('scroll')
		await settle()
		mouse(document, 'mousemove', 370, 150)
		await settle()
		expect(lists[1].find('[data-card-id="403"]').element.style.transform).toBe('translateY(100px)')
		mouse(document, 'mouseup', 370, 150)
		await settle()
		expect(drops).toHaveBeenCalledWith(1, expect.objectContaining({
			payload: expect.objectContaining({ id: 1 }),
			addedIndex: 102,
		}))
	})

	it('shifts cards around the insertion gap and keeps the gap stable under the pointer', async () => {
		const target = cards.slice(3, 6)
		const { lists, drops } = await renderLists([cards.slice(0, 3), target])
		mouse(lists[0].find('[data-card-id="1"] .card').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 60, 50)
		await settle()
		mouse(document, 'mousemove', 370, 130)
		await settle()
		expect(lists[0].find('[data-card-id="2"]').element.style.transform).toBe('translateY(-100px)')
		expect(lists[1].find('[data-card-id="4"]').element.style.transform).toBe('')
		expect(lists[1].find('[data-card-id="5"]').element.style.transform).toBe('translateY(100px)')

		mouse(document, 'mousemove', 370, 150)
		await settle()
		expect(lists[1].find('[data-card-id="5"]').element.style.transform).toBe('translateY(100px)')

		mouse(document, 'mousemove', 370, 250)
		await settle()
		expect(lists[1].find('[data-card-id="5"]').element.style.transform).toBe('')
		expect(lists[1].find('[data-card-id="6"]').element.style.transform).toBe('translateY(100px)')
		mouse(document, 'mouseup', 370, 250)
		await settle()
		expect(drops).toHaveBeenCalledWith(1, expect.objectContaining({ addedIndex: 2 }))
	})

	it('shifts cards down when moving a card upward within the same column', async () => {
		const { lists, drops } = await renderLists([cards.slice(0, 4)])
		mouse(lists[0].find('[data-card-id="3"] .card').element, 'mousedown', 50, 250)
		mouse(document, 'mousemove', 60, 250)
		await settle()
		mouse(document, 'mousemove', 50, 25)
		await settle()
		expect(lists[0].find('[data-card-id="1"]').element.style.transform).toBe('translateY(100px)')
		expect(lists[0].find('[data-card-id="2"]').element.style.transform).toBe('translateY(100px)')
		expect(lists[0].find('[data-card-id="4"]').element.style.transform).toBe('')
		mouse(document, 'mouseup', 50, 25)
		await settle()
		expect(drops).toHaveBeenCalledWith(0, expect.objectContaining({ addedIndex: 0 }))
	})

	it('preserves the source layout until cards of different heights are remeasured', async () => {
		const variableCards = [
			{ id: 1, height: 100 },
			{ id: 2, height: 120 },
			{ id: 3, height: 80 },
			{ id: 4, height: 100 },
		]
		const { lists, state } = await renderLists([variableCards, []])
		mouse(lists[0].find('[data-card-id="1"] .card').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 60, 50)
		await settle()
		mouse(document, 'mousemove', 370, 150)
		await settle()
		mouse(document, 'mouseup', 370, 150)
		await nextTick()
		state.lists[0] = variableCards.slice(1)
		state.lists[1] = variableCards.slice(0, 1)
		await nextTick()
		await nextTick()

		const next = lists[0].find('[data-card-id="3"]').element
		expect(next.style.top).toBe('100px')
		expect(next.style.transform).toBe('translateY(20px)')

		await settle()
		expect(next.style.top).toBe('120px')
		expect(next.style.transform).toBe('')
	})

	it('preserves the target layout until inserted cards are remeasured', async () => {
		const source = [{ id: 1, height: 100 }]
		const target = [
			{ id: 2, height: 120 },
			{ id: 3, height: 80 },
			{ id: 4, height: 100 },
		]
		const { lists, state } = await renderLists([source, target])
		mouse(lists[0].find('[data-card-id="1"] .card').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 60, 50)
		await settle()
		mouse(document, 'mousemove', 370, 130)
		await settle()
		mouse(document, 'mouseup', 370, 130)
		await nextTick()
		state.lists[0] = []
		state.lists[1] = [target[0], source[0], target[1], target[2]]
		await nextTick()
		await nextTick()

		const next = lists[1].find('[data-card-id="3"]').element
		expect(next.style.top).toBe('200px')
		expect(next.style.transform).toBe('translateY(20px)')
		await settle()
		expect(next.style.top).toBe('220px')
		expect(next.style.transform).toBe('')
	})

	it('finishes a card shift smoothly when the card is dropped mid-animation', async () => {
		const variableCards = [
			{ id: 1, height: 100 },
			{ id: 2, height: 120 },
			{ id: 3, height: 80 },
			{ id: 4, height: 100 },
		]
		const { lists, state } = await renderLists([variableCards, []])
		mouse(lists[0].find('[data-card-id="1"] .card').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 60, 50)
		await settle()
		mouse(document, 'mousemove', 370, 150)
		await settle()
		const next = lists[0].find('[data-card-id="3"]').element
		const virtualList = lists[0].vm.$refs.list
		const top = lists[0].element.getBoundingClientRect().top - virtualList.scrollOffset
			+ virtualList.getItemOffset(2) - virtualList.getItemSize(0) + 40
		next.getBoundingClientRect = () => ({
			x: 0,
			y: top,
			top,
			left: 0,
			right: 300,
			bottom: top + 80,
			width: 300,
			height: 80,
		})
		mouse(document, 'mouseup', 370, 150)
		await nextTick()
		state.lists[0] = variableCards.slice(1)
		state.lists[1] = variableCards.slice(0, 1)
		await nextTick()
		await nextTick()

		const content = next.querySelector('.virtual-card-content')
		expect(content.style.transform).toBe('translateY(40px)')
		jest.advanceTimersByTime(40)
		await nextTick()
		expect(content.style.transform).toBe('')
		expect(lists[0].classes()).toContain('dnd-container--settling')
		jest.advanceTimersByTime(250)
		await nextTick()
		expect(lists[0].classes()).not.toContain('dnd-container--settling')
	})

	it('preserves the preview when cards are reordered within a column', async () => {
		const variableCards = [
			{ id: 1, height: 100 },
			{ id: 2, height: 120 },
			{ id: 3, height: 80 },
			{ id: 4, height: 100 },
		]
		const { lists, state } = await renderLists([variableCards])
		mouse(lists[0].find('[data-card-id="1"] .card').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 60, 50)
		await settle()
		mouse(document, 'mousemove', 50, 280)
		await settle()
		mouse(document, 'mouseup', 50, 280)
		await nextTick()
		state.lists[0] = [variableCards[1], variableCards[2], variableCards[0], variableCards[3]]
		await nextTick()
		await nextTick()

		const next = lists[0].find('[data-card-id="3"]').element
		expect(next.style.top).toBe('100px')
		expect(next.style.transform).toBe('translateY(20px)')
		await settle()
		expect(next.style.top).toBe('120px')
		expect(next.style.transform).toBe('')
	})

	it('does not include the source column bottom padding in the drop gap', async () => {
		const { lists, drops } = await renderLists([cards.slice(0, 3), cards.slice(3, 6)])
		const last = lists[0].find('[data-card-id="3"]')
		last.find('.virtual-card-content').element.style.paddingBottom = '12px'
		mouse(last.find('.card').element, 'mousedown', 50, 250)
		mouse(document, 'mousemove', 60, 250)
		await settle()
		mouse(document, 'mousemove', 370, 130)
		await settle()
		expect(lists[1].find('[data-card-id="5"]').element.style.transform).toBe('translateY(88px)')
		mouse(document, 'mouseup', 370, 130)
		await settle()
		expect(drops).toHaveBeenCalledWith(1, expect.objectContaining({ addedIndex: 1 }))
	})

	it('keeps space for a drop after the last card in another column', async () => {
		const { lists, drops } = await renderLists([cards.slice(0, 3), cards.slice(3, 6)])
		mouse(lists[0].find('[data-card-id="1"] .card').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 60, 50)
		await settle()
		mouse(document, 'mousemove', 370, 450)
		await settle()
		expect(lists[1].classes()).toContain('dnd-container--expanded')
		expect(lists[1].element.style.getPropertyValue('--drag-content-height')).toBe('300px')
		expect(lists[1].element.style.getPropertyValue('--drag-gap-height')).toBe('100px')
		mouse(document, 'mousemove', 370, 350)
		await settle()
		mouse(document, 'mouseup', 370, 350)
		await settle()
		expect(drops).toHaveBeenCalledWith(1, expect.objectContaining({ addedIndex: 3 }))
	})

	it('keeps the dragged source mounted and moves it within a scrolled column', async () => {
		const { lists, drops } = await renderLists([cards])
		const list = lists[0]
		mouse(list.find('[data-card-id="1"] .card').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 60, 50)
		await settle()
		list.element.scrollTop = 10000
		await list.trigger('scroll')
		await settle()
		expect(list.find('[data-card-id="1"]').exists()).toBe(true)
		expect(list.findAll('[data-card-id]').length).toBeLessThan(25)
		mouse(document, 'mousemove', 50, 150)
		await settle()
		mouse(document, 'mouseup', 50, 150)
		await settle()
		expect(drops).toHaveBeenCalledWith(0, expect.objectContaining({
			payload: expect.objectContaining({ id: 1 }),
			addedIndex: 100,
		}))
	})

	it('accepts a card in an empty column', async () => {
		const { lists, drops } = await renderLists([cards.slice(0, 3), []])
		mouse(lists[0].find('[data-card-id="1"] .card').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 60, 50)
		await settle()
		mouse(document, 'mousemove', 370, 150)
		await settle()
		mouse(document, 'mouseup', 370, 150)
		await settle()
		expect(drops).toHaveBeenCalledWith(1, expect.objectContaining({
			payload: expect.objectContaining({ id: 1 }),
			addedIndex: 0,
		}))
	})

	it('uses the correct payload when the source starts in a scrolled column', async () => {
		const { lists, drops } = await renderLists([cards, []])
		lists[0].element.scrollTop = 10000
		await lists[0].trigger('scroll')
		await settle()
		mouse(lists[0].find('[data-card-id="102"] .card').element, 'mousedown', 50, 150)
		mouse(document, 'mousemove', 60, 150)
		await settle()
		mouse(document, 'mousemove', 370, 150)
		await settle()
		mouse(document, 'mouseup', 370, 150)
		await settle()
		expect(drops).toHaveBeenCalledWith(1, expect.objectContaining({
			payload: expect.objectContaining({ id: 102 }),
			addedIndex: 0,
		}))
	})

	it('does not start a drag from an excluded card control', async () => {
		const { lists, drops } = await renderLists([cards.slice(0, 3), []], { nonDragAreaSelector: '.dragDisabled' })
		mouse(lists[0].find('[data-card-id="1"] button').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 370, 150)
		await settle()
		mouse(document, 'mouseup', 370, 150)
		await settle()
		expect(drops).not.toHaveBeenCalled()
	})

	it('drops in the column under the pointer even when the drag ghost overlaps another column', async () => {
		const { lists, drops } = await renderLists([cards.slice(0, 3), []])
		mouse(lists[0].find('[data-card-id="1"] .card').element, 'mousedown', 10, 50)
		mouse(document, 'mousemove', 20, 50)
		await settle()
		mouse(document, 'mousemove', 290, 150)
		await settle()
		mouse(document, 'mouseup', 290, 150)
		await settle()
		expect(drops).toHaveBeenCalledTimes(1)
		expect(drops).toHaveBeenCalledWith(0, expect.objectContaining({
			payload: expect.objectContaining({ id: 1 }),
		}))
	})

	it('does not save a drag canceled outside the columns', async () => {
		const { lists, drops } = await renderLists([cards.slice(0, 3), []])
		mouse(lists[0].find('[data-card-id="1"] .card').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 60, 50)
		await settle()
		mouse(document, 'mousemove', 900, 150)
		await settle()
		mouse(document, 'mouseup', 900, 150)
		await settle()
		expect(drops).not.toHaveBeenCalled()
	})

	it('does not save a canceled drag', async () => {
		const { lists, drops } = await renderLists([cards.slice(0, 3), []])
		mouse(lists[0].find('[data-card-id="1"] .card').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 60, 50)
		await settle()
		mouse(document, 'mousemove', 370, 150)
		await settle()
		smoothDnD.cancelDrag()
		jest.advanceTimersByTime(500)
		await settle()
		expect(drops).not.toHaveBeenCalled()
	})

	it('cancels a drag when card data changes', async () => {
		const { lists, state, drops } = await renderLists([cards.slice(0, 3), []])
		mouse(lists[0].find('[data-card-id="1"] .card').element, 'mousedown', 50, 50)
		mouse(document, 'mousemove', 60, 50)
		await settle()
		state.lists[0] = cards.slice(1, 3)
		await nextTick()
		jest.advanceTimersByTime(500)
		await settle()
		mouse(document, 'mouseup', 370, 150)
		await settle()
		expect(drops).not.toHaveBeenCalled()
	})
})
