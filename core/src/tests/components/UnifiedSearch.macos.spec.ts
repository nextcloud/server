/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { enableAutoUnmount, shallowMount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'

// useHotKey decides once, when it is first imported, whether Ctrl means Cmd.
vi.hoisted(() => {
	Object.defineProperty(window.navigator, 'userAgent', {
		configurable: true,
		value: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Safari/605.1.15',
	})
})
// jsdom has no layout, so the real composable would always report a small mobile screen.
vi.mock('@nextcloud/vue/composables/useIsMobile', () => ({
	useIsSmallMobile: () => ref(false),
	useIsMobile: () => ref(false),
}))
vi.mock('@nextcloud/event-bus', () => ({ emit: vi.fn(), subscribe: vi.fn() }))

import UnifiedSearch from '../../views/UnifiedSearch.vue'

const inputApi = { focus: vi.fn() }

const UnifiedSearchInputStub = defineComponent({
	name: 'UnifiedSearchInput',
	setup(_, { expose }) {
		expose(inputApi)
		return () => h('div', { class: 'unified-search-input' }, [h('input')])
	},
})

function factory() {
	return shallowMount(UnifiedSearch, {
		global: {
			mocks: { t: (_: string, s: string) => s, OCP: {} },
			stubs: {
				UnifiedSearchInput: UnifiedSearchInputStub,
				UnifiedSearchModal: defineComponent({ name: 'UnifiedSearchModal', render: () => h('div') }),
			},
		},
	})
}

/**
 * Dispatch a shortcut from the page and report whether the handler claimed it.
 *
 * @param key The key to press
 * @param modifiers The modifier keys held down
 */
function press(key: string, modifiers: KeyboardEventInit) {
	const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...modifiers })
	const prevented = vi.spyOn(event, 'preventDefault')
	document.body.dispatchEvent(event)
	return prevented
}

enableAutoUnmount(afterEach)
afterEach(() => {
	vi.clearAllMocks()
})

describe('UnifiedSearch shortcuts on macOS', () => {
	it('focuses the search on Cmd+K', () => {
		factory()

		const prevented = press('k', { metaKey: true })

		expect(inputApi.focus).toHaveBeenCalled()
		expect(prevented).toHaveBeenCalled()
	})

	// Cmd+F is the system-wide Find command on macOS, so it stays with the browser.
	it('leaves Cmd+F to the browser', () => {
		factory()

		const prevented = press('f', { metaKey: true })

		expect(inputApi.focus).not.toHaveBeenCalled()
		expect(prevented).not.toHaveBeenCalled()
	})

	it('leaves Ctrl+F to the browser', () => {
		factory()

		const prevented = press('f', { ctrlKey: true })

		expect(inputApi.focus).not.toHaveBeenCalled()
		expect(prevented).not.toHaveBeenCalled()
	})
})
