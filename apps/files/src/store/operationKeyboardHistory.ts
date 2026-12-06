/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ActivityCard } from '../composables/useOperationCards.ts'

export function createOperationKeyboardHistory() {
	// Keep local submission order even when the server timestamps several actions within one second.
	const reversed = new Map<string, Set<string>>()
	const order = new Map<string, number>()
	let sequence = 0

	return {
		reverse(source: string, result: string) {
			const results = reversed.get(source) ?? new Set<string>()
			results.add(result)
			reversed.set(source, results)
			order.set(result, ++sequence)
		},
		select(cards: ActivityCard[], action: 'undo' | 'redo') {
			const byId = new Map(cards.map((card) => [card.id, card]))
			for (const [source, results] of reversed) {
				for (const id of results) {
					const result = byId.get(id)
					if (result && !result.active && result.done > 0 && result.done === result.issues) {
						// No file was reversed. The original remains available.
						results.delete(id)
					}
				}
				if (!results.size || !byId.has(source)) {
					reversed.delete(source)
				}
			}
			for (const id of order.keys()) {
				if (!byId.has(id) && ![...reversed.values()].some((items) => items.has(id))) {
					order.delete(id)
				}
			}
			return cards.filter((card) => !card.active && card.reversible && card.done > card.issues
				&& !reversed.has(card.id) && (action === 'redo' ? card.action === 'undo' : card.action !== 'undo'))
				.sort((a, b) => b.createdAt - a.createdAt || (order.get(b.id) ?? 0) - (order.get(a.id) ?? 0))[0]
		},
	}
}

// A Files view can remount while the same browser session continues.
export const keyboardHistory = createOperationKeyboardHistory()
