/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FileStat, ResponseDataDetailed } from 'webdav'

import { getClient } from '@nextcloud/files/dav'

export interface SystemTag {
	id: string
	displayName: string
	userVisible: boolean
	userAssignable: boolean
	canAssign: boolean
}

const propfindPayload = `<?xml version="1.0"?>
<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">
	<d:prop>
		<oc:id />
		<oc:display-name />
		<oc:user-visible />
		<oc:user-assignable />
		<oc:can-assign />
	</d:prop>
</d:propfind>`

/**
 * Fetch all system tags the current user can see.
 *
 * Tag ids are kept as strings, as they exceed the safe integer range of numbers.
 */
export async function fetchSystemTags(): Promise<SystemTag[]> {
	const { data } = await getClient().getDirectoryContents('/systemtags', {
		data: propfindPayload,
		details: true,
		glob: '/systemtags/*',
	}) as ResponseDataDetailed<Required<FileStat>[]>

	return data.map(({ props }) => ({
		id: String(props.id),
		displayName: String(props['display-name']),
		userVisible: props['user-visible'] === true,
		userAssignable: props['user-assignable'] === true,
		canAssign: props['can-assign'] === true,
	}))
}
