/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { emit } from '@nextcloud/event-bus'
import { File, Folder } from '@nextcloud/files'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, test } from 'vitest'
import { useFilesStore } from './files.ts'
import { usePathsStore } from './paths.ts'

describe('Path store', () => {
	let store: ReturnType<typeof usePathsStore>
	let files: ReturnType<typeof useFilesStore>
	let root: Folder & { _children?: string[] }

	beforeEach(() => {
		setActivePinia(createPinia())

		root = new Folder({
			owner: 'test',
			source: 'http://example.com/remote.php/dav/files/test/',
			id: 1,
			root: '/files/test',
		})
		files = useFilesStore()
		files.setRoot({ service: 'files', root })

		store = usePathsStore()
	})

	test('Folder is created', () => {
		// no defined paths
		expect(store.paths).toEqual({})

		// create the folder
		const node = new Folder({
			owner: 'test',
			source: 'http://example.com/remote.php/dav/files/test/folder',
			id: 2,
			root: '/files/test',
		})
		emit('files:node:created', node)

		// see that the path is added
		expect(store.paths).toEqual({ files: { [node.path]: node.source } })

		// see that the node is added
		expect(root._children).toEqual([node.source])
	})

	test('File is created', () => {
		// no defined paths
		expect(store.paths).toEqual({})

		// create the file
		const node = new File({
			owner: 'test',
			source: 'http://example.com/remote.php/dav/files/test/file.txt',
			id: 2,
			mime: 'text/plain',
			root: '/files/test',
		})
		emit('files:node:created', node)

		// see that there are still no paths
		expect(store.paths).toEqual({})

		// see that the node is added
		expect(root._children).toEqual([node.source])
	})

	test('Existing file is created', () => {
		// no defined paths
		expect(store.paths).toEqual({})

		// create the file
		const node1 = new File({
			owner: 'test',
			source: 'http://example.com/remote.php/dav/files/test/file.txt',
			id: 2,
			mime: 'text/plain',
			root: '/files/test',
		})
		emit('files:node:created', node1)

		// see that there are still no paths
		expect(store.paths).toEqual({})

		// see that the node is added
		expect(root._children).toEqual([node1.source])

		// create the same named file again
		const node2 = new File({
			owner: 'test',
			source: 'http://example.com/remote.php/dav/files/test/file.txt',
			id: 2,
			mime: 'text/plain',
			root: '/files/test',
		})
		emit('files:node:created', node2)

		// see that there are still no paths and the children are not duplicated
		expect(store.paths).toEqual({})
		expect(root._children).toEqual([node1.source])
	})

	test('Existing folder is created', () => {
		// no defined paths
		expect(store.paths).toEqual({})

		// create the file
		const node1 = new Folder({
			owner: 'test',
			source: 'http://example.com/remote.php/dav/files/test/folder',
			id: 2,
			root: '/files/test',
		})
		emit('files:node:created', node1)

		// see the path is added
		expect(store.paths).toEqual({ files: { [node1.path]: node1.source } })

		// see that the node is added
		expect(root._children).toEqual([node1.source])

		// create the same named file again
		const node2 = new Folder({
			owner: 'test',
			source: 'http://example.com/remote.php/dav/files/test/folder',
			id: 2,
			root: '/files/test',
		})
		emit('files:node:created', node2)

		// see that there is still only one paths and the children are not duplicated
		expect(store.paths).toEqual({ files: { [node1.path]: node1.source } })
		expect(root._children).toEqual([node1.source])
	})

	test('Folder is deleted', () => {
		const node = new Folder({
			owner: 'test',
			source: 'http://example.com/remote.php/dav/files/test/folder',
			id: 2,
			root: '/files/test',
		})
		emit('files:node:created', node)
		// see that the path is added and the children are set-up
		expect(store.paths).toEqual({ files: { [node.path]: node.source } })
		expect(root._children).toEqual([node.source])

		emit('files:node:deleted', node)
		// See the path is removed
		expect(store.paths).toEqual({ files: {} })
		// See the child is removed
		expect(root._children).toEqual([])
	})

	test('File is deleted', () => {
		const node = new File({
			owner: 'test',
			source: 'http://example.com/remote.php/dav/files/test/file.txt',
			id: 2,
			mime: 'text/plain',
			root: '/files/test',
		})
		emit('files:node:created', node)
		// see that the children are set-up
		expect(root._children).toEqual([node.source])

		emit('files:node:deleted', node)
		// See the child is removed
		expect(root._children).toEqual([])
	})

	test('Folder is moved', () => {
		const node = new Folder({
			owner: 'test',
			source: 'http://example.com/remote.php/dav/files/test/folder',
			id: 2,
			root: '/files/test',
		})
		emit('files:node:created', node)
		// see that the path is added and the children are set-up
		expect(store.paths).toEqual({ files: { [node.path]: node.source } })
		expect(root._children).toEqual([node.source])

		const renamedNode = node.clone()
		renamedNode.rename('new-folder')

		expect(renamedNode.path).toBe('/new-folder')
		expect(renamedNode.source).toBe('http://example.com/remote.php/dav/files/test/new-folder')

		emit('files:node:moved', { node: renamedNode, oldSource: node.source })
		// See the path is updated
		expect(store.paths).toEqual({
			files: { [renamedNode.path]: renamedNode.source },
		})
		// See the child is updated
		expect(root._children).toEqual([renamedNode.source])
	})

	test('File is moved', () => {
		const node = new File({
			owner: 'test',
			source: 'http://example.com/remote.php/dav/files/test/file.txt',
			id: 2,
			mime: 'text/plain',
			root: '/files/test',
		})
		emit('files:node:created', node)
		// see that the children are set-up
		expect(root._children).toEqual([node.source])
		expect(store.paths).toEqual({})

		const renamedNode = node.clone()
		renamedNode.rename('new-file.txt')

		emit('files:node:moved', { node: renamedNode, oldSource: node.source })
		// See the child is updated
		expect(root._children).toEqual([renamedNode.source])
		expect(store.paths).toEqual({})
	})

	test('Moving a previously unseen folder initializes the path index', () => {
		const node = new Folder({ owner: 'test', source: root.source + '/new', id: 2, root: '/files/test' })
		store.onMovedNode({ node, oldSource: root.source + '/old' })
		expect(store.paths).toEqual({ files: { '/new': node.source } })
	})

	test('Moving a folder invalidates cached child paths while preserving similar names', () => {
		const folder = (path: string) => new Folder({ owner: 'test', source: root.source + '/' + path, id: 2, root: '/files/test' })
		for (const path of ['old', 'old/child', 'older']) {
			store.onCreatedNode(folder(path))
		}
		store.onMovedNode({ node: folder('new'), oldSource: folder('old').source })
		expect(store.paths).toEqual({ files: { '/new': folder('new').source, '/older': folder('older').source } })
	})

	test('A delayed move refreshes the cached DAV parent while removing stale virtual entries', () => {
		const source = root.source + '/old/subfolder'
		const destination = new Folder({ source: root.source + '/subfolder', owner: 'test', id: 2, root: '/files/test' })
		const recent = new Folder({ source: root.source, owner: 'test', id: 0, root: '/files/test' }) as typeof root
		recent._children = [source, source + '-other']
		files.setRoot({ service: 'recent', root: recent })
		store.addPath({ service: 'files', path: '/old/subfolder', source })
		store.addPath({ service: 'recent', path: '/subfolder', source })
		store.addPath({ service: 'recent', path: '/subfolder/child', source: source + '/child' })
		store.addPath({ service: 'recent', path: '/subfolder-other', source: source + '-other' })

		store.onMovedNode({ node: destination, oldSource: source })

		expect(store.paths).toEqual({
			files: { '/subfolder': destination.source },
			recent: { '/subfolder-other': source + '-other' },
		})
		expect(root._children).toEqual([destination.source])
		expect(recent._children).toEqual([source + '-other'])
	})
})
