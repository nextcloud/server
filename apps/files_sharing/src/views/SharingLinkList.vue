<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<ul
		v-if="canLinkShare"
		:aria-label="t('files_sharing', 'Link shares')"
		class="sharing-link-list">
		<!-- Else we display the list -->
		<template v-if="hasShares">
			<!-- using shares[index] to work with v-model -->
			<SharingEntryLink
				v-for="(share, index) in shares"
				:key="share.id"
				ref="entries"
				v-model:share="shares[index]"
				:index="shares.length > 1 ? index + 1 : null"
				:can-reshare="canReshare"
				:canCreateShare="canCreateShare"
				:file-info="fileInfo"
				@add:share="addShare"
				@update:share="awaitForShare"
				@remove:share="removeShare"
				@open-sharing-details="openSharingDetails(share)" />
		</template>

		<!-- If no link shares, show the add link default entry -->
		<SharingEntryLink
			v-if="!hasLinkShares && canCreateShare"
			:canCreateShare="canCreateShare"
			:can-reshare="canReshare"
			:file-info="fileInfo"
			@add:share="addShare" />
	</ul>
</template>

<script>
import { getCapabilities } from '@nextcloud/capabilities'
import { t } from '@nextcloud/l10n'
import { ShareType } from '@nextcloud/sharing'
import { toRaw } from 'vue'
import SharingEntryLink from '../components/SharingEntryLink.vue'
import ShareDetails from '../mixins/ShareDetails.js'

/** @typedef {import('../models/Share.js').default} Share */
export default {
	name: 'SharingLinkList',

	components: {
		SharingEntryLink,
	},

	mixins: [ShareDetails],

	props: {
		fileInfo: {
			type: Object,
			required: true,
		},

		shares: {
			type: Array,
			required: true,
		},

		canReshare: {
			type: Boolean,
			required: true,
		},
		canCreateShare: {
			type: Boolean,
			required: true,
		},
	},

	data() {
		return {
			canLinkShare: getCapabilities().files_sharing.public.enabled,
		}
	},

	computed: {
		/**
		 * Do we have link shares?
		 * Using this to still show the `new link share`
		 * button regardless of mail shares
		 *
		 * @return {Array}
		 */
		hasLinkShares() {
			return this.shares.filter((share) => share.type === ShareType.Link).length > 0
		},

		/**
		 * Do we have any link or email shares?
		 *
		 * @return {boolean}
		 */
		hasShares() {
			return this.shares.length > 0
		},
	},

	methods: {
		t,

		/**
		 * Add a new share into the link shares list
		 * and return the newly created share component
		 *
		 * @param {Share} share the share to add to the array
		 * @param {Function} resolve a function to run after the share is added and its component initialized
		 */
		addShare(share, resolve) {
			// eslint-disable-next-line vue/no-mutating-props
			this.shares.push(share)
			this.awaitForShare(share, resolve)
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
				const newShare = this.$refs.entries?.find((component) => toRaw(component.share) === toRaw(share))
				if (newShare) {
					resolve(newShare)
				}
			})
		},

		/**
		 * Remove a share from the shares list
		 *
		 * @param {Share} share the share to remove
		 */
		removeShare(share) {
			const index = this.shares.findIndex((item) => item === share)
			// eslint-disable-next-line vue/no-mutating-props
			this.shares.splice(index, 1)
		},
	},
}
</script>
