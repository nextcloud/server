/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { emit } from '@nextcloud/event-bus'
import { Folder, getNavigation, View } from '@nextcloud/files'
import { beforeAll, beforeEach, describe, expect, test, vi } from 'vitest'
import { folderTreeId, sourceRoot } from '../services/FolderTree.ts'
import { registerFolderTreeView } from './folderTree.ts'

vi.mock('@nextcloud/auth', async (original) => ({
	...(await original()),
	getCurrentUser: () => ({ uid: 'admin', displayName: 'Admin', isAdmin: true }),
}))

vi.mock('../services/FolderTree.ts', async (original) => ({
	...(await original()),
	getFolderTreeNodes: async () => [],
}))

const navigation = getNavigation()

/**
 * @param path path of the folder relative to the user root
 */
function folder(path: string): Folder {
	return new Folder({
		id: path.length,
		source: `${sourceRoot}${path}`,
		owner: 'admin',
		root: '/files/admin',
	})
}

/**
 * Paths of all folder tree views currently registered in the navigation
 */
function treeDirs() {
	return navigation.views
		.filter((view) => view.id.startsWith(`${folderTreeId}::`))
		.map((view) => view.params!.dir)
		.sort()
}

beforeAll(async () => {
	await registerFolderTreeView()
	const treeView = navigation.views.find((view) => view.id === folderTreeId)!
	await treeView.loadChildViews!(treeView)
})

beforeEach(() => {
	for (const view of [...navigation.views]) {
		if (view.id !== folderTreeId) {
			navigation.remove(view.id)
		}
	}
	for (const path of ['/Projects', '/Projects/Alpha', '/Projects/Alpha/Docs', '/Projects/Beta', '/Projectsbar']) {
		emit('files:node:created', folder(path))
	}
})

describe('Folder tree views', () => {
	test('removes a deleted folder and its subfolders', () => {
		emit('files:node:deleted', folder('/Projects/Alpha'))

		expect(treeDirs()).toEqual(['/Projects', '/Projects/Beta', '/Projectsbar'])
	})

	test('replaces a renamed folder and drops the views of its old subfolders', () => {
		emit('files:node:moved', { node: folder('/Projects/Gamma'), oldSource: `${sourceRoot}/Projects/Alpha` })

		expect(treeDirs()).toEqual(['/Projects', '/Projects/Beta', '/Projects/Gamma', '/Projectsbar'])
		const gamma = navigation.views.find((view) => view.params?.dir === '/Projects/Gamma')!
		expect(gamma.id).toBe(`${folderTreeId}::${folder('/Projects/Gamma').encodedSource}`)
		expect(gamma.parent).toBe(`${folderTreeId}::${folder('/Projects').encodedSource}`)
	})

	test('does not touch folders that only share a name prefix with the moved folder', () => {
		emit('files:node:moved', { node: folder('/Archive'), oldSource: `${sourceRoot}/Projects` })

		expect(treeDirs()).toEqual(['/Archive', '/Projectsbar'])
	})

	test('keeps all views when the moved folder is the user root', () => {
		emit('files:node:moved', { node: folder('/Projects/Gamma'), oldSource: sourceRoot })

		expect(treeDirs()).toContain('/Projects/Alpha/Docs')
	})

	test('does not touch views of other navigation sections', () => {
		navigation.register(new View({
			id: 'favorites-docs',
			name: 'Docs',
			icon: '<svg></svg>',
			getContents: vi.fn(),
			params: { view: 'favorites', dir: '/Projects/Alpha/Docs' },
		}))

		emit('files:node:moved', { node: folder('/Projects/Gamma'), oldSource: `${sourceRoot}/Projects/Alpha` })

		expect(navigation.views.find((view) => view.id === 'favorites-docs')?.params?.dir).toBe('/Projects/Alpha/Docs')
	})
})
