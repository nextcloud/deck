<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog v-model:open="modalShow" :name="t('deck', 'Move/copy card')">
		<div class="modal__content">
			<NcSelect
				v-model="selectedBoard"
				:inputLabel="t('deck', 'Select a board')"
				:placeholder="t('deck', 'Select a board')"
				:options="activeBoards"
				:max-height="100"
				data-cy="select-board"
				label="title"
				@option:selected="loadStacksFromBoard" />
			<NcSelect
				v-model="selectedStack"
				:disabled="stacksFromBoard.length === 0"
				:placeholder="stacksFromBoard.length === 0 ? t('deck', 'No lists available') : t('deck', 'Select a list')"
				:inputLabel="t('deck', 'Select a list')"
				:options="stacksFromBoard"
				:max-height="100"
				data-cy="select-stack"
				label="title" />
		</div>
		<template #actions>
			<NcButton
				v-if="canMoveCard"
				:disabled="!isBoardAndStackChoosen"
				variant="secondary"
				@click="moveCard">
				{{ t('deck', 'Move card') }}
			</NcButton>
			<NcButton :disabled="!isBoardAndStackChoosen" variant="primary" @click="cloneCard">
				{{ t('deck', 'Copy card') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import axios from '@nextcloud/axios'
import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { generateOcsUrl } from '@nextcloud/router'
import { NcButton, NcDialog, NcSelect } from '@nextcloud/vue'
import { mapActions, mapState } from 'pinia'
import { useBoardStore } from './stores/board.js'
import { useCardStore } from './stores/card.js'
import { useStackStore } from './stores/stack.js'

export default {
	name: 'CardMoveDialog',
	components: { NcDialog, NcSelect, NcButton },
	data() {
		return {
			card: null,
			modalShow: false,
			selectedBoard: '',
			selectedStack: '',
			stacksFromBoard: [],
		}
	},

	computed: {
		...mapState(useStackStore, ['stackById']),
		...mapState(useBoardStore, ['boardById', 'boards', 'currentBoard']),
		activeBoards() {
			return this.boards.filter((item) => item.deletedAt === 0 && item.archived === false && item.permissions?.PERMISSION_EDIT)
		},

		canMoveCard() {
			const boardId = this.card?.boardId ?? this.stackById(this.card?.stackId)?.boardId
			return !!this.boardById(boardId)?.permissions?.PERMISSION_EDIT
		},

		isBoardAndStackChoosen() {
			return !(this.selectedBoard === '' || this.selectedStack === '')
		},
	},

	watch: {
		selectedBoard: {
			immediate: true,
			handler() {
				this.selectedStack = ''
				this.stacksFromBoard = []
			},
		},
	},

	mounted() {
		subscribe('deck:card:show-move-dialog', this.openModal)
	},

	unmounted() {
		unsubscribe('deck:card:show-move-dialog', this.openModal)
	},

	methods: {
		...mapActions(useCardStore, {
			moveCardInStore: 'moveCard',
			addNewCardInStore: 'addNewCard',
			cloneCardInStore: 'cloneCard',
		}),

		openModal(payload) {
			this.card = payload.card ?? payload
			const sourceBoardId = this.card.boardId ?? this.stackById(this.card.stackId)?.boardId
			this.selectedBoard = this.boardById(payload.targetBoardId ?? sourceBoardId)
			this.loadStacksFromBoard(this.selectedBoard, !!payload.targetBoardId)
			this.modalShow = true
		},

		async loadStacksFromBoard(board, selectFirstStack = false) {
			this.selectedStack = ''
			this.stacksFromBoard = []
			try {
				const url = generateOcsUrl(`/apps/deck/api/v1.0/stacks/${board.id}`)
				const response = await axios.get(url)
				if (this.selectedBoard.id === board.id) {
					this.stacksFromBoard = response.data.ocs.data.sort((a, b) => a.order - b.order)
					this.selectedStack = this.stacksFromBoard.find((stack) => stack.id === this.card.stackId)
						?? (selectFirstStack ? this.stacksFromBoard[0] : '') ?? ''
				}
			} catch (err) {
				return err
			}
		},

		async moveCard() {
			const card = { ...this.card, stackId: this.selectedStack.id }
			const oldBoardId = this.card.boardId ?? this.stackById(this.card.stackId)?.boardId
			await this.moveCardInStore({ card, oldBoardId })
			if (this.currentBoard?.id === this.selectedBoard.id) {
				this.addNewCardInStore(card)
			}
			this.modalShow = false
		},

		async cloneCard() {
			await this.cloneCardInStore({ cardId: this.card.id, targetStackId: this.selectedStack.id })
			this.modalShow = false
		},
	},
}
</script>

<style lang="scss" scoped>
.modal__content {
	.select {
		margin-bottom: 12px;
	}
}
</style>
