<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { ITheme } from './ThemeListItem.vue'

import axios, { isAxiosError } from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, ref } from 'vue'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcFormGroup from '@nextcloud/vue/components/NcFormGroup'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import { logger } from '../utils/logger.ts'

/** Font themes, such as the dyslexia font. */
const THEME_TYPE_FONT = 2

const availableThemes = ref(loadState<ITheme[]>('theming', 'themes', []))
for (const theme of availableThemes.value) {
	theme.enabled = theme.enabled || false
}

const mainThemes = computed(() => availableThemes.value.filter((theme) => theme.type === 1))
const fontThemes = computed(() => availableThemes.value.filter((theme) => theme.type === 2))
const supplementaryThemes = computed(() => availableThemes.value.filter((theme) => theme.type === 3))

if (mainThemes.value.every((theme) => !theme.enabled)) {
	const defaultTheme = mainThemes.value.find((theme) => theme.id === 'default')
	if (defaultTheme) {
		defaultTheme.enabled = true
	}
}

const loadingTheme = ref(false)
const enforcedTheme = loadState('theming', 'enforceTheme', '')

const colorSchemaOptions = [
	{ id: 'light', label: t('theming', 'Light mode') },
	{ id: 'default', label: t('theming', 'Automatic (System)') },
	{ id: 'dark', label: t('theming', 'Dark mode') },
]
const colorSchemaIds: string[] = colorSchemaOptions.map((option) => option.id)
const storedColorSchema = loadState('theming', 'colorSchema', 'default')
const selectedColorSchema = ref(colorSchemaIds.includes(storedColorSchema) ? storedColorSchema : 'default')
const highContrast = ref(loadState('theming', 'highContrast', 'no') === 'yes')

const description = t(
	'theming',
	'Universal access is very important to us. We follow web standards and check to make everything usable also without mouse, and assistive software such as screenreaders. We aim to be compliant with the {linkstart}Web Content Accessibility Guidelines{linkend} 2.1 on AA level, with the high contrast theme even on AAA level.',
	{
		linkstart: '<a target="_blank" href="https://www.w3.org/WAI/standards-guidelines/wcag/" rel="noreferrer nofollow">',
		linkend: '</a>',
	},
	{ escape: false },
)

const descriptionDetail = t(
	'theming',
	'If you find any issues, do not hesitate to report them on {issuetracker}our issue tracker{linkend}. And if you want to get involved, come join {designteam}our design team{linkend}!',
	{
		issuetracker: '<a target="_blank" href="https://github.com/nextcloud/server/issues/" rel="noreferrer nofollow">',
		designteam: '<a target="_blank" href="https://nextcloud.com/design" rel="noreferrer nofollow">',
		linkend: '</a>',
	},
	{ escape: false },
)

/**
 * Enable or disable a theme.
 * When multiple is false, enabling one theme disables the other enabled theme.
 *
 * @param theme - The theme toggled
 * @param state - The new enabled state
 * @param themes - Themes in the same list
 * @param multiple - Allow several themes from this list to stay enabled
 * @param defaultTheme - Theme enabled when the last single-select theme is turned off
 */
async function toggleTheme(theme: ITheme, state: boolean, themes: ITheme[], multiple = false, defaultTheme?: ITheme) {
	if (enforcedTheme !== '' || loadingTheme.value || theme.enabled === state) {
		return
	}

	try {
		loadingTheme.value = true
		if (state === false) {
			await axios.delete(generateOcsUrl('apps/theming/api/v1/theme/{themeId}', { themeId: theme.id }))
			if (!multiple && defaultTheme) {
				// If the theme was disabled, we need to enable the default theme
				const fallbackTheme = themes.find((item) => item.id === defaultTheme.id)
				if (fallbackTheme && !fallbackTheme.enabled) {
					await axios.put(generateOcsUrl('apps/theming/api/v1/theme/{themeId}/enable', { themeId: fallbackTheme.id }))
					fallbackTheme.enabled = true
				}
			}
		} else {
			await axios.put(generateOcsUrl('apps/theming/api/v1/theme/{themeId}/enable', { themeId: theme.id }))
			if (!multiple) {
				const otherTheme = themes.find((item) => item.id !== theme.id && item.enabled)
				if (otherTheme) {
					await axios.delete(generateOcsUrl('apps/theming/api/v1/theme/{themeId}', { themeId: otherTheme.id }))
					otherTheme.enabled = false
				}
			}
		}
		theme.enabled = state
		updateBodyAttributes()
	} catch (error) {
		let message = ''
		if (isAxiosError(error) && error.response?.data.ocs?.meta?.message) {
			message = `${error.response.data.ocs.meta.message}. ${message}`
		}
		showError(t('theming', 'Failed to update theme.') + message)
		logger.error('Failed to update theme', { error })
	} finally {
		loadingTheme.value = false
	}
}

/**
 * Attributes that apply a font theme's own typeface to its name.
 *
 * @param theme - Theme being rendered
 */
function fontPreviewAttrs(theme: ITheme): Record<string, string> {
	if (theme.type !== THEME_TYPE_FONT) {
		return {}
	}
	return { [`data-theme-${theme.id}`]: '' }
}

/**
 * Store the selected color schema in the user configuration.
 *
 * @param colorSchema - Color schema to save
 */
async function selectColorSchema(colorSchema: string) {
	if (enforcedTheme !== '' || loadingTheme.value || !colorSchemaIds.includes(colorSchema) || colorSchema === selectedColorSchema.value) {
		return
	}

	const previousColorSchema = selectedColorSchema.value
	selectedColorSchema.value = colorSchema

	try {
		loadingTheme.value = true
		await axios.post(generateOcsUrl('apps/provisioning_api/api/v1/config/users/{appId}/{configKey}', {
			appId: 'theming',
			configKey: 'color_schema',
		}), {
			configValue: colorSchema,
		})
		updateAppearanceAttributes()
	} catch (error) {
		selectedColorSchema.value = previousColorSchema
		showError(t('theming', 'Failed to update color schema.'))
		logger.error('Failed to update color schema', { error })
	} finally {
		loadingTheme.value = false
	}
}

/**
 * Store whether high contrast is enabled.
 *
 * @param enabled - Whether high contrast should be turned on
 */
async function updateHighContrast(enabled: boolean) {
	if (enforcedTheme !== '' || loadingTheme.value || enabled === highContrast.value) {
		return
	}

	const previousHighContrast = highContrast.value
	highContrast.value = enabled

	try {
		loadingTheme.value = true
		await axios.post(generateOcsUrl('apps/provisioning_api/api/v1/config/users/{appId}/{configKey}', {
			appId: 'theming',
			configKey: 'high_contrast',
		}), {
			configValue: enabled ? 'yes' : 'no',
		})
		updateAppearanceAttributes()
	} catch (error) {
		highContrast.value = previousHighContrast
		showError(t('theming', 'Failed to update high contrast mode.'))
		logger.error('Failed to update high contrast mode', { error })
	} finally {
		loadingTheme.value = false
	}
}

const appearanceAttributes = [
	'data-theme-default',
	'data-theme-highcontrast',
	'data-theme-light',
	'data-theme-light-highcontrast',
	'data-theme-dark',
	'data-theme-dark-highcontrast',
]

/**
 * The single data-theme attribute for the selected color schema and high contrast pair.
 */
function appearanceAttribute(): string {
	if (selectedColorSchema.value === 'light') {
		return highContrast.value ? 'data-theme-light-highcontrast' : 'data-theme-light'
	}
	if (selectedColorSchema.value === 'dark') {
		return highContrast.value ? 'data-theme-dark-highcontrast' : 'data-theme-dark'
	}
	return highContrast.value ? 'data-theme-highcontrast' : 'data-theme-default'
}

/**
 * Ids for data-themes. The default theme id is replaced by the color schema and high contrast value.
 */
function themeAttributeIds(): string[] {
	const ids = [
		...mainThemes.value
			.filter((theme) => theme.enabled && theme.id !== 'default')
			.map((theme) => theme.id),
		...supplementaryThemes.value
			.filter((theme) => theme.enabled)
			.map((theme) => theme.id),
		...fontThemes.value
			.filter((font) => font.enabled)
			.map((font) => font.id),
	]
	return [appearanceAttribute().slice('data-theme-'.length), ...ids]
}

/**
 * Reflect the color schema and high contrast preferences on the document body.
 */
function updateAppearanceAttributes() {
	const active = appearanceAttribute()
	for (const attribute of appearanceAttributes) {
		document.body.toggleAttribute(attribute, attribute === active)
	}
	document.body.setAttribute('data-themes', themeAttributeIds().join(','))
}

/**
 * Update the body attributes to reflect the selected themes
 */
function updateBodyAttributes() {
	mainThemes.value.forEach((theme) => {
		// data-theme-default is the system color appearance, not the enabled default theme.
		if (theme.id === 'default') {
			return
		}
		document.body.toggleAttribute(`data-theme-${theme.id}`, theme.enabled)
	})
	supplementaryThemes.value.forEach((theme) => {
		document.body.toggleAttribute(`data-theme-${theme.id}`, theme.enabled)
	})
	fontThemes.value.forEach((font) => {
		document.body.toggleAttribute(`data-theme-${font.id}`, font.enabled)
	})

	document.body.setAttribute('data-themes', themeAttributeIds().join(','))
}
</script>

<template>
	<NcSettingsSection
		:name="t('theming', 'Appearance and accessibility settings')"
		class="theme-quick-settings">
		<!-- eslint-disable-next-line vue/no-v-html -->
		<p v-html="description" />
		<!-- eslint-disable-next-line vue/no-v-html -->
		<p v-html="descriptionDetail" />

		<NcRadioGroup
			:modelValue="selectedColorSchema"
			:label="t('theming', 'Color schema')"
			class="theme-quick-settings_section"
			@update:modelValue="selectColorSchema">
			<NcRadioGroupButton
				v-for="option in colorSchemaOptions"
				:key="option.id"
				:label="option.label"
				:value="option.id"
				:loading="loadingTheme"
				:disabled="enforcedTheme !== ''" />
		</NcRadioGroup>
		<NcFormGroup
			:label="t('theming', 'Accessibility')"
			class="theme-quick-settings_section">
			<NcFormBox
				class="theme-list">
				<NcFormBoxSwitch
					:modelValue="highContrast"
					:disabled="enforcedTheme !== ''"
					:loading="loadingTheme"
					@update:modelValue="updateHighContrast">
					{{ t('theming', 'High contrast') }}
				</NcFormBoxSwitch>
				<NcFormBoxSwitch
					v-for="theme in supplementaryThemes"
					:key="theme.id"
					:modelValue="theme.enabled"
					:disabled="enforcedTheme !== ''"
					:loading="loadingTheme"
					@update:modelValue="toggleTheme(theme, $event, supplementaryThemes, true)">
					{{ theme.title }}
				</NcFormBoxSwitch>
				<NcFormBoxSwitch
					v-for="theme in fontThemes"
					:key="theme.id"
					:modelValue="theme.enabled"
					:disabled="enforcedTheme !== ''"
					:loading="loadingTheme"
					@update:modelValue="toggleTheme(theme, $event, fontThemes)">
					<span
						class="theme-list__font-name"
						v-bind="fontPreviewAttrs(theme)">
						{{ theme.title }}
					</span>
				</NcFormBoxSwitch>
			</NcFormBox>
		</NcFormGroup>
		<NcNoteCard
			v-if="enforcedTheme !== ''"
			type="warning"
			class="theme-quick-settings_section">
			{{ t('theming', 'Theme selection is enforced') }}
		</NcNoteCard>
	</NcSettingsSection>
</template>

<style lang="scss" scoped>
.theme-quick-settings {
	p {
		max-width: 800px;
	}

	:deep(a) {
		font-weight: bold;

		&:hover,
		&:focus {
			text-decoration: underline;
		}
	}

	&_section {
		margin-top: calc(5 * var(--default-grid-baseline));
	}
}

.theme-list {
	gap: calc(2 * var(--default-grid-baseline));
}

.theme-list__font-name {
	font-family: var(--font-face);
}
</style>
