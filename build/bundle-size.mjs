#!/usr/bin/env node
/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Bundle size statistics per entry point of the vite build.
 *
 *   node build/bundle-size.mjs collect [dist] > stats.json
 *   node build/bundle-size.mjs compare base.json head.json > report.md
 *
 * For every entry point (`dist/<app>-<entry>.mjs`) it records:
 * - initial JS: the entry and all chunks it imports statically (loaded on page load)
 * - initial CSS: the entry CSS file and everything it `@import`s
 * - lazy: JS and CSS additionally reachable through dynamic `import()`
 * Gzip sizes are summed per file, as every file is transferred separately.
 *
 * `compare` only needs Node.js, so it can render untrusted statistics without installed dependencies.
 */

import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import process from 'node:process'
import { fileURLToPath } from 'node:url'
import { gzipSync } from 'node:zlib'

export const COMMENT_MARKER = '<!-- nextcloud-bundle-size-report -->'

/**
 * An entry point is reported as changed if one of its initial gzip sizes
 * changed by at least `bytes` and by at least `ratio` of its base size.
 * Lazy assets are only listed, as they are not loaded with the page.
 */
const THRESHOLDS = {
	initialJs: { bytes: 2000, ratio: 0.01 },
	initialCss: { bytes: 1000, ratio: 0.01 },
}

/**
 * Changed entry points whose initial JS changed by about the same size are
 * reported together, as this usually is a change of a chunk shared by all of them.
 */
const GROUPING = { minSize: 3, bytes: 200, ratio: 0.02 }

/**
 * Collect the size statistics of a vite build output directory.
 *
 * @param {string} dist the build output directory
 */
export async function collect(dist) {
	const { init, parse } = await import('es-module-lexer')
	await init

	const fileNames = new Set(readdirSync(dist))
	const files = new Map()
	/**
	 * @param {string} name file name relative to dist
	 */
	function getFile(name) {
		if (!files.has(name)) {
			const content = readFileSync(join(dist, name))
			files.set(name, {
				content: content.toString('utf-8'),
				raw: content.length,
				gzip: gzipSync(content).length,
			})
		}
		return files.get(name)
	}

	const jsGraph = new Map()
	/**
	 * Get the statically and dynamically imported files of a JS file.
	 *
	 * @param {string} name file name relative to dist
	 */
	function getImports(name) {
		if (!jsGraph.has(name)) {
			const { content } = getFile(name)
			const [imports] = parse(content, name)
			const node = { static: new Set(), dynamic: new Set(), css: new Set() }
			for (const { n: specifier, d } of imports) {
				if (!specifier?.startsWith('./')) {
					continue
				}
				// d === -1: static import, d > -1: dynamic import with the specifier as string literal
				if (d === -1) {
					node.static.add(specifier.slice(2))
				} else if (d > -1) {
					node.dynamic.add(specifier.slice(2))
				}
			}
			// stylesheets of lazy chunks are loaded by vite's preload helper
			for (const [, file] of content.matchAll(/'dist\/([^'/]+\.css)'/g)) {
				node.css.add(file)
			}
			jsGraph.set(name, node)
		}
		return jsGraph.get(name)
	}

	/**
	 * @param {Iterable<string>} start the files to start from
	 * @param {(name: string) => Iterable<string>} next the files directly loaded by a file
	 */
	function closure(start, next) {
		const seen = new Set()
		const queue = [...start]
		while (queue.length > 0) {
			const name = queue.pop()
			if (seen.has(name) || !fileNames.has(name)) {
				continue
			}
			seen.add(name)
			queue.push(...next(name))
		}
		return seen
	}

	const cssImports = (name) => [...getFile(name).content.matchAll(/@import\s+(?:url\()?['"]?\.\/([^'")]+)/g)]
		.map(([, file]) => file)

	/**
	 * @param {Set<string>} names file names
	 */
	function sum(names) {
		let raw = 0
		let gzip = 0
		for (const name of names) {
			raw += getFile(name).raw
			gzip += getFile(name).gzip
		}
		return { files: names.size, raw, gzip }
	}

	const entries = {}
	const entryNames = [...fileNames]
		.filter((name) => name.endsWith('.mjs') && !name.endsWith('.chunk.mjs'))
		.sort()
	for (const entry of entryNames) {
		const name = entry.slice(0, -'.mjs'.length)
		const initialJs = closure([entry], (file) => getImports(file).static)
		const lazyJs = closure(
			[...initialJs].flatMap((file) => [...getImports(file).dynamic]),
			(file) => [...getImports(file).static, ...getImports(file).dynamic],
		).difference(initialJs)

		const initialCss = fileNames.has(`${name}.css`)
			? closure([`${name}.css`], cssImports)
			: new Set()
		const lazyCss = closure(
			[...initialJs, ...lazyJs].flatMap((file) => [...getImports(file).css]),
			cssImports,
		).difference(initialCss)

		entries[name] = {
			entry: sum(new Set([entry])),
			initialJs: sum(initialJs),
			initialCss: sum(initialCss),
			lazy: sum(lazyJs.union(lazyCss)),
		}
	}

	const allJs = [...fileNames].filter((name) => name.endsWith('.mjs'))
	const allCss = [...fileNames].filter((name) => name.endsWith('.css'))
	return {
		entries,
		total: {
			js: sum(new Set(allJs)),
			css: sum(new Set(allCss)),
		},
	}
}

/**
 * Check if a size change is large enough to report.
 *
 * @param {keyof THRESHOLDS} metric the changed metric
 * @param {number} base the base size
 * @param {number} delta the size change
 */
function exceedsThreshold(metric, base, delta) {
	const { bytes, ratio } = THRESHOLDS[metric]
	return Math.abs(delta) >= bytes && (base === 0 || Math.abs(delta) >= ratio * base)
}

/**
 * Format a size in bytes.
 *
 * @param {number} bytes the size
 * @param {boolean} signed prefix positive values with a plus sign
 */
function formatSize(bytes, signed = false) {
	const sign = signed && bytes > 0 ? '+' : (bytes < 0 ? '−' : '')
	const absolute = Math.abs(bytes)
	if (absolute < 1000) {
		return `${sign}${absolute} B`
	}
	if (absolute < 1000 * 1000) {
		return `${sign}${(absolute / 1000).toFixed(1)} kB`
	}
	return `${sign}${(absolute / 1000 / 1000).toFixed(2)} MB`
}

/**
 * Format the change of a size metric.
 *
 * @param {number} base the base size
 * @param {number} head the new size
 * @param {boolean} added the size belongs to a new entry point
 */
function formatDelta(base, head, added = false) {
	const delta = head - base
	if (delta === 0) {
		return '±0'
	}
	let percent = ''
	if (base !== 0) {
		percent = ` (${delta > 0 ? '+' : '−'}${(Math.abs(delta) / base * 100).toFixed(1)} %)`
	} else if (added) {
		percent = ' (+100.0 %)'
	}
	return `${formatSize(delta, true)}${percent}`
}

/**
 * Format the change of a count.
 *
 * @param {number} base the base count
 * @param {number} head the new count
 */
function formatCountDelta(base, head) {
	const delta = head - base
	return delta === 0 ? '±0' : `${delta > 0 ? '+' : '−'}${Math.abs(delta)}`
}

/**
 * Assert that statistics only contain entry point names and sizes.
 *
 * @param {unknown} stats the statistics to validate
 */
export function validateStats(stats) {
	const isSize = (size) => ['files', 'raw', 'gzip']
		.every((key) => Number.isSafeInteger(size?.[key]) && size[key] >= 0)
	const valid = typeof stats?.entries === 'object' && stats.entries !== null
		&& isSize(stats.total?.js) && isSize(stats.total?.css)
		&& Object.entries(stats.entries).every(([name, entry]) => /^[\w.-]{1,100}$/.test(name)
			&& ['entry', 'initialJs', 'initialCss', 'lazy'].every((metric) => isSize(entry?.[metric])))
	if (!valid) {
		throw new Error('Invalid bundle size statistics')
	}
}

/**
 * Compare two collected statistics and render a markdown report.
 *
 * @param {ReturnType<typeof collect>} base statistics of the base build
 * @param {ReturnType<typeof collect>} head statistics of the head build
 */
export function compare(base, head) {
	validateStats(base)
	validateStats(head)

	const empty = { files: 0, raw: 0, gzip: 0 }
	const emptyEntry = { entry: empty, initialJs: empty, initialCss: empty, lazy: empty }
	const names = [...new Set([...Object.keys(base.entries), ...Object.keys(head.entries)])]
	const byChange = (a, b) => Math.abs(b.delta.initialJs) - Math.abs(a.delta.initialJs)
		|| Math.abs(b.delta.initialCss) - Math.abs(a.delta.initialCss)
		|| Math.abs(b.delta.lazy) - Math.abs(a.delta.lazy)
		|| a.name.localeCompare(b.name)

	const rows = names.map((name) => {
		const before = base.entries[name] ?? emptyEntry
		const after = head.entries[name] ?? emptyEntry
		const delta = Object.fromEntries(['initialJs', 'initialCss', 'lazy']
			.map((metric) => [metric, after[metric].gzip - before[metric].gzip]))
		const changed = Object.fromEntries(Object.keys(THRESHOLDS)
			.map((metric) => [metric, exceedsThreshold(metric, before[metric].gzip, delta[metric])]))
		const status = !(name in base.entries) ? 'added' : (!(name in head.entries) ? 'removed' : undefined)
		const significant = status !== undefined || Object.values(changed).some(Boolean)
		return { name, before, after, delta, changed, status, significant }
	}).sort(byChange)
	const significant = rows.filter((row) => row.significant)

	// cluster entry points with only an initial JS change of about the same size
	const groups = []
	const groupable = significant
		.filter((row) => row.status === undefined && !row.changed.initialCss)
		.sort((a, b) => a.delta.initialJs - b.delta.initialJs)
	for (const row of groupable) {
		const group = groups.at(-1)
		const previous = group?.at(-1).delta.initialJs
		const tolerance = Math.max(GROUPING.bytes, GROUPING.ratio * Math.abs(row.delta.initialJs))
		if (group && Math.sign(previous) === Math.sign(row.delta.initialJs) && row.delta.initialJs - previous <= tolerance) {
			group.push(row)
		} else {
			groups.push([row])
		}
	}
	const sharedGroups = groups.filter((group) => group.length >= GROUPING.minSize)
		.sort((a, b) => b.length - a.length)
	const grouped = new Set(sharedGroups.flat())
	const individual = significant.filter((row) => !grouped.has(row))

	const renderRow = ({ name, before, after, status }) => {
		const added = status === 'added'
		const icon = added ? ' 🆕' : (status === 'removed' ? ' 🗑️' : '')
		return `| \`${name}\`${icon}`
			+ ` | ${formatSize(after.initialJs.gzip)} | ${formatDelta(before.initialJs.gzip, after.initialJs.gzip, added)}`
			+ ` | ${after.initialJs.files} (${formatCountDelta(before.initialJs.files, after.initialJs.files)})`
			+ ` | ${formatSize(after.initialCss.gzip)} | ${formatDelta(before.initialCss.gzip, after.initialCss.gzip, added)}`
			+ ` | ${formatSize(after.lazy.gzip)} | ${formatDelta(before.lazy.gzip, after.lazy.gzip, added)} |`
	}
	const formatRange = (values, format) => {
		const [min, max] = [format(Math.min(...values)), format(Math.max(...values))]
		return min === max ? min : `${min} to ${max}`
	}
	const renderGroup = (group) => {
		const icon = group[0].delta.initialJs > 0 ? '🔺' : '🔻'
		const sizeRange = formatRange(group.map((row) => row.delta.initialJs), (size) => formatSize(size, true))
		const percentRange = formatRange(
			group.map((row) => row.delta.initialJs / row.before.initialJs.gzip * 100),
			(percent) => `${percent > 0 ? '+' : '−'}${Math.abs(percent).toFixed(1)} %`,
		)
		const members = group.map((row) => `\`${row.name}\``).sort().join(', ')
		return [
			`<details><summary>${icon} <b>${group.length} entry points</b>: ${sizeRange} initial JS each (${percentRange})</summary>`,
			'',
			members,
			'',
			'</details>',
		]
	}
	const tableHeader = [
		'| Entry point | Initial JS | Δ | Chunks | Initial CSS | Δ | Lazy | Δ |',
		'|---|--:|--:|--:|--:|--:|--:|--:|',
	]

	const lines = [COMMENT_MARKER, `<!-- significant-entries: ${significant.length} -->`, '### 📦 Bundle size report', '']
	if (significant.length === 0) {
		const largest = rows[0]
		lines.push('✅ **No significant changes** of the entry point sizes.')
		if (largest && largest.delta.initialJs !== 0) {
			lines.push('', `Largest change of initial JS: \`${largest.name}\` ${formatDelta(largest.before.initialJs.gzip, largest.after.initialJs.gzip)}.`)
		}
	} else {
		const grown = significant.filter((row) => row.delta.initialJs + row.delta.initialCss > 0).length
		const shrunk = significant.filter((row) => row.delta.initialJs + row.delta.initialCss < 0).length
		lines.push(`**${significant.length} of ${names.length} entry points changed significantly** (${grown} 🔺 grew, ${shrunk} 🔻 shrank).`, '')
		if (sharedGroups.length > 0) {
			lines.push('Changed together, likely through a shared chunk:', '', ...sharedGroups.flatMap(renderGroup), '')
		}
		if (individual.length > 0) {
			lines.push(...tableHeader, ...individual.map(renderRow), '')
		}
		lines.pop()
	}

	const describe = ({ bytes, ratio }) => `${formatSize(bytes)} and ${ratio * 100} %`
	lines.push(
		'',
		'| Total | Base | Head | Δ |',
		'|---|--:|--:|--:|',
		`| JS files | ${base.total.js.files} | ${head.total.js.files} | ${formatCountDelta(base.total.js.files, head.total.js.files)} |`,
		`| JS (gzip) | ${formatSize(base.total.js.gzip)} | ${formatSize(head.total.js.gzip)} | ${formatDelta(base.total.js.gzip, head.total.js.gzip)} |`,
		`| CSS (gzip) | ${formatSize(base.total.css.gzip)} | ${formatSize(head.total.css.gzip)} | ${formatDelta(base.total.css.gzip, head.total.css.gzip)} |`,
		'',
		'<details><summary>All entry points</summary>',
		'',
		...tableHeader,
		...rows.map(renderRow),
		'',
		'</details>',
		'',
		'<sub>All sizes are gzip compressed. <b>Initial</b>: the entry point and everything it imports statically, loaded together with the entry point. '
		+ '<b>Lazy</b>: JS and CSS additionally reachable through dynamic imports, not loaded with the page. '
		+ `Entry points are listed as changed if added, removed, or if their initial JS changed by at least ${describe(THRESHOLDS.initialJs)} or their initial CSS by at least ${describe(THRESHOLDS.initialCss)}.</sub>`,
	)
	return lines.join('\n') + '\n'
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
	const [command, ...args] = process.argv.slice(2)
	if (command === 'collect') {
		process.stdout.write(JSON.stringify(await collect(args[0] ?? 'dist'), null, '\t') + '\n')
	} else if (command === 'compare' && args.length === 2) {
		const [base, head] = args.map((file) => JSON.parse(readFileSync(file, 'utf-8')))
		process.stdout.write(compare(base, head))
	} else {
		process.stderr.write('Usage: bundle-size.mjs collect [dist] | compare <base.json> <head.json>\n')
		process.exitCode = 1
	}
}
