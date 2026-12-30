<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div v-element-visibility="onVisibilityChange" class="comments">
		<!-- Editor -->
		<CommentEntry
			v-bind="editorData"
			editor
			:autoComplete
			:resourceType
			:userData
			:resourceId="currentResourceId"
			class="comments__writer"
			@new="onNewComment" />

		<template v-if="!isFirstLoading">
			<NcEmptyContent
				v-if="!hasComments && done"
				class="comments__empty"
				:name="t('comments', 'No comments yet, start the conversation!')">
				<template #icon>
					<IconMessageReplyTextOutline />
				</template>
			</NcEmptyContent>
			<ul v-else>
				<!-- Comments -->
				<CommentEntry
					v-for="comment in comments"
					:key="comment.props.id"
					v-model="comment.props.message"
					tag="li"
					v-bind="comment.props"
					:autoComplete
					:resourceType
					:resourceId="currentResourceId"
					:userData="genMentionsData(comment.props.mentions)"
					class="comments__list"
					@delete="onDelete" />
			</ul>

			<!-- Loading more message -->
			<NcLoadingIcon v-if="loading && !isFirstLoading" class="comments__info" :size="28" />

			<div v-else-if="hasComments && done" class="comments__info">
				{{ t('comments', 'No more messages') }}
			</div>

			<!-- Error message -->
			<template v-else-if="error">
				<NcEmptyContent class="comments__error" :name="error">
					<template #icon>
						<IconAlertCircleOutline />
					</template>
				</NcEmptyContent>
				<NcButton class="comments__retry" @click="getComments">
					<template #icon>
						<IconRefresh />
					</template>
					{{ t('comments', 'Retry') }}
				</NcButton>
			</template>
		</template>
		<NcLoadingIcon v-else class="comments__loading" :size="28" />
	</div>
</template>

<script>
import { showError } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { vElementVisibility as elementVisibility } from '@vueuse/components'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import IconAlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import IconMessageReplyTextOutline from 'vue-material-design-icons/MessageReplyTextOutline.vue'
import IconRefresh from 'vue-material-design-icons/Refresh.vue'
import CommentEntry from '../components/CommentEntry.vue'
import logger from '../logger.ts'
import CommentView from '../mixins/CommentView.ts'
import { DEFAULT_LIMIT, getComments } from '../services/GetComments.ts'
import { markCommentsAsRead } from '../services/ReadComments.ts'
import cancelableRequest from '../utils/cancelableRequest.ts'

export default {
	name: 'CommentsApp',

	components: {
		CommentEntry,
		NcEmptyContent,
		NcButton,
		NcLoadingIcon,
		IconRefresh,
		IconMessageReplyTextOutline,
		IconAlertCircleOutline,
	},

	directives: {
		elementVisibility,
	},

	mixins: [CommentView],

	expose: ['update'],

	data() {
		return {
			error: '',
			loading: false,
			done: false,
			isVisible: false,

			offset: 0,
			comments: [],

			cancelRequest: () => {},

			Comment,
			userData: {},
		}
	},

	computed: {
		hasComments() {
			return this.comments.length > 0
		},

		isFirstLoading() {
			return this.loading && this.offset === 0
		},
	},

	watch: {
		resourceId() {
			this.currentResourceId = this.resourceId
		},
	},

	mounted() {
		this.getComments()
	},

	methods: {
		t,

		async onVisibilityChange(isVisible) {
			this.isVisible = isVisible
			await this.markAsRead()
		},

		/**
		 * Mark the comments as read once they are shown: the tab is visible
		 * and the first page of comments is loaded
		 */
		async markAsRead() {
			if (!this.isVisible || this.offset === 0) {
				return
			}

			try {
				await markCommentsAsRead(this.resourceType, this.currentResourceId, new Date())
			} catch (e) {
				showError(e.message || t('comments', 'Failed to mark comments as read'))
			}
		},

		/**
		 * Update current resourceId and fetch new data
		 *
		 * @param {number} resourceId the current resourceId (fileId...)
		 */
		async update(resourceId) {
			this.currentResourceId = resourceId
			this.resetState()
			await this.getComments()
		},

		/**
		 * Ran when the bottom of the tab is reached
		 */
		onScrollBottomReached() {
			/**
			 * Do not fetch more if we:
			 * - are showing an error
			 * - already fetched everything
			 * - are currently loading
			 */
			if (this.error || this.done || this.loading) {
				return
			}
			this.getComments()
		},

		/**
		 * Get the existing shares infos
		 */
		async getComments() {
			// Cancel any ongoing request
			this.cancelRequest()

			// Init cancellable request
			const { request, abort } = cancelableRequest(getComments)
			this.cancelRequest = abort

			try {
				this.loading = true
				this.error = ''

				// Fetch comments
				const { data: comments } = await request({
					resourceType: this.resourceType,
					resourceId: this.currentResourceId,
				}, { offset: this.offset }) || { data: [] }

				logger.debug(`Processed ${comments.length} comments`, { comments })

				// We received less than the requested amount,
				// we're done fetching comments
				if (comments.length < DEFAULT_LIMIT) {
					this.done = true
				}

				// Ensure actor id is a string
				for (const comment of comments) {
					comment.props.actorId = comment.props.actorId.toString()
				}

				// Insert results
				this.comments = [...this.comments, ...comments]

				// Increase offset for next fetch
				const isFirstPage = this.offset === 0
				this.offset += DEFAULT_LIMIT

				if (isFirstPage) {
					this.markAsRead()
				}
			} catch (error) {
				// A newer request replaced this one and owns the state now
				if (this.cancelRequest !== abort) {
					return
				}
				this.error = t('comments', 'Unable to load the comments list')
				logger.error('Error loading the comments list', { error })
			} finally {
				if (this.cancelRequest === abort) {
					this.loading = false
				}
			}
		},

		/**
		 * Add newly created comment to the list
		 *
		 * @param {object} comment the new comment
		 */
		onNewComment(comment) {
			this.comments.unshift(comment)
		},

		/**
		 * Remove deleted comment from the list
		 *
		 * @param {number} id the deleted comment
		 */
		onDelete(id) {
			const index = this.comments.findIndex((comment) => comment.props.id === id)
			if (index > -1) {
				this.comments.splice(index, 1)
			} else {
				logger.error('Could not find the deleted comment in the list', { id })
			}
		},

		/**
		 * Reset the current view to its default state
		 */
		resetState() {
			this.error = ''
			this.loading = false
			this.done = false
			this.offset = 0
			this.comments = []
		},
	},
}
</script>

<style lang="scss" scoped>
.comments {
	min-height: 100%;
	display: flex;
	flex-direction: column;

	&__empty,
	&__error,
	&__loading {
		flex: 1 0;
	}

	&__retry {
		margin: 0 auto;
	}

	&__info {
		height: 60px;
		color: var(--color-text-maxcontrast);
		text-align: center;
		line-height: 60px;
	}
}
</style>
