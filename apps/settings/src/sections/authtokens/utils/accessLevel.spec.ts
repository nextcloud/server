/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Selection } from './accessLevel.ts'

import { describe, expect, it, vi } from 'vitest'
vi.mock('@nextcloud/initial-state', () => ({
	loadState: () => [
		{ id: 'spreed', name: 'Talk', icon: '', scopes: [{ id: 'spreed:rooms:read', name: 'Read conversations' }, { id: 'spreed:rooms:write', name: 'Send messages' }] },
		{ id: 'activity', name: 'Activity', icon: '', scopes: [] },
	],
}))

import { accessLabel, appState, areaState, fromScopes, GRANTABLE_APPS, setApp, setAppScope, setBase, setGrant, toScopes } from './accessLevel.ts'

const files = ['files:files:read', 'files:files:write', 'files:dav:read', 'files:dav:write', 'files_sharing:shares:write']
const calendarContacts = ['dav:calendar:read', 'dav:calendar:write', 'dav:contacts:read', 'dav:contacts:write']

describe('accessLevel', () => {
	it.each<[string, Selection]>([
		['files', { preset: 'files', grants: ['files', 'filesEdit', 'filesShare'], apps: [] }],
		['read-only files', { preset: 'readOnly', grants: ['files'], apps: [] }],
		['read and share files', { preset: 'custom', grants: ['files', 'filesShare'], apps: [] }],
		['files with trash and versions', { preset: 'custom', grants: ['files', 'filesEdit', 'filesShare', 'filesTrash', 'filesVersions'], apps: [] }],
		['calendar and contacts', { preset: 'calendarContacts', grants: ['calendar', 'calendarWrite', 'contacts', 'contactsWrite'], apps: [] }],
		['files without sharing', { preset: 'custom', grants: ['files', 'filesEdit'], apps: [] }],
		['read-only calendar', { preset: 'custom', grants: ['calendar'], apps: [] }],
		['files with search', { preset: 'custom', grants: ['files', 'filesEdit', 'filesShare', 'search'], apps: [] }],
		['people lookup alone', { preset: 'custom', grants: ['people'], apps: [] }],
	])('round-trips %s', (_, selection) => {
		const scopes = toScopes(selection, [])!
		expect(fromScopes(scopes)).toEqual({ selection, kept: [] })
	})

	it('reads app ids as ticked apps and keeps unknown ones', () => {
		const { selection, kept } = fromScopes(['spreed', 'deck', 'spreed:rooms:old'])
		expect(selection).toEqual({ preset: 'custom', grants: [], apps: ['spreed'] })
		expect(kept).toEqual(['deck', 'spreed:rooms:old'])
		expect(toScopes(selection, kept)).toEqual(['spreed', 'deck', 'spreed:rooms:old'])
	})

	it.each([
		[['spreed', 'spreed:rooms:read'], 'all'],
		[['spreed:rooms:read', 'spreed:rooms:write'], 'all'],
	])('reads app scopes %o as %s', (scopes, state) => {
		const { selection, kept } = fromScopes(scopes)
		expect(appState(selection.apps, GRANTABLE_APPS[0]!)).toBe(state)
		expect(toScopes(selection, kept)).toEqual(scopes)
	})

	it('ticks a whole app in place of its scopes, and unticks both', () => {
		const talk = GRANTABLE_APPS[0]!
		expect(setApp(['activity', 'spreed:rooms:read'], talk, true)).toEqual(['activity', 'spreed'])
		expect(setApp(['activity', 'spreed', 'spreed:rooms:read'], talk, false)).toEqual(['activity'])
	})

	it('ticks a whole app with its last part, and keeps the other parts when unticking one', () => {
		const talk = GRANTABLE_APPS[0]!
		expect(setAppScope(['activity', 'spreed:rooms:read'], talk, 'spreed:rooms:write', true)).toEqual(['activity', 'spreed'])
		expect(setAppScope(['activity', 'spreed'], talk, 'spreed:rooms:write', false)).toEqual(['activity', 'spreed:rooms:read'])
	})

	it('labels ticked apps by name', () => {
		expect(accessLabel({ filesystem: true, scopes: [...files, 'spreed', 'activity'] })).toBe('Files, Talk, and Activity')
		expect(accessLabel({ filesystem: false, scopes: ['spreed:rooms:read'] })).toBe('Talk (limited)')
	})

	it('reads a token without scopes as all access', () => {
		expect(fromScopes(undefined).selection.preset).toBe('all')
		expect(toScopes({ preset: 'all', grants: ['files'], apps: [] }, [])).toBeNull()
	})

	it('matches presets regardless of order', () => {
		expect(fromScopes([...calendarContacts].reverse()).selection.preset).toBe('calendarContacts')
	})

	it('keeps scopes the picker can not show and sends them back', () => {
		const { selection, kept } = fromScopes([...files, 'app:deck', 'dav:calendar:write'])

		// Write without read is possible through the API, the picker never creates it
		expect(selection).toEqual({ preset: 'custom', grants: ['files', 'filesEdit', 'filesShare'], apps: [] })
		expect(kept).toEqual(['app:deck', 'dav:calendar:write'])
		expect(toScopes({ preset: 'custom', grants: ['contacts'], apps: [] }, kept))
			.toEqual(['dav:contacts:read', 'app:deck', 'dav:calendar:write'])
	})

	it.each([
		[['calendar', 'calendarWrite'], 'all'],
		[['calendar'], 'partial'],
		[['files'], 'none'],
	] as const)('shows %o as %s for the calendar', (grants, state) => {
		expect(areaState([...grants], 'calendar')).toBe(state)
	})

	it('ticks an area with its sub-options and unticks them together', () => {
		expect(setGrant([], 'calendar', true)).toEqual(['calendar', 'calendarWrite'])
		expect(setGrant(['calendar', 'calendarWrite', 'files'], 'calendar', false)).toEqual(['files'])
	})

	it('ticks editing with the restore options, and unticks them with it', () => {
		expect(setGrant(['files'], 'filesTrash', true)).toEqual(['files', 'filesEdit', 'filesTrash'])
		expect(setGrant(['files', 'filesEdit', 'filesShare', 'filesTrash', 'filesVersions'], 'filesEdit', false)).toEqual(['files', 'filesShare'])
	})

	it('ticks an area\'s own grant alone, and unticks its sub-options with it', () => {
		expect(setBase([], 'files', true)).toEqual(['files'])
		expect(setBase(['files', 'filesEdit', 'filesShare', 'search'], 'files', false)).toEqual(['search'])
	})

	it('ticks a service on its own', () => {
		expect(setGrant(['files'], 'search', true)).toEqual(['files', 'search'])
		expect(setGrant(['files', 'search'], 'search', false)).toEqual(['files'])
	})

	it('ticks the area with a sub-option, and unticks only the sub-option', () => {
		expect(setGrant([], 'contactsWrite', true)).toEqual(['contacts', 'contactsWrite'])
		expect(setGrant(['contacts', 'contactsWrite'], 'contactsWrite', false)).toEqual(['contacts'])
	})

	it.each([
		[{ filesystem: true }, 'All access'],
		[{ filesystem: false }, 'All access without files'],
		[{ filesystem: true, scopes: files }, 'Files'],
		[{ filesystem: true, scopes: ['files:files:read', 'files:files:write', 'files:dav:read', 'files:dav:write'] }, 'Files'],
		[{ filesystem: true, scopes: ['files:files:read', 'files:files:write'] }, 'Other access'],
		[{ filesystem: true, scopes: ['files:files:read', 'files:dav:read'] }, 'Files (read only)'],
		[{ filesystem: true, scopes: ['files:files:read', 'files:dav:read', 'files_sharing:shares:write'] }, 'Files (read only)'],
		[{ filesystem: false, scopes: calendarContacts }, 'Calendar and Contacts'],
		[{ filesystem: false, scopes: ['dav:calendar:read'] }, 'Calendar (read only)'],
		[{ filesystem: false, scopes: ['app:deck'] }, 'Other access'],
		[{ filesystem: true, scopes: [...files, 'app:deck'] }, 'Files and other access'],
		[{ filesystem: false, scopes: [] }, 'No access'],
		[{ filesystem: true, scopes: [...files, 'core:search:read', 'core:people:read'] }, 'Files, Search across all apps, and People lookup across all apps'],
		[{ filesystem: false, scopes: ['notifications:notifications:read'] }, 'Notifications across all apps'],
	])('labels %o as %s', (scope, label) => {
		expect(accessLabel(scope)).toBe(label)
	})
})
