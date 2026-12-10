<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { IToken, ITokenResponse } from '../store/authtoken.ts'

import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import SettingsColumn from '../../../components/SettingsColumn.vue'
import AuthToken from './AuthToken.vue'
import AuthTokenRegenerateDialog from './AuthTokenRegenerateDialog.vue'
import AuthTokenRevokeAllDialog from './AuthTokenRevokeAllDialog.vue'
import AuthTokenSetup from './AuthTokenSetup.vue'
import AuthTokenSetupDialog from './AuthTokenSetupDialog.vue'
import logger from '../../../logger.ts'
import { TokenType, useAuthTokenStore } from '../store/authtoken.ts'

const authTokenStore = useAuthTokenStore()

const canCreateToken = loadState<boolean>('settings', 'can_create_app_token')
const revokeAllDialogOpen = ref(false)
const regeneratedToken = ref<ITokenResponse | null>(null)
/** Token waiting for the user to confirm regenerating it, with its row label */
const regenerating = ref<{ token: IToken, label: string } | null>(null)

const sortedTokens = computed(() => [...authTokenStore.tokens]
	.filter((t) => t.type !== TokenType.ONETIME_TOKEN)
	.sort((t1, t2) => t2.lastActivity - t1.lastActivity))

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
			:description="t('settings', 'Web, desktop and mobile apps currently logged in to your account.')">
			<NcFormBox id="app-tokens-table">
				<AuthTokenSetup v-if="canCreateToken" />
				<AuthToken
					v-for="token in sortedTokens"
					:key="token.id"
					:token="token"
					@regenerate="regenerating = { token, label: $event }" />
			</NcFormBox>
			<div v-if="authTokenStore.revocableCount > 0" class="auth-token-section__revoke-all">
				<NcButton variant="error" @click="revokeAllDialogOpen = true">
					{{ t('settings', 'Revoke all other sessions') }}
				</NcButton>
				<p class="auth-token-section__revoke-all-hint">
					{{ t('settings', 'Signs out every device and app except this one.') }}
				</p>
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

<style lang="scss" scoped>
.auth-token-section__revoke-all {
	margin-block-start: calc(var(--default-grid-baseline) * 6);

	&-hint {
		color: var(--color-text-maxcontrast);
		margin-block-start: calc(var(--default-grid-baseline) * 2);
	}
}
</style>
