/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

vi.mock('./UserStatus.vue', () => ({
	default: defineComponent({ render: () => h('li', { class: 'user-status-entry' }) }),
}))

it('replaces the whole account menu entry core renders', async () => {
	// What core's AccountMenuEntry renders: the id is on the link inside the list item
	document.body.innerHTML = `
		<ul class="account-menu__list">
			<li id="user_status-menu-entry-account-menu-entry" class="account-menu-entry">
				<div class="list-item"><a id="user_status-menu-entry"></a></div>
			</li>
		</ul>`

	await import('./menu.js')

	const list = document.querySelector('.account-menu__list')!
	expect(list.querySelector('.account-menu-entry')).toBeNull()
	expect(list.querySelector('.list-item .user-status-entry')).toBeNull()
	expect(list.querySelector(':scope > div > .user-status-entry')).not.toBeNull()
})
