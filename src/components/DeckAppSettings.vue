<!--
  - SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppSettingsDialog
		:open="open"
		:name="t('deck', 'Deck settings')"
		:legacy="false"
		showNavigation
		@update:open="onClose">
		<NcAppSettingsSection id="general-settings" :name="t('deck', 'General')">
			<NcFormBox>
				<NcFormBoxSwitch
					v-model="cardDetailsInModal"
					:label="t('deck', 'Use bigger card view')" />
				<NcFormBoxSwitch
					v-model="stackAddCardAtTop"
					data-cy="setting:add-card-at-top"
					:label="t('deck', 'Add new cards at the top of a list')" />
			</NcFormBox>
			<NcFormBox>
				<NcSelect
					v-model="defaultBoardView"
					openDirection="bottom"
					:options="boardViewOptions"
					:inputLabel="t('deck', 'Default view for all boards')"
					label="label"
					trackBy="id"
					clearable />
				<p class="settings-hint">
					{{ t('deck', 'The selected view is applied automatically when you open any board.') }}
				</p>
			</NcFormBox>
		</NcAppSettingsSection>

		<NcAppSettingsSection id="appearance-settings" :name="t('deck', 'Appearance')">
			<NcFormBox>
				<NcFormBoxSwitch
					v-model="cardIdBadge"
					:label="t('deck', 'Show card ID badge')" />
				<NcFormBoxSwitch
					v-model="configCalendar"
					:label="t('deck', 'Show boards in calendar/tasks')" />
			</NcFormBox>
		</NcAppSettingsSection>

		<NcAppSettingsSection v-if="isAdmin" id="admin-settings" :name="t('deck', 'Admin settings')">
			<NcSelect
				v-model="groupLimit"
				openDirection="bottom"
				:options="groups"
				:multiple="true"
				:inputLabel="t('deck', 'Limit board creation to some groups')"
				label="displayname"
				trackBy="id"
				@update:modelValue="updateConfig" />
			<p>
				{{ t('deck', 'Users outside of those groups will not be able to create their own boards, but will still be able to work on boards that have been shared with them.') }}
			</p>
			<NcFormBox>
				<NcFormBoxSwitch
					v-model="federationEnabled"
					:label="t('deck', 'Enable federation')" />
			</NcFormBox>
		</NcAppSettingsSection>

		<NcAppSettingsShortcutsSection>
			<NcHotkeyList :label="t('deck', 'Board actions')">
				<NcHotkey :label="t('deck', 'Scroll sideways')" hotkey="Shift Scroll" />
				<NcHotkey :label="t('deck', 'Navigate between cards')" hotkey="ArrowUp ArrowDown ArrowLeft ArrowRight" />
				<NcHotkey :label="t('deck', 'Close card details')" hotkey="Escape" />
				<NcHotkey :label="t('deck', 'Search')" hotkey="Control F" />
				<NcHotkey :label="t('deck', 'Show card filters')" hotkey="F" />
				<NcHotkey :label="t('deck', 'Clear card filters')" hotkey="X" />
				<NcHotkey :label="t('deck', 'Show those shortcuts')" hotkey="?" />
			</NcHotkeyList>
			<NcHotkeyList :label="t('deck', 'Card actions')">
				<NcHotkey :label="t('deck', 'Open card details')" hotkey="Enter Space" />
				<NcHotkey :label="t('deck', 'Edit the card title')" hotkey="E" />
				<NcHotkey :label="t('deck', 'Assign yourself to the current card')" hotkey="S" />
				<NcHotkey :label="t('deck', 'Archive/unarchive the current card')" hotkey="A" />
				<NcHotkey :label="t('deck', 'Mark card as completed/not completed')" hotkey="O" />
				<NcHotkey :label="t('deck', 'Open card menu')" hotkey="M" />
			</NcHotkeyList>
		</NcAppSettingsShortcutsSection>
	</NcAppSettingsDialog>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { confirmPassword } from '@nextcloud/password-confirmation'
import { generateOcsUrl } from '@nextcloud/router'
import { NcSelect } from '@nextcloud/vue'
import { useHotKey } from '@nextcloud/vue/composables/useHotKey'
import { mapActions, mapState } from 'pinia'
import NcAppSettingsDialog from '@nextcloud/vue/components/NcAppSettingsDialog'
import NcAppSettingsSection from '@nextcloud/vue/components/NcAppSettingsSection'
import NcAppSettingsShortcutsSection from '@nextcloud/vue/components/NcAppSettingsShortcutsSection'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcHotkey from '@nextcloud/vue/components/NcHotkey'
import NcHotkeyList from '@nextcloud/vue/components/NcHotkeyList'
import logger from '../logger.js'
import { useBoardStore } from '../stores/board.js'
import { useSettingsStore } from '../stores/settings.js'

import '@nextcloud/password-confirmation/style.css' // Required for dialog styles

export default {
	name: 'DeckAppSettings',
	components: {
		NcSelect,
		NcAppSettingsDialog,
		NcAppSettingsSection,
		NcAppSettingsShortcutsSection,
		NcFormBox,
		NcFormBoxSwitch,
		NcHotkeyList,
		NcHotkey,
	},

	props: {
		open: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:open', 'close'],

	data() {
		return {
			groups: [],
			groupLimit: [],
		}
	},

	computed: {
		...mapState(useBoardStore, ['allBoardViews', 'boards']),
		isAdmin() {
			return !!getCurrentUser()?.isAdmin
		},

		boardViewOptions() {
			return this.allBoardViews.map((view) => {
				const board = this.boards.find((candidate) => candidate.id === view.boardId)
				const boardTitle = board?.title || `#${view.boardId}`
				return {
					id: view.id,
					label: `${view.name} (${boardTitle})`,
				}
			})
		},

		cardDetailsInModal: {
			get() {
				return useSettingsStore().configByKey('cardDetailsInModal')
			},

			set(newValue) {
				useSettingsStore().setConfig({ cardDetailsInModal: newValue })
			},
		},

		stackAddCardAtTop: {
			get() {
				return useSettingsStore().configByKey('stackAddCardAtTop') === true
			},

			set(newValue) {
				useSettingsStore().setConfig({ stackAddCardAtTop: newValue })
			},
		},

		cardIdBadge: {
			get() {
				return useSettingsStore().configByKey('cardIdBadge')
			},

			set(newValue) {
				useSettingsStore().setConfig({ cardIdBadge: newValue })
			},
		},

		defaultBoardView: {
			get() {
				const id = useSettingsStore().configByKey('defaultBoardView')
				if (!id) {
					return null
				}
				return this.boardViewOptions.find((view) => view.id === id) || null
			},

			set(view) {
				useSettingsStore().setConfig({ defaultBoardView: view ? view.id : null })
			},
		},

		federationEnabled: {
			get() {
				const value = useSettingsStore().configByKey('federationEnabled')
				return value
			},

			set(newValue) {
				confirmPassword().then(() => {
					useSettingsStore().setConfig({ federationEnabled: newValue ? 'yes' : 'no' })
				})
			},
		},

		configCalendar: {
			get() {
				return useSettingsStore().configByKey('calendar')
			},

			set(newValue) {
				useSettingsStore().setConfig({ calendar: newValue })
			},
		},
	},

	beforeMount() {
		this.loadAllBoardViews()
		if (this.isAdmin) {
			this.groupLimit = useSettingsStore().configByKey('groupLimit')
			axios.get(generateOcsUrl('cloud/groups')).then((response) => {
				this.groups = response.data.ocs.data.groups.reduce((obj, item) => {
					obj.push({
						id: item,
						displayname: item,
					})
					return obj
				}, [])
			}, (error) => {
				logger.error('Error while loading group list', { error })
			})
		}
	},

	created() {
		// ? opens the settings dialog on the keyboard shortcuts section
		useHotKey('?', this.showKeyboardShortcuts, {
			stop: true,
			prevent: true,
		})
	},

	methods: {
		...mapActions(useBoardStore, ['loadAllBoardViews']),
		onClose() {
			this.$emit('close')
		},

		async updateConfig() {
			await useSettingsStore().setConfig({ groupLimit: this.groupLimit })
		},

		async showKeyboardShortcuts() {
			this.$emit('update:open', true)

			await this.$nextTick()
			document.getElementById('settings-section_keyboard-shortcuts').scrollIntoView({
				behavior: 'smooth',
				inline: 'nearest',
			})
		},
	},
}
</script>

<style lang="scss" scoped>
.app-settings-section {
	&#settings-section_admin-settings p {
		margin-bottom: 20px;
	}

	.settings-hint {
		margin: 0;
		padding-inline-start: calc(var(--default-clickable-area) * 0.5);
		color: var(--color-text-maxcontrast);
	}
}
</style>
