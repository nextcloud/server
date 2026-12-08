/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFolder, INode, NewMenuEntry } from '@nextcloud/files'

import FolderPlusSvg from '@mdi/svg/svg/folder-plus-outline.svg?raw'
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { Permission } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { join } from 'path'
import { fetchNode } from '../services/WebdavClient.ts'
import { logger } from '../utils/logger.ts'
import { newNodeName } from '../utils/newNodeDialog.ts'

export const entry: NewMenuEntry = {
	id: 'newFolder',
	order: 0,
	displayName: t('files', 'New folder'),
	// Make the svg icon color match the primary element color
	iconSvgInline: FolderPlusSvg.replace(/viewBox/gi, 'style="color: var(--color-primary-element)" viewBox'),

	enabled(context) {
		return Boolean(context.permissions & Permission.CREATE)
			&& Boolean(context.permissions & Permission.READ)
	},

	async handler(context: IFolder, content: INode[]) {
		const name = await newNodeName(t('files', 'New folder'), content, { isFolder: true })
		if (name === null) {
			return
		}
		const folderName = name.trim()
		try {
			await axios({
				method: 'MKCOL',
				url: context.encodedSource + '/' + encodeURIComponent(folderName),
				headers: { Overwrite: 'F' },
			})
		} catch (error) {
			logger.error('Creating new folder failed', { error })
			showError(t('files', 'Creating new folder failed'))
			return
		}

		let folder
		try {
			folder = await fetchNode(join(context.path, folderName), context.root)
		} catch (error) {
			logger.error('Could not load the newly created folder', { error })
			showError(t('files', 'The folder was created, but its details could not be loaded. Reload the folder list.'))
			return
		}
		emit('files:node:created', folder)
		showSuccess(t('files', 'Created new folder "{name}"', { name: folderName }))
		window.OCP.Files.Router.goToRoute(
			null,
			{ view: 'files', fileid: folder.id },
			{ dir: context.path },
		)
	},
}
