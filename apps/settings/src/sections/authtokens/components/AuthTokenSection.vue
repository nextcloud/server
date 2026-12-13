<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { mdiLogoutVariant } from '@mdi/js'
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
import AuthTokenRevokeAllDialog from './AuthTokenRevokeAllDialog.vue'
import AuthTokenSetup from './AuthTokenSetup.vue'
import { useAuthTokenStore } from '../store/authtoken.ts'

const authTokenStore = useAuthTokenStore()

const canCreateToken = loadState<boolean>('settings', 'can_create_app_token')
const revokeAllDialogOpen = ref(false)

const showAppPasswords = computed(() => canCreateToken || authTokenStore.appPasswords.length > 0)

/**
 * Revoke every token except the current session
 */
function revokeAllOthers() {
	authTokenStore.deleteAllOtherTokens()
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
							:token="token" />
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
