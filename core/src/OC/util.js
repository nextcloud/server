/*!
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { formatFileSize as humanFileSize } from '@nextcloud/files'
import { formatRelativeTime, getCanonicalLocale } from '@nextcloud/l10n'
import { logger } from '../utils/logger.ts'
import OC from './index.js'
import History from './util-history.js'

/**
 * Intl options for the localized moment.js format tokens
 */
const localizedFormats = {
	LT: { timeStyle: 'short' },
	LTS: { timeStyle: 'medium' },
	L: { year: 'numeric', month: '2-digit', day: '2-digit' },
	l: { year: 'numeric', month: 'numeric', day: 'numeric' },
	LL: { dateStyle: 'long' },
	ll: { dateStyle: 'medium' },
	LLL: { dateStyle: 'long', timeStyle: 'short' },
	lll: { dateStyle: 'medium', timeStyle: 'short' },
	LLLL: { dateStyle: 'full', timeStyle: 'short' },
	llll: { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: 'numeric' },
}

/**
 * Format a single moment.js format token
 *
 * @param {Date} date the date to format
 * @param {string} token the format token
 * @return {string} the formatted token
 */
function formatToken(date, token) {
	const locale = getCanonicalLocale()
	const intl = (options) => new Intl.DateTimeFormat(locale, options).format(date)
	const pad = (value, length = 2) => String(value).padStart(length, '0')

	if (token.startsWith('[')) {
		return token.slice(1, -1)
	}
	if (token in localizedFormats) {
		return intl(localizedFormats[token])
	}

	switch (token) {
		case 'YYYY': return pad(date.getFullYear(), 4)
		case 'YY': return pad(date.getFullYear() % 100)
		case 'MMMM': return intl({ month: 'long' })
		case 'MMM': return intl({ month: 'short' })
		case 'MM': return pad(date.getMonth() + 1)
		case 'M': return String(date.getMonth() + 1)
		case 'DD': return pad(date.getDate())
		case 'D':
		case 'Do': return String(date.getDate())
		case 'dddd': return intl({ weekday: 'long' })
		case 'ddd': return intl({ weekday: 'short' })
		case 'dd': return intl({ weekday: 'narrow' })
		case 'd': return String(date.getDay())
		case 'HH': return pad(date.getHours())
		case 'H': return String(date.getHours())
		case 'hh': return pad(date.getHours() % 12 || 12)
		case 'h': return String(date.getHours() % 12 || 12)
		case 'mm': return pad(date.getMinutes())
		case 'm': return String(date.getMinutes())
		case 'ss': return pad(date.getSeconds())
		case 's': return String(date.getSeconds())
		case 'X': return String(Math.floor(date.getTime() / 1000))
		case 'x': return String(date.getTime())
		case 'Z':
		case 'ZZ': {
			const offset = -date.getTimezoneOffset()
			const sign = offset < 0 ? '-' : '+'
			const separator = token === 'Z' ? ':' : ''
			return sign + pad(Math.floor(Math.abs(offset) / 60)) + separator + pad(Math.abs(offset) % 60)
		}
		case 'A':
		case 'a': {
			const dayPeriod = new Intl.DateTimeFormat(locale, { hour: 'numeric', hour12: true })
				.formatToParts(date)
				.find(({ type }) => type === 'dayPeriod')?.value ?? ''
			return token === 'a' ? dayPeriod.toLocaleLowerCase(locale) : dayPeriod
		}
	}
	return token
}

/**
 * @param {any} t -
 */
function chunkify(t) {
	// Adapted from http://my.opera.com/GreyWyvern/blog/show.dml/1671288
	const tz = []
	let x = 0
	let y = -1
	let n = 0
	let c

	while (x < t.length) {
		c = t.charAt(x)
		// only include the dot in strings
		const m = ((!n && c === '.') || (c >= '0' && c <= '9'))
		if (m !== n) {
			// next chunk
			y++
			tz[y] = ''
			n = m
		}
		tz[y] += c
		x++
	}
	return tz
}

/**
 * Utility functions
 *
 * @namespace OC.Util
 */
export default {
	/**
	 * @deprecated 36.0.0 - Use your app's router or native browser APIs instead.
	 */
	History,

	/**
	 * @deprecated use https://nextcloud.github.io/nextcloud-files/functions/formatFileSize.html
	 */
	humanFileSize,

	/**
	 * Returns a file size in bytes from a humanly readable string
	 * Makes 2kB to 2048.
	 * Inspired by computerFileSize in helper.php
	 *
	 * @param  {string} string file size in human-readable format
	 * @return {number} or null if string could not be parsed
	 */
	computerFileSize(string) {
		if (typeof string !== 'string') {
			return null
		}

		const s = string.toLowerCase().trim()
		const bytesArray = {
			b: 1,
			k: 1024,
			kb: 1024,
			mb: 1024 * 1024,
			m: 1024 * 1024,
			gb: 1024 * 1024 * 1024,
			g: 1024 * 1024 * 1024,
			tb: 1024 * 1024 * 1024 * 1024,
			t: 1024 * 1024 * 1024 * 1024,
			pb: 1024 * 1024 * 1024 * 1024 * 1024,
			p: 1024 * 1024 * 1024 * 1024 * 1024,
		}

		let bytes
		const matches = s.match(/^[\s+]?([0-9]*)(\.([0-9]+))?( +)?([kmgtp]?b?)$/i)
		if (matches !== null) {
			bytes = parseFloat(s)
			if (!isFinite(bytes)) {
				return null
			}
		} else {
			return null
		}
		if (matches[5]) {
			bytes = bytes * bytesArray[matches[5]]
		}

		bytes = Math.round(bytes)
		return bytes
	},

	/**
	 * @param {string|number} timestamp timestamp
	 * @param {string} format date format using the moment.js format tokens
	 * @return {string} timestamp formatted as requested
	 */
	formatDate(timestamp, format) {
		if (window.TESTING === undefined && OC.debug) {
			logger.warn('OC.Util.formatDate is deprecated and will be removed in Nextcloud 21. Use Intl.DateTimeFormat')
		}
		const date = new Date(timestamp)
		return (format || 'LLL').replace(
			/\[[^\]]*\]|LTS?|L{1,4}|l{1,4}|YYYY|YY|M{1,4}|D[Do]?|d{1,4}|H{1,2}|h{1,2}|m{1,2}|s{1,2}|Z{1,2}|[AaXx]/g,
			(token) => formatToken(date, token),
		)
	},

	/**
	 * @param {string|number} timestamp timestamp
	 * @return {string} human readable difference from now
	 */
	relativeModifiedDate(timestamp) {
		if (window.TESTING === undefined && OC.debug) {
			logger.warn('OC.Util.relativeModifiedDate is deprecated and will be removed in Nextcloud 21. Use formatRelativeTime from @nextcloud/l10n')
		}
		const date = new Date(timestamp)
		const diff = Date.now() - date.getTime()
		if (diff >= 0 && diff < 45000) {
			return t('core', 'seconds ago')
		}
		return formatRelativeTime(date)
	},

	/**
	 * Returns the width of a generic browser scrollbar
	 *
	 * @return {number} width of scrollbar
	 */
	getScrollBarWidth() {
		if (this._scrollBarWidth) {
			return this._scrollBarWidth
		}

		const inner = document.createElement('p')
		inner.style.width = '100%'
		inner.style.height = '200px'

		const outer = document.createElement('div')
		outer.style.position = 'absolute'
		outer.style.top = '0px'
		outer.style.left = '0px'
		outer.style.visibility = 'hidden'
		outer.style.width = '200px'
		outer.style.height = '150px'
		outer.style.overflow = 'hidden'
		outer.appendChild(inner)

		document.body.appendChild(outer)
		const w1 = inner.offsetWidth
		outer.style.overflow = 'scroll'
		let w2 = inner.offsetWidth
		if (w1 === w2) {
			w2 = outer.clientWidth
		}

		document.body.removeChild(outer)

		this._scrollBarWidth = (w1 - w2)

		return this._scrollBarWidth
	},

	/**
	 * Remove the time component from a given date
	 *
	 * @param {Date} date date
	 * @return {Date} date with stripped time
	 */
	stripTime(date) {
		// FIXME: likely to break when crossing DST
		// would be better to use a library like momentJS
		return new Date(date.getFullYear(), date.getMonth(), date.getDate())
	},

	/**
	 * Compare two strings to provide a natural sort
	 *
	 * @param {string} a first string to compare
	 * @param {string} b second string to compare
	 * @return {number} -1 if b comes before a, 1 if a comes before b
	 * or 0 if the strings are identical
	 */
	naturalSortCompare(a, b) {
		let x
		const aa = chunkify(a)
		const bb = chunkify(b)

		for (x = 0; aa[x] && bb[x]; x++) {
			if (aa[x] !== bb[x]) {
				const aNum = Number(aa[x])
				const bNum = Number(bb[x])
				// note: == is correct here to include null == undefined
				// eslint-disable-next-line eqeqeq
				if (aNum == aa[x] && bNum == bb[x]) {
					return aNum - bNum
				} else {
					// Note: This locale setting isn't supported by all browsers but for the ones
					// that do there will be more consistency between client-server sorting
					return aa[x].localeCompare(bb[x], OC.getLanguage())
				}
			}
		}
		return aa.length - bb.length
	},

	/**
	 * Calls the callback in a given interval until it returns true
	 *
	 * @param {Function} callback function to call on success
	 * @param {number} interval in milliseconds
	 */
	waitFor(callback, interval) {
		const internalCallback = function() {
			if (callback() !== true) {
				setTimeout(internalCallback, interval)
			}
		}

		internalCallback()
	},

	/**
	 * Checks if a cookie with the given name is present and is set to the provided value.
	 *
	 * @param {string} name name of the cookie
	 * @param {string} value value of the cookie
	 * @return {boolean} true if the cookie with the given name has the given value
	 */
	isCookieSetToValue(name, value) {
		const cookies = document.cookie.split(';')
		for (let i = 0; i < cookies.length; i++) {
			const cookie = cookies[i].split('=')
			if (cookie[0].trim() === name && cookie[1].trim() === value) {
				return true
			}
		}
		return false
	},
}
