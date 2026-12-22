/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { TeamDashboardOptions } from './dashboardApi.ts'

import { createApp } from 'vue'
import TeamDashboard from './components/TeamDashboard.vue'

/**
 * Mount the team dashboard and return its cleanup function.
 *
 * @param el - Host element
 * @param options - Team and host-owned layout callbacks
 */
export function mountTeamDashboard(el: HTMLElement, options: TeamDashboardOptions): () => void {
	const app = createApp(TeamDashboard, { options })
	app.mount(el)
	return () => app.unmount()
}

// Kept out of OCA.Dashboard, which apps treat as a sign that the dashboard page is loaded
window.OCA.TeamDashboard = { mount: mountTeamDashboard }
