<!--
  - SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<Container
		tag="span"
		class="board-drop-target"
		:class="{ 'board-drop-target--active': draggingOver }"
		behaviour="drop-zone"
		nonDragAreaSelector="*"
		:shouldAcceptDrop="shouldAcceptCard"
		:shouldAnimateDrop="() => false"
		@dragEnter="draggingOver = true"
		@dragLeave="draggingOver = false"
		@dragEnd="draggingOver = false"
		@drop="onDropCard">
		<NcAppNavigationItem
			v-if="!editing"
			:name="!deleted ? board.title : undoText"
			:loading="loading"
			:to="routeTo"
			:undo="deleted"
			menuPlacement="auto"
			:forceDisplayActions="isTouchDevice"
			@click="onNavigate"
			@undo="unDelete">
			<template #icon>
				<NcAppNavigationIconBullet :color="board.color" />
				<BoardCloneModal v-if="cloneModalOpen" :boardTitle="board.title" @close="onCloseCloneModal" />
				<BoardExportModal
					v-if="exportModalOpen"
					:boardTitle="board.title"
					@export="onExportBoard"
					@close="onCloseExportBoard" />
			</template>

			<template #counter>
				<AccountIcon v-if="board.acl?.length > 0" />
			</template>

			<template v-if="!deleted" #actions>
				<template v-if="!isDueSubmenuActive">
					<NcActionButton
						:closeAfterClick="true"
						@click="actionDetails">
						<template #icon>
							<InformationOutlineIcon :size="20" decorative />
						</template>
						{{ t('deck', 'Board details') }}
					</NcActionButton>
					<NcActionButton
						v-if="canManage && !board.archived"
						:closeAfterClick="true"
						@click="actionEdit">
						<template #icon>
							<PencilIcon :size="20" decorative />
						</template>
						{{ t('deck', 'Edit board') }}
					</NcActionButton>
					<NcActionButton
						v-if="canCreate && !board.archived"
						:closeAfterClick="true"
						@click="showCloneModal">
						<template #icon>
							<CloneIcon :size="20" decorative />
						</template>
						{{ t('deck', 'Clone board') }}
					</NcActionButton>
					<NcActionButton
						v-if="canManage && board.archived"
						:closeAfterClick="true"
						@click="actionUnarchive">
						<template #icon>
							<ArchiveIcon :size="20" decorative />
						</template>
						{{ t('deck', 'Unarchive board') }}
					</NcActionButton>
					<NcActionButton
						v-else-if="canManage && !board.archived"
						:closeAfterClick="true"
						@click="actionArchive">
						<template #icon>
							<ArchiveIcon :size="20" decorative />
						</template>
						{{ t('deck', 'Archive board') }}
					</NcActionButton>
					<NcActionButton
						v-if="canManage && !board.archived"
						:closeAfterClick="true"
						@click="actionExport">
						<template #icon>
							<DownloadIcon :size="20" decorative />
						</template>
						{{ t('deck', 'Export board') }}
					</NcActionButton>
					<NcActionButton v-if="!board.archived && board.acl?.length === 0" @click="board.settings['notify-due'] === 'off' ? updateSetting('notify-due', 'all') : updateSetting('notify-due', 'off')">
						<template #icon>
							<BellOutlineIcon v-if="board.settings['notify-due'] === 'off'" :size="20" decorative />
							<BellOffOutlineIcon v-else :size="20" decorative />
						</template>
						{{ board.settings['notify-due'] === 'off' ? t('deck', 'Turn on due date reminders') : t('deck', 'Turn off due date reminders') }}
					</NcActionButton>
					<NcActionButton :closeAfterClick="true" @click="toggleDefaultBoard">
						<template #icon>
							<PinOffIcon v-if="isDefaultBoard" :size="20" decorative />
							<PinIcon v-else :size="20" decorative />
						</template>
						{{ isDefaultBoard ? t('deck', 'Remove as default board') : t('deck', 'Set as default board') }}
					</NcActionButton>
				</template>

				<!-- Due date reminder settings -->
				<template v-if="isDueSubmenuActive">
					<NcActionButton
						:disabled="updateDueSetting"
						@click="isDueSubmenuActive = false">
						<template #icon>
							<NcLoadingIcon v-if="updateDueSetting" :size="20" />
							<ChevronLeftIcon v-else :size="20" decorative />
						</template>
						{{ t('deck', 'Due date reminders') }}
					</NcActionButton>

					<NcActionButton
						name="notification"
						:disabled="updateDueSetting"
						:class="{ 'forced-active': board.settings['notify-due'] === 'all' }"
						@click="updateSetting('notify-due', 'all')">
						<template #icon>
							<BellOutlineIcon :size="20" decorative />
						</template>
						{{ t('deck', 'All cards') }}
					</NcActionButton>
					<NcActionButton
						name="notification"
						:disabled="updateDueSetting"
						:class="{ 'forced-active': board.settings['notify-due'] === 'assigned' }"
						@click="updateSetting('notify-due', 'assigned')">
						<template #icon>
							<AccountIcon :size="20" decorative />
						</template>
						{{ t('deck', 'Assigned cards') }}
					</NcActionButton>
					<NcActionButton
						name="notification"
						:disabled="updateDueSetting"
						:class="{ 'forced-active': board.settings['notify-due'] === 'off' }"
						@click="updateSetting('notify-due', 'off')">
						<template #icon>
							<BellOffOutlineIcon :size="20" decorative />
						</template>
						{{ t('deck', 'No notifications') }}
					</NcActionButton>
				</template>
				<NcActionButton
					v-else-if="!board.archived && board.acl?.length > 0"
					:name="t('deck', 'Due date reminders')"
					@click="isDueSubmenuActive = true">
					<template #icon>
						<component :is="dueDateReminderIcon" :size="20" decorative />
					</template>
					{{ dueDateReminderText }}
				</NcActionButton>

				<NcActionButton
					v-if="canManage && !isDueSubmenuActive"
					:closeAfterClick="true"
					@click="actionDelete">
					<template #icon>
						<DeleteIcon :size="20" decorative />
					</template>
					{{ t('deck', 'Delete board') }}
				</NcActionButton>

				<NcActionButton
					v-if="canLeave && !isDueSubmenuActive"
					:closeAfterClick="true"
					@click="actionLeave">
					<template #icon>
						<LeaveIcon :size="20" decorative />
					</template>
					{{ t('deck', 'Leave board') }}
				</NcActionButton>
			</template>
		</NcAppNavigationItem>
		<div v-else-if="editing" class="board-edit">
			<NcColorPicker v-model="editColor" class="app-navigation-entry-bullet-wrapper">
				<button :style="{ backgroundColor: getColor }" class="color0 icon-colorpicker app-navigation-entry-bullet" />
			</NcColorPicker>
			<form @submit.prevent.stop="applyEdit">
				<NcTextField
					ref="inputField"
					v-model="editTitle"
					:disable="loading"
					:placeholder="t('deck', 'Board name')"
					type="text"
					required />
				<NcButton
					variant="tertiary"
					:disabled="loading"
					type="button"
					:title="t('deck', 'Cancel edit')"
					@click.stop.prevent="cancelEdit">
					<template #icon>
						<CloseIcon :size="20" />
					</template>
				</NcButton>
				<NcButton
					variant="tertiary"
					type="submit"
					:disabled="loading"
					:title="t('deck', 'Save board')">
					<template #icon>
						<CheckIcon v-if="!loading" :size="20" />
						<NcLoadingIcon v-else :size="20" />
					</template>
				</NcButton>
			</form>
		</div>
	</Container>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import { showError, showLoading } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { NcActionButton, NcAppNavigationIconBullet, NcAppNavigationItem, NcButton, NcColorPicker, NcLoadingIcon, NcTextField } from '@nextcloud/vue'
import { vOnClickOutside } from '@vueuse/components'
import { mapActions, mapState } from 'pinia'
import { Container } from 'vue3-smooth-dnd'
import AccountIcon from 'vue-material-design-icons/AccountOutline.vue'
import ArchiveIcon from 'vue-material-design-icons/ArchiveOutline.vue'
import BellOffOutlineIcon from 'vue-material-design-icons/BellOffOutline.vue'
import BellOutlineIcon from 'vue-material-design-icons/BellOutline.vue'
import CheckIcon from 'vue-material-design-icons/Check.vue'
import ChevronLeftIcon from 'vue-material-design-icons/ChevronLeft.vue'
import CloseIcon from 'vue-material-design-icons/Close.vue'
import CloneIcon from 'vue-material-design-icons/ContentDuplicate.vue'
import DeleteIcon from 'vue-material-design-icons/Delete.vue'
import DownloadIcon from 'vue-material-design-icons/Download.vue'
import LeaveIcon from 'vue-material-design-icons/ExitRun.vue'
import InformationOutlineIcon from 'vue-material-design-icons/InformationOutline.vue'
import PencilIcon from 'vue-material-design-icons/PencilOutline.vue'
import PinIcon from 'vue-material-design-icons/Pin.vue'
import PinOffIcon from 'vue-material-design-icons/PinOff.vue'
import BoardCloneModal from './BoardCloneModal.vue'
import BoardExportModal from './BoardExportModal.vue'
import logger from '../../logger.js'
import isTouchDevice from '../../mixins/isTouchDevice.js'
import { useBoardStore } from '../../stores/board.js'
import { useSettingsStore } from '../../stores/settings.js'
import { useStackStore } from '../../stores/stack.js'

const canCreateState = loadState('deck', 'canCreate')

export default {
	name: 'AppNavigationBoard',
	components: {
		Container,
		NcAppNavigationIconBullet,
		NcAppNavigationItem,
		NcColorPicker,
		NcButton,
		NcTextField,
		NcActionButton,
		NcLoadingIcon,
		AccountIcon,
		ArchiveIcon,
		CloneIcon,
		CloseIcon,
		CheckIcon,
		PinIcon,
		PinOffIcon,
		LeaveIcon,
		InformationOutlineIcon,
		PencilIcon,
		DownloadIcon,
		DeleteIcon,
		ChevronLeftIcon,
		BellOutlineIcon,
		BellOffOutlineIcon,
		BoardCloneModal,
		BoardExportModal,
	},

	directives: {
		vOnClickOutside,
	},

	mixins: [isTouchDevice],
	inject: [
		'boardApi',
	],

	props: {
		board: {
			type: Object,
			required: true,
		},
	},

	data() {
		return {
			draggingOver: false,
			classes: [],
			deleted: false,
			loading: false,
			editing: false,
			menuOpen: false,
			undoTimeoutHandle: null,
			editTitle: '',
			editColor: '',
			isDueSubmenuActive: false,
			updateDueSetting: null,
			canCreate: canCreateState,
			cloneModalOpen: false,
			exportModalOpen: false,
			currentUser: getCurrentUser(),
			defaultBoardId: localStorage.getItem('deck.defaultBoardId'),
		}
	},

	computed: {
		...mapState(useBoardStore, ['boardById']),
		...mapState(useStackStore, ['stackById']),
		getColor() {
			if (this.editColor !== '') {
				return this.editColor
			}
			return this.board.color
		},

		undoText() {
			return t('deck', 'Board {0} deleted', [this.board.title])
		},

		routeTo() {
			return {
				name: 'board',
				params: { id: this.board.id },
			}
		},

		canManage() {
			return this.board.permissions.PERMISSION_MANAGE
		},

		canLeave() {
			return this.board.acl?.find((acl) => acl.participant.uid === this.currentUser?.uid && acl.participant.type === 0) !== undefined
		},

		dueDateReminderIcon() {
			if (this.board.settings['notify-due'] === 'all') {
				return 'BellOutlineIcon'
			} else if (this.board.settings['notify-due'] === 'assigned') {
				return 'AccountIcon'
			} else if (this.board.settings['notify-due'] === 'off') {
				return 'BellOffOutlineIcon'
			}
			return 'BellOutlineIcon'
		},

		dueDateReminderText() {
			if (this.board.settings['notify-due'] === 'all') {
				return t('deck', 'All cards')
			} else if (this.board.settings['notify-due'] === 'assigned') {
				return t('deck', 'Only assigned cards')
			} else if (this.board.settings['notify-due'] === 'off') {
				return t('deck', 'No reminder')
			}
			return ''
		},

		isDefaultBoard() {
			return this.defaultBoardId === String(this.board.id)
		},
	},

	mounted() {
		// prevent click outside event with popupItem.
		this.popupItem = this.$el
	},

	methods: {
		...mapActions(useBoardStore, ['cloneBoard', 'archiveBoard', 'unarchiveBoard', 'removeBoard', 'updateBoard']),
		shouldAcceptCard({ groupName }, card) {
			// Overview cards include boardId; cards loaded through a list only have stackId.
			// In that case, resolve the source board through the list.
			const sourceBoardId = card?.boardId ?? this.stackById(card?.stackId)?.boardId
			const sourceBoard = this.boardById(sourceBoardId)
			// The 'stack' drag group contains cards. Moving requires edit access on both boards.
			return groupName === 'stack'
				&& !!sourceBoard?.permissions?.PERMISSION_EDIT
				&& !sourceBoard.archived
				&& !card.archived
				&& !card.deletedAt
				// this.board is the sidebar destination, which must differ from the source.
				&& sourceBoardId !== this.board.id
				&& !!this.board.permissions?.PERMISSION_EDIT
				&& !this.board.archived
				&& !this.board.deletedAt
				&& !this.deleted
				&& !this.editing
		},

		onDropCard({ addedIndex, payload }) {
			this.draggingOver = false
			if (addedIndex !== null && this.shouldAcceptCard({ groupName: 'stack' }, payload)) {
				emit('deck:card:show-move-dialog', { card: payload, targetBoardId: this.board.id })
			}
		},

		toggleDefaultBoard() {
			if (this.isDefaultBoard) {
				localStorage.removeItem('deck.defaultBoardId')
				this.defaultBoardId = null
			} else {
				localStorage.setItem('deck.defaultBoardId', String(this.board.id))
				this.defaultBoardId = String(this.board.id)
			}
		},

		unDelete() {
			clearTimeout(this.undoTimeoutHandle)
			this.boardApi.unDeleteBoard(this.board)
				.then(() => {
					this.deleted = false
				})
		},

		actionEdit() {
			this.editTitle = this.board.title
			this.editColor = '#' + this.board.color
			this.editing = true
			this.$nextTick(() => {
				this.$refs?.inputField.focus()
			})
		},

		actionArchive() {
			this.loading = true
			this.archiveBoard(this.board)
		},

		actionUnarchive() {
			this.loading = true
			this.unarchiveBoard(this.board)
		},

		actionDelete() {
			OC.dialogs.confirmDestructive(
				t('deck', 'Are you sure you want to delete the board {title}? This will delete all the data of this board including archived cards.', { title: this.board.title }),
				t('deck', 'Delete the board?'),
				{
					type: OC.dialogs.YES_NO_BUTTONS,
					confirm: t('deck', 'Delete'),
					confirmClasses: 'error',
					cancel: t('deck', 'Cancel'),
				},
				(result) => {
					if (result) {
						this.loading = true
						this.boardApi.deleteBoard(this.board)
							.then(() => {
								this.loading = false
								this.deleted = true
								this.redirectToOverviewIfCurrentBoard()
								this.undoTimeoutHandle = setTimeout(() => {
									this.removeBoard(this.board)
								}, 7000)
							})
					}
				},
				true,
			)
		},

		actionLeave() {
			OC.dialogs.confirmDestructive(
				t('deck', 'Are you sure you want to leave the board {title}?', { title: this.board.title }),
				t('deck', 'Leave the board?'),
				{
					type: OC.dialogs.YES_NO_BUTTONS,
					confirm: t('deck', 'Leave'),
					confirmClasses: 'error',
					cancel: t('deck', 'Cancel'),
				},
				(result) => {
					if (result) {
						this.loading = true
						this.boardApi.leaveBoard(this.board)
							.then(() => {
								this.loading = false
								this.redirectToOverviewIfCurrentBoard()
								this.removeBoard(this.board)
							})
							.catch(() => {
								showError(t('deck', 'Failed to leave the board'))
								this.loading = false
							})
					}
				},
				true,
			)
		},

		actionDetails() {
			this.$router.push({ name: 'board.details', params: { id: this.board.id } })
		},

		applyEdit(e) {
			this.editing = false
			if (this.editTitle || this.editColor) {
				this.loading = true
				const copy = JSON.parse(JSON.stringify(this.board))
				copy.title = this.editTitle
				copy.color = (typeof this.editColor.hex !== 'undefined' ? this.editColor.hex : this.editColor).substring(1)
				this.updateBoard(copy)
					.then(() => {
						this.loading = false
					})
			}
		},

		cancelEdit(e) {
			this.editing = false
		},

		async updateSetting(key, value) {
			this.updateDueSetting = value
			const setting = {}
			setting['board:' + this.board.id + ':' + key] = value
			await useSettingsStore().setConfig(setting)
			this.isDueSubmenuActive = false
			this.updateDueSetting = null
		},

		actionExport() {
			this.exportModalOpen = true
		},

		async onExportBoard(format) {
			this.exportModalOpen = false
			const loadingToast = showLoading(t('deck', 'Exporting board…'))
			await this.boardApi.exportBoard(this.board, format)
			loadingToast.hideToast()
		},

		onCloseExportBoard() {
			this.exportModalOpen = false
		},

		onNavigate() {
			if (this.isTouchDevice) {
				emit('toggle-navigation', {
					open: false,
				})
			}
		},

		showCloneModal() {
			this.cloneModalOpen = true
		},

		async onCloseCloneModal(data) {
			this.cloneModalOpen = false
			if (data) {
				this.loading = true
				try {
					const newBoard = await this.cloneBoard({
						boardData: this.board,
						settings: data,
					})
					this.loading = false
					this.$router.push({ name: 'board', params: { id: newBoard.id } })
				} catch (e) {
					logger.error('Failed to clone board', { error: e })
					OC.Notification.showTemporary(t('deck', 'An error occurred'))
				}
			}
		},

		redirectToOverviewIfCurrentBoard() {
			const currentBoardId = Number.parseInt(this.$route?.params?.id, 10)
			if (!Number.isNaN(currentBoardId) && currentBoardId === this.board.id) {
				this.$router.push({ name: 'main' })
			}
		},
	},
}
</script>

<style lang="scss" scoped>
	.board-drop-target {
		display: block;

		&--active :deep(.app-navigation-entry-link) {
			background-color: var(--color-primary-element-light);
			outline: 2px solid var(--color-primary-element);
			outline-offset: -2px;
		}
	}

	.board-edit {
		margin-inline-start: calc(var(--default-clickable-area) / 2);
		order: 1;
		display: flex;
		height: var(--default-clickable-area);

		form {
			display: flex;
			flex-grow: 1;

			input[type='text'] {
				flex-grow: 1;
			}
		}
	}

	.app-navigation-entry-bullet-wrapper {
		width: var(--default-clickable-area);
		height: var(--default-clickable-area);
		.color0 {
			width: 24px !important;
			height: 24px;
			min-height: 0;
			margin: var(--default-grid-baseline);
			border-radius: 50%;
			background-size: 14px;
		}
	}

	.forced-active {
		box-shadow: inset 4px 0 var(--color-primary-element);
	}
</style>
