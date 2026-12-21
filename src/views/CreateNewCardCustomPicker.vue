<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="card-picker">
		<div class="modal-scroller">
			<div v-if="!creating && !created" id="modal-inner" :class="{ 'icon-loading': loading }">
				<h2>{{ t('deck', 'Create a new card') }}</h2>
				<input
					ref="cardTitleInput"
					v-model="card.title"
					v-focus
					type="text"
					class="card-title"
					:placeholder="t('deck', 'Card title')"
					:disabled="loading">

				<div class="row">
					<div class="col selector-wrapper">
						<div class="selector-wrapper--icon">
							<DeckIcon :size="20" />
						</div>
						<NcSelect
							v-model="selectedBoard"
							:placeholder="t('deck', 'Select a board')"
							:options="boards"
							:disabled="loading"
							label="title"
							class="selector-wrapper--selector multiselect-board"
							@update:modelValue="onSelectBoard">
							<template #selected-option="option">
								<span class="board-option" :title="option.title">
									<span :style="{ backgroundColor: '#' + option.color }" class="board-bullet" />
									<span data-cy="board-select-title">{{ option.title }}</span>
								</span>
							</template>
							<template #option="option">
								<span class="board-option" :title="option.title">
									<span :style="{ backgroundColor: '#' + option.color }" class="board-bullet" />
									<span data-cy="board-select-title">{{ option.title }}</span>
								</span>
							</template>
						</NcSelect>
					</div>

					<div class="col selector-wrapper">
						<div class="selector-wrapper--icon">
							<FormatColumnsIcon :size="20" />
						</div>
						<NcSelect
							v-model="selectedStack"
							:placeholder="t('deck', 'Select a list')"
							:options="stacksFromBoard"
							:max-height="100"
							:disabled="loading || !selectedBoard"
							class="selector-wrapper--selector multiselect-list"
							label="title"
							@option:selected="onSelectStack" />
					</div>
				</div>

				<TagSelector
					:card="card"
					:labels="labels"
					:disabled="loading || !selectedBoard"
					@select="onSelectLabel"
					@remove="onRemoveLabel"
					@newtag="addLabelToBoardAndCard" />

				<AssignmentSelector
					:card="card"
					:assignables="assignables"
					@select="onSelectUser"
					@remove="onRemoveUser" />

				<DueDateSelector
					:card="card"
					:canEdit="!loading && !!selectedBoard"
					isNewCard
					@change="updateCardDue"
					@input="updateCardDue"
					@update:done="updateCardDone" />

				<Description
					:key="card.id"
					:card="card"
					@change="descriptionChanged" />
			</div>
			<div v-else id="modal-inner">
				<NcEmptyContent v-if="creating">
					<template #icon>
						<NcLoadingIcon />
					</template>
					<template #name>
						{{ t('deck', 'Creating the new card …') }}
					</template>
				</NcEmptyContent>
				<NcEmptyContent v-else-if="created && showCreatedNotice">
					<template #icon>
						<CardPlusOutline />
					</template>
					<template #name>
						{{ t('deck', 'Card "{card}" was added to "{board}"', { card: card.title, board: selectedBoard.title }) }}
					</template>
					<template #action>
						<button class="primary" @click="openNewCard">
							{{ t('deck', 'Open card') }}
						</button>
						<button @click="close">
							{{ t('deck', 'Close') }}
						</button>
					</template>
				</NcEmptyContent>
			</div>
		</div>
		<div v-if="!creating && !created" class="modal-buttons">
			<NcButton @click="close">
				{{ t('deck', 'Cancel') }}
			</NcButton>
			<NcButton
				:disabled="loading || !isBoardAndStackChoosen"
				variant="primary"
				@click="createCard">
				{{ t('deck', 'Create card') }}
			</NcButton>
		</div>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import {
	NcButton,
	NcEmptyContent,
	NcLoadingIcon,
	NcSelect,
} from '@nextcloud/vue'
import CardPlusOutline from 'vue-material-design-icons/CardPlusOutline.vue'
import FormatColumnsIcon from 'vue-material-design-icons/FormatColumns.vue'
import AssignmentSelector from '../components/card/AssignmentSelector.vue'
import Description from '../components/card/Description.vue'
import DueDateSelector from '../components/card/DueDateSelector.vue'
import TagSelector from '../components/card/TagSelector.vue'
import DeckIcon from '../components/icons/DeckIcon.vue'
import { showError } from '../helpers/errors.js'
import logger from '../logger.js'
import Color from '../mixins/color.js'
import { BoardApi } from '../services/BoardApi.js'
import { CardApi } from '../services/CardApi.js'

const cardApi = new CardApi()
const apiClient = new BoardApi()

export default {
	name: 'CreateNewCardCustomPicker',
	components: {
		DeckIcon,
		FormatColumnsIcon,
		CardPlusOutline,
		Description,
		DueDateSelector,
		TagSelector,
		AssignmentSelector,
		NcButton,
		NcSelect,
		NcEmptyContent,
		NcLoadingIcon,
	},

	mixins: [Color],
	props: {
		showCreatedNotice: {
			type: Boolean,
			default: false,
		},

		title: {
			type: String,
			default: '',
		},

		description: {
			type: String,
			default: '',
		},

		action: {
			type: String,
			default: t('deck', 'Create card'),
		},
	},

	emits: ['submit', 'cancel'],
	data() {
		return {
			card: {
				title: '',
				description: '',
				labels: [],
				assignedUsers: [],
				duedate: null,
				done: null,
			},

			boards: [],
			stacksFromBoard: [],
			labels: [],
			selectedUsers: [],
			loading: true,
			selectedStack: '',
			selectedBoard: '',
			selectedLabels: [],
			boardUsers: [],
			boardAcl: [],
			creating: false,
			created: false,
			newCard: {},
		}
	},

	computed: {
		isBoardAndStackChoosen() {
			return !!this.selectedBoard && !!this.selectedStack
		},

		assignables() {
			return [
				...this.boardUsers.map((user) => ({ ...user, type: 0 })),
				...this.boardAcl.filter((acl) => acl.type === 1 && typeof acl.participant === 'object').map((group) => ({ ...group.participant, type: 1 })),
				...this.boardAcl.filter((acl) => acl.type === 7 && typeof acl.participant === 'object').map((circle) => ({ ...circle.participant, type: 7 })),
			]
		},
	},

	beforeMount() {
		this.card.title = this.title
		this.card.description = this.description
		this.fetchBoards()
	},

	mounted() {
		this.$nextTick(() => {
			this.$refs.cardTitleInput.focus()
		})
	},

	methods: {
		fetchBoards() {
			axios.get(generateUrl('/apps/deck/boards')).then((response) => {
				this.boards = response.data.filter((board) => {
					return board?.permissions?.PERMISSION_EDIT && !board?.archived && !board?.deletedAt
				})
				this.loading = false
				this.preSelectBoard()
			})
		},

		async fetchBoardDetails(board) {
			try {
				const url = generateUrl('/apps/deck/boards/' + board.id)
				const response = await axios.get(url)
				// Ignore responses for a board that is no longer selected
				if (this.selectedBoard?.id !== board.id) {
					return
				}
				this.stacksFromBoard = response.data.stacks
				this.labels = response.data.labels
				this.boardUsers = response.data.users
				this.boardAcl = response.data.acl
				this.preSelectStack()
			} catch (err) {
				return err
			}
		},

		close() {
			this.$emit('cancel')
		},

		async createCard() {
			this.creating = true

			try {
				const response = await cardApi.addCard({
					boardId: this.selectedBoard.id,
					stackId: this.selectedStack.id,
					title: this.card.title,
					description: this.card.description,
					duedate: this.card.duedate,
					labels: this.card.labels.map((label) => label.id),
					users: this.card.assignedUsers.map((user) => {
						return {
							id: user.uid,
							type: user.type,
						}
					}),
				})
				this.newCard = response
				if (this.card.done) {
					try {
						this.newCard = await cardApi.markCardAsDone(response)
					} catch (error) {
						logger.error('Failed to mark newly created card as done', { error })
						showError(new Error(t('deck', 'The card was created, but could not be marked as done.')))
					}
				}
				this.creating = false
				this.created = true
				this.emitSubmit(window.location.protocol + '//' + window.location.host + generateUrl('/apps/deck') + `/card/${this.newCard.id}`)
			} catch (e) {
				this.creating = false
				showError(e)
			}
		},

		emitSubmit(link) {
			this.$emit('submit', link)
			this.$el.dispatchEvent(new CustomEvent('submit', { bubbles: true, detail: link }))
		},

		onSelectLabel(label) {
			if (!label.id) {
				return
			}
			this.card.labels.push(label)
		},

		onRemoveLabel(removedLabel) {
			this.card.labels = this.card.labels.filter((label) => label.id !== removedLabel.id)
		},

		onSelectUser(user) {
			this.card.assignedUsers.push(user)
		},

		onRemoveUser(removedUser) {
			this.card.assignedUsers = this.card.assignedUsers.filter((user) => user.uid !== removedUser.uid)
		},

		async addLabelToBoardAndCard(name) {
			const label = await apiClient.createLabel({
				title: name,
				color: this.randomColor(),
				boardId: this.selectedBoard.id,
			})
			this.card.labels.push(label)
			this.labels.push(label)
		},

		updateCardDue(newValue) {
			this.card.duedate = newValue
		},

		updateCardDone(done) {
			this.card.done = done
		},

		descriptionChanged(newValue) {
			this.card.description = newValue
		},

		openNewCard() {
			window.location = generateUrl('/apps/deck') + `#/board/${this.selectedBoard.id}/card/${this.newCard.id}`
		},

		preSelectBoard() {
			const selectedBoardId = Number(localStorage.getItem('deck.selectedBoardId'))
			const preSelectedBoard = this.boards.find((item) => item.id === selectedBoardId)

			if (preSelectedBoard) {
				this.selectedBoard = preSelectedBoard
				this.onSelectBoard(preSelectedBoard)
			}
		},

		preSelectStack() {
			const selectedStackId = Number(localStorage.getItem('deck.selectedStackId'))
			const preSelectedStack = this.stacksFromBoard.find((item) => item.id === selectedStackId)

			if (preSelectedStack) {
				this.selectedStack = preSelectedStack
			}
		},

		async onSelectBoard(board) {
			this.selectedStack = ''
			this.stacksFromBoard = []
			if (!board) {
				return
			}
			localStorage.setItem('deck.selectedBoardId', board.id)
			await this.fetchBoardDetails(board)
		},

		onSelectStack(stack) {
			localStorage.setItem('deck.selectedStackId', stack.id)
		},
	},

}
</script>

<style lang="scss" scoped>
@use '../css/selector.scss';

.card-picker {
	display: flex;
	flex-direction: column;
	max-height: calc(80vh - 40px);
	width: 100%;
}

.modal-scroller {
	min-height: 0;
	overflow: auto;
	padding: 12px;
}

@media (max-width: 512px), (max-height: 400px) {
	.card-picker {
		height: 100%;
		max-height: none;
	}

	.modal-scroller {
		flex: 1;
	}
}

#modal-inner {
	width: auto;
	margin-inline: 10px;
}

h2 {
	text-align: center;
}

.card-title {
	width: 100%;
}

.board-bullet {
	display: inline-block;
	width: 12px;
	height: 12px;
	border: none;
	border-radius: 50%;
	cursor: pointer;
}

.board-option {
	display: flex;
	align-items: center;
	gap: 4px;
	min-width: 0;
	overflow: hidden;

	.board-bullet {
		flex-shrink: 0;
	}

	[data-cy='board-select-title'] {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
}

.modal-buttons {
	display: flex;
	justify-content: flex-end;
	flex-shrink: 0;
	gap: 12px;
	padding: 12px 22px;
}

.v-select {
	min-width: auto !important;
}

.empty-content {
	margin-top: 5vh !important;

	&:deep(h2) {
		margin-bottom: 5vh;
	}
}

.row {
	display: flex;
	gap: 12px;

	.col {
		display: flex;
		align-items: center;
		min-width: 0;
		width: 50%;
	}
}
</style>
