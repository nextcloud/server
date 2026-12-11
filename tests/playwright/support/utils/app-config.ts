/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { runExec } from '@nextcloud/e2e-test-server/docker'

/**
 * Set several app config values in a single occ call. Every occ call boots
 * Nextcloud, which takes about a second, so prefer this over a loop of
 * `config:app:set` / `config:app:delete`.
 *
 * @param app - The app the config belongs to
 * @param values - Values to set, `null` deletes the key
 */
export async function setAppConfig(app: string, values: Record<string, string | null>): Promise<void> {
	await runExec(['sh', '-c', 'printf %s "$CONFIG" | php occ config:import'], {
		env: [`CONFIG=${JSON.stringify({ apps: { [app]: values } })}`],
	})
}
