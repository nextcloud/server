/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { DAVResultResponseProps } from 'webdav'
import type { ServerTag, Tag } from './types.js'

import { Folder } from '@nextcloud/files'
import { describe, expect, it } from 'vitest'
import { formatTag, getNodeSystemTags, parseIdFromLocation, parseTags } from './utils.ts'

describe('systemtags - utils', () => {
	describe('parseTags', () => {
		it('renames properties', () => {
			const tags = parseTags([{
				props: {
					displayname: 'display-name',
					resourcetype: {
						collection: false,
					},
					'user-visible': true,
					'user-assignable': true,
					'can-assign': true,
				} as DAVResultResponseProps,
			}])

			expect(tags).toEqual([
				{
					displayname: 'display-name',
					resourcetype: {
						collection: false,
					},
					userVisible: true,
					userAssignable: true,
					canAssign: true,
				},
			])
		})

		it('returns ids as strings', () => {
			// The WebDAV client parses small ids as numbers and keeps larger ones as strings
			const tags = parseTags([
				{ props: { id: 3 } as unknown as DAVResultResponseProps },
				{ props: { id: '187654321098765432' } as unknown as DAVResultResponseProps },
			])

			expect(tags.map((tag) => tag.id)).toEqual(['3', '187654321098765432'])
		})
	})

	describe('parseIdFromLocation', () => {
		it('works with simple url', () => {
			const url = 'http://some.domain/remote.php/dav/3'
			expect(parseIdFromLocation(url)).toEqual('3')
		})
		it('works with trailing slash', () => {
			const url = 'http://some.domain/remote.php/dav/3/'
			expect(parseIdFromLocation(url)).toEqual('3')
		})
		it('works with query', () => {
			const url = 'http://some.domain/remote.php/dav/3?some-value'
			expect(parseIdFromLocation(url)).toEqual('3')
		})
	})

	describe('formatTag', () => {
		it('handles tags', () => {
			const tag: Tag = {
				canAssign: true,
				displayName: 'DisplayName',
				userAssignable: true,
				userVisible: true,
			}

			expect(formatTag(tag)).toEqual({
				canAssign: true,
				name: 'DisplayName',
				userAssignable: true,
				userVisible: true,
			})
		})
		it('handles server tags', () => {
			const tag: ServerTag = {
				canAssign: true,
				name: 'DisplayName',
				userAssignable: true,
				userVisible: true,
			}

			expect(formatTag(tag)).toEqual({
				canAssign: true,
				name: 'DisplayName',
				userAssignable: true,
				userVisible: true,
			})
		})
	})

	describe('getNodeSystemTags', () => {
		it('parses a plain tag', () => {
			const node = new Folder({
				owner: 'test',
				source: 'https://example.com/remote.php/dav/files/test/folder',
				attributes: {
					'system-tags': {
						'system-tag': 'tag',
					},
				},
				root: '/files/test',
			})
			expect(getNodeSystemTags(node)).toStrictEqual(['tag'])
		})

		it('parses plain tags', () => {
			const node = new Folder({
				owner: 'test',
				source: 'https://example.com/remote.php/dav/files/test/folder',
				attributes: {
					'system-tags': {
						'system-tag': [
							'tag',
							'my-tag',
						],
					},
				},
				root: '/files/test',
			})
			expect(getNodeSystemTags(node)).toStrictEqual(['tag', 'my-tag'])
		})

		it('parses tag with attributes', () => {
			const node = new Folder({
				owner: 'test',
				source: 'https://example.com/remote.php/dav/files/test/folder',
				attributes: {
					'system-tags': {
						'system-tag': {
							text: 'tag',
							'@can-assign': true,
						},
					},
				},
				root: '/files/test',
			})
			expect(getNodeSystemTags(node)).toStrictEqual(['tag'])
		})

		it('parses tags with attributes', () => {
			const node = new Folder({
				owner: 'test',
				source: 'https://example.com/remote.php/dav/files/test/folder',
				attributes: {
					'system-tags': {
						'system-tag': [
							{
								text: 'tag',
								'@can-assign': true,
							},
							{
								text: 'my-tag',
								'@can-assign': false,
							},
						],
					},
				},
				root: '/files/test',
			})
			expect(getNodeSystemTags(node)).toStrictEqual(['tag', 'my-tag'])
		})

		it('parses tags mixed with and without attributes', () => {
			const node = new Folder({
				owner: 'test',
				source: 'https://example.com/remote.php/dav/files/test/folder',
				attributes: {
					'system-tags': {
						'system-tag': [
							'tag',
							{
								text: 'my-tag',
								'@can-assign': false,
							},
						],
					},
				},
				root: '/files/test',
			})
			expect(getNodeSystemTags(node)).toStrictEqual(['tag', 'my-tag'])
		})
	})
})
