<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { IToken, ITokenResponse } from '../store/authtoken.ts'

import { mdiLogoutVariant } from '@mdi/js'
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxButton from '@nextcloud/vue/components/NcFormBoxButton'
import NcFormGroup from '@nextcloud/vue/components/NcFormGroup'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import SettingsColumn from '../../../components/SettingsColumn.vue'
import AuthToken from './AuthToken.vue'
import AuthTokenRegenerateDialog from './AuthTokenRegenerateDialog.vue'
import AuthTokenRevokeAllDialog from './AuthTokenRevokeAllDialog.vue'
import AuthTokenSetup from './AuthTokenSetup.vue'
import AuthTokenSetupDialog from './AuthTokenSetupDialog.vue'
import logger from '../../../logger.ts'
import { useAuthTokenStore } from '../store/authtoken.ts'

const authTokenStore = useAuthTokenStore()

const canCreateToken = loadState<boolean>('settings', 'can_create_app_token')
const revokeAllDialogOpen = ref(false)
const regeneratedToken = ref<ITokenResponse | null>(null)
/** Token waiting for the user to confirm regenerating it, with its row label */
const regenerating = ref<{ token: IToken, label: string } | null>(null)

const showAppPasswords = computed(() => canCreateToken || authTokenStore.appPasswords.length > 0)

/**
 * Revoke every token except the current session
 */
function revokeAllOthers() {
	authTokenStore.deleteAllOtherTokens()
}

/**
 * Replace the confirmed token's secret and show the new one
 *
 * @param token - App password to regenerate
 * @param expiresInDays - Days until the new password stops working, null for no own limit
 */
async function regenerate(token: IToken, expiresInDays: number | null) {
	try {
		regeneratedToken.value = await authTokenStore.regenerateToken(token, expiresInDays)
	} catch (error) {
		logger.error('Could not regenerate app token', { error })
		showError(t('settings', 'Could not regenerate the app password'))
	}
}
</script>

<template>
	<SettingsColumn>
		<NcSettingsSection
			:name="t('settings', 'Apps and devices')"
			:description="t('settings', 'Browsers, apps and devices that can access your account.')">
			<div :class="$style.authTokenSection__groups">
				<NcFormGroup
					v-if="showAppPasswords"
					:label="t('settings', 'App passwords')">
					<NcFormBox id="app-passwords-list">
						<AuthTokenSetup v-if="canCreateToken" />
						<AuthToken
							v-for="token in authTokenStore.appPasswords"
							:key="token.id"
							:token="token"
							@regenerate="regenerating = { token, label: $event }" />
					</NcFormBox>
				</NcFormGroup>
				<NcFormGroup
					v-if="authTokenStore.sessions.length > 0"
					:label="t('settings', 'Sessions')">
					<NcFormBox id="sessions-list">
						<AuthToken
							v-for="token in authTokenStore.sessions"
							:key="token.id"
							:token="token" />
					</NcFormBox>
				</NcFormGroup>
				<NcFormBox v-if="authTokenStore.revocableCount > 0">
					<NcFormBoxButton
						variant="error"
						:label="t('settings', 'Revoke all other sessions and app passwords')"
						:description="t('settings', 'Signs out every device and app except this one.')"
						@click="revokeAllDialogOpen = true">
						<template #icon>
							<NcIconSvgWrapper :path="mdiLogoutVariant" directional />
						</template>
					</NcFormBoxButton>
				</NcFormBox>
			</div>
			<AuthTokenRegenerateDialog
				v-if="regenerating"
				:open="true"
				:label="regenerating.label"
				:maxExpires="regenerating.token.maxExpires"
				@update:open="regenerating = null"
				@confirm="regenerate(regenerating.token, $event)" />
			<AuthTokenSetupDialog v-if="regeneratedToken" :token="regeneratedToken" @close="regeneratedToken = null" />
			<AuthTokenRevokeAllDialog
				v-if="revokeAllDialogOpen"
				v-model:open="revokeAllDialogOpen"
				:count="authTokenStore.revocableCount"
				:wipePendingCount="authTokenStore.wipePendingCount"
				@confirm="revokeAllOthers" />
		</NcSettingsSection>
	</SettingsColumn>
</template>

<style module>
.authTokenSection__groups {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 6);
}
</style>
