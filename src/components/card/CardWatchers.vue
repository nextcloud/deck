<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcPopover v-model:shown="popoverShown" class="card-watchers" popupRole="dialog">
		<template #trigger="{ attrs }">
			<button
				class="card-watchers__trigger"
				v-bind="attrs"
				:title="triggerTitle"
				:aria-label="triggerTitle"
				data-test="card-watchers-trigger"
				@click.stop>
				<span v-if="watchers.length > 0" class="card-watchers__avatars">
					<NcAvatar
						v-for="watcher in visibleWatchers"
						:key="watcher.uid"
						:user="watcher.uid"
						:displayName="watcher.displayname"
						:disableMenu="true"
						:disableTooltip="true"
						:hideStatus="true"
						:size="24" />
					<span v-if="hiddenCount > 0" class="card-watchers__more">+{{ hiddenCount }}</span>
				</span>
				<span class="card-watchers__add">
					<PlusIcon v-if="canEdit" :size="16" />
					<EyeIcon v-else-if="isWatching" :size="16" />
					<EyeOutlineIcon v-else :size="16" />
				</span>
			</button>
		</template>

		<div class="card-watchers__popover">
			<h3 class="card-watchers__title">
				{{ t('deck', 'Watchers') }}
			</h3>
			<p class="card-watchers__hint">
				{{ t('deck', 'Watchers get a notification when this card changes.') }}
			</p>

			<NcButton
				v-if="currentUserId"
				variant="secondary"
				wide
				:disabled="loading"
				data-test="card-watchers-toggle-self"
				@click="toggleSelf">
				<template #icon>
					<EyeOffOutlineIcon v-if="isWatching" :size="20" />
					<EyeOutlineIcon v-else :size="20" />
				</template>
				{{ isWatching ? t('deck', 'Stop watching') : t('deck', 'Watch this card') }}
			</NcButton>

			<NcSelectUsers
				v-if="canEdit"
				class="card-watchers__select"
				:modelValue="null"
				:options="selectableUsers"
				:disabled="loading || selectableUsers.length === 0"
				:inputLabel="t('deck', 'Add watcher')"
				:placeholder="t('deck', 'Select a board member…')"
				@update:modelValue="onSelect" />

			<ul v-if="watchers.length > 0" class="card-watchers__list">
				<li v-for="watcher in watchers" :key="watcher.uid" class="card-watchers__entry">
					<NcUserBubble :user="watcher.uid" :displayName="watcher.displayname" :size="24" />
					<NcButton
						v-if="canRemove(watcher)"
						variant="tertiary"
						:aria-label="t('deck', 'Remove {name} from watchers', { name: watcher.displayname })"
						:disabled="loading"
						@click="removeWatcher(watcher.uid)">
						<template #icon>
							<CloseIcon :size="20" />
						</template>
					</NcButton>
				</li>
			</ul>
			<p v-else class="card-watchers__empty">
				{{ t('deck', 'Nobody is watching this card yet.') }}
			</p>
		</div>
	</NcPopover>
</template>

<script setup>
import { getCurrentUser } from '@nextcloud/auth'
import { showError } from '@nextcloud/dialogs'
import { NcAvatar, NcButton, NcPopover, NcSelectUsers, NcUserBubble } from '@nextcloud/vue'
import { computed, ref } from 'vue'
import CloseIcon from 'vue-material-design-icons/Close.vue'
import EyeIcon from 'vue-material-design-icons/Eye.vue'
import EyeOffOutlineIcon from 'vue-material-design-icons/EyeOffOutline.vue'
import EyeOutlineIcon from 'vue-material-design-icons/EyeOutline.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'
import { useBoardStore } from '../../stores/board.js'
import { useCardStore } from '../../stores/card.js'

const { card } = defineProps({
	card: {
		type: Object,
		required: true,
	},
})

const MAX_VISIBLE = 3

const boardStore = useBoardStore()
const cardStore = useCardStore()

const popoverShown = ref(false)
const loading = ref(false)

const currentUserId = getCurrentUser()?.uid ?? null

const canEdit = computed(() => boardStore.canEdit)
const watchers = computed(() => card.watchers ?? [])
const visibleWatchers = computed(() => watchers.value.slice(0, MAX_VISIBLE))
const hiddenCount = computed(() => Math.max(0, watchers.value.length - MAX_VISIBLE))
const isWatching = computed(() => watchers.value.some((watcher) => watcher.uid === currentUserId))

const triggerTitle = computed(() => {
	if (watchers.value.length === 0) {
		return t('deck', 'Watchers')
	}
	return t('deck', 'Watchers: {names}', {
		names: watchers.value.map((watcher) => watcher.displayname).join(', '),
	})
})

const selectableUsers = computed(() => {
	const watcherIds = new Set(watchers.value.map((watcher) => watcher.uid))
	return boardStore.assignableUsers
		.filter((user) => user.type === 0 && !watcherIds.has(user.uid))
		.map((user) => ({
			id: user.uid,
			user: user.uid,
			displayName: user.displayname,
		}))
})

/**
 * @param {object} watcher the watcher entry
 */
function canRemove(watcher) {
	return canEdit.value || watcher.uid === currentUserId
}

/**
 * @param {(payload: { card: object, userId: string }) => Promise<void>} action the store action to run
 * @param {string} userId the affected user
 */
async function runAction(action, userId) {
	loading.value = true
	try {
		await action({ card, userId })
	} catch (error) {
		showError(error?.response?.data?.ocs?.meta?.message || t('deck', 'Failed to update the watchers of this card'))
	} finally {
		loading.value = false
	}
}

/**
 * @param {string} userId the user to add
 */
function addWatcher(userId) {
	return runAction(cardStore.addCardWatcher, userId)
}

/**
 * @param {string} userId the user to remove
 */
function removeWatcher(userId) {
	return runAction(cardStore.removeCardWatcher, userId)
}

/**
 * @param {object|null} option the selected user option
 */
function onSelect(option) {
	if (option?.id) {
		addWatcher(option.id)
	}
}

/**
 *
 */
function toggleSelf() {
	if (isWatching.value) {
		removeWatcher(currentUserId)
	} else {
		addWatcher(currentUserId)
	}
}
</script>

<style lang="scss" scoped>
.card-watchers {
	display: inline-flex;
	vertical-align: middle;
}

.card-watchers__trigger {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	min-height: 28px;
	margin: 0;
	padding: 2px 6px 2px 2px;
	border: none;
	border-radius: var(--border-radius-pill);
	background: transparent;
	cursor: pointer;

	&:hover,
	&:focus-visible {
		background-color: var(--color-background-hover);
	}
}

.card-watchers__avatars {
	display: inline-flex;
	align-items: center;

	:deep(.avatardiv) {
		box-shadow: 0 0 0 2px var(--color-main-background);
	}

	:deep(.avatardiv:not(:first-child)) {
		margin-inline-start: -8px;
	}
}

.card-watchers__more {
	margin-inline-start: 4px;
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small, 13px);
}

.card-watchers__add {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 24px;
	height: 24px;
	border: 1px dashed var(--color-border-dark);
	border-radius: 50%;
	color: var(--color-text-maxcontrast);
}

.card-watchers__popover {
	display: flex;
	flex-direction: column;
	gap: 8px;
	width: 300px;
	padding: 12px;
}

.card-watchers__title {
	margin: 0;
	font-size: 1.1em;
	font-weight: bold;
}

.card-watchers__hint,
.card-watchers__empty {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.card-watchers__select {
	width: 100%;
}

.card-watchers__list {
	display: flex;
	flex-direction: column;
	gap: 4px;
	max-height: 240px;
	overflow-y: auto;
}

.card-watchers__entry {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
}
</style>
