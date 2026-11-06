<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<NcSelectUsers
			v-model="addAcl"
			:options="formatedSharees"
			:loading="isLoading"
			@search="(search) => asyncFind(search)" />

		<ul
			id="shareWithList"
			class="shareWithList">
			<li>
				<NcAvatar :user="board.owner.uid" :isNoUser="board.owner.type !== 0" />
				<span class="username">
					{{ board.owner.type === 6 ? board.owner.uid : board.owner.displayname }}
					<span v-if="!isCurrentUser(board.owner.uid)" class="board-owner-label">
						{{ t('deck', 'Board owner') }}
					</span>
				</span>
			</li>
			<li v-for="acl in board.acl" :key="acl.id" :data-cy="'acl-participant:' + acl.participant.uid">
				<NcAvatar v-if="acl.type === 0 || acl.type === 6" :user="acl.participant.uid" :isNoUser="acl.type !== 0" />
				<div v-if="acl.type === 1" class="avatardiv icon icon-group" />
				<div v-if="acl.type === 7" class="avatardiv icon icon-circles" />
				<span class="username">
					{{ acl.type === 6 ? acl.participant.uid : acl.participant.displayname || acl.participant }}
					<span v-if="acl.type === 1">{{ t('deck', '(Group)') }}</span>
					<span v-if="acl.type === 7">{{ t('deck', '(Team)') }}</span>
					<span v-if="acl.type === 6">{{ t('deck', '(remote)') }}</span>
				</span>

				<NcActionCheckbox
					v-if="!(isCurrentUser(acl.participant.uid) && acl.type === 0) && (canManage || (canEdit && canShare))"
					:modelValue="acl.permissionEdit"
					data-cy="action:permission-edit"
					@change="clickEditAcl(acl)">
					{{ t('deck', 'Can edit') }}
				</NcActionCheckbox>
				<NcActions v-if="!(isCurrentUser(acl.participant.uid) && acl.type === 0)" :forceMenu="true">
					<NcActionCheckbox
						v-if="canManage || canShare"
						:modelValue="acl.permissionShare"
						data-cy="action:permission-share"
						@change="clickShareAcl(acl)">
						{{ t('deck', 'Can share') }}
					</NcActionCheckbox>
					<NcActionCheckbox
						v-if="canManage"
						:modelValue="acl.permissionManage"
						data-cy="action:permission-manage"
						@change="clickManageAcl(acl)">
						{{ t('deck', 'Can manage') }}
					</NcActionCheckbox>
					<NcActionCheckbox
						v-if="acl.type === 0 && isCurrentUser(board.owner.uid)"
						:modelValue="acl.owner"
						data-cy="action:permission-owner"
						@change="clickTransferOwner(acl.participant.uid)">
						{{ t('deck', 'Owner') }}
					</NcActionCheckbox>
					<NcActionButton
						v-if="canManage"
						icon="icon-delete"
						data-cy="action:acl-delete"
						@click="clickDeleteAcl(acl)">
						{{ t('deck', 'Delete') }}
					</NcActionButton>
				</NcActions>
			</li>
		</ul>

		<NcRelatedResourcesPanel
			v-if="board.id"
			providerId="deck"
			:itemId="board.id" />

		<NcCollectionList
			v-if="projectsEnabled && board.id"
			:id="`${board.id}`"
			:name="board.title"
			type="deck" />
	</div>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { NcActionButton, NcActionCheckbox, NcActions, NcAvatar, NcCollectionList, NcRelatedResourcesPanel, NcSelectUsers } from '@nextcloud/vue'
import debounce from 'lodash/debounce.js'
import { mapActions, mapState } from 'pinia'
import logger from '../../logger.js'
import { useBoardStore } from '../../stores/board.js'
import { useSettingsStore } from '../../stores/settings.js'
const SOURCE_TO_SHARE_TYPE = {
	users: 0,
	groups: 1,
	emails: 4,
	remotes: 6,
	circles: 7,
	teams: 7,
}

export default {
	name: 'SharingTabSidebar',
	components: {
		NcAvatar,
		NcActions,
		NcActionButton,
		NcActionCheckbox,
		NcSelectUsers,
		NcCollectionList,
		NcRelatedResourcesPanel,
	},

	props: {
		board: {
			type: Object,
			default: undefined,
		},
	},

	data() {
		return {
			isLoading: false,
			isSearching: false,
			addAcl: null,
			addAclForAPI: null,
			newOwner: null,
			projectsEnabled: loadState('core', 'projects_enabled', false),
		}
	},

	computed: {
		...mapState(useSettingsStore, [
			'sharees',
		]),

		...mapState(useBoardStore, [
			'canEdit',
			'canManage',
			'canShare',
		]),

		isCurrentUser() {
			return (uid) => uid === getCurrentUser().uid
		},

		formatedSharees() {
			const result = this.unallocatedSharees.map((item) => {
				const shareWithDisplayNameUnique = Array.isArray(item.shareWithDisplayNameUnique) ? item.shareWithDisplayNameUnique[0] : item.shareWithDisplayNameUnique
				const res = {
					...item,
					displayName: item.displayname || item.name || item.label || item.id,
					user: item.id,
					subname: shareWithDisplayNameUnique || item.subline || item.id, // NcSelectUser does its own pattern matching to filter things out
					type: SOURCE_TO_SHARE_TYPE[item.source],
				}
				return res
			}).slice(0, 10)
			return result
		},

		unallocatedSharees() {
			return this.sharees.filter((sharee) => {
				const foundIndex = this.board.acl.findIndex((acl) => {
					if (acl.participant.uid === sharee.id && acl.type === SOURCE_TO_SHARE_TYPE[sharee.source]) {
						return true
					}
					if (acl.participant.id === sharee.id && acl.type === SOURCE_TO_SHARE_TYPE[sharee.source]) {
						return true
					}
					return false
				})
				if (foundIndex === -1) {
					return true
				}
				return false
			})
		},
	},

	watch: {
		addAcl: {
			handler() {
				if (this.addAcl) {
					this.clickAddAcl()
				}
			},
		},
	},

	mounted() {
		this.asyncFind('', () => {})
	},

	methods: {
		...mapActions(useBoardStore, [
			'addAclToCurrentBoard',
			'updateAclFromCurrentBoard',
			'deleteAclFromCurrentBoard',
			'transferOwnership',
		]),

		...mapActions(useSettingsStore, [
			'loadSharees',
		]),

		debouncedFind: debounce(async function(query) {
			this.isSearching = true

			await this.loadSharees(query)
			this.isSearching = false
		}, 300),

		async asyncFind(query) {
			this.isLoading = true
			await this.debouncedFind(query)
			this.isLoading = false
		},

		async clickAddAcl() {
			this.addAclForAPI = {
				type: SOURCE_TO_SHARE_TYPE[this.addAcl.source],
				participant: this.addAcl.id,
				permissionEdit: false,
				permissionShare: false,
				permissionManage: false,
			}
			this.isLoading = true
			try {
				await this.addAclToCurrentBoard(this.addAclForAPI)
			} catch (e) {
				const errorMessage = t('deck', 'Failed to create share with {displayName}', { displayName: this.addAcl.displayName })
				logger.error('Failed to create share', { error: e })
				showError(errorMessage)
			}
			this.addAcl = null
			this.isLoading = false
		},

		clickEditAcl(acl) {
			this.addAclForAPI = { ...acl }
			this.addAclForAPI.permissionEdit = !acl.permissionEdit
			this.updateAclFromCurrentBoard(this.addAclForAPI)
		},

		clickShareAcl(acl) {
			this.addAclForAPI = { ...acl }
			this.addAclForAPI.permissionShare = !acl.permissionShare
			this.updateAclFromCurrentBoard(this.addAclForAPI)
		},

		clickManageAcl(acl) {
			this.addAclForAPI = { ...acl }
			this.addAclForAPI.permissionManage = !acl.permissionManage
			this.updateAclFromCurrentBoard(this.addAclForAPI)
		},

		clickDeleteAcl(acl) {
			this.deleteAclFromCurrentBoard(acl)
		},

		clickTransferOwner(newOwner) {
			OC.dialogs.confirmDestructive(
				t('deck', 'Are you sure you want to transfer the board {title} to {user}?', { title: this.board.title, user: newOwner }),
				t('deck', 'Transfer the board.'),
				{
					type: OC.dialogs.YES_NO_BUTTONS,
					confirm: t('deck', 'Transfer'),
					confirmClasses: 'error',
					cancel: t('deck', 'Cancel'),
				},
				async (result) => {
					if (result) {
						try {
							this.isLoading = true
							await this.transferOwnership({
								boardId: this.board.id,
								newOwner,
							})
							const successMessage = t('deck', 'The board has been transferred to {user}', { user: newOwner })
							showSuccess(successMessage)
							this.$router.push({ name: 'main' })
						} catch (e) {
							const errorMessage = t('deck', 'Failed to transfer the board to {user}', { user: newOwner.user })
							showError(errorMessage)
						} finally {
							this.isLoading = false
						}
					}
				},
				true,
			)
		},
	},
}
</script>

<style scoped>
	#shareWithList {
		margin-bottom: 20px;
	}

	#shareWithList li {
		display: flex;
		align-items: center;
	}

	.username {
		padding: 12px 9px;
		flex-grow: 1;
		min-width: 0;
	}

	.board-owner-label {
		opacity: .7;
	}

	.avatarLabel {
		padding: 6px
	}

	.avatardiv {
		background-color: var(--color-background-dark);
		border-radius: 16px;
		width: 32px;
		height: 32px;
	}
</style>
