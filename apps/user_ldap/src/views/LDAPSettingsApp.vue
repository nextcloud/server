<!--
 - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
 -->
<template>
	<form class="ldap-wizard">
		<h2>{{ t('user_ldap', 'LDAP/AD integration') }}</h2>

		<NcNoteCard
			v-if="!ldapModuleInstalled"
			type="warning"
			:text="t('user_ldap', 'The PHP LDAP module is not installed, the backend will not work. Please ask your system administrator to install it.')" />

		<template v-if="ldapModuleInstalled">
			<div class="ldap-wizard__config-selection">
				<NcSelect
					v-if="selectedConfigId !== undefined"
					v-model="selectedConfigId"
					:options="Object.keys(ldapConfigs)"
					:inputLabel="t('user_ldap', 'Select LDAP Config')">
					<template #option="{ label: configId }">
						{{ `${configId}: ${ldapConfigs[configId]?.ldapHost ?? ''}` }}
					</template>
					<template #selected-option="{ label: configId }">
						{{ `${configId}: ${ldapConfigs[configId]?.ldapHost ?? ''}` }}
					</template>
				</NcSelect>
				<NcButton
					:label="t('user_ldap', 'Create New Config')"
					class="ldap-wizard__config-selection__create-button"
					@click="ldapConfigsStore.create">
					<template #icon>
						<Plus :size="20" />
					</template>
					{{ t('user_ldap', 'Create configuration') }}
				</NcButton>
			</div>

			<div v-if="selectedConfigId !== undefined" class="ldap-wizard__tab-container">
				<div class="ldap-wizard__tab-selection-container">
					<div class="ldap-wizard__tab-selection">
						<NcCheckboxRadioSwitch
							v-for="(tabLabel, tabId) in tabs"
							:key="tabId"
							v-model="selectedTab"
							:buttonVariant="true"
							:value="tabId"
							type="radio"
							:disabled="tabId !== 'server' && !selectedConfigHasServerInfo"
							buttonVariantGrouped="horizontal">
							{{ tabLabel }}
						</NcCheckboxRadioSwitch>
					</div>
				</div>

				<ServerTab v-if="selectedTab === 'server'" :configId="selectedConfigId" />
				<UsersTab v-else-if="selectedTab === 'users'" :configId="selectedConfigId" />
				<LoginTab v-else-if="selectedTab === 'login'" :configId="selectedConfigId" />
				<GroupsTab v-else-if="selectedTab === 'groups'" :configId="selectedConfigId" />
				<ExpertTab v-else-if="selectedTab === 'expert'" :configId="selectedConfigId" />
				<AdvancedTab v-else-if="selectedTab === 'advanced'" :configId="selectedConfigId" />

				<div class="ldap-wizard__actions">
					<WizardControls :configId="selectedConfigId" />
					<NcButton
						v-if="selectedTab === 'server'"
						type="button"
						:disabled="!selectedConfigHasServerInfo"
						@click="selectedTab = 'users'">
						{{ t('user_ldap', 'Continue') }}
					</NcButton>
				</div>
			</div>

			<div class="ldap-wizard__global-settings">
				<strong>{{ t('user_ldap', 'Configuration-independent settings') }}</strong>
				<NcCheckboxRadioSwitch
					:modelValue="markRemnantsAsDisabled"
					:loading="markRemnantsAsDisabledLoading"
					:description="t('user_ldap', 'When switched on, users imported from LDAP which are then missing will be disabled')"
					type="switch"
					@update:modelValue="updateMarkRemnantsAsDisabled">
					{{ t('user_ldap', 'Disable users missing from LDAP') }}
				</NcCheckboxRadioSwitch>
			</div>

			<div class="ldap-wizard__clear-mapping">
				<strong>{{ t('user_ldap', 'Username-LDAP User Mapping') }}</strong>
				{{ t('user_ldap', 'Usernames are used to store and assign metadata. In order to precisely identify and recognize users, each LDAP user will have an internal username. This requires a mapping from username to LDAP user. The created username is mapped to the UUID of the LDAP user. Additionally the DN is cached as well to reduce LDAP interaction, but it is not used for identification. If the DN changes, the changes will be found. The internal username is used all over. Clearing the mappings will have leftovers everywhere. Clearing the mappings is not configuration sensitive, it affects all LDAP configurations! Never clear the mappings in a production environment, only in a testing or experimental stage.') }}

				<div class="ldap-wizard__clear-mapping__buttons">
					<NcButton
						variant="error"
						:disabled="clearMappingLoading"
						@click="requestClearMapping('user')">
						{{ t('user_ldap', 'Clear Username-LDAP User Mapping') }}
					</NcButton>
					<NcButton
						variant="error"
						:disabled="clearMappingLoading"
						@click="requestClearMapping('group')">
						{{ t('user_ldap', 'Clear Groupname-LDAP Group Mapping') }}
					</NcButton>
				</div>
			</div>
		</template>
	</form>
</template>

<script lang="ts" setup>
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { storeToRefs } from 'pinia'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import Plus from 'vue-material-design-icons/Plus.vue'
import AdvancedTab from '../components/SettingsTabs/AdvancedTab.vue'
import ExpertTab from '../components/SettingsTabs/ExpertTab.vue'
import GroupsTab from '../components/SettingsTabs/GroupsTab.vue'
import LoginTab from '../components/SettingsTabs/LoginTab.vue'
import ServerTab from '../components/SettingsTabs/ServerTab.vue'
import UsersTab from '../components/SettingsTabs/UsersTab.vue'
import WizardControls from '../components/WizardControls.vue'
import { clearMapping, setMarkRemnantsAsDisabled } from '../services/ldapConfigService.ts'
import logger from '../services/logger.ts'
import { useLDAPConfigsStore } from '../store/configs.ts'

const ldapModuleInstalled = loadState('user_ldap', 'ldapModuleInstalled')

const tabs = {
	server: t('user_ldap', 'Server'),
	users: t('user_ldap', 'Users'),
	login: t('user_ldap', 'Login Attributes'),
	groups: t('user_ldap', 'Groups'),
	advanced: t('user_ldap', 'Advanced'),
	expert: t('user_ldap', 'Expert'),
}

const ldapConfigsStore = useLDAPConfigsStore()
const { ldapConfigs, selectedConfigId, selectedConfig } = storeToRefs(ldapConfigsStore)

const selectedTab = ref('server')
const clearMappingLoading = ref(false)
const markRemnantsAsDisabled = ref(loadState<boolean>('user_ldap', 'markRemnantsAsDisabled'))
const markRemnantsAsDisabledLoading = ref(false)

const selectedConfigHasServerInfo = computed(() => {
	return selectedConfig.value !== undefined
		&& selectedConfig.value.ldapHost !== ''
		&& selectedConfig.value.ldapPort !== ''
		&& selectedConfig.value.ldapBase !== ''
})

/**
 * Store whether users missing from LDAP are disabled.
 *
 * @param enabled - The new value
 */
async function updateMarkRemnantsAsDisabled(enabled: boolean) {
	try {
		markRemnantsAsDisabledLoading.value = true
		await setMarkRemnantsAsDisabled(enabled)
		markRemnantsAsDisabled.value = enabled
	} catch (error) {
		logger.error('Failed to update disabling of users missing from LDAP', { error })
		showError(t('user_ldap', 'Failed to save settings'))
	} finally {
		markRemnantsAsDisabledLoading.value = false
	}
}

/**
 * Request to clear the mapping.
 *
 * @param subject - The subject to clear
 */
async function requestClearMapping(subject: 'user' | 'group') {
	try {
		clearMappingLoading.value = true
		await clearMapping(subject)
	} finally {
		clearMappingLoading.value = false
	}
}
</script>

<style lang="scss" scoped>
.ldap-wizard {
	padding: 16px;
	max-width: 1000px;

	&__config-selection {
		display: flex;
		align-items: end;
		margin-bottom: 8px;
		gap: 16px;

		&__create-button {
			margin-bottom: 4px;
		}
	}

	&__tab-selection-container {
		display: flex;
	}

	&__tab-selection {
		display: flex;
		margin-inline-start: -16px;
		margin-bottom: 16px;

		&:last-of-type {
			margin-inline-end: -16px;
		}
	}

	&__tab-container {
		border-bottom: 1px solid var(--color-text-light);
		padding: 0 16px 16px 16px;
	}

	&__actions {
		display: flex;
		align-items: center;
		gap: 16px;
		margin-top: 16px;
	}

	&__global-settings {
		padding: 16px 16px 0 16px;
	}

	&__clear-mapping {
		padding: 16px;

		&__buttons {
			display: flex;
			margin-top: 8px;
			gap: 16px;
		}
	}
}
</style>
