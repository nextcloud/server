/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { emit } from '@nextcloud/event-bus'
import { Folder } from '@nextcloud/files'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, test } from 'vitest'
import { useFilesStore } from './files.ts'

/**
 * @param path - path of the folder relative to the user root
 */
function favorite(path: string): Folder {
	return new Folder({
		id: path.length,
		source: `http://example.com/remote.php/dav/files/test${path}`,
		owner: 'test',
		root: '/files/test',
		attributes: { favorite: 1 },
	})
}

describe('Files store: favorites', () => {
	let files: ReturnType<typeof useFilesStore>
	let favoritesRoot: Folder & { _children?: string[] }

	beforeEach(() => {
		setActivePinia(createPinia())
		files = useFilesStore()

		favoritesRoot = new Folder({
			id: 0,
			source: 'http://example.com/remote.php/dav/files/test',
			owner: 'test',
			root: '/files/test',
		})
		favoritesRoot._children = [favorite('/Projects').source, favorite('/Projects/Alpha').source]
		files.setRoot({ service: 'favorites', root: favoritesRoot })
	})

	test('removes an unfavorited node from the favorites listing', () => {
		emit('files:favorites:removed', favorite('/Projects/Alpha'))

		expect(files.getRoot('favorites')!._children).toEqual([favorite('/Projects').source])
	})

	test('keeps the favorites listing when the node is not listed', () => {
		emit('files:favorites:removed', favorite('/Other'))

		expect(files.getRoot('favorites')!._children).toEqual([favorite('/Projects').source, favorite('/Projects/Alpha').source])
	})
})
