<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-v-infinite-scroll="[infiniteHandler, {distance: 10, canLoadMore: () => commentStore.hasMoreComments(card.id)}]" class="comments">
		<div class="comment--header">
			<NcAvatar :user="currentUser.uid" />
			<span class="username">
				{{ currentUser.displayName }}
			</span>
		</div>

		<CommentItem
			v-if="commentStore.replyTo"
			:comment="commentStore.replyTo"
			:reply="true"
			:preview="true"
			@cancel="cancelReply" />
		<CommentForm ref="commentForm" v-model="newComment" @submit="createComment($event)" />

		<ul v-if="commentStore.getCommentsForCard(card.id).length > 0" id="commentsFeed">
			<CommentItem
				v-for="comment in commentStore.getCommentsForCard(card.id)"
				:key="comment.id"
				:comment="comment"
				@doReload="loadComments" />
		</ul>
		<div v-else-if="isLoading" class="icon icon-loading" />
		<div v-else class="emptycontent">
			<div :class="{ 'icon-comment': !error, 'icon-error': error }" />
			<p>{{ error || t('deck', 'No comments yet. Begin the discussion!') }}</p>
		</div>
	</div>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import { NcAvatar } from '@nextcloud/vue'
import { vInfiniteScroll } from '@vueuse/components'
import { mapState } from 'pinia'
import CommentForm from './CommentForm.vue'
import CommentItem from './CommentItem.vue'
import logger from '../../logger.js'
import { useBoardStore } from '../../stores/board.js'
import { useCommentStore } from '../../stores/comment.js'

export default {
	name: 'CardSidebarTabComments',
	components: {
		NcAvatar,
		CommentItem,
		CommentForm,
	},

	directives: {
		vInfiniteScroll,
	},

	props: {
		card: {
			type: Object,
			default: undefined,
		},

		tabQuery: {
			type: String,
			required: false,
			default: null,
		},
	},

	setup() {
		const commentStore = useCommentStore()
		return { commentStore }
	},

	data() {
		return {
			newComment: '',
			isLoading: false,
			currentUser: getCurrentUser(),
			error: null,
		}
	},

	computed: {
		...mapState(useBoardStore, {
			currentBoard: 'currentBoard',
		}),

		members() {
			return this.currentBoard.users
		},
	},

	watch: {
		card: {
			immediate: true,
			handler() {
				this.loadComments()
			},
		},

		'commentStore.replyTo'(replyTo) {
			if (replyTo) {
				this.$nextTick(() => {
					this.$refs.commentForm?.focus()
				})
			}
		},
	},

	methods: {
		async infiniteHandler() {
			this.error = null
			try {
				await this.loadMore()
			} catch (e) {
				logger.error('Failed to fetch more comments during infinite loading', { error: e })
				this.error = t('deck', 'Failed to load comments')
			}
		},

		async loadComments() {
			this.commentStore.setReplyTo(null)
			this.error = null
			this.isLoading = true
			try {
				await this.commentStore.fetchComments({ cardId: this.card.id })
				this.isLoading = false
				if (this.card.commentsUnread > 0) {
					await this.commentStore.markCommentsAsRead(this.card.id)
				}
			} catch (e) {
				this.isLoading = false
				logger.error('Failed to fetch more comments during infinite loading', { error: e })
				this.error = t('deck', 'Failed to load comments')
			}
		},

		async createComment(comment) {
			const commentObj = {
				cardId: this.card.id,
				comment,
			}
			await this.commentStore.createComment(commentObj)
			this.commentStore.setReplyTo(null)
			this.newComment = ''
			await this.loadComments()
		},

		async loadMore() {
			this.isLoading = true
			await this.commentStore.fetchMore({ cardId: this.card.id })
			this.isLoading = false
		},

		cancelReply() {
			this.commentStore.setReplyTo(null)
		},
	},
}
</script>

<style scoped lang="scss">
	@use '../../css/comments.scss';
</style>
