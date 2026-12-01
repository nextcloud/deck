<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<Container
		ref="container"
		class="dnd-container"
		v-bind="$attrs"
		:getChildPayload="(index) => cards[index]"
		@scroll.passive="updateViewport"
		@keydown="navigate"
		@dragStart="dragStart"
		@dragEnd="dragEnd">
		<!-- Keep drag targets stable; only their contents are virtualized. -->
		<Draggable v-for="(card, index) in cards" :key="card.id" :data-card-id="card.id">
			<div
				v-if="isMounted(card.id, index)"
				:ref="(element) => observeCard(card.id, element)"
				@focusin="focusedId = card.id">
				<slot :card="card" />
			</div>
			<div
				v-else
				class="card-placeholder"
				tabindex="0"
				:aria-label="card.title"
				:style="{ height: `${heights[card.id] ?? estimatedHeight}px` }"
				@focus="revealCard(card.id, true)" />
		</Draggable>
	</Container>
</template>

<script>
import { markRaw } from 'vue'
import { Container, Draggable } from 'vue3-smooth-dnd'
import { cardOffsets, ESTIMATED_CARD_HEIGHT, visibleCardRange } from '../../helpers/virtualCards.js'

export default {
	name: 'VirtualCardList',
	components: { Container, Draggable },
	inheritAttrs: false,
	props: {
		cards: { type: Array, required: true },
		targetCardId: { type: Number, default: null },
		keyboardLocked: { type: Boolean, default: false },
	},

	emits: ['dragStart', 'dragEnd'],

	data() {
		return {
			scrollTop: 0,
			viewportHeight: 800,
			gap: 12,
			heights: {},
			estimatedHeight: ESTIMATED_CARD_HEIGHT,
			focusedId: null,
			draggedId: null,
			elements: markRaw(new Map()),
			observer: null,
		}
	},

	computed: {
		offsets() {
			return cardOffsets(this.cards, this.heights, this.gap)
		},

		range() {
			return visibleCardRange(this.offsets, this.scrollTop, this.viewportHeight)
		},

		targetIndex() {
			return this.cards.findIndex((card) => card.id === this.targetCardId)
		},
	},

	watch: {
		targetCardId() {
			this.revealCard(this.targetCardId)
		},

		targetIndex(index, previous) {
			if (previous === -1 && index !== -1) {
				this.revealCard(this.targetCardId)
			}
		},

		cards() {
			this.$nextTick(this.updateViewport)
		},
	},

	mounted() {
		const container = this.$refs.container.$el
		const style = getComputedStyle(container)
		this.gap = parseFloat(style.rowGap) || 0
		this.observer = markRaw(new ResizeObserver(this.measureCards))
		this.observer.observe(container)
		for (const element of this.elements.values()) {
			this.observer.observe(element)
		}
		this.updateViewport()
		this.revealCard(this.targetCardId)
	},

	beforeUnmount() {
		this.observer?.disconnect()
	},

	methods: {
		isMounted(id, index) {
			return (index >= this.range.start && index < this.range.end)
				|| id === this.focusedId || id === this.draggedId || id === this.targetCardId
		},

		updateViewport() {
			const element = this.$refs.container?.$el
			if (!element) {
				return
			}
			this.scrollTop = element.scrollTop
			this.viewportHeight = element.clientHeight
		},

		observeCard(id, element) {
			const previous = this.elements.get(id)
			if (previous === element) {
				return
			}
			if (previous) {
				this.observer?.unobserve(previous)
				this.elements.delete(id)
			}
			if (element) {
				this.elements.set(id, element)
				this.observer?.observe(element)
			}
		},

		measureCards(entries) {
			for (const entry of entries) {
				const id = Number(entry.target.parentElement?.dataset.cardId)
				if (this.elements.get(id) !== entry.target) {
					continue
				}
				const height = entry.borderBoxSize?.[0]?.blockSize ?? entry.target.getBoundingClientRect().height
				if (height > 0) {
					this.heights[id] = height
				}
			}
			this.updateViewport()
		},

		async revealCard(id, focus = false) {
			const index = this.cards.findIndex((card) => card.id === id)
			if (index === -1) {
				return
			}
			const container = this.$refs.container?.$el
			if (!container) {
				return
			}
			const top = this.offsets[index]
			const bottom = this.offsets[index + 1]
			if (top < container.scrollTop || bottom > container.scrollTop + container.clientHeight) {
				container.scrollTop = top
			}
			this.updateViewport()
			await this.$nextTick()
			if (focus) {
				this.elements.get(id)?.querySelector('.card')?.focus()
			}
		},

		navigate(event) {
			if (this.keyboardLocked || OCP.Accessibility.disableKeyboardShortcuts()
				|| event.shiftKey || event.ctrlKey || event.altKey || event.metaKey
				|| !['ArrowUp', 'ArrowDown'].includes(event.code)
				|| !event.target.classList.contains('card')) {
				return
			}
			event.preventDefault()
			event.stopPropagation()
			const id = Number(event.target.closest('[data-card-id]').dataset.cardId)
			const index = this.cards.findIndex((card) => card.id === id)
			const next = this.cards[index + (event.code === 'ArrowDown' ? 1 : -1)]
			if (next) {
				this.revealCard(next.id, true)
			}
		},

		dragStart(event) {
			this.draggedId = event.isSource ? event.payload.id : null
			this.$emit('dragStart', event)
		},

		dragEnd(event) {
			this.draggedId = null
			this.$emit('dragEnd', event)
		},
	},
}
</script>

<style scoped>
.card-placeholder {
	pointer-events: none;
}
</style>
