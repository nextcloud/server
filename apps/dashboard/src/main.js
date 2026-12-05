/*!
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createApp } from 'vue'
import DashboardApp from './DashboardApp.vue'

const app = createApp(DashboardApp)
const Instance = app.mount('#app-content-vue')

Object.assign(window.OCA.Dashboard ??= {}, {
	register: (app, callback) => Instance.register(app, callback),
	registerStatus: (app, callback) => Instance.registerStatus(app, callback),
})
