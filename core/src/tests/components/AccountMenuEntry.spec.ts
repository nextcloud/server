/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import AccountMenuEntry from '../../components/AccountMenu/AccountMenuEntry.vue'

vi.mock('@nextcloud/initial-state', () => ({
	loadState: (_app: string, _key: string, fallback: unknown) => fallback,
}))

function mountEntry() {
	return mount(AccountMenuEntry, {
		props: { id: 'settings', name: 'Settings', href: '#settings' },
	})
}

async function click(wrapper: ReturnType<typeof mountEntry>, init: MouseEventInit = {}) {
	wrapper.get('a').element.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, ...init }))
	await vi.runAllTimersAsync()
}

describe('AccountMenuEntry', () => {
	beforeEach(() => {
		vi.useFakeTimers()
	})

	afterEach(() => {
		vi.useRealTimers()
	})

	it('shows the loading icon when navigating', async () => {
		const wrapper = mountEntry()
		await click(wrapper)
		expect(wrapper.findComponent(NcLoadingIcon).exists()).toBe(true)
	})

	it.each(['ctrlKey', 'metaKey', 'shiftKey', 'altKey'])('does not show the loading icon on click with %s', async (key) => {
		const wrapper = mountEntry()
		await click(wrapper, { [key]: true })
		expect(wrapper.findComponent(NcLoadingIcon).exists()).toBe(false)
	})

	it('does not show the loading icon when a later listener on the link prevents navigation', async () => {
		const wrapper = mountEntry()
		wrapper.get('a').element.addEventListener('click', (event) => {
			event.stopPropagation()
			event.preventDefault()
		})
		await click(wrapper)
		expect(wrapper.findComponent(NcLoadingIcon).exists()).toBe(false)
	})

	it('does not show the loading icon when the parent prevents navigation', async () => {
		const wrapper = mount(AccountMenuEntry, {
			props: { id: 'nickname', name: 'Set public name', href: '#' },
			attrs: { onClick: (event: MouseEvent) => event.preventDefault() },
		})
		await click(wrapper)
		expect(wrapper.findComponent(NcLoadingIcon).exists()).toBe(false)
	})
})
