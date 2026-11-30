<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="reply" class="reply" :class="{ 'reply--preview': preview }">
		<div class="reply--wrapper">
			<div class="reply--header">
				<div class="reply--hint">
					{{ t('deck', 'In reply to') }}
					<NcUserBubble
						:user="comment.actorRemote !== null ? undefined : comment.actorId"
						:displayName="comment.actorDisplayName"
						:isNoUser="comment.actorRemote !== null" />
				</div>
				<NcActions v-if="preview" class="reply--cancel">
					<NcActionButton icon="icon-close" @click="$emit('cancel')">
						{{ t('deck', 'Cancel reply') }}
					</NcActionButton>
				</NcActions>
			</div>
			<NcRichText
				class="comment--content"
				dir="auto"
				useMarkdown
				:text="richText(comment)"
				:arguments="richArgs(comment)"
				:autolink="true" />
		</div>
	</div>
	<li v-else class="comment">
		<div class="comment--header">
			<NcAvatar :user="comment.actorId" :isNoUser="comment.actorRemote !== null" />
			<span class="username">
				{{ comment.actorDisplayName }}
			</span>
			<NcActions v-show="!edit" :forceMenu="true">
				<NcActionButton :closeAfterClick="true" @click="replyTo()">
					<template #icon>
						<ReplyIcon decorative />
					</template>
					{{ t('deck', 'Reply') }}
				</NcActionButton>
				<NcActionButton
					v-if="canEdit"
					icon="icon-rename"
					:closeAfterClick="true"
					@click="showUpdateForm()">
					{{ t('deck', 'Update') }}
				</NcActionButton>
				<NcActionButton
					v-if="canEdit"
					icon="icon-delete"
					:closeAfterClick="true"
					@click="deleteComment()">
					{{ t('deck', 'Delete') }}
				</NcActionButton>
			</NcActions>
			<NcActions v-if="edit">
				<NcActionButton icon="icon-close" @click="hideUpdateForm" />
			</NcActions>
			<div class="spacer" />
			<div
				class="timestamp"
				:aria-label="formattedTimestamp"
				:title="formattedTimestamp">
				{{ relativeDate(comment.creationDateTime) }}
			</div>
		</div>
		<CommentItem v-if="comment.replyTo" :reply="true" :comment="comment.replyTo" />
		<div v-show="!edit" ref="richTextElement">
			<NcRichText
				class="comment--content"
				dir="auto"
				useMarkdown
				:text="richText(comment)"
				:arguments="richArgs(comment)"
				:autolink="true" />
		</div>
		<CommentForm
			v-if="edit"
			v-model="commentMsg"
			dir="auto"
			@submit="updateComment($event)" />
	</li>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import { NcActionButton, NcActions, NcAvatar, NcRichText, NcUserBubble } from '@nextcloud/vue'
import md5 from 'blueimp-md5'
import moment from 'moment'
import { mapState } from 'pinia'
import { h } from 'vue'
import ReplyIcon from 'vue-material-design-icons/ReplyOutline.vue'
import CommentForm from './CommentForm.vue'
import relativeDate from '../../mixins/relativeDate.js'
import { useBoardStore } from '../../stores/board.js'
import { useCommentStore } from '../../stores/comment.js'

// Vue 2's `{ functional: true, render(createElement, context) }` signature no
// longer exists in Vue 3, so this is a regular component instead.
const AtMention = {
	name: 'AtMention',
	props: {
		user: {
			type: String,
			required: true,
		},
		displayName: {
			type: String,
			default: '',
		},
	},
	render() {
		return h(
			'span',
			{ 'data-at-embedded': true, 'data-mention-id': this.user, contenteditable: false },
			[h(NcUserBubble, { user: this.user, displayName: this.displayName })],
		)
	},
}

export default {
	name: 'CommentItem',
	components: {
		NcAvatar,
		NcUserBubble,
		NcActions,
		NcActionButton,
		CommentForm,
		NcRichText,
		ReplyIcon,
	},

	mixins: [relativeDate],
	props: {
		comment: {
			type: Object,
			default: undefined,
		},

		reply: {
			type: Boolean,
			default: false,
		},

		preview: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['cancel'],
	setup() {
		const commentStore = useCommentStore()
		return { commentStore }
	},

	data() {
		return {
			edit: false,
			commentMsg: '',
		}
	},

	computed: {
		...mapState(useBoardStore, {
			currentBoard: (state) => state.currentBoard,
		}),

		canEdit() {
			return this.comment.actorId === getCurrentUser().uid
		},

		richText() {
			return (comment) => {
				let message = this.parsedMessage(comment.message)
				comment.mentions.forEach((mention) => {
					const itemKey = this.mentionPlaceholderKey(mention)
					this.mentionTokensInText(mention).forEach((token) => {
						message = message.split('@' + token).join(`{${itemKey}}`)
						message = message.split('@"' + token + '"').join(`{${itemKey}}`)
					})
				})
				return message
			}
		},

		richArgs() {
			return (comment) => {
				const mentions = [...comment.mentions]
				const result = mentions.reduce((result, item) => {
					const itemKey = this.mentionPlaceholderKey(item)
					const mentionUserId = item.mentionUserId ?? this.mentionIdentity(item)
					result[itemKey] = {
						component: AtMention,
						props: {
							user: mentionUserId,
							displayName: item.mentionDisplayName,
						},
					}
					return result
				}, {})
				return result
			}
		},

		parsedMessage() {
			return (message) => {
				const div = document.createElement('div')
				div.innerHTML = message
				return (div.textContent || div.innerText || '')
			}
		},

		formattedTimestamp() {
			return t('deck', 'Created:') + ' ' + moment(this.comment.creationDateTime).format('LLLL')
		},
	},

	methods: {
		mentionIdentity(mention) {
			const candidate = mention.mentionCloudId ?? mention.mentionId
			if (candidate?.startsWith('federated_user/')) {
				return candidate.substring('federated_user/'.length)
			}
			return candidate
		},

		mentionPlaceholderKey(mention) {
			return `user-${md5(this.mentionIdentity(mention))}`
		},

		mentionTokensInText(mention) {
			const tokens = new Set()
			const addTokenVariants = (value) => {
				if (!value) {
					return
				}
				tokens.add(value)
				if (value.startsWith('federated_user/')) {
					tokens.add(value.substring('federated_user/'.length))
				} else {
					tokens.add(`federated_user/${value}`)
				}
			}

			addTokenVariants(mention.mentionId)
			addTokenVariants(mention.mentionCloudId)
			return [...tokens]
		},

		replyTo() {
			this.commentStore.setReplyTo(this.comment)
		},

		showUpdateForm() {
			this.edit = true
			this.commentMsg = this.comment.message
		},

		hideUpdateForm() {
			this.commentMsg = ''
			this.edit = false
		},

		async updateComment(message) {
			const data = {
				comment: { id: this.comment.id, message },
				cardId: this.comment.objectId,
				boardId: this.currentBoard.id,
			}
			await this.commentStore.updateComment(data)
			this.hideUpdateForm()
		},

		deleteComment() {
			const data = {
				id: this.comment.id,
				cardId: this.comment.objectId,
				boardId: this.currentBoard.id,
			}
			this.commentStore.deleteComment(data)
		},
	},
}
</script>

<style scoped lang="scss">
	@use '../../css/comments.scss';

	.reply {
		margin: 0 0 0 var(--default-clickable-area);

		&.reply--preview {
			margin: 4px 0;
			padding: 8px;
			background-color: var(--color-background-hover);
			border-radius: var(--border-radius-large);

			.reply--wrapper {
				margin: 8px;
			}

			.reply--cancel {
				margin-inline-end: -12px;
				margin-top: -12px;
			}
		}

		.reply--wrapper {
			border-inline-start: 4px solid var(--color-border-dark);
			padding-inline-start: 8px;
		}

		&:deep(.rich-text--wrapper) {
			margin-top: -3px;
			color: var(--color-text-lighter);
		}

		.reply--header {
			display: flex;
		}

		.reply--hint {
			color: var(--color-text-lighter);
			flex-grow: 1;
		}

		.comment--content {
			margin: 0;
		}
	}

	.comment--content:deep {
		a {
			text-decoration: underline;
		}

		p {
			margin-bottom: 1em;
		}
	}
</style>
