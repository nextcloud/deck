<!--
  - SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="board-wrapper" :tabindex="-1" @touchend="fixActionRestriction">
		<Controls
			:board="board"
			showSearch
			:searchLabel="t('deck', 'Search cards')"
			:searchHint="searchHint" />

		<transition name="fade" mode="out-in">
			<div v-if="loading" key="loading" class="emptycontent">
				<div class="icon icon-loading" />
				<h2>{{ t('deck', 'Loading board') }}</h2>
				<p />
			</div>
			<div v-else-if="!board" key="notfound" class="emptycontent">
				<div class="icon icon-deck" />
				<h2>{{ t('deck', 'Board not found') }}</h2>
				<p />
			</div>
			<NcEmptyContent v-else-if="isEmpty" key="empty">
				<template #icon>
					<DeckIcon />
				</template>
				<template #name>
					{{ t('deck', 'No lists available') }}
				</template>
				<template v-if="canManage" #action>
					{{ t('deck', 'Create a new list to add cards to this board') }}
					<form @submit.prevent="addNewStack()">
						<NcTextField
							ref="newStackInput"
							v-model="newStackTitle"
							:disable="loading"
							:placeholder="t('deck', 'List name')"
							type="text" />
						<NcButton
							variant="secondary"
							type="submit"
							:disabled="loading"
							:title="t('deck', 'Add list')">
							<template #icon>
								<CheckIcon v-if="!loading" :size="20" />
								<NcLoadingIcon v-else :size="20" />
							</template>
							{{ t('deck', 'Add list') }}
						</NcButton>
					</form>
				</template>
			</NcEmptyContent>
			<GanttView
				v-else-if="!isEmpty && !loading && viewMode === 'gantt'"
				key="gantt"
				:board="board"
				:stacks="stacks" />
			<div
				v-else-if="!isEmpty && !loading"
				key="board"
				ref="board"
				class="board"
				@mousedown="onMouseDown">
				<Container
					lockAxis="x"
					orientation="horizontal"
					:dragHandleSelector="dragHandleSelector"
					data-click-closes-sidebar="true"
					@dragStart="draggingStack = true"
					@dragEnd="draggingStack = false"
					@drop="onDropStack">
					<Draggable
						v-for="stack in stacks"
						:key="stack.id"
						data-click-closes-sidebar="true"
						data-dragscroll-enabled
						class="stack-draggable-wrapper">
						<Stack :stack="stack" :dragging="draggingStack" data-click-closes-sidebar="true" />
					</Draggable>
				</Container>
			</div>
		</transition>
		<GlobalSearchResults v-if="isFullApp" />
		<NcModal
			v-if="localModal"
			:clearViewDelay="0"
			:closeOnClickOutside="true"
			size="large"
			@close="localModal = null">
			<div class="modal__content modal__card">
				<CardSidebar :id="localModal" @close="localModal = null" />
			</div>
		</NcModal>
	</div>
</template>

<script>
import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { NcButton, NcEmptyContent, NcLoadingIcon, NcModal, NcTextField } from '@nextcloud/vue'
import { mapActions, mapState } from 'pinia'
import { Container, Draggable } from 'vue3-smooth-dnd'
import CheckIcon from 'vue-material-design-icons/Check.vue'
import CardSidebar from '../card/CardSidebar.vue'
import Controls from '../Controls.vue'
import DeckIcon from '../icons/DeckIcon.vue'
import GlobalSearchResults from '../search/GlobalSearchResults.vue'
import GanttView from './GanttView.vue'
import Stack from './Stack.vue'
import { showError } from '../../helpers/errors.js'
import logger from '../../logger.js'
import { createSession } from '../../sessions.js'
import { useBoardStore } from '../../stores/board.js'
import { useCardStore } from '../../stores/card.js'
import { useSettingsStore } from '../../stores/settings.js'
import { useStackStore } from '../../stores/stack.js'
export default {
	name: 'Board',
	components: {
		GlobalSearchResults,
		Controls,
		Container,
		DeckIcon,
		Draggable,
		Stack,
		GanttView,
		NcEmptyContent,
		NcModal,
		NcTextField,
		NcButton,
		NcLoadingIcon,
		CheckIcon,
		CardSidebar,
	},

	inject: [
		'boardApi',
	],

	props: {
		id: {
			type: Number,
			default: null,
		},
	},

	data() {
		return {
			draggingStack: false,
			loading: true,
			newStackTitle: '',
			currentScrollPosX: null,
			currentMousePosX: null,
			localModal: null,
			disposed: false,
			loadId: 0,
			session: null,
			sessionClosing: null,
		}
	},

	computed: {
		...mapState(useStackStore, ['stacksByBoard', 'stackById']),
		...mapState(useCardStore, ['cardById']),
		...mapState(useBoardStore, {
			board: 'currentBoard',
			showArchived: 'showArchived',
			canEdit: 'canEdit',
			canManage: 'canManage',
			viewMode: 'viewMode',
		}),

		...mapState(useSettingsStore, ['isFullApp']),
		stacks() {
			return this.board?.id ? this.stacksByBoard(this.board.id) : []
		},

		searchHint() {
			// Parameterised so translators never see the prefixes as translatable text
			return t('deck', 'Supported prefixes: {prefixes}. Wrap phrases in double quotes.', {
				prefixes: 'title:, description:, tag:, assigned:, list:, date:',
			})
		},

		dragHandleSelector() {
			return this.canEdit ? '.stack__title' : '.no-drag'
		},

		isEmpty() {
			return this.stacks.length === 0
		},

		routeCardId() {
			// The card of the URL, once this board has loaded
			const route = this.$route
			if (this.loading || route?.name !== 'card' || parseInt(route.params.id) !== this.id) {
				return null
			}
			return parseInt(route.params.cardId)
		},
	},

	watch: {
		id(newValue, oldValue) {
			this.fetchData()
		},

		showArchived() {
			this.fetchData()
		},

		routeCardId(cardId) {
			// Going back to an older card URL of this board reuses the board without a reload
			if (!cardId) {
				return
			}
			const loadId = this.loadId
			const isCurrent = () => !this.disposed && loadId === this.loadId
			const staleCheck = new Error('Superseded card check')
			// Like fetchData, stop when the board unmounts, reloads or shows another card meanwhile
			const whileCurrent = async (promise) => {
				const result = await promise
				if (!isCurrent() || this.routeCardId !== cardId) {
					throw staleCheck
				}
				return result
			}
			this.showRouteCard(cardId, whileCurrent).catch((error) => {
				if (error === staleCheck) {
					return
				}
				logger.error('Failed to load board', { error })
				if (isCurrent()) {
					showError(error)
				}
			})
		},

		isEmpty(newValue) {
			if (newValue) {
				this.$nextTick(() => {
					this.$refs?.newStackInput?.focus()
				})
			}
		},
	},

	created() {
		// Session is created in fetchData() after loadBoardById succeeds
		this.fetchData()
		subscribe('deck:card:open-modal', this.openCardModal)
	},

	beforeUnmount() {
		this.disposed = true
		this.stopMouseDrag()
		this.closeSession().catch((error) => {
			logger.error('Failed to close board session', { error })
		})
		unsubscribe('deck:card:open-modal', this.openCardModal)
	},

	methods: {
		...mapActions(useBoardStore, ['loadBoardById', 'toggleShowArchived']),
		...mapActions(useStackStore, ['loadStacks', 'loadArchivedStacks', 'createStack', 'orderStack']),
		openCardModal(cardId) {
			if (this.cardById(cardId)) {
				this.localModal = cardId
			}
		},

		closeSession() {
			if (!this.sessionClosing && this.session) {
				const session = this.session
				this.session = null
				// Reloads and unmount share one close operation.
				this.sessionClosing = session.close().finally(() => {
					this.sessionClosing = null
				})
			}
			return this.sessionClosing ?? Promise.resolve()
		},

		async fetchData() {
			const loadId = ++this.loadId
			const boardId = this.id
			const isCurrentLoad = () => !this.disposed && loadId === this.loadId
			const staleLoad = new Error('Superseded board load')
			// Any await can resume after unmount or a newer load. Wrapping it aborts
			// a stale load, so only the current load continues or creates a session.
			const whileCurrent = async (promise) => {
				const result = await promise
				if (!isCurrentLoad()) {
					throw staleLoad
				}
				return result
			}
			this.loading = true
			try {
				await whileCurrent(Promise.all([this.loadBoardById(boardId), this.loadStacks(boardId)]))

				const routeCardId = this.$route?.params?.cardId ? parseInt(this.$route.params.cardId) : null
				if (routeCardId) {
					await this.showRouteCard(routeCardId, whileCurrent)
				}

				await whileCurrent(this.closeSession())
				this.session = createSession(boardId)
			} catch (e) {
				if (e === staleLoad) {
					return
				}
				logger.error('Failed to load board', { error: e })
				if (isCurrentLoad()) {
					showError(e)
				}
			} finally {
				if (isCurrentLoad()) {
					this.loading = false
				}
			}
		},

		async showRouteCard(cardId, whileCurrent = (promise) => promise) {
			const card = this.cardById(cardId)
			if (card && this.stackById(card.stackId)?.boardId === this.id) {
				return
			}
			// If an archived card is requested, and we cannot find it in the current we load the archived stacks instead
			if (!card) {
				await whileCurrent(this.loadArchivedStacks(this.id, cardId))

				if (this.cardById(cardId)) {
					this.toggleShowArchived(true)
					return
				}
			}
			if (parseInt(this.$route.params.cardId) === cardId) {
				// The card is no longer on this board (moved or deleted): show the board without it
				this.$router.replace({ name: 'board', params: { id: this.id } })
			}
		},

		onDropStack({ removedIndex, addedIndex }) {
			this.orderStack({ stack: this.stacks[removedIndex], removedIndex, addedIndex })
		},

		addNewStack() {
			const newStack = {
				title: this.newStackTitle,
				boardId: this.id,
			}
			this.createStack(newStack)
			this.newStackTitle = ''
		},

		onMouseDown(event) {
			this.startMouseDrag(event)
		},

		startMouseDrag(event) {
			if (!('dragscrollEnabled' in event.target.dataset)) {
				return
			}

			event.preventDefault()
			this.currentMousePosX = event.clientX
			this.currentScrollPosX = this.$refs.board.scrollLeft
			window.addEventListener('mousemove', this.handleMouseDrag)
			window.addEventListener('mouseup', this.stopMouseDrag)
			window.addEventListener('mouseleave', this.stopMouseDrag)
		},

		handleMouseDrag(event) {
			event.preventDefault()
			const deltaX = event.clientX - this.currentMousePosX
			this.$refs.board.scrollLeft = this.currentScrollPosX - deltaX
		},

		stopMouseDrag(event) {
			window.removeEventListener('mousemove', this.handleMouseDrag)
			window.removeEventListener('mouseup', this.stopMouseDrag)
			window.removeEventListener('mouseleave', this.stopMouseDrag)
		},

		fixActionRestriction() {
			document.body.classList.remove(
				'smooth-dnd-no-user-select',
				'smooth-dnd-disable-touch-action',
			)
		},
	},
}
</script>

<style lang="scss" scoped>
	@use '../../css/animations.scss';
	@use '../../css/variables.scss' as *;

	form {
		text-align: center;
		display: flex;
		width: 100%;
		margin: auto;
		margin-top: calc(var(--default-grid-baseline) * 4);
		gap: var(--default-grid-baseline);

		input[type="text"] {
			flex-grow: 1;
		}
		button[type="submit"] {
			flex-shrink: 0;
		}
	}

	.board-wrapper {
		position: relative;
		width: 100%;
		height: 100%;
		display: flex;
		flex-direction: column;
	}

	.board {
		position: relative;
		overflow-x: auto;
		flex-grow: 1;
		scrollbar-gutter: stable;
	}

	/**
	 * Combined rules to handle proper board scrolling and
	 * drag and drop behavior
	 */
	.smooth-dnd-container.horizontal {
		display: flex;
		align-items: stretch;
		gap: $board-gap;
		padding: 0 $board-gap;
		height: 100%;

		&:deep(.stack-draggable-wrapper.smooth-dnd-draggable-wrapper) {
			display: flex;
			height: auto;
			flex: 0 1 $card-max-width;
			min-width: $card-min-width;

			.stack {
				display: flex;
				flex-direction: column;
				position: relative;

				.smooth-dnd-container.vertical {
					display: flex;
					flex-direction: column;
					gap: $stack-gap;
					padding: $stack-gap;
					margin: 0 calc(#{$stack-gap} * -1);
					overflow-y: auto;
					scrollbar-gutter: stable;
				}

				.smooth-dnd-container.vertical > .smooth-dnd-draggable-wrapper {
					overflow: initial;
				}

				.smooth-dnd-container.vertical .smooth-dnd-draggable-wrapper {
					height: auto;
				}
			}
		}
	}

</style>
