/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type * as DialogsModule from '@nextcloud/dialogs'
import type { IFilePickerButton } from '@nextcloud/dialogs'
import type { IFolder, INode, IView } from '@nextcloud/files'

import { File, Folder, Permission } from '@nextcloud/files'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { action } from './moveOrCopyAction.ts'

type ButtonFactory = (selection: INode[], path: string) => IFilePickerButton[]

const picker = vi.hoisted(() => ({ buttonFactory: undefined as ButtonFactory | undefined }))

vi.mock('@nextcloud/dialogs', async (importOriginal) => {
	const builder = {
		allowDirectories: () => builder,
		setFilter: () => builder,
		setCanPick: () => builder,
		setMimeTypeFilter: () => builder,
		setMultiSelect: () => builder,
		startAt: () => builder,
		setButtonFactory: (factory: ButtonFactory) => {
			picker.buttonFactory = factory
			return builder
		},
		build: () => ({ pick: () => new Promise(() => {}) }),
	}
	return {
		...await importOriginal<typeof DialogsModule>(),
		getFilePickerBuilder: () => builder,
	}
})

const view = { id: 'files', name: 'Files' } as IView
const root = '/files/test'
const sourceUrl = 'https://cloud.domain.com/remote.php/dav/files/test'

const folderA = new Folder({ id: 1, source: `${sourceUrl}/A`, owner: 'test', permissions: Permission.ALL, root })
const folderB = new Folder({ id: 2, source: `${sourceUrl}/A/B`, owner: 'test', permissions: Permission.ALL, root })
const file = new File({ id: 3, source: `${sourceUrl}/A/f.txt`, owner: 'test', mime: 'text/plain', permissions: Permission.ALL, root })

/**
 * Open the file picker of the move or copy action and return the buttons it shows
 *
 * @param selection - The nodes selected in the file picker
 * @param path - The path of the folder shown in the file picker
 */
function getButtons(selection: INode[], path: string) {
	action.execBatch!({ nodes: [file], folder: folderA as IFolder, view, contents: [] })
	return picker.buttonFactory!(selection, path)
}

describe('Move or copy action file picker', () => {
	beforeEach(() => {
		picker.buttonFactory = undefined
	})

	test('offers moving into a subfolder of the source folder', () => {
		const buttons = getButtons([folderB], '/A')
		expect(buttons.map((button) => button.label)).toEqual(['Copy to B', 'Move to B'])
	})

	test('does not offer moving into the folder the file is already in', () => {
		const buttons = getButtons([folderA], '/')
		expect(buttons.map((button) => button.label)).toEqual(['Copy to A'])
	})

	test('uses the shown folder if nothing is selected', () => {
		const buttons = getButtons([], '/A')
		expect(buttons.map((button) => button.label)).toEqual(['Copy to A'])
	})
})
