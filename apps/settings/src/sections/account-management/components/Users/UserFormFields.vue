<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { QuotaOption } from '../../../../components/Users/userFormUtils.ts'

import { t } from '@nextcloud/l10n'
import { computed, inject, ref } from 'vue'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import UserFormDepartments from './UserFormDepartments.vue'
import UserFormGroups from './UserFormGroups.vue'
import UserFormLanguage from './UserFormLanguage.vue'
import UserFormManager from './UserFormManager.vue'
import UserFormQuota from './UserFormQuota.vue'
import { useUsersStore } from '../../store/users.ts'
import { formDataKey } from './injectionKeys.ts'

interface FieldConfig {
	username?: { show?: boolean, disabled?: boolean, label?: string, required?: boolean }
	password?: { show?: boolean, label?: string, required?: boolean }
	email?: { label?: string, required?: boolean }
	showPasswordEmailHint?: boolean
	/** Show the departments the account works in and manages */
	departments?: { show?: boolean }
}

const props = withDefaults(defineProps<{
	/** Quota presets to pick from */
	quotaOptions: QuotaOption[]
	/** Labels and required state per field */
	fieldConfig?: FieldConfig
	/** Server-side validation errors by field */
	errors?: Record<string, string>
}>(), {
	fieldConfig: () => ({}),
	errors: () => ({}),
})

const usersStore = useUsersStore()

const formData = inject(formDataKey)!

const username = ref<{ focus?: () => void } | null>(null)
const password = ref<{ focus?: () => void } | null>(null)

const minPasswordLength = computed(() => usersStore.minPasswordLength)

/**
 * Customize the browser-native constraint validation message.
 *
 * @param event Input/blur event from the underlying input element
 */
function updateUsernameValidity(event: Event) {
	const input = event.target as HTMLInputElement | null
	if (!input) {
		return
	}

	// Clear first so native constraint flags are evaluated without a stale customError.
	input.setCustomValidity('')
	if (input.validity.patternMismatch) {
		input.setCustomValidity(t('settings', 'Only letters, numbers, spaces, and _.@-\' are allowed'))
	}
}

// Errors not bound to a dedicated input, shown in the catch-all live region.
const unhandledErrors = computed(() => {
	const handled = new Set(['displayName', 'password', 'email'])
	return Object.fromEntries(Object.entries(props.errors).filter(([key]) => !handled.has(key)))
})

/**
 * Focus a field. Exposed so the parent dialog can call it on mount or on a 422.
 *
 * @param name The field to focus
 */
function focusField(name: 'username' | 'password') {
	const field = name === 'username' ? username : password
	field.value?.focus?.()
}

defineExpose({ focusField })
</script>

<template>
	<div class="user-form-fields">
		<!-- Static display for non-editable username (edit dialog) -->
		<div
			v-if="fieldConfig.username?.show && fieldConfig.username?.disabled"
			class="user-form-fields__item user-form-fields__static"
			data-test="username">
			<span class="user-form-fields__static-label">
				{{ fieldConfig.username?.label }}
			</span>
			<span class="user-form-fields__static-value">
				{{ formData.username }}
			</span>
		</div>

		<!-- Editable username input (create dialog) -->
		<NcTextField
			v-else-if="fieldConfig.username?.show"
			ref="username"
			v-model="formData.username"
			class="user-form-fields__item"
			data-test="username"
			:label="fieldConfig.username?.label"
			autocapitalize="none"
			autocomplete="off"
			spellcheck="false"
			pattern="[a-zA-Z0-9 _\.@\-']+"
			:required="fieldConfig.username?.required"
			@input="updateUsernameValidity"
			@blur="updateUsernameValidity" />

		<NcTextField
			v-model="formData.displayName"
			class="user-form-fields__item"
			data-test="displayName"
			:label="t('settings', 'Display name')"
			:error="!!errors.displayName"
			:helperText="errors.displayName"
			autocapitalize="none"
			autocomplete="off"
			spellcheck="false" />

		<span
			v-if="fieldConfig.showPasswordEmailHint"
			id="password-email-hint"
			class="user-form-fields__hint">
			{{ t('settings', 'Either password or email is required') }}
		</span>

		<NcPasswordField
			v-if="fieldConfig.password?.show !== false"
			ref="password"
			v-model="formData.password"
			class="user-form-fields__item"
			data-test="password"
			:minlength="minPasswordLength"
			:maxlength="469"
			:aria-describedby="fieldConfig.showPasswordEmailHint ? 'password-email-hint' : undefined"
			:label="fieldConfig.password?.label"
			:error="!!errors.password"
			:helperText="errors.password"
			autocapitalize="none"
			autocomplete="new-password"
			spellcheck="false"
			:required="fieldConfig.password?.required" />

		<NcTextField
			v-model="formData.email"
			class="user-form-fields__item"
			data-test="email"
			type="email"
			:aria-describedby="fieldConfig.showPasswordEmailHint ? 'password-email-hint' : undefined"
			:label="fieldConfig.email?.label || t('settings', 'Email')"
			:error="!!errors.email"
			:helperText="errors.email"
			autocapitalize="none"
			autocomplete="off"
			spellcheck="false"
			:required="fieldConfig.email?.required" />

		<UserFormGroups />
		<UserFormQuota :quotaOptions="quotaOptions" />
		<UserFormLanguage />
		<template v-if="fieldConfig.departments?.show">
			<UserFormDepartments field="departments" :label="t('settings', 'Departments')" />
			<UserFormDepartments field="managedDepartments" :label="t('settings', 'Manages')" />
		</template>
		<!-- The lead of the account's department is its manager, set by hand only without a department -->
		<UserFormManager v-if="!fieldConfig.departments?.show || formData.departments.length === 0" />

		<!-- Catch-all for validation errors on NcSelect-based fields (groups, quota, etc.) -->
		<div
			v-if="Object.keys(unhandledErrors).length > 0"
			class="user-form-fields__error-summary"
			aria-live="polite"
			role="status">
			<p v-for="(message, field) in unhandledErrors" :key="field">
				{{ field }}: {{ message }}
			</p>
		</div>
	</div>
</template>

<style lang="scss" scoped>
.user-form-fields {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: calc(var(--default-grid-baseline, 4px) * 2) 0;

	&__item {
		width: 100%;

		&:not(:focus):not(:active) {
			border-color: var(--color-border-dark);
		}
	}

	&__static {
		display: flex;
		flex-direction: column;
		justify-content: center;
		min-height: var(--default-clickable-area, 44px);
		padding: var(--border-width-input-focused, 2px);
		padding-inline: calc(var(--border-radius-element, 8px) + var(--border-width-input-focused, 2px));

		// Manually align static value with inputs below until we have a static field in component lib.
		// See: https://github.com/nextcloud/server/issues/53862#issuecomment-4212613996
		margin-left: 18px;

		&-label {
			font-size: var(--font-size-small, 13px);
			font-weight: 500;
			line-height: 1.5;
			color: var(--color-text-maxcontrast);
		}

		&-value {
			font-size: var(--default-font-size, 14px);
			line-height: 1.5;
			color: var(--color-main-text);
		}
	}

	&__hint {
		color: var(--color-text-maxcontrast);
		margin-block-start: calc(var(--default-grid-baseline, 4px) * 2);
		align-self: flex-start;
	}

	// Reach into sub-component root elements to apply consistent sizing
	:deep(.user-form__item) {
		width: 100%;
	}

	:deep(.user-form__select) {
		width: 100%;
	}

	&__error-summary {
		width: 100%;
		margin-block-start: calc(var(--default-grid-baseline, 4px) * 2);
		color: var(--color-error);
		font-size: var(--default-font-size, 14px);

		p {
			margin-block: calc(var(--default-grid-baseline, 4px) / 2);
		}
	}
}
</style>
