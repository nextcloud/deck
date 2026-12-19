<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<VList
		ref="list"
		class="dnd-container"
		:class="{
			'dnd-container--dragging': dragging,
			'dnd-container--settling': settling,
			'dnd-container--drop-empty': overList && !cards.length,
			'dnd-container--expanded': overList && sourceIndex === -1,
		}"
		:style="{ '--drag-gap-height': `${dragHeight}px`, '--drag-content-height': `${dragContentHeight}px` }"
		v-bind="$attrs"
		:data="cards"
		:bufferSize="400 + dragHeight"
		:keepMounted="keptIndexes"
		:itemProps="itemProps"
		@scroll="onListChange"
		@resize="onResize"
		@focusin="onFocus"
		@keydown="navigate">
		<template #default="{ item: card, index }">
			<div
				:key="card.id"
				class="virtual-card-content"
				:class="{ 'virtual-card-content--last': index === cards.length - 1 }"
				:style="{ transform: settleOffsets?.has(card.id) ? `translateY(${settleOffsets.get(card.id)}px)` : undefined }">
				<slot :card="card" />
			</div>
		</template>
	</VList>
</template>

<script>
import { VList } from 'virtua/vue'
import { markRaw } from 'vue'
import { smoothDnD } from 'vue3-smooth-dnd'

export default {
	name: 'VirtualCardList',
	components: { VList },
	inheritAttrs: false,
	props: {
		cards: { type: Array, required: true },
		targetCardId: { type: Number, default: null },
		keyboardLocked: { type: Boolean, default: false },
		groupName: { type: String, default: null },
		dragHandleSelector: { type: String, default: null },
		nonDragAreaSelector: { type: String, default: null },
		shouldAcceptDrop: { type: Function, default: null },
	},

	emits: ['dragStart', 'dragEnd', 'drop'],

	data() {
		return {
			focusedId: null,
			draggedId: null,
			activeDragId: null,
			dragHeight: 0,
			dragContentHeight: 0,
			dragging: false,
			pointer: null,
			dropIndex: null,
			overList: false,
			released: false,
			pendingOffsets: null,
			preservedOffsets: null,
			settleOffsets: null,
			settling: false,
			settleFrame: null,
			settleTimer: null,
			pendingOffsetsTimer: null,
			preservedOffsetsTimer: null,
			dnd: null,
		}
	},

	computed: {
		keptIndexes() {
			const ids = [this.focusedId, this.draggedId, this.targetCardId]
			return this.cards.flatMap((card, index) => ids.includes(card.id) ? [index] : [])
		},

		targetIndex() {
			return this.cards.findIndex((card) => card.id === this.targetCardId)
		},

		sourceIndex() {
			return this.cards.findIndex((card) => card.id === this.activeDragId)
		},

		cardIds() {
			return this.cards.map((card) => card.id)
		},

		dndOptions() {
			return {
				// Sortable indexes are based on the children present when the drag starts.
				behaviour: 'drop-zone',
				groupName: this.groupName,
				dragHandleSelector: this.dragHandleSelector,
				nonDragAreaSelector: this.nonDragAreaSelector,
				shouldAcceptDrop: this.shouldAcceptDrop,
				shouldAnimateDrop: () => false,
				getChildPayload: this.getChildPayload,
				onDragStart: this.dragStart,
				onDragEnd: this.dragEnd,
			}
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
			if (this.dragging) {
				smoothDnD.cancelDrag()
			}
		},

		cardIds() {
			if (this.pendingOffsets) {
				const { positions, animation } = this.pendingOffsets
				this.preservedOffsets = positions
				this.pendingOffsets = null
				clearTimeout(this.pendingOffsetsTimer)
				clearTimeout(this.preservedOffsetsTimer)
				this.preservedOffsetsTimer = setTimeout(() => {
					this.preservedOffsets = null
				}, 500)
				if (animation.size) {
					this.settleOffsets = animation
					this.$nextTick(() => {
						if (this.settleOffsets !== animation) {
							return
						}
						// Paint the current positions before transitioning to the final ones.
						this.settleFrame = requestAnimationFrame(() => {
							this.settleFrame = requestAnimationFrame(() => {
								this.settling = true
								this.settleOffsets = null
								this.settleTimer = setTimeout(() => {
									this.settling = false
								}, 250)
							})
						})
					})
				}
			} else if (this.preservedOffsets || this.settleOffsets || this.settling) {
				this.preservedOffsets = null
				this.stopSettling()
				clearTimeout(this.preservedOffsetsTimer)
			}
		},

		dndOptions(options) {
			this.dnd?.setOptions(options, false)
		},
	},

	mounted() {
		// Virtua owns the direct children that smooth-dnd uses as drag sources.
		this.dnd = markRaw(smoothDnD(this.$refs.list.$el.firstElementChild, this.dndOptions))
		this.revealCard(this.targetCardId)
	},

	beforeUnmount() {
		this.stopTracking()
		clearTimeout(this.pendingOffsetsTimer)
		clearTimeout(this.preservedOffsetsTimer)
		this.stopSettling()
		this.dnd?.dispose()
	},

	methods: {
		cardShift(index) {
			let shift = 0
			if (this.dragging && index !== this.sourceIndex) {
				const afterSource = this.sourceIndex !== -1 && index > this.sourceIndex
				const visibleIndex = index - (afterSource ? 1 : 0)
				shift = afterSource ? -this.sourceSize() : 0
				if (this.overList && this.dropIndex !== null && visibleIndex >= this.dropIndex) {
					shift += this.dragHeight
				}
			}
			return shift
		},

		itemProps({ item, index }) {
			let shift = this.cardShift(index)
			const preserved = this.preservedOffsets?.get(item.id)
			if (!this.dragging && preserved !== undefined) {
				shift = preserved - this.$refs.list.getItemOffset(index)
			}
			return {
				class: {
					'smooth-dnd-draggable-wrapper': true,
					'virtual-card': true,
				},

				style: { transform: shift ? `translateY(${shift}px)` : undefined },
				'data-card-id': item.id,
			}
		},

		getChildPayload(index) {
			const id = Number(this.$refs.list.$el.firstElementChild.children[index]?.dataset.cardId)
			return this.cards.find((card) => card.id === id)
		},

		onFocus(event) {
			const id = event.target.closest('[data-card-id]')?.dataset.cardId
			this.focusedId = id ? Number(id) : null
		},

		async revealCard(id, focus = false) {
			const index = this.cards.findIndex((card) => card.id === id)
			if (index === -1 || !this.$refs.list) {
				return
			}
			await this.$refs.list.scrollToIndex(index, { align: 'nearest' })
			if (focus) {
				this.focusedId = id
				await this.$nextTick()
				this.$refs.list.$el.querySelector(`[data-card-id="${id}"] .card`)?.focus()
			}
		},

		navigate(event) {
			const isTab = event.code === 'Tab'
			if (event.ctrlKey || event.altKey || event.metaKey
				|| !['ArrowUp', 'ArrowDown', 'Tab'].includes(event.code)
				|| (!isTab && (this.keyboardLocked || OCP.Accessibility.disableKeyboardShortcuts()
					|| event.shiftKey || !event.target.classList.contains('card')))) {
				return
			}
			const wrapper = event.target.closest('[data-card-id]')
			if (!wrapper) {
				return
			}
			const id = Number(wrapper.dataset.cardId)
			const index = this.cards.findIndex((card) => card.id === id)
			const forward = event.code === 'ArrowDown' || (isTab && !event.shiftKey)
			const next = this.cards[index + (forward ? 1 : -1)]
			if (isTab) {
				if (!next || this.$refs.list.$el.querySelector(`[data-card-id="${next.id}"]`)) {
					return
				}
				const controls = [...wrapper.querySelectorAll('a[href], button, input, textarea, select, [tabindex], [contenteditable="true"]')]
					.filter((element) => element.tabIndex >= 0 && !element.disabled && element.getClientRects().length)
				if (event.target !== controls.at(event.shiftKey ? 0 : -1)) {
					return
				}
			}
			event.preventDefault()
			event.stopPropagation()
			if (next) {
				this.revealCard(next.id, true)
			}
		},

		dragStart(event) {
			this.pendingOffsets = null
			this.preservedOffsets = null
			clearTimeout(this.pendingOffsetsTimer)
			clearTimeout(this.preservedOffsetsTimer)
			this.stopSettling()
			this.draggedId = event.isSource ? event.payload.id : null
			this.dragging = event.willAcceptDrop
			this.activeDragId = this.dragging ? event.payload.id : null
			const source = this.dragging ? document.querySelector(`.dnd-container [data-card-id="${event.payload.id}"]`) : null
			const lastContent = source?.querySelector('.virtual-card-content--last')
			const bottomPadding = lastContent ? parseFloat(getComputedStyle(lastContent).paddingBottom) || 0 : 0
			this.dragHeight = Math.max(0, (source?.getBoundingClientRect().height ?? 0) - bottomPadding)
			this.dragContentHeight = 0
			this.pointer = null
			this.dropIndex = event.isSource ? this.sourceIndex : null
			this.overList = event.isSource && this.dragging
			this.released = false
			if (this.dragging) {
				window.addEventListener('mousemove', this.trackDrag)
				window.addEventListener('touchmove', this.trackDrag, { passive: true })
				window.addEventListener('mouseup', this.trackRelease, true)
				window.addEventListener('touchend', this.trackRelease, true)
			}
			this.$emit('dragStart', event)
		},

		trackDrag(event) {
			const pointer = event.touches?.[0] ?? event
			this.pointer = { x: pointer.clientX, y: pointer.clientY }
			this.updateDropIndex()
		},

		trackRelease(event) {
			const pointer = event.changedTouches?.[0] ?? event
			this.pointer = { x: pointer.clientX, y: pointer.clientY }
			this.released = true
			this.updateDropIndex()
		},

		onListChange() {
			if (this.dragging && this.pointer) {
				this.updateDropIndex()
			}
		},

		onResize() {
			if (this.preservedOffsets) {
				this.preservedOffsets = null
				clearTimeout(this.preservedOffsetsTimer)
			}
			this.onListChange()
		},

		updateDropIndex() {
			const list = this.$refs.list
			const rect = list.$el.getBoundingClientRect()
			const wasOverList = this.overList
			this.overList = this.pointer.x >= rect.left && this.pointer.x <= rect.right
				&& this.pointer.y >= rect.top && this.pointer.y <= rect.bottom
				&& list.$el.contains(document.elementFromPoint(this.pointer.x, this.pointer.y))
			if (!this.overList) {
				this.dropIndex = null
				return
			}
			const last = this.cards.length - 1
			this.dragContentHeight = last < 0 ? 0 : list.getItemOffset(last) + list.getItemSize(last)
			const count = this.cards.length - (this.sourceIndex === -1 ? 0 : 1)
			if (!count) {
				this.dropIndex = 0
				return
			}
			let offset = this.pointer.y - rect.top + list.scrollOffset
			// Map the visible gap and hidden source back to virtua's original offsets.
			if (wasOverList && this.dropIndex !== null) {
				const gapStart = this.dropOffset(this.dropIndex)
				if (offset >= gapStart && offset < gapStart + this.dragHeight) {
					return
				}
				if (offset >= gapStart + this.dragHeight) {
					offset -= this.dragHeight
				}
			}
			if (this.sourceIndex !== -1 && offset >= list.getItemOffset(this.sourceIndex)) {
				offset += this.sourceSize()
			}
			const index = list.findItemIndex(offset)
			const after = offset >= list.getItemOffset(index) + list.getItemSize(index) / 2 ? 1 : 0
			this.dropIndex = Math.max(0, Math.min(count, index + after - (this.sourceIndex !== -1 && index > this.sourceIndex ? 1 : 0)))
		},

		sourceSize() {
			return this.sourceIndex === -1 ? 0 : this.$refs.list.getItemSize(this.sourceIndex)
		},

		dropOffset(index) {
			const list = this.$refs.list
			const sourceSize = this.sourceSize()
			const remaining = this.cards.length - (this.sourceIndex === -1 ? 0 : 1)
			if (index === remaining) {
				const last = this.cards.length - 1
				return list.getItemOffset(last) + list.getItemSize(last) - sourceSize
			}
			const originalIndex = index + (this.sourceIndex !== -1 && index >= this.sourceIndex ? 1 : 0)
			return list.getItemOffset(originalIndex) - (originalIndex > this.sourceIndex && this.sourceIndex !== -1 ? sourceSize : 0)
		},

		dragEnd(event) {
			this.stopTracking()
			if (this.dragging && this.released && (event.isSource || this.overList)) {
				const list = this.$refs.list
				// Preserve the preview until virtua remeasures the reordered indexes.
				const positions = markRaw(new Map(this.cards.map((card, index) => [
					card.id,
					index === this.sourceIndex && this.overList
						? this.dropOffset(this.dropIndex)
						: list.getItemOffset(index) + this.cardShift(index),
				])))
				const animation = markRaw(new Map())
				const viewportTop = list.$el.getBoundingClientRect().top
				for (const element of list.$el.querySelectorAll('[data-card-id]')) {
					const id = Number(element.dataset.cardId)
					if (id !== this.activeDragId && positions.has(id)) {
						const current = element.getBoundingClientRect().top - viewportTop + list.scrollOffset
						const shift = current - positions.get(id)
						if (Math.abs(shift) > 0.5) {
							animation.set(id, shift)
						}
					}
				}
				this.pendingOffsets = markRaw({ positions, animation })
				clearTimeout(this.pendingOffsetsTimer)
				this.pendingOffsetsTimer = setTimeout(() => {
					this.pendingOffsets = null
				}, 0)
			}
			if (this.dragging && event.willAcceptDrop && this.released && this.overList && this.dropIndex !== null) {
				const addedIndex = this.dropIndex
				// Finish smooth-dnd's DOM cleanup before updating the card store.
				this.$nextTick(() => this.$emit('drop', { payload: event.payload, addedIndex }))
			}
			this.draggedId = null
			this.activeDragId = null
			this.dragHeight = 0
			this.dragContentHeight = 0
			this.dragging = false
			this.overList = false
			this.pointer = null
			this.dropIndex = null
			this.released = false
			this.$emit('dragEnd', event)
		},

		stopTracking() {
			window.removeEventListener('mousemove', this.trackDrag)
			window.removeEventListener('touchmove', this.trackDrag)
			window.removeEventListener('mouseup', this.trackRelease, true)
			window.removeEventListener('touchend', this.trackRelease, true)
		},

		stopSettling() {
			cancelAnimationFrame(this.settleFrame)
			clearTimeout(this.settleTimer)
			this.settleOffsets = null
			this.settling = false
		},
	},
}
</script>

<style lang="scss" scoped>
@use '../../css/variables.scss' as *;

.dnd-container {
	margin: 0 calc(#{$stack-gap} * -1);
	scrollbar-gutter: stable;
	width: calc(100% + #{$stack-gap} + #{$stack-gap}) !important;
}

.dnd-container--drop-empty {
	outline: 2px solid var(--color-primary-element);
	outline-offset: -2px;
}

.dnd-container :deep(.smooth-dnd-container.vertical) {
	min-height: 100%;
	pointer-events: auto !important;
}

.dnd-container--expanded :deep(.smooth-dnd-container.vertical::after) {
	position: absolute;
	top: var(--drag-content-height);
	width: 1px;
	height: var(--drag-gap-height);
	content: '';
	pointer-events: none;
}

.dnd-container :deep(.virtual-card) {
	box-sizing: border-box;
	overflow: visible;
}

.dnd-container--dragging :deep(.virtual-card) {
	transition: transform 200ms ease;
}

.virtual-card-content {
	padding: $stack-gap $stack-gap 0;
}

.virtual-card-content--last {
	padding-bottom: $stack-gap;
}

.dnd-container--settling .virtual-card-content {
	transition: transform 200ms ease;
}

@media (prefers-reduced-motion: reduce) {
	.dnd-container--dragging :deep(.virtual-card),
	.dnd-container--settling .virtual-card-content {
		transition: none;
	}
}
</style>
