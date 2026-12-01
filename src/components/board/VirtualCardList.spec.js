/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, jest } from '@jest/globals'
import { renderToString } from '@vue/server-renderer'
import { createSSRApp, h } from 'vue'
import VirtualCardList from './VirtualCardList.vue'
import { cardOffsets } from '../../helpers/virtualCards.js'

jest.mock('vue3-smooth-dnd', () => {
	const { h } = jest.requireActual('vue')
	const wrapper = {
		render() {
			return h('div', this.$slots.default?.())
		},
	}
	return { Container: wrapper, Draggable: wrapper }
})

const cards = Array.from({ length: 300 }, (_, id) => ({ id: id + 1, title: `Card ${id + 1}` }))

async function renderedIds(state = {}, props = {}) {
	const component = { extends: VirtualCardList, data: () => state }
	const html = await renderToString(createSSRApp({
		render: () => h(component, { cards, ...props }, {
			default: ({ card }) => h('article', { 'data-mounted-id': card.id }, card.title),
		}),
	}))
	return [...html.matchAll(/data-mounted-id="(\d+)"/g)].map((match) => Number(match[1]))
}

describe('virtual card content', () => {
	it('unmounts offscreen card slots throughout a full-column scroll', async () => {
		for (const scrollTop of [0, 1000, 15000, 30000, 50800]) {
			const ids = await renderedIds({ scrollTop })
			expect(ids.length).toBeGreaterThan(0)
			expect(ids.length).toBeLessThanOrEqual(11)
			if (scrollTop > 1000) {
				expect(ids).not.toContain(1)
			}
		}
		expect(await renderedIds({ scrollTop: 50800 })).toContain(300)
	})

	it('uses measured variable heights instead of fixed-height rows', async () => {
		const ids = await renderedIds({ heights: { 1: 2000 } })
		expect(ids).toEqual([1])
	})

	it('retains the selected card so scrolling past it does not remount and auto-scroll it', async () => {
		const ids = await renderedIds({ scrollTop: 30000 }, { targetCardId: 1 })
		expect(ids).toContain(1)
		expect(ids.length).toBeLessThanOrEqual(12)
	})

	it('keeps a focused editor and the dragged source mounted without growing the range', async () => {
		const ids = await renderedIds({ scrollTop: 30000, focusedId: 1, draggedId: 300 })
		expect(ids).toContain(1)
		expect(ids).toContain(300)
		expect(ids.length).toBeLessThanOrEqual(13)
	})

	it('pins the dragged source until drag end and forwards both lifecycle events', () => {
		const context = { draggedId: null, $emit: jest.fn() }
		const event = { isSource: true, payload: cards[299] }
		VirtualCardList.methods.dragStart.call(context, event)
		expect(context.draggedId).toBe(300)
		expect(context.$emit).toHaveBeenCalledWith('dragStart', event)
		VirtualCardList.methods.dragEnd.call(context, event)
		expect(context.draggedId).toBeNull()
		expect(context.$emit).toHaveBeenCalledWith('dragEnd', event)
	})
})

describe('offscreen card navigation', () => {
	it('reveals a target when loaded, but does not jump back to it after reordering', () => {
		const revealCard = jest.fn()
		const context = { targetCardId: 300, revealCard }
		VirtualCardList.watch.targetIndex.call(context, 299, -1)
		expect(revealCard).toHaveBeenCalledWith(300)
		revealCard.mockClear()
		VirtualCardList.watch.targetIndex.call(context, 298, 299)
		expect(revealCard).not.toHaveBeenCalled()
	})

	it('scrolls, mounts, and focuses an offscreen keyboard or search target', async () => {
		const focus = jest.fn()
		const viewport = { scrollTop: 0, clientHeight: 800 }
		const context = {
			cards,
			offsets: cardOffsets(cards, {}, 12),
			$refs: { container: { $el: viewport } },
			elements: new Map(),
			updateViewport: jest.fn(),
			$nextTick: async () => {
				context.elements.set(300, { querySelector: () => ({ focus }) })
			},
		}
		await VirtualCardList.methods.revealCard.call(context, 300, true)
		expect(viewport.scrollTop).toBe(299 * 172)
		expect(context.updateViewport).toHaveBeenCalled()
		expect(focus).toHaveBeenCalled()
	})

	it('does not scroll when the target already fits in the viewport', async () => {
		const viewport = { scrollTop: 0, clientHeight: 800 }
		await VirtualCardList.methods.revealCard.call({
			cards,
			offsets: cardOffsets(cards, {}, 12),
			$refs: { container: { $el: viewport } },
			updateViewport: jest.fn(),
			$nextTick: async () => {},
		}, 2)
		expect(viewport.scrollTop).toBe(0)
	})

	it('navigates beyond the mounted range and stops the DOM-only global shortcut', () => {
		const revealCard = jest.fn()
		const event = {
			code: 'ArrowDown',
			target: {
				classList: { contains: () => true },
				closest: () => ({ dataset: { cardId: '25' } }),
			},
			preventDefault: jest.fn(),
			stopPropagation: jest.fn(),
		}
		global.OCP = { Accessibility: { disableKeyboardShortcuts: () => false } }
		try {
			VirtualCardList.methods.navigate.call({ cards, revealCard }, event)
			expect(revealCard).toHaveBeenCalledWith(26, true)
			expect(event.stopPropagation).toHaveBeenCalled()
		} finally {
			delete global.OCP
		}
	})
})

describe('card height observation', () => {
	it('releases observers when a column is removed', () => {
		const disconnect = jest.fn()
		VirtualCardList.beforeUnmount.call({ observer: { disconnect } })
		expect(disconnect).toHaveBeenCalled()
	})

	it('measures resized cards and ignores removed elements and zero-height observations', () => {
		const element = { parentElement: { dataset: { cardId: '1' } } }
		const context = {
			heights: {},
			elements: new Map([[1, element]]),
			updateViewport: jest.fn(),
		}
		VirtualCardList.methods.measureCards.call(context, [
			{ target: element, borderBoxSize: [{ blockSize: 350 }] },
			{ target: { parentElement: { dataset: { cardId: '2' } } } },
		])
		expect(context.heights).toEqual({ 1: 350 })
		VirtualCardList.methods.measureCards.call(context, [
			{ target: element, borderBoxSize: [{ blockSize: 0 }] },
		])
		expect(context.heights).toEqual({ 1: 350 })
	})
})
