/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { readFile, rm, writeFile } from 'node:fs/promises'
import { resolve } from 'node:path'

/**
 * Fields of a manifest record that the server reads. Everything else is ignored,
 * so any bundler emitting this shape can provide an assets manifest.
 */
const CONTRACT_FIELDS = ['file', 'isEntry', 'imports', 'css']

/**
 * Vite plugin that turns the raw build manifest into the slimmed, tool-neutral
 * `assets-manifest.json` contract consumed by `OC\Template\AssetsManifest`.
 *
 * - Enables `build.manifest` so Vite emits `dist/.vite/manifest.json`
 * - Keeps only JS chunk records and the contract fields
 * - Writes the result to `assets-manifest.json` inside the outDir and removes
 *   the raw manifest from `dist/.vite/`
 *
 * @param {object} options Options
 * @param {string} options.manifestName File name of the slimmed manifest inside the outDir
 */
export function AssetsManifestPlugin({ manifestName = 'assets-manifest.json' } = {}) {
	let outDir = 'dist'
	return {
		name: 'assets-manifest',
		apply: 'build',
		config(config) {
			config.build ??= {}
			config.build.manifest = true
		},
		configResolved(config) {
			outDir = config.build.outDir
		},
		async closeBundle() {
			const rawPath = resolve(outDir, '.vite/manifest.json')
			let raw
			try {
				raw = JSON.parse(await readFile(rawPath, 'utf8'))
			} catch {
				// No manifest was emitted, nothing to do
				return
			}

			const slim = {}
			for (const [key, record] of Object.entries(raw)) {
				if (typeof record?.file !== 'string' || !/\.m?js$/.test(record.file)) {
					continue
				}
				const slimRecord = {}
				for (const field of CONTRACT_FIELDS) {
					if (record[field] !== undefined) {
						slimRecord[field] = record[field]
					}
				}
				slim[key] = slimRecord
			}

			await writeFile(resolve(outDir, manifestName), JSON.stringify(slim, null, 2) + '\n')
			await rm(resolve(outDir, '.vite'), { recursive: true, force: true })
		},
	}
}
