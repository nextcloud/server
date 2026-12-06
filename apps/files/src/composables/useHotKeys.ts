/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getFileActions } from '@nextcloud/files'
import { useHotKey } from '@nextcloud/vue/composables/useHotKey'
import { dirname } from 'path'
import { useRoute, useRouter } from 'vue-router'
import { useUserConfigStore } from '../store/userconfig.ts'
import { executeAction } from '../utils/actionUtils.ts'
import { filesPreviewStateKey } from '../utils/fileUtils.ts'
import { logger } from '../utils/logger.ts'
import { useRouteParameters } from './useRouteParameters.ts'

/**
 * This register the hotkeys for the Files app.
 * As much as possible, we try to have all the hotkeys in one place.
 * Please make sure to add tests for the hotkeys after adding a new one.
 */
export function useHotKeys(): void {
	const userConfigStore = useUserConfigStore()
	const { directory, openFile } = useRouteParameters()
	const router = useRouter()
	const route = useRoute()

	const actions = getFileActions()
	for (const action of actions) {
		if (!action.hotkey) {
			continue
		}
		const key = action.hotkey.key.match(/^[a-z]$/)
			? action.hotkey.key.toUpperCase()
			: action.hotkey.key

		logger.debug(`Register hotkey for action "${action.id}"`)
		const isDelete = key === 'Delete' && action.destructive
		useHotKey(isDelete ? (event) => event.key === 'Delete' && isPlainFileKey(event) : key, () => executeAction(action, 'hotkey'), {
			allowInInput: isDelete,
			stop: true,
			prevent: true,
			alt: action.hotkey.alt,
			ctrl: action.hotkey.ctrl,
			shift: action.hotkey.shift,
		})
	}

	// alt+up go to parent directory
	useHotKey('ArrowUp', goToParentDir, {
		stop: true,
		prevent: true,
		alt: true,
	})

	useHotKey((event) => event.key === 'Backspace' && !openFile.value && directory.value !== '/' && isPlainFileKey(event), goToParentDir, {
		allowInInput: true,
		stop: true,
		prevent: true,
	})

	useHotKey((event) => event.key === 'Backspace' && openFile.value
		&& window.history.state?.[filesPreviewStateKey] === true
		&& event.target instanceof HTMLElement && !!event.target.closest('#viewer')
		&& isPlainFileKey(event), () => router.back(), {
		allowInModal: true,
		stop: true,
		prevent: true,
	})

	// v toggle grid view
	useHotKey('v', toggleGridView, {
		stop: true,
		prevent: true,
	})

	logger.debug('Hotkeys registered')

	/**
	 * Use the router to go to the parent directory
	 */
	function goToParentDir() {
		const dir = dirname(directory.value)

		logger.debug('Navigating to parent directory', { dir })
		const params = { ...route.params }
		const query = { ...route.query }
		delete params.fileid
		delete query.openfile
		delete query.opendetails
		router.push({ params, query: { ...query, dir } })
	}

	/**
	 * Toggle the grid view
	 */
	function toggleGridView() {
		const value = userConfigStore.userConfig.grid_view
		logger.debug('Toggling grid view', { old: value, new: !value })
		userConfigStore.update('grid_view', !value)
	}
}

/**
 * Allow file shortcuts on checkboxes and outside editable fields.
 *
 * @param event The keyboard event
 */
function isPlainFileKey(event: KeyboardEvent): boolean {
	if (event.isComposing || event.defaultPrevented
		|| event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
		return false
	}

	const target = event.target
	if (target instanceof HTMLInputElement) {
		return target.type === 'checkbox'
	}
	return target instanceof HTMLElement && !target.isContentEditable
		&& !(target instanceof HTMLTextAreaElement || target instanceof HTMLSelectElement)
}
