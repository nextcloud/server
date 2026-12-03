/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

import './reference-files.ts'

const { widgets, unmounted } = vi.hoisted(() => ({
	widgets: new Map<string, { render: (el: HTMLElement, options: object) => void, destroy: (el: HTMLElement) => void }>(),
	unmounted: vi.fn(),
}))

vi.mock('@nextcloud/vue/components/NcRichText', () => ({
	registerWidget: (id: string, render: (el: HTMLElement, options: object) => void, destroy: (el: HTMLElement) => void) => widgets.set(id, { render, destroy }),
	registerCustomPickerElement: vi.fn(),
	NcCustomPickerRenderResult: class {},
}))
vi.mock('./views/FileReferencePickerElement.vue', () => ({ default: {} }))
vi.mock('./views/ReferenceFileWidget.vue', () => ({ default: {} }))
vi.mock('./views/TeamFolderReference.vue', async () => {
	const { defineComponent, onBeforeUnmount } = await import('vue')
	return { __esModule: true, default: defineComponent({ setup() {
		onBeforeUnmount(unmounted)
		return () => null
	} }) }
})

describe('team folder reference widget', () => {
	it('unmounts the embedded app when the reference host is destroyed', async () => {
		const root = document.createElement('div')
		const child = document.createElement('div')
		root.appendChild(child)
		const widget = widgets.get('team-folder')!
		widget.render(child, { richObject: {}, accessible: true, interactive: true })
		await flushPromises()

		widget.destroy(root)

		expect(unmounted).toHaveBeenCalledOnce()
	})
})
