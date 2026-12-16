<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="sharingTab" :class="{ 'icon-loading': loading && !config.sharingDialogEnabled }">
		<!-- error message -->
		<div v-if="error" class="emptycontent" :class="{ emptyContentWithSections: hasExternalSections }">
			<div class="icon icon-error" />
			<h2>{{ error }}</h2>
		</div>

		<!-- shares content -->
		<div
			v-show="!showSharingDetailsView"
			class="sharingTab__content">
			<!-- shared with me information -->
			<ul v-if="isSharedWithMe">
				<SharingEntrySimple v-bind="sharedWithMe" class="sharing-entry__reshare">
					<template #avatar>
						<NcAvatar
							:user="sharedWithMe.user"
							:displayName="sharedWithMe.displayName"
							class="sharing-entry__avatar" />
					</template>
				</SharingEntrySimple>
			</ul>

			<!-- Unified sharing dialog entry point (replaces the inline inputs) -->
			<NcButton
				v-if="config.sharingDialogEnabled"
				class="sharingTab__share-button"
				:disabled="!canCreateShare"
				variant="primary"
				wide
				@click="openShareDialog">
				<template #icon>
					<ShareVariantIcon :size="20" />
				</template>
				{{ t('files_sharing', 'Share') }}
			</NcButton>

			<!-- Unified flat share list: all shares, ordered by permission -->
			<section v-if="config.sharingDialogEnabled">
				<UnifiedShareListSkeleton v-if="loading" />
				<UnifiedShareList
					v-else
					:shares="unifiedShares"
					:fileInfo="fileInfo"
					@refresh="getUnifiedShares(false)" />
				<!-- internal link copy -->
				<SharingEntryInternal :fileInfo="fileInfo" />
			</section>

			<section v-if="!config.sharingDialogEnabled">
				<div class="section-header">
					<h4>{{ config.showExternalSharing ? t('files_sharing', 'Internal shares') : t('files_sharing', 'Shares') }}</h4>
					<NcPopover popupRole="dialog">
						<template #trigger>
							<NcButton
								class="hint-icon"
								variant="tertiary-no-background"
								:aria-label="t('files_sharing', 'Internal shares explanation')">
								<template #icon>
									<InfoIcon :size="20" />
								</template>
							</NcButton>
						</template>
						<p class="hint-body">
							{{ internalSharesHelpText }}
						</p>
					</NcPopover>
				</div>
				<!-- add new share input -->
				<SharingInput
					v-if="!loading && !config.sharingDialogEnabled"
					:canReshare="canCreateShare"
					:fileInfo="fileInfo"
					:linkShares="linkShares"
					:reshare="reshare"
					:shares="shares"
					:placeholder="internalShareInputPlaceholder"
					@open-sharing-details="toggleShareDetailsView" />

				<!-- other shares list -->
				<SharingList
					v-if="!loading"
					ref="shareList"
					:shares="shares"
					:fileInfo="fileInfo"
					@open-sharing-details="toggleShareDetailsView" />

				<!-- inherited shares -->
				<SharingInherited v-if="canReshare && !loading" :fileInfo="fileInfo" />

				<!-- internal link copy -->
				<SharingEntryInternal :fileInfo="fileInfo" />
			</section>

			<section v-if="config.showExternalSharing && !config.sharingDialogEnabled">
				<div class="section-header">
					<h4>{{ t('files_sharing', 'External shares') }}</h4>
					<NcPopover popupRole="dialog">
						<template #trigger>
							<NcButton
								class="hint-icon"
								variant="tertiary-no-background"
								:aria-label="t('files_sharing', 'External shares explanation')">
								<template #icon>
									<InfoIcon :size="20" />
								</template>
							</NcButton>
						</template>
						<p class="hint-body">
							{{ externalSharesHelpText }}
						</p>
					</NcPopover>
				</div>
				<SharingInput
					v-if="!loading && !config.sharingDialogEnabled"
					:canReshare="canCreateShare"
					:fileInfo="fileInfo"
					:linkShares="linkShares"
					:isExternal="true"
					:placeholder="externalShareInputPlaceholder"
					:reshare="reshare"
					:shares="shares"
					@open-sharing-details="toggleShareDetailsView" />
				<!-- Non link external shares list -->
				<SharingList
					v-if="!loading"
					:shares="externalShares"
					:fileInfo="fileInfo"
					@open-sharing-details="toggleShareDetailsView" />
				<!-- link shares list -->
				<SharingLinkList
					v-if="!loading && isLinkSharingAllowed"
					ref="linkShareList"
					:canReshare="canReshare"
					:canCreateShare="canCreateShare"
					:fileInfo="fileInfo"
					:shares="linkShares"
					@open-sharing-details="toggleShareDetailsView" />
			</section>

			<section v-if="hasExternalSections && !showSharingDetailsView">
				<div class="section-header">
					<h4>{{ t('files_sharing', 'Additional shares') }}</h4>
					<NcPopover popupRole="dialog">
						<template #trigger>
							<NcButton
								class="hint-icon"
								variant="tertiary-no-background"
								:aria-label="t('files_sharing', 'Additional shares explanation')">
								<template #icon>
									<InfoIcon :size="20" />
								</template>
							</NcButton>
						</template>
						<p class="hint-body">
							{{ additionalSharesHelpText }}
						</p>
					</NcPopover>
				</div>
				<!-- additional entries, use it with cautious -->
				<SidebarTabExternalSection
					v-for="section in sortedExternalSections"
					:key="section.id"
					:section="section"
					:node="fileInfo.node /* TODO: Fix once we have proper Node API */"
					class="sharingTab__additionalContent" />

				<!-- legacy sections: TODO: Remove as soon as possible -->
				<SidebarTabExternalSectionLegacy
					v-for="(section, index) in legacySections"
					:key="index"
					:fileInfo="fileInfo"
					:sectionCallback="section"
					class="sharingTab__additionalContent" />

				<!-- projects (deprecated as of NC25 (replaced by related_resources) - see instance config "projects.enabled" ; ignore this / remove it / move into own section) -->
				<div
					v-if="projectsEnabled"
					v-show="!showSharingDetailsView && fileInfo"
					class="sharingTab__additionalContent">
					<NcCollectionList
						:id="`${fileInfo.id}`"
						type="file"
						:name="fileInfo.name" />
				</div>
			</section>
		</div>

		<!-- share details -->
		<SharingDetailsTab
			v-if="showSharingDetailsView"
			:fileInfo="shareDetailsData.fileInfo"
			:share="shareDetailsData.share"
			@close-sharing-details="toggleShareDetailsView"
			@add:share="addShare"
			@remove:share="removeShare" />
	</div>
</template>

<script>
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { getCapabilities } from '@nextcloud/capabilities'
import { orderBy } from '@nextcloud/files'
import { loadState } from '@nextcloud/initial-state'
import { formatRelativeTime } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { ShareType } from '@nextcloud/sharing'
import { getSidebarSections } from '@nextcloud/sharing/ui'
import { toRaw } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCollectionList from '@nextcloud/vue/components/NcCollectionList'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import InfoIcon from 'vue-material-design-icons/InformationOutline.vue'
import ShareVariantIcon from 'vue-material-design-icons/ShareVariant.vue'
import SharingEntryInternal from '../components/SharingEntryInternal.vue'
import SharingEntrySimple from '../components/SharingEntrySimple.vue'
import SharingInput from '../components/SharingInput.vue'
import SidebarTabExternalSection from '../components/SidebarTabExternal/SidebarTabExternalSection.vue'
import SidebarTabExternalSectionLegacy from '../components/SidebarTabExternal/SidebarTabExternalSectionLegacy.vue'
import UnifiedShareList from '../components/UnifiedShareList.vue'
import UnifiedShareListSkeleton from '../components/UnifiedShareListSkeleton.vue'
import SharingDetailsTab from './SharingDetailsTab.vue'
import SharingInherited from './SharingInherited.vue'
import SharingLinkList from './SharingLinkList.vue'
import SharingList from './SharingList.vue'
import { isShareCreationDisabled } from '../../../files/src/utils/permissions.ts'
import ShareDetails from '../mixins/ShareDetails.js'
import Share from '../models/Share.ts'
import Config from '../services/ConfigService.ts'
import logger from '../services/logger.ts'
import { openShareCreateDialog } from '../services/SharingDialog.ts'
import { getSharesForNode } from '../services/unifiedShares.ts'
import { originalShareLabel, shareWithTitle } from '../utils/SharedWithMe.js'

const productName = window.OC.theme.productName

export default {
	name: 'SharingTab',

	components: {
		InfoIcon,
		NcAvatar,
		NcButton,
		NcCollectionList,
		NcPopover,
		ShareVariantIcon,
		SharingEntryInternal,
		SharingEntrySimple,
		SharingInherited,
		SharingInput,
		SharingLinkList,
		SharingList,
		SharingDetailsTab,
		SidebarTabExternalSection,
		SidebarTabExternalSectionLegacy,
		UnifiedShareList,
		UnifiedShareListSkeleton,
	},

	mixins: [ShareDetails],

	props: {
		fileInfo: {
			type: Object,
			required: true,
		},
	},

	data() {
		return {
			config: new Config(),
			deleteEvent: null,
			error: '',
			expirationInterval: null,
			loading: true,

			// reshare Share object
			reshare: null,
			sharedWithMe: {},
			shares: [],
			linkShares: [],
			externalShares: [],
			// Flat list of unified-API shares (new sidebar), used when the dialog is enabled
			unifiedShares: [],

			legacySections: OCA.Sharing.ShareTabSections.getSections(),
			sections: getSidebarSections(),

			projectsEnabled: loadState('core', 'projects_enabled', false),
			showSharingDetailsView: false,
			shareDetailsData: {},
			returnFocusElement: null,

			internalSharesHelpText: t('files_sharing', 'Share files within your organization. Recipients who can already view the file can also use this link for easy access.'),
			externalSharesHelpText: t('files_sharing', 'Share files with others outside your organization via public links and email addresses. You can also share to {productName} accounts on other instances using their federated cloud ID.', { productName }),
			additionalSharesHelpText: t('files_sharing', 'Shares from apps or other sources which are not included in internal or external shares.'),
		}
	},

	computed: {
		/**
		 * Are any sections registered by other apps.
		 *
		 * @return {boolean}
		 */
		hasExternalSections() {
			return this.sections.length > 0 || this.legacySections.length > 0
		},

		sortedExternalSections() {
			return this.sections
				.filter((section) => section.enabled(this.fileInfo.node))
				.sort((a, b) => a.order - b.order)
		},

		/**
		 * Is this share shared with me?
		 *
		 * @return {boolean}
		 */
		isSharedWithMe() {
			return !!this.sharedWithMe?.user
		},

		/**
		 * Is link sharing allowed for the current user?
		 *
		 * @return {boolean}
		 */
		isLinkSharingAllowed() {
			const currentUser = getCurrentUser()
			if (!currentUser) {
				return false
			}

			const capabilities = getCapabilities()
			const publicSharing = capabilities.files_sharing?.public || {}
			return publicSharing.enabled === true
		},

		canReshare() {
			return !!(this.fileInfo.permissions & OC.PERMISSION_SHARE)
				|| !!(this.reshare && this.reshare.hasSharePermission && this.config.isResharingAllowed)
		},

		canCreateShare() {
			return this.canReshare && !isShareCreationDisabled(this.fileInfo.node)
		},

		internalShareInputPlaceholder() {
			const hasFederation = this.config.showFederatedSharesAsInternal && this.config.isFederationEnabled
			if (hasFederation && this.config.teamsEnabled) {
				// TRANSLATORS: Type as in with a keyboard
				return t('files_sharing', 'Type names, teams, federated cloud IDs')
			}
			if (this.config.teamsEnabled) {
				// TRANSLATORS: Type as in with a keyboard
				return t('files_sharing', 'Type names or teams')
			}
			if (hasFederation) {
				// TRANSLATORS: Type as in with a keyboard
				return t('files_sharing', 'Type names or federated cloud IDs')
			}
			// TRANSLATORS: Type as in with a keyboard
			return t('files_sharing', 'Type names')
		},

		externalShareInputPlaceholder() {
			if (!this.isLinkSharingAllowed) {
				// TRANSLATORS: Type as in with a keyboard
				return this.config.isFederationEnabled ? t('files_sharing', 'Type a federated cloud ID') : ''
			}
			return !this.config.showFederatedSharesAsInternal && !this.config.isFederationEnabled
				// TRANSLATORS: Type as in with a keyboard
				? t('files_sharing', 'Type an email')
				// TRANSLATORS: Type as in with a keyboard
				: t('files_sharing', 'Type an email or federated cloud ID')
		},

		/**
		 * Source name of the received share when it differs from the current name.
		 *
		 * @return {string}
		 */
		originalDisplayName() {
			return this.fileInfo?.attributes?.['original-displayname'] || ''
		},
	},

	watch: {
		fileInfo: {
			immediate: true,
			handler(newValue, oldValue) {
				if (oldValue?.id === undefined || oldValue?.id !== newValue?.id) {
					this.resetState()
					this.getShares()
				}
			},
		},
	},

	methods: {
		/**
		 * Open the unified sharing dialog to create a share for the current node.
		 */
		async openShareDialog() {
			try {
				await openShareCreateDialog(this.fileInfo.node)
			} catch (error) {
				logger.error('Failed to open the sharing dialog', { error })
			} finally {
				// The dialog writes straight to the backend, so pick up whatever it
				// created (or changed) once it closes.
				await this.getUnifiedShares(false)
			}
		},

		/**
		 * Get the existing shares infos
		 */
		async getShares() {
			// New unified sidebar: a single flat list from the unified sharing API.
			if (this.config.sharingDialogEnabled) {
				return this.getUnifiedShares()
			}
			try {
				this.loading = true

				// init params
				const shareUrl = generateOcsUrl('apps/files_sharing/api/v1/shares')
				const format = 'json'
				// TODO: replace with proper getFUllpath implementation of our own FileInfo model
				const path = (this.fileInfo.path + '/' + this.fileInfo.name).replace('//', '/')

				// fetch shares
				const fetchShares = axios.get(shareUrl, {
					params: {
						format,
						path,
						reshares: true,
					},
				})
				const fetchSharedWithMe = axios.get(shareUrl, {
					params: {
						format,
						path,
						shared_with_me: true,
					},
				})

				// wait for data
				const [shares, sharedWithMe] = await Promise.all([fetchShares, fetchSharedWithMe])
				this.loading = false

				// process results
				this.processSharedWithMe(sharedWithMe)
				this.processShares(shares)
			} catch (error) {
				if (error?.response?.data?.ocs?.meta?.message) {
					this.error = error.response.data.ocs.meta.message
				} else {
					this.error = t('files_sharing', 'Unable to load the shares list')
				}
				this.loading = false
				logger.error('Error loading the shares list', error)
			}
		},

		/**
		 * Get the existing shares from the unified sharing API as one flat list.
		 *
		 * @param {boolean} showLoading Toggle the loading state (unmounts the
		 *   list). Skipped on in-place refreshes so keyed rows keep their state
		 *   (e.g. an expanded recipient group).
		 */
		async getUnifiedShares(showLoading = true) {
			try {
				if (showLoading) {
					this.loading = true
				}
				this.unifiedShares = await getSharesForNode(this.fileInfo.node)
			} catch (error) {
				if (error?.response?.data?.ocs?.meta?.message) {
					this.error = error.response.data.ocs.meta.message
				} else {
					this.error = t('files_sharing', 'Unable to load the shares list')
				}
				logger.error('Error loading the unified shares list', error)
			} finally {
				this.loading = false
			}
		},

		/**
		 * Reset the current view to its default state
		 */
		resetState() {
			clearInterval(this.expirationInterval)
			this.loading = true
			this.error = ''
			this.sharedWithMe = {}
			this.shares = []
			this.linkShares = []
			this.externalShares = []
			this.unifiedShares = []
			this.showSharingDetailsView = false
			this.shareDetailsData = {}
		},

		/**
		 * Update sharedWithMe.extra with the appropriate
		 * expiration time left
		 *
		 * @param {Share} share the sharedWith Share object
		 */
		updateExpirationSubtitle(share) {
			const expiration = new Date(share.expireDate).getTime()
			this.sharedWithMe.extra = t('files_sharing', 'Expires {relativetime}', {
				relativetime: formatRelativeTime(expiration),
			})

			// share have expired
			if (Date.now() > expiration) {
				clearInterval(this.expirationInterval)
				// TODO: clear ui if share is expired
				this.sharedWithMe.extra = t('files_sharing', 'this share just expired.')
			}
		},

		/**
		 * Process the current shares data
		 * and init shares[]
		 *
		 * @param {object} share the share ocs api request data
		 * @param {object} share.data the request data
		 */
		processShares({ data }) {
			if (data.ocs && data.ocs.data && data.ocs.data.length > 0) {
				const shares = orderBy(
					data.ocs.data.map((share) => new Share(share)),
					[
						// First order by the "share with" label
						(share) => share.shareWithDisplayName,
						// Then by the label
						(share) => share.label,
						// And last resort order by createdTime
						(share) => share.createdTime,
					],
				)

				for (const share of shares) {
					const shareList = this.findShareListByShare(share)
					shareList.push(share)
				}

				logger.debug(`Processed ${this.linkShares.length} link share(s)`)
				logger.debug(`Processed ${this.shares.length} share(s)`)
				logger.debug(`Processed ${this.externalShares.length} external share(s)`)
			}
		},

		/**
		 * Process the sharedWithMe share data
		 * and init sharedWithMe
		 *
		 * @param {object} share the share ocs api request data
		 * @param {object} share.data the request data
		 */
		processSharedWithMe({ data }) {
			if (data.ocs && data.ocs.data && data.ocs.data[0]) {
				const share = new Share(data)
				const title = shareWithTitle(share)
				const originalDisplayName = share.originalDisplayName || this.originalDisplayName
				const displayName = share.ownerDisplayName
				const user = share.owner

				this.sharedWithMe = {
					displayName,
					title,
					subtitle: originalShareLabel(originalDisplayName),
					user,
				}
				this.reshare = share

				// If we have an expiration date, use it as extra
				// Refresh the status every 10s and clear if expired
				if (share.expireDate && new Date(share.expireDate).getTime() > Date.now()) {
					// first update
					this.updateExpirationSubtitle(share)
					// interval update
					this.expirationInterval = setInterval(this.updateExpirationSubtitle, 10000, share)
				}
			} else if (this.fileInfo && this.fileInfo.shareOwnerId !== undefined ? this.fileInfo.shareOwnerId !== getCurrentUser().uid : false) {
				// Fallback to compare owner and current user.
				this.sharedWithMe = {
					displayName: this.fileInfo.shareOwner,
					title: shareWithTitle({
						type: ShareType.User,
						ownerDisplayName: this.fileInfo.shareOwner,
					}),

					subtitle: originalShareLabel(this.originalDisplayName),
					user: this.fileInfo.shareOwnerId,
				}
			}
		},

		/**
		 * Add a new share into the shares list
		 * and return the newly created share component
		 *
		 * @param {Share} share the share to add to the array
		 * @param {Function} [resolve] a function to run after the share is added and its component initialized
		 */
		addShare(share, resolve = () => { }) {
			const shareList = this.findShareListByShare(share)
			shareList.unshift(share)
			this.awaitForShare(share, resolve)
		},

		/**
		 * Remove a share from the shares list
		 *
		 * @param {Share} share the share to remove
		 */
		removeShare(share) {
			this.removeShareFromList(this.findShareListByShare(share), share)
		},

		findShareListByShare(share) {
			if (share.type === ShareType.Remote || share.type === ShareType.RemoteGroup) {
				if (this.config.showFederatedSharesToTrustedServersAsInternal) {
					return share.isTrustedServer ? this.shares : this.externalShares
				} else if (this.config.showFederatedSharesAsInternal) {
					return this.shares
				} else {
					return this.externalShares
				}
			} else if (share.type === ShareType.Email || share.type === ShareType.Link) {
				return this.linkShares
			} else {
				return this.shares
			}
		},

		removeShareFromList(shareList, share) {
			const index = shareList.findIndex((item) => item.id === share.id)
			if (index !== -1) {
				shareList.splice(index, 1)
			}
		},

		/**
		 * Await for next tick and render after the list updated
		 * Then resolve with the matched vue component of the
		 * provided share object
		 *
		 * @param {Share} share newly created share
		 * @param {Function} resolve a function to execute after
		 */
		awaitForShare(share, resolve) {
			this.$nextTick(() => {
				let listComponent = this.$refs.shareList
				// Only mail shares comes from the input, link shares
				// are managed internally in the SharingLinkList component
				if (share.type === ShareType.Email) {
					listComponent = this.$refs.linkShareList
				}
				const newShare = listComponent?.$refs.entries?.find((component) => toRaw(component.share) === toRaw(share))
				if (newShare) {
					resolve(newShare)
				}
			})
		},

		toggleShareDetailsView(eventData) {
			if (!this.showSharingDetailsView) {
				const isAction = Array.from(document.activeElement.classList)
					.some((className) => className.startsWith('action-'))
				if (isAction) {
					const menuId = document.activeElement.closest('[role="menu"]')?.id
					this.returnFocusElement = document.querySelector(`[aria-controls="${menuId}"]`)
				} else {
					this.returnFocusElement = document.activeElement
				}
			}

			if (eventData) {
				this.shareDetailsData = eventData
			}

			this.showSharingDetailsView = !this.showSharingDetailsView

			if (!this.showSharingDetailsView) {
				this.$nextTick(() => { // Wait for next tick as the element must be visible to be focused
					this.returnFocusElement?.focus()
					this.returnFocusElement = null
				})
			}
		},
	},
}
</script>

<style scoped lang="scss">
.emptyContentWithSections {
	margin: 1rem auto;
}

.sharingTab {
	position: relative;
	height: 100%;

	&__content {
		padding: 0 6px;

		// Space between the big Share button and the list of shares below.
		.sharingTab__share-button {
			margin-block-end: 12px;
		}

		section {
			padding-bottom: 16px;

			.section-header {
				margin-top: 2px;
				margin-bottom: 2px;
				display: flex;
				align-items: center;
				padding-bottom: 4px;

				h4 {
					margin: 0;
					font-size: 16px;
				}

				.visually-hidden {
					display: none;
				}

				.hint-icon {
					color: var(--color-primary-element);
				}

			}

		}

		& > section:not(:last-child) {
			border-bottom: 2px solid var(--color-border);
		}

	}

	&__additionalContent {
		margin: var(--default-clickable-area) 0;
	}
}

.hint-body {
	max-width: 300px;
	padding: var(--border-radius-element);
}
</style>
