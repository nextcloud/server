/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { collect, COMMENT_MARKER, compare } from './bundle-size.mjs'

describe('collect', () => {
	let dist

	beforeEach(() => {
		dist = mkdtempSync(join(tmpdir(), 'bundle-size-'))
	})

	afterEach(() => {
		rmSync(dist, { recursive: true })
	})

	/**
	 * @param {Record<string, string>} files file name to content
	 */
	function writeDist(files) {
		for (const [name, content] of Object.entries(files)) {
			writeFileSync(join(dist, name), content)
		}
	}

	it('separates static and dynamic imports of an entry point', async () => {
		writeDist({
			'app-main.mjs': 'import{a}from"./shared-A.chunk.mjs";import"./side-B.chunk.mjs";const l=()=>import("./lazy-C.chunk.mjs");console.log(a,l)',
			'shared-A.chunk.mjs': 'import"./nested-D.chunk.mjs";export const a=1',
			'side-B.chunk.mjs': 'console.log(2)',
			'nested-D.chunk.mjs': 'console.log(3)',
			'lazy-C.chunk.mjs': 'import{a}from"./shared-A.chunk.mjs";import"./lazy-dep-E.chunk.mjs";const l=()=>import("./lazy-F.chunk.mjs");export default [a,l]',
			'lazy-dep-E.chunk.mjs': 'console.log(4)',
			'lazy-F.chunk.mjs': 'console.log(5)',
			'unused-G.chunk.mjs': 'console.log(6)',
		})

		const stats = await collect(dist)

		expect(Object.keys(stats.entries)).toEqual(['app-main'])
		const entry = stats.entries['app-main']
		expect(entry.entry.files).toBe(1)
		// app-main, shared-A, side-B, nested-D
		expect(entry.initialJs.files).toBe(4)
		// lazy-C, lazy-dep-E, lazy-F but not shared-A which is already loaded
		expect(entry.lazy.files).toBe(3)
		expect(entry.initialCss.files).toBe(0)
		expect(stats.total.js.files).toBe(8)
	})

	it('sums raw and gzip sizes of all files', async () => {
		const main = 'import"./a-A.chunk.mjs";'
		const chunk = 'console.log("a")'
		writeDist({ 'app-main.mjs': main, 'a-A.chunk.mjs': chunk })

		const { entries } = await collect(dist)

		expect(entries['app-main'].entry.raw).toBe(main.length)
		expect(entries['app-main'].initialJs.raw).toBe(main.length + chunk.length)
		expect(entries['app-main'].initialJs.gzip).toBeGreaterThan(0)
	})

	it('follows CSS imports of the entry point and stylesheets of lazy chunks', async () => {
		writeDist({
			'app-main.mjs': 'const l=()=>__vitePreload(()=>import("./lazy-A.chunk.mjs"),__vite__mapDeps([0,1]))',
			'app-main.css': "@import './app-main-X.chunk.css';\n@import './common-Y.chunk.css';",
			'app-main-X.chunk.css': '.a{color:red}',
			'common-Y.chunk.css': '.b{color:blue}',
			'lazy-A.chunk.mjs': "const d=[window.OC.filePath('', '', 'dist/lazy-A.chunk.css'),window.OC.filePath('', '', 'dist/common-Y.chunk.css')]",
			'lazy-A.chunk.css': '.c{color:green}',
		})

		const { entries, total } = await collect(dist)

		expect(entries['app-main'].initialCss.files).toBe(3)
		// lazy-A.chunk.mjs and lazy-A.chunk.css, common-Y is already loaded
		expect(entries['app-main'].lazy.files).toBe(2)
		expect(total.css.files).toBe(4)
	})
})

describe('compare', () => {
	/**
	 * @param {number} gzip initial JS gzip size
	 * @param {object} overrides other metrics
	 */
	function entry(gzip, overrides = {}) {
		const size = (value) => ({ files: 1, raw: value * 3, gzip: value })
		return {
			entry: size(100),
			initialJs: size(gzip),
			initialCss: size(1000),
			lazy: size(0),
			...overrides,
		}
	}

	/**
	 * @param {Record<string, object>} entries entry statistics
	 */
	function stats(entries) {
		return {
			entries,
			total: {
				js: { files: 10, raw: 300000, gzip: 100000 },
				css: { files: 5, raw: 30000, gzip: 10000 },
			},
		}
	}

	it('reports no significant changes below the thresholds', () => {
		const report = compare(
			stats({ 'files-main': entry(500000), 'core-main': entry(300000) }),
			stats({ 'files-main': entry(500900), 'core-main': entry(300000) }),
		)

		expect(report.startsWith(COMMENT_MARKER)).toBe(true)
		expect(report).toContain('No significant changes')
		expect(report).toContain('`files-main` +900 B (+0.2 %)')
	})

	it('lists entry points with significant initial size changes', () => {
		const report = compare(
			stats({ 'files-main': entry(500000), 'core-main': entry(300000), 'core-login': entry(200000) }),
			stats({ 'files-main': entry(530000), 'core-main': entry(298000), 'core-login': entry(200010) }),
		)

		expect(report).toContain('**2 of 3 entry points changed significantly** (1 🔺 grew, 1 🔻 shrank)')
		const [summary] = report.split('<details>')
		expect(summary).toContain('| `files-main` | 530.0 kB | +30.0 kB (+6.0 %) |')
		expect(summary).toContain('| `core-main` | 298.0 kB | −2.0 kB (−0.7 %) |')
		expect(summary).not.toContain('core-login')
		expect(summary.indexOf('files-main')).toBeLessThan(summary.indexOf('core-main'))
	})

	it('uses a higher threshold for lazy assets', () => {
		const lazy = (gzip) => ({ files: 1, raw: gzip, gzip })
		const report = compare(
			stats({ a: entry(1000, { lazy: lazy(50000) }), b: entry(1000, { lazy: lazy(50000) }) }),
			stats({ a: entry(1000, { lazy: lazy(55000) }), b: entry(1000, { lazy: lazy(61000) }) }),
		)

		expect(report).toContain('**1 of 2 entry points changed significantly**')
		expect(report.split('<details>')[0]).toContain('| `b` |')
	})

	it('rejects statistics that are not entry point names and sizes', () => {
		const valid = stats({ 'core-main': entry(300000) })

		expect(() => compare(valid, stats({ '@nextcloud/server-team': entry(1) }))).toThrow('Invalid bundle size statistics')
		expect(() => compare(valid, stats({ 'core-main': entry('[click](https://example.com)') }))).toThrow('Invalid bundle size statistics')
		expect(() => compare(valid, stats({ 'core-main': entry(-1) }))).toThrow('Invalid bundle size statistics')
		expect(() => compare({ entries: {} }, valid)).toThrow('Invalid bundle size statistics')
	})

	it('marks added and removed entry points', () => {
		const report = compare(
			stats({ 'core-main': entry(300000), 'files-old': entry(100) }),
			stats({ 'core-main': entry(300000), 'files-new': entry(30000) }),
		)

		expect(report).toContain('**2 of 3 entry points changed significantly**')
		expect(report).toContain('| `files-new` 🆕 | 30.0 kB | +30.0 kB (+100.0 %) | 1 (+1) | 1.0 kB | +1.0 kB (+100.0 %) | 0 B | ±0 |')
		expect(report).toContain('| `files-old` 🗑️ | 0 B | −100 B (−100.0 %) |')
	})
})
