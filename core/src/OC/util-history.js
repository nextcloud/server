/*!
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import OC from './index.js'

/**
 * Utility class for the history API
 *
 * @namespace OC.Util.History
 */
export default {

	_handlers: [],

	/**
	 * Push or replace a history entry and change the visible URL.
	 *
	 * @param {object | string} [params] History state; also used to build the default query string
	 * @param {string} [url] URL to use; defaults to the current path with params as the query string
	 * @param {boolean} [replace] Whether to replace the current entry instead of pushing
	 */
	_pushState(params, url, replace) {
		let strParams
		if (typeof (params) === 'string') {
			strParams = params
		} else {
			strParams = OC.buildQueryString(params)
		}

		url = url || location.pathname + '?' + strParams
		if (replace) {
			window.history.replaceState(params, '', url)
		} else {
			window.history.pushState(params, '', url)
		}
	},

	/**
	 * Push a history entry and change the visible URL
	 *
	 * @deprecated 36.0.0 - Use your app's router or `window.history.pushState()` with an explicit URL and state.
	 * @param {object | string} [params] History state; also used to build the default query string
	 * @param {string} [url] URL to use; defaults to the current path with params as the query string
	 */
	pushState(params, url) {
		this._pushState(params, url, false)
	},

	/**
	 * Replace the current history entry and change the visible URL.
	 *
	 * @deprecated 36.0.0 - Use your app's router or `window.history.replaceState()` with an explicit URL and state.
	 * @param {object | string} [params] History state; also used to build the default query string
	 * @param {string} [url] URL to use; defaults to the current path with params as the query string
	 */
	replaceState(params, url) {
		this._pushState(params, url, true)
	},

	/**
	 * Add a popstate handler
	 *
	 * @deprecated 36.0.0 - Use your app's router or listen for `popstate` directly.
	 * Native listeners receive a `PopStateEvent`, not resolved parameters.
	 * @param {Function} handler Callback that receives the resolved history parameters
	 */
	addOnPopStateHandler(handler) {
		this._handlers.push(handler)
	},

	/**
	 * Extract the query string from the URL fragment.
	 *
	 * @return {string}
	 */
	_parseHashQuery() {
		const hash = window.location.hash
		const pos = hash.indexOf('?')
		if (pos >= 0) {
			return hash.substr(pos + 1)
		}
		if (hash.length) {
			return hash.substr(1)
		}
		return ''
	},

	/**
	 * Parse parameters from the URL hash and query string.
	 * Query-string parameters take precedence.
	 *
	 * @deprecated 36.0.0 - Use `URLSearchParams` for the query string. If fragment
	 * parameters are needed, parse them separately and let query-string
	 * parameters take precedence.
	 * @return {object} map of parameters
	 */
	parseUrlQuery() {
		const query = this._parseHashQuery()
		let params

		if (query) {
			params = OC.parseQueryString(query)
		}

		return {
			...(params || {}),
			...OC.parseQueryString(location.search),
		}
	},

	/**
	 * Notify registered handlers using the history state, or URL parameters
	 * if the state is absent. String states are parsed as query strings.
	 *
	 * @param {PopStateEvent} e Browser history event
	 */
	_onPopState(e) {
		let params
		if (!this._handlers.length) {
			return
		}
		params = (e && e.state)
		if (typeof params === 'string') {
			params = OC.parseQueryString(params)
		} else if (!params) {
			params = this.parseUrlQuery() || {}
		}
		for (let i = 0; i < this._handlers.length; i++) {
			this._handlers[i](params)
		}
	},
}
