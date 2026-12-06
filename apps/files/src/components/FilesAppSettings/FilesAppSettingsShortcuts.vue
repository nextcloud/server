<!--
  - SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { IHotkeyConfig } from '@nextcloud/files'

import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcAppSettingsShortcutsSection from '@nextcloud/vue/components/NcAppSettingsShortcutsSection'
import NcHotkey from '@nextcloud/vue/components/NcHotkey'
import NcHotkeyList from '@nextcloud/vue/components/NcHotkeyList'
import { useFileActions } from '../../composables/useFileActions.ts'
import { useUserConfigStore } from '../../store/userconfig.ts'

const store = useUserConfigStore()
const selectOnClick = computed(() => store.userConfig.select_on_click)

const actions = useFileActions()
const actionHotkeys = computed(() => actions.value
	.filter((action) => !!action.hotkey)
	.sort((a, b) => (a.order || 0) - (b.order || 0))
	.map((action) => ({
		id: action.id,
		label: action.hotkey!.description,
		hotkey: hotkeyToString(action.hotkey!),
	})))

/**
 * Convert a hotkey configuration to a hotkey string.
 *
 * @param hotkey - The hotkey configuration
 */
function hotkeyToString(hotkey: IHotkeyConfig): string {
	const parts: string[] = []
	if (hotkey.ctrl) {
		parts.push('Control')
	}
	if (hotkey.alt) {
		parts.push('Alt')
	}
	if (hotkey.shift) {
		parts.push('Shift')
	}
	if (hotkey.key.match(/^[a-z]$/)) {
		parts.push(hotkey.key.toUpperCase())
	} else {
		parts.push(hotkey.key)
	}
	return parts.join(' ')
}
</script>

<template>
	<NcAppSettingsShortcutsSection>
		<NcHotkeyList :label="t('files', 'Actions')">
			<NcHotkey :label="t('files', 'File actions')" hotkey="A" />

			<NcHotkey
				v-for="hotkey of actionHotkeys"
				:key="hotkey.id"
				:label="hotkey.label"
				:hotkey="hotkey.hotkey" />
		</NcHotkeyList>

		<NcHotkeyList :label="t('files', 'Selection')">
			<NcHotkey :label="t('files', 'Select all files')" hotkey="Control A" />
			<NcHotkey :label="t('files', 'Deselect all')" hotkey="Escape" />
			<NcHotkey :label="t('files', 'Select or deselect')" hotkey="Control Space" />
			<NcHotkey :label="t('files', 'Select a range')" hotkey="Control Shift Space" />
			<NcHotkey :label="t('files', 'Extend or shrink the selection range up')" hotkey="Shift ArrowUp" />
			<NcHotkey :label="t('files', 'Extend or shrink the selection range down')" hotkey="Shift ArrowDown" />
			<NcHotkey v-if="store.userConfig.grid_view" :label="t('files', 'Extend or shrink the selection range to the left')" hotkey="Shift ArrowLeft" />
			<NcHotkey v-if="store.userConfig.grid_view" :label="t('files', 'Extend or shrink the selection range to the right')" hotkey="Shift ArrowRight" />
			<NcHotkey :label="t('files', 'Open the selected item')" hotkey="Enter" />
		</NcHotkeyList>

		<NcHotkeyList :label="t('files', 'Mouse clicks')">
			<li>{{ t('files', 'Click a checkbox to select or deselect an item.') }}</li>
			<li>{{ t('files', 'Hold Shift while clicking a checkbox to select a range.') }}</li>
			<template v-if="selectOnClick">
				<li>{{ t('files', 'Click an item to select it. Double-click to open it.') }}</li>
				<li>{{ t('files', 'Hold Shift while clicking an item to select a range.') }}</li>
				<li>{{ t('files', 'Hold Ctrl or Command while clicking an item to add it to or remove it from the selection.') }}</li>
			</template>
			<template v-else>
				<li>{{ t('files', 'Click an item to open it.') }}</li>
				<li>{{ t('files', 'Hold Ctrl or Command while clicking a name or icon to open it in a new tab.') }}</li>
			</template>
			<li>{{ t('files', 'Click an empty area of the file list to clear selection.') }}</li>
			<li>{{ t('files', 'Drag from an empty area to select items with a rectangle.') }}</li>
			<li>{{ t('files', 'Right-click an empty area to open the New menu where you can upload or create files.') }}</li>
		</NcHotkeyList>

		<NcHotkeyList :label="t('files', 'Navigation')">
			<NcHotkey :label="t('files', 'Go to parent folder')" hotkey="Backspace" />
			<NcHotkey :label="t('files', 'Go to parent folder')" hotkey="Alt ArrowUp" />
			<NcHotkey :label="t('files', 'Select the item above the selection')" hotkey="ArrowUp" />
			<NcHotkey :label="t('files', 'Select the item below the selection')" hotkey="ArrowDown" />
			<NcHotkey v-if="store.userConfig.grid_view" :label="t('files', 'Select the item to the left')" hotkey="ArrowLeft" />
			<NcHotkey v-if="store.userConfig.grid_view" :label="t('files', 'Select the item to the right')" hotkey="ArrowRight" />
		</NcHotkeyList>

		<NcHotkeyList :label="t('files', 'View')">
			<NcHotkey :label="t('files', 'Toggle grid view')" hotkey="V" />
			<NcHotkey :label="t('files', 'Show those shortcuts')" hotkey="?" />
		</NcHotkeyList>
	</NcAppSettingsShortcutsSection>
</template>
