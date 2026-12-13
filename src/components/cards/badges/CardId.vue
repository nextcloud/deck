<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<button
		v-if="card"
		type="button"
		class="cardid"
		:title="copyHint"
		:aria-label="copyHint"
		@click.stop.prevent="copy">
		{{ label }}
	</button>
</template>

<script>
import { showError, showSuccess } from '@nextcloud/dialogs'
import { copyCardId, formatCardId } from '../../../helpers/cardId.js'

export default {
	name: 'CardId',
	props: {
		card: {
			type: Object,
			default: null,
		},
	},

	computed: {
		label() {
			return formatCardId(this.card.id)
		},

		copyHint() {
			return t('deck', 'Copy card ID {cardId}', { cardId: this.label })
		},
	},

	methods: {
		async copy() {
			try {
				const text = await copyCardId(this.card.id)
				showSuccess(t('deck', 'Card ID {cardId} copied', { cardId: text }))
			} catch {
				showError(t('deck', 'Could not copy the card ID'))
			}
		},
	},
}
</script>

<style lang="scss" scoped>
	.cardid {
		all: unset;
		font-size: .9em;
		cursor: pointer;
		border-radius: var(--border-radius);

		&:hover,
		&:focus-visible {
			text-decoration: underline;
		}

		&:focus-visible {
			outline: 2px solid var(--color-main-text);
			outline-offset: 1px;
		}
	}
</style>
