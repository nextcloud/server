<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { IToken, ITokenResponse } from '../store/authtoken.ts'

import { showConfirmation, showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import SettingsColumn from '../../../components/SettingsColumn.vue'
import AuthToken from './AuthToken.vue'
import AuthTokenRevokeAllDialog from './AuthTokenRevokeAllDialog.vue'
import AuthTokenSetup from './AuthTokenSetup.vue'
import AuthTokenSetupDialog from './AuthTokenSetupDialog.vue'
import logger from '../../../logger.ts'
import { TokenType, useAuthTokenStore } from '../store/authtoken.ts'

const authTokenStore = useAuthTokenStore()

const canCreateToken = loadState<boolean>('settings', 'can_create_app_token')
const revokeAllDialogOpen = ref(false)
const regeneratedToken = ref<ITokenResponse | null>(null)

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
 * Confirm, then replace the token's secret and show the new one
 *
 * @param token - Token to regenerate
 * @param label - Name of the token as shown in its row
 */
async function regenerate(token: IToken, label: string) {
	const confirmed = await showConfirmation({
		name: t('settings', 'Regenerate app password?'),
		text: t('settings', '"{name}" gets a new password. The old one stops working right away, so enter the new one in the app that uses it.', { name: label }, undefined, { escape: false }),
		labelConfirm: t('settings', 'Regenerate'),
		labelReject: t('settings', 'Cancel'),
	})
	if (!confirmed) {
		return
	}
	try {
		regeneratedToken.value = await authTokenStore.regenerateToken(token)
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
					@regenerate="regenerate(token, $event)" />
			</NcFormBox>
			<div v-if="authTokenStore.revocableCount > 0" class="auth-token-section__revoke-all">
				<NcButton variant="error" @click="revokeAllDialogOpen = true">
					{{ t('settings', 'Revoke all other sessions') }}
				</NcButton>
				<p class="auth-token-section__revoke-all-hint">
					{{ t('settings', 'Signs out every device and app except this one.') }}
				</p>
			</div>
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
