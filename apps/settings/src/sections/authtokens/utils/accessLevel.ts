/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ITokenScope } from '../store/authtoken.ts'

import { loadState } from '@nextcloud/initial-state'
import { getLanguage, t } from '@nextcloud/l10n'

export type Area = 'files' | 'calendar' | 'contacts'
/** Services that mix every app's data */
export const SERVICES = ['search', 'notifications', 'people'] as const
export type Service = typeof SERVICES[number]
export type Grant = Area | Service | 'filesEdit' | 'filesShare' | 'filesTrash' | 'filesVersions' | 'calendarWrite' | 'contactsWrite'
export type Preset = 'all' | 'files' | 'readOnly' | 'calendarContacts' | 'custom'
type AreaState = 'all' | 'partial' | 'none'

interface IGrantableApp {
	id: string
	name: string
	icon: string
	/** Parts of the app a password can be limited to, ids with the app id in front */
	scopes: { id: string, name: string }[]
}

export const GRANTABLE_APPS = loadState<IGrantableApp[]>('settings', 'grantable_apps', [])

export interface Selection {
	preset: Preset
	/** Ticked apps and app scopes. A bare app id covers the whole app */
	apps: string[]
	/** Ticked grants, only used when the preset is not `all` */
	grants: Grant[]
}

/** Must match the scope names the server checks */
const GRANT_SCOPES: Record<Grant, string[]> = {
	files: ['files:files:read', 'files:dav:read'],
	filesEdit: ['files:files:write', 'files:dav:write'],
	filesShare: ['files_sharing:shares:write'],
	filesTrash: ['files_trashbin:dav:read', 'files_trashbin:dav:write'],
	filesVersions: ['files_versions:dav:read', 'files_versions:dav:write'],
	calendar: ['dav:calendar:read'],
	calendarWrite: ['dav:calendar:write'],
	contacts: ['dav:contacts:read'],
	contactsWrite: ['dav:contacts:write'],
	search: ['core:search:read'],
	notifications: ['notifications:notifications:read'],
	people: ['core:people:read'],
}

export const AREA_OPTIONS: Record<Area, Grant[]> = {
	files: ['filesEdit', 'filesShare', 'filesTrash', 'filesVersions'],
	calendar: ['calendarWrite'],
	contacts: ['contactsWrite'],
}

export const PRESET_GRANTS: Record<'files' | 'readOnly' | 'calendarContacts', Grant[]> = {
	files: ['files', 'filesEdit', 'filesShare'],
	readOnly: ['files'],
	calendarContacts: ['calendar', 'calendarWrite', 'contacts', 'contactsWrite'],
}

export const AREAS = Object.keys(AREA_OPTIONS) as Area[]

/** Must match the editors the server checks */
const EDITORS = ['richdocuments', 'text']

/** Restoring writes into the files, so it only works with editing */
const NEEDS: Partial<Record<Grant, Grant>> = {
	filesTrash: 'filesEdit',
	filesVersions: 'filesEdit',
}

export const GRANT_LABELS: Record<Grant, string> = {
	files: t('settings', 'Files'),
	filesEdit: t('settings', 'Can edit files'),
	filesShare: t('settings', 'Can create shares and public links'),
	filesTrash: t('settings', 'Can restore deleted files'),
	filesVersions: t('settings', 'Can restore older versions'),
	calendar: t('settings', 'Calendar'),
	calendarWrite: t('settings', 'Can edit calendars'),
	contacts: t('settings', 'Contacts'),
	contactsWrite: t('settings', 'Can edit contacts'),
	search: t('settings', 'Search across all apps'),
	notifications: t('settings', 'Notifications across all apps'),
	people: t('settings', 'People lookup across all apps'),
}
/** The area's own grant, shown as its first sub-option */
export const BASE_LABELS: Record<Area, string> = {
	files: t('settings', 'View and download files'),
	calendar: t('settings', 'View calendars'),
	contacts: t('settings', 'View contacts'),
}
/** An area is read only without its write grant */
const READ_ONLY: Record<Area, { write: Grant, label: string }> = {
	files: { write: 'filesEdit', label: t('settings', 'Files (read only)') },
	calendar: { write: 'calendarWrite', label: t('settings', 'Calendar (read only)') },
	contacts: { write: 'contactsWrite', label: t('settings', 'Contacts (read only)') },
}
const GRANTS = Object.keys(GRANT_SCOPES) as Grant[]

/**
 * Read a stored scope into what the picker shows.
 * A grant counts as ticked only when all its scopes are there, and a sub-option only with its area.
 * Everything else is kept as is.
 *
 * @param scopes Stored scopes, undefined for all access
 */
export function fromScopes(scopes?: string[]): { selection: Selection, kept: string[] } {
	if (scopes === undefined) {
		return { selection: { preset: 'all', grants: [], apps: [] }, kept: [] }
	}

	const held = GRANTS.filter((grant) => GRANT_SCOPES[grant].every((scope) => scopes.includes(scope)))
	const grants = held.filter((grant) => held.includes(parentOf(grant)))
	const apps = GRANTABLE_APPS.flatMap((app) => [app.id, ...app.scopes.map((scope) => scope.id)]).filter((id) => scopes.includes(id))
	const shown = [...grants.flatMap((grant) => GRANT_SCOPES[grant]), ...apps]
	const kept = scopes.filter((scope) => !shown.includes(scope))

	const presets = Object.keys(PRESET_GRANTS) as (keyof typeof PRESET_GRANTS)[]
	const preset = kept.length === 0 && apps.length === 0 ? presets.find((name) => sameItems(PRESET_GRANTS[name], grants)) : undefined
	return { selection: { preset: preset ?? 'custom', grants, apps }, kept }
}

/**
 * Turn the picker's selection back into the scopes to send, null for all access
 *
 * @param selection What the picker shows
 * @param kept Scopes the picker can't show, sent back unchanged
 */
export function toScopes(selection: Selection, kept: string[]): string[] | null {
	if (selection.preset === 'all') {
		return null
	}
	return [...new Set([...selection.grants.flatMap((grant) => GRANT_SCOPES[grant]), ...selection.apps, ...kept])]
}

/**
 * @param grants Ticked grants
 * @param area Area to check
 */
export function areaState(grants: Grant[], area: Area): AreaState {
	if (!grants.includes(area)) {
		return 'none'
	}
	return AREA_OPTIONS[area].every((option) => grants.includes(option)) ? 'all' : 'partial'
}

/**
 * @param apps Ticked apps and app scopes
 * @param app App to check
 */
export function appState(apps: string[], app: IGrantableApp): AreaState {
	if (apps.includes(app.id)) {
		return 'all'
	}
	const held = app.scopes.filter((scope) => apps.includes(scope.id)).length
	if (held === 0) {
		return 'none'
	}
	return held === app.scopes.length ? 'all' : 'partial'
}

/**
 * @param selection What the picker shows
 */
export function blockedEditor(selection: Selection): IGrantableApp | undefined {
	const readOnly = selection.grants.includes('files') && !selection.grants.includes('filesEdit')
	return readOnly ? GRANTABLE_APPS.find(({ id }) => EDITORS.includes(id) && selection.apps.includes(id)) : undefined
}

/**
 * Drops the app's parts either way, the app id covers them.
 *
 * @param apps Ticked apps and app scopes
 * @param app App to change
 * @param on Whether to tick it
 */
export function setApp(apps: string[], app: IGrantableApp, on: boolean): string[] {
	const own = [app.id, ...app.scopes.map((scope) => scope.id)]
	const others = apps.filter((id) => !own.includes(id))
	return on ? [...others, app.id] : others
}

/**
 * @param apps Ticked apps and app scopes
 * @param app App the part belongs to
 * @param scope Part to check
 */
export function hasAppScope(apps: string[], app: IGrantableApp, scope: string): boolean {
	return apps.includes(app.id) || apps.includes(scope)
}

/**
 * Ticking the last missing part stores the app id instead, it stands for all parts.
 *
 * @param apps Ticked apps and app scopes
 * @param app App the part belongs to
 * @param scope Part to change
 * @param on Whether to tick it
 */
export function setAppScope(apps: string[], app: IGrantableApp, scope: string, on: boolean): string[] {
	const ids = app.scopes.map((option) => option.id)
	const held = ids.filter((id) => id === scope ? on : hasAppScope(apps, app, id))
	const others = setApp(apps, app, false)
	return held.length === ids.length ? [...others, app.id] : [...others, ...held]
}

/**
 * Tick or untick a grant. An area takes its sub-options with it, a sub-option brings its area
 * and what it needs, and unticking a sub-option also unticks what needs it.
 *
 * @param grants Ticked grants
 * @param grant Grant to change
 * @param on Whether to tick it
 */
export function setGrant(grants: Grant[], grant: Grant, on: boolean): Grant[] {
	const changed = grant in AREA_OPTIONS ? [grant, ...AREA_OPTIONS[grant as Area]] : [grant]
	if (!on) {
		return grants.filter((held) => !changed.includes(held) && !changed.includes(NEEDS[held] ?? held))
	}
	return [...new Set([...grants, parentOf(grant), NEEDS[grant] ?? grant, ...changed])]
}

/**
 * Tick or untick an area's own grant. Ticking leaves the sub-options as they are, unticking takes them with it.
 *
 * @param grants Ticked grants
 * @param area Area to change
 * @param on Whether to tick it
 */
export function setBase(grants: Grant[], area: Area, on: boolean): Grant[] {
	return on ? [...new Set([...grants, area])] : setGrant(grants, area, false)
}

/**
 * Short description of what an app password can reach, for its row
 *
 * @param scope Stored scope of the app password
 */
export function accessLabel(scope: ITokenScope): string {
	if (scope.scopes === undefined) {
		return scope.filesystem
			? t('settings', 'All access')
			: t('settings', 'All access without files')
	}

	const { selection, kept } = fromScopes(scope.scopes)
	const parts = AREAS.flatMap((area) => {
		if (!selection.grants.includes(area)) {
			return []
		}
		return [selection.grants.includes(READ_ONLY[area].write) ? GRANT_LABELS[area] : READ_ONLY[area].label]
	})
	parts.push(...SERVICES.filter((service) => selection.grants.includes(service)).map((service) => GRANT_LABELS[service]))
	parts.push(...GRANTABLE_APPS.flatMap((app) => {
		const state = appState(selection.apps, app)
		if (state === 'none') {
			return []
		}
		// TRANSLATORS {app} is an app name. The app password can reach only some parts of that app
		return [state === 'all' ? app.name : t('settings', '{app} (limited)', { app: app.name }, undefined, { escape: false })]
	}))
	if (kept.length > 0) {
		// TRANSLATORS Last item of a list such as "Files and other access"
		parts.push(parts.length === 0 ? t('settings', 'Other access') : t('settings', 'other access'))
	}
	if (parts.length === 0) {
		return t('settings', 'No access')
	}
	return new Intl.ListFormat(getLanguage(), { type: 'conjunction' }).format(parts)
}

/**
 * @param grant An area, sub-option or service
 */
function parentOf(grant: Grant): Grant {
	return AREAS.find((area) => AREA_OPTIONS[area].includes(grant)) ?? grant
}

/**
 * Same items in any order
 *
 * @param a First list
 * @param b Second list
 */
export function sameItems<T>(a: T[], b: T[]): boolean {
	return a.length === b.length && a.every((item) => b.includes(item))
}
