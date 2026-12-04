/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { App } from 'vue'

import { t } from '@nextcloud/l10n'
import { createApp, defineAsyncComponent } from 'vue'
import { NcCustomPickerRenderResult, registerCustomPickerElement, registerWidget } from '@nextcloud/vue/components/NcRichText'
import FileReferencePickerElement from './views/FileReferencePickerElement.vue'
import FileWidget from './views/ReferenceFileWidget.vue'

const TeamFolderReference = defineAsyncComponent(() => import('./views/TeamFolderReference.vue'))

const teamFolderWidgets = new WeakMap<HTMLElement, App>()

registerWidget('team-folder', (el, { richObject, accessible, interactive }) => {
	const app = createApp(TeamFolderReference, { richObject, accessible, interactive })
	app.mount(el)
	el.dataset.filesTeamFolderWidget = ''
	teamFolderWidgets.set(el, app)
}, (el) => {
	const widget = teamFolderWidgets.has(el) ? el : el.querySelector<HTMLElement>('[data-files-team-folder-widget]')
	if (widget) {
		teamFolderWidgets.get(widget)?.unmount()
		teamFolderWidgets.delete(widget)
	}
}, { hasInteractiveView: true, fullWidth: true })

registerWidget('file', (el, { richObjectType, richObject, accessible, interactive }) => {
	const app = createApp(FileWidget, {
		richObjectType,
		richObject,
		accessible,
		interactive,
	})
	app.mixin({ methods: { t } })
	app.mount(el)
}, () => {}, { hasInteractiveView: true, isResizable: true })

registerCustomPickerElement('files', (el, { providerId, accessible }) => {
	const app = createApp(FileReferencePickerElement, {
		providerId,
		accessible,
	})
	app.mixin({ methods: { t } })
	app.mount(el)
	return new NcCustomPickerRenderResult(el, app)
}, (el, renderResult) => {
	(renderResult.object as App).unmount()
})
