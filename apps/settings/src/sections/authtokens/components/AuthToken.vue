<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { IToken } from '../store/authtoken.ts'

import { mdiAlertCircleOutline, mdiAndroid, mdiAppleIos, mdiAppleSafari, mdiCellphone, mdiCheck, mdiClockAlertOutline, mdiFirefox, mdiGoogleChrome, mdiKeyOutline, mdiLogout, mdiMicrosoftEdge, mdiMonitor, mdiPencilOutline, mdiRefresh, mdiShieldEditOutline, mdiTablet, mdiTrashCanOutline, mdiWeb } from '@mdi/js'
import { showConfirmation } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { formatRelativeTime, t } from '@nextcloud/l10n'
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcFormBoxButton from '@nextcloud/vue/components/NcFormBoxButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AuthTokenAccessDialog from './AuthTokenAccessDialog.vue'
import AuthTokenDeleteDialog from './AuthTokenDeleteDialog.vue'
import { TokenType, useAuthTokenStore } from '../store/authtoken.ts'
import { accessLabel } from '../utils/accessLevel.ts'
import { getExpiryState } from '../utils/expiry.ts'
import { detect } from '../utils/userAgentDetect.ts'

const props = defineProps<{
	/** The token shown in this row */
	token: IToken
}>()

const emit = defineEmits<{
	/** Regenerating removes this row, so the section asks for confirmation and shows the new password */
	regenerate: [label: string]
}>()

const productName = window.OC.theme.productName as string
const logoutUrl = loadState<Record<string, { href: string }>>('core', 'settingsNavEntries', {}).logout?.href
const expiredTokenRetention = loadState<number>('settings', 'expired_token_retention', 7 * 24 * 60 * 60)

const nameMap = {
	edge: 'Microsoft Edge',
	firefox: 'Firefox',
	chrome: 'Google Chrome',
	safari: 'Safari',
	androidChrome: t('settings', 'Google Chrome for Android'),
	iphone: 'iPhone',
	ipad: 'iPad',
	iosClient: t('settings', '{productName} iOS app', { productName }),
	androidClient: t('settings', '{productName} Android app', { productName }),
	iosTalkClient: t('settings', '{productName} Talk for iOS', { productName }),
	androidTalkClient: t('settings', '{productName} Talk for Android', { productName }),
	syncClient: t('settings', 'Sync client'),
	davx5: 'DAVx5',
	webPirate: 'WebPirate',
	sailfishBrowser: 'SailfishBrowser',
	neon: 'Neon',
}

const authTokenStore = useAuthTokenStore()

const nameField = useTemplateRef('input')
const actions = useTemplateRef('actions')

const actionOpen = ref(false)
const renaming = ref(false)
const newName = ref('')
const deleteDialogOpen = ref(false)
const accessDialogOpen = ref(false)

const canChangeScope = computed(() => props.token.type === TokenType.PERMANENT_TOKEN)
// The current session can only log out, and only when the backend has a logout URL
const hasActions = computed(() => !props.token.current || !!logoutUrl)
const access = computed(() => accessLabel(props.token.scope))
// Clients and apps keep using the old secret, a new one would only log them out
const canRegenerate = computed(() => canChangeScope.value && !props.token.current && props.token.canDelete
	&& (!props.token.origin || props.token.origin === 'app_password'))

const expiry = computed(() => getExpiryState(props.token.maxExpires, Date.now() / 1000))
/** When the server deletes the expired token, as ECMA timestamp (in ms) */
const removalDate = computed(() => ((props.token.maxExpires ?? 0) + expiredTokenRetention) * 1000)
// TRANSLATORS State of an app password that passed its expiration date, not a verb
const expiredLabel = t('settings', 'Expired')
// TRANSLATORS {date} is a relative time such as "in 3 days", or a date such as "February 14" when further away
const expiresText = computed(() => t('settings', 'Expires {date}', { date: formatRelativeTime((props.token.maxExpires ?? 0) * 1000) }, undefined, { escape: false }))
// TRANSLATORS {date} is a relative time such as "in 3 days", or a date such as "February 14"; the expired app password is deleted then
const removedText = computed(() => t('settings', 'Removed {date}', { date: formatRelativeTime(removalDate.value) }, undefined, { escape: false }))

watch(accessDialogOpen, (open) => {
	if (!open) {
		focusActions()
	}
})

/**
 * Object ob the current user agent used by the token
 * This either returns an object containing user agent information or `null` if unknown
 */
const client = computed(() => {
	// pretty format sync client user agent
	const matches = props.token.name.match(/Mozilla\/5\.0 \((\w+)\) (?:mirall|csyncoC)\/(\d+\.\d+\.\d+)/)

	if (matches) {
		return {
			id: 'syncClient',
			os: matches[1],
			version: matches[2],
		}
	}

	return detect(props.token.name)
})

/**
 * Last activity of the token as ECMA timestamp (in ms)
 */
const tokenLastActivity = computed(() => props.token.lastActivity * 1000)

/**
 * Icon to use for the current token
 */
const tokenIcon = computed(() => {
	// For custom created app tokens / app passwords
	if (props.token.type === TokenType.PERMANENT_TOKEN) {
		return mdiKeyOutline
	}

	switch (client.value?.id) {
		case 'edge':
			return mdiMicrosoftEdge
		case 'firefox':
			return mdiFirefox
		case 'chrome':
			return mdiGoogleChrome
		case 'safari':
			return mdiAppleSafari
		case 'androidChrome':
		case 'androidClient':
		case 'androidTalkClient':
			return mdiAndroid
		case 'iphone':
		case 'iosClient':
		case 'iosTalkClient':
			return mdiAppleIos
		case 'ipad':
			return mdiTablet
		case 'davx5':
			return mdiCellphone
		case 'syncClient':
			return mdiMonitor
		case 'webPirate':
		case 'sailfishBrowser':
		default:
			return mdiWeb
	}
})

/**
 * Label to be shown for current token
 */
const tokenLabel = computed(() => {
	if (props.token.current) {
		return t('settings', 'This session')
	}
	if (client.value === null) {
		return props.token.name
	}

	const name = nameMap[client.value.id]
	if (client.value.os) {
		return t('settings', '{client} - {version} ({system})', { client: name, system: client.value.os, version: client.value.version })
	} else if (client.value.version) {
		return t('settings', '{client} - {version}', { client: name, version: client.value.version })
	}
	return name
})

/**
 * If the current token is considered for remote wiping
 */
const wiping = computed(() => props.token.type === TokenType.WIPING_TOKEN)

/**
 * Allow or deny filesystem access for this token
 *
 * @param state - Whether the token may access the filesystem
 */
function updateFileSystemScope(state: boolean) {
	authTokenStore.setTokenScope(props.token, 'filesystem', state)
}

/**
 * Open the dialog to change what this token can reach
 */
function editAccess() {
	accessDialogOpen.value = true
}

/**
 * Show the rename form for this token
 */
function startRename() {
	// Close action (popover menu)
	actionOpen.value = false

	newName.value = props.token.name
	renaming.value = true
	nextTick(() => {
		nameField.value!.select()
	})
}

/**
 * Close the rename form without saving
 */
function cancelRename() {
	renaming.value = false
	focusActions()
}

/**
 * Move focus back to the row's actions menu
 */
async function focusActions() {
	await nextTick()
	actions.value?.$el.querySelector('button')?.focus()
}

/**
 * Ask for confirmation before revoking the token
 */
function revoke() {
	actionOpen.value = false
	deleteDialogOpen.value = true
}

/**
 * Revoke the token once the dialog was confirmed
 */
function confirmDelete() {
	authTokenStore.deleteToken(props.token)
}

/**
 * Save the new name and close the rename form
 */
async function rename() {
	renaming.value = false
	// The password confirmation holds focus until it closes, so refocus after it
	await authTokenStore.renameToken(props.token, newName.value)
	focusActions()
}

/**
 * Ask for confirmation, then mark the device for remote wipe
 */
async function wipe() {
	actionOpen.value = false
	const confirmed = await showConfirmation({
		name: t('settings', 'Confirm wipe'),
		text: t('settings', 'Do you really want to wipe your data from this device?'),
		labelConfirm: t('settings', 'Wipe device'),
		labelReject: t('settings', 'Cancel'),
		severity: 'warning',
	})
	if (confirmed) {
		authTokenStore.wipeToken(props.token)
	}
}
</script>

<template>
	<form
		v-if="token.canRename && renaming"
		:data-id="token.id"
		:class="$style.authToken__nameForm"
		@submit.prevent.stop="rename">
		<NcTextField
			ref="input"
			v-model="newName"
			:label="t('settings', 'Device name')"
			:showTrailingButton="true"
			:trailingButtonLabel="t('settings', 'Cancel renaming')"
			@trailingButtonClick="cancelRename"
			@keyup.esc="cancelRename" />
		<NcButton :aria-label="t('settings', 'Save new name')" variant="tertiary" type="submit">
			<template #icon>
				<NcIconSvgWrapper :path="mdiCheck" />
			</template>
		</NcButton>
	</form>
	<NcFormBoxButton
		v-else
		:class="$style.authToken"
		:data-id="token.id"
		:disabled="!hasActions"
		:aria-haspopup="token.current ? undefined : 'menu'"
		:aria-expanded="actionOpen ? 'true' : 'false'"
		@click="actionOpen = true">
		<span :class="$style.authToken__label">
			<span :class="$style.authToken__icon">
				<NcIconSvgWrapper inline :path="tokenIcon" :size="20" />
			</span>
			<span>{{ tokenLabel }}</span>
		</span>
		<template #description>
			<NcDateTime :class="$style.authToken__date" :ignoreSeconds="true" :timestamp="tokenLastActivity" />
			<template v-if="canChangeScope">
				· {{ access }}
			</template>
			<template v-if="wiping">
				· {{ t('settings', 'Marked for remote wipe') }}
			</template>
			<span v-if="expiry === 'expired'" :class="$style.authToken__expiry">
				<span :class="$style.authToken__separator"> · </span>
				<span :class="$style.authToken__expired">
					<NcIconSvgWrapper inline :path="mdiAlertCircleOutline" :size="16" />
					{{ expiredLabel }} · {{ removedText }}
				</span>
			</span>
			<span v-else-if="expiry !== 'none'" :class="$style.authToken__expiry">
				<span :class="$style.authToken__separator"> · </span>
				<span :class="{ [$style.authToken__expiringSoon]: expiry === 'soon' }">
					<NcIconSvgWrapper
						v-if="expiry === 'soon'"
						inline
						:path="mdiClockAlertOutline"
						:size="16" />
					{{ expiresText }}
				</span>
			</span>
		</template>
		<template #icon>
			<NcActions
				ref="actions"
				v-model:open="actionOpen"
				:class="$style.authToken__actions"
				forceMenu
				:title="t('settings', 'Device settings')"
				:aria-label="t('settings', 'Device settings')">
				<NcActionLink v-if="token.current && logoutUrl" :href="logoutUrl">
					<template #icon>
						<NcIconSvgWrapper :path="mdiLogout" directional />
					</template>
					{{ t('settings', 'Log out') }}
				</NcActionLink>
				<NcActionButton
					v-if="canRegenerate"
					closeAfterClick
					@click.stop.prevent="emit('regenerate', tokenLabel)">
					<template #icon>
						<NcIconSvgWrapper :path="mdiRefresh" />
					</template>
					{{ t('settings', 'Regenerate password') }}
				</NcActionButton>
				<NcActionButton
					v-if="canChangeScope"
					closeAfterClick
					@click.stop.prevent="editAccess">
					<template #icon>
						<NcIconSvgWrapper :path="mdiShieldEditOutline" />
					</template>
					{{ t('settings', 'Edit access') }}
				</NcActionButton>
				<!-- TODO: add text/longtext with some description -->
				<NcActionCheckbox
					v-if="canChangeScope && token.scope.scopes === undefined"
					:modelValue="token.scope.filesystem"
					@update:modelValue="updateFileSystemScope">
					{{ t('settings', 'Allow filesystem access') }}
				</NcActionCheckbox>
				<!-- TODO: add text/longtext with some description -->
				<NcActionButton
					v-if="token.canRename"
					@click.stop.prevent="startRename">
					<template #icon>
						<NcIconSvgWrapper :path="mdiPencilOutline" />
					</template>
					{{ t('settings', 'Rename') }}
				</NcActionButton>

				<!-- revoke & wipe -->
				<template v-if="token.canDelete">
					<template v-if="token.type !== TokenType.WIPING_TOKEN">
						<!-- TODO: add text/longtext with some description -->
						<NcActionButton
							@click.stop.prevent="revoke">
							<template #icon>
								<NcIconSvgWrapper :path="mdiTrashCanOutline" />
							</template>
							{{ t('settings', 'Revoke') }}
						</NcActionButton>
						<NcActionButton
							@click.stop.prevent="wipe">
							<template #icon>
								<NcIconSvgWrapper :path="mdiTrashCanOutline" />
							</template>
							{{ t('settings', 'Wipe device') }}
						</NcActionButton>
					</template>
					<NcActionButton
						v-else
						:name="t('settings', 'Revoke')"
						@click.stop.prevent="revoke">
						<template #icon>
							<NcIconSvgWrapper :path="mdiTrashCanOutline" />
						</template>
						{{ t('settings', 'Revoking this token might prevent the wiping of your device if it has not started the wipe yet.') }}
					</NcActionButton>
				</template>
			</NcActions>
		</template>
	</NcFormBoxButton>
	<AuthTokenAccessDialog
		v-if="accessDialogOpen"
		v-model:open="accessDialogOpen"
		:token="token" />
	<AuthTokenDeleteDialog
		v-if="deleteDialogOpen"
		v-model:open="deleteDialogOpen"
		:token="token"
		@confirm="confirmDelete" />
</template>

<style module>
/* Sizes the expiry line below against the row, not the window */
.authToken {
	container-type: inline-size;
}

.authToken__label {
	display: flex;
	align-items: flex-start;
	gap: calc(2 * var(--default-grid-baseline));
}

/* One line tall, so the icon centres on the title line when the label wraps */
.authToken__icon {
	display: flex;
	flex-shrink: 0;
	align-items: center;
	height: 1lh;
	/* Pull the glyph flush with the description; MDI icons have 2/24 inner padding */
	margin-inline-start: calc(-1 * var(--default-grid-baseline) / 2);
}

/* Lift the menu, and the date for its exact-time tooltip, above the row's full-size click target */
.authToken__actions,
.authToken__date {
	position: relative;
}

/* Narrow rows show the expiry on its own line */
@container (max-width: 400px) {
	.authToken__expiry {
		display: block;
	}

	.authToken__separator {
		display: none;
	}
}

/* Keeps the icon on the same line as its text */
.authToken__expired,
.authToken__expiringSoon {
	display: inline-block;
}

.authToken__expired {
	color: var(--color-error-text);
}

.authToken__expiringSoon {
	color: var(--color-warning-text);
}

.authToken__nameForm {
	display: flex;
	align-items: end;
	gap: var(--default-grid-baseline);
}
</style>
