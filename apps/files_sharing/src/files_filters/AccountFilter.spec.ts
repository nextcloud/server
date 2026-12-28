/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { AccountFilter } from './AccountFilter.ts'

import { emit } from '@nextcloud/event-bus'
import { File, getFileListFilters } from '@nextcloud/files'
import { beforeAll, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { registerAccountFilter } from './AccountFilter.ts'

vi.hoisted(() => {
	document.head.setAttribute('data-user', 'alice')
	document.head.setAttribute('data-user-displayname', 'Alice')
})

const TAG_NAME = 'files_sharing-file-list-filter-account'

/**
 * Create a file node owned by the given account.
 *
 * @param name - File name
 * @param owner - Owner uid
 * @param ownerDisplayName - Owner display name
 */
function file(name: string, owner: string, ownerDisplayName: string) {
	return new File({
		source: `https://cloud.example.com/remote.php/dav/files/alice/${name}`,
		root: '/files/alice',
		owner,
		mime: 'text/plain',
		attributes: { 'owner-display-name': ownerDisplayName },
	})
}

/**
 * Mount the filter's custom element the way the files app does.
 *
 * @param filter - The account filter instance
 */
async function mountFilterElement(filter: AccountFilter) {
	const element = document.createElement(TAG_NAME) as HTMLElement & { filter?: AccountFilter }
	element.filter = filter
	document.body.appendChild(element)
	await nextTick()
	await nextTick()
	return element
}

describe('AccountFilter', () => {
	let filter: AccountFilter

	beforeAll(() => {
		registerAccountFilter()
		filter = getFileListFilters().find(({ id }) => id === 'files_sharing:account') as AccountFilter
	})

	it('registers the filter and its custom element', () => {
		expect(filter).toBeTruthy()
		expect(filter.tagName).toBe(TAG_NAME)
		expect(customElements.get(TAG_NAME)).toBeTruthy()
	})

	it('passes the available accounts in the accounts-updated event detail', () => {
		const details: unknown[] = []
		const listener = (event: CustomEvent) => {
			details.push(event.detail)
		}
		filter.addEventListener('accounts-updated', listener)

		emit('files:list:updated', {
			contents: [file('a.txt', 'alice', 'Alice'), file('b.txt', 'bob', 'Bob')],
		} as never)
		filter.removeEventListener('accounts-updated', listener)

		expect(details).toEqual([[
			{ uid: 'alice', displayName: 'Alice' },
			{ uid: 'bob', displayName: 'Bob' },
		]])
	})

	it('updates the People filter when the directory contents change while it is mounted', async () => {
		const element = await mountFilterElement(filter)

		emit('files:list:updated', {
			contents: [file('a.txt', 'alice', 'Alice'), file('c.txt', 'carol', 'Carol')],
		} as never)
		await nextTick()

		expect(element.textContent).toContain('Alice')
		expect(element.textContent).toContain('Carol')
		expect(element.textContent).not.toContain('Bob')
		element.remove()
	})
})
