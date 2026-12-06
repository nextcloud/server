/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ActivityCard } from '../composables/useOperationCards.ts'
import { expect, test } from 'vitest'
import { createOperationKeyboardHistory } from './operationKeyboardHistory.ts'

const card = (id: string, createdAt: number, action?: ActivityCard['action']): ActivityCard => ({
	id, createdAt, action, label: id, icon: '', name: id, active: false, reversible: true, entries: [], done: 1, total: 1, issues: 0,
})

test('undo twice and redo twice, including two worker receipts with the same timestamp', () => {
	const history = createOperationKeyboardHistory()
	const cards = [card('B', 2), card('A', 1)]
	expect(history.select(cards, 'undo')?.id).toBe('B')
	history.reverse('B', 'undo-B')
	cards.push(card('undo-B', 3, 'undo'))
	expect(history.select(cards, 'undo')?.id).toBe('A')
	history.reverse('A', 'undo-A')
	cards.push(card('undo-A', 3, 'undo'))
	expect(history.select(cards, 'undo')).toBeUndefined()
	expect(history.select(cards, 'redo')?.id).toBe('undo-A')
	history.reverse('undo-A', 'redo-A')
	cards.push(card('redo-A', 4, 'redo'))
	expect(history.select(cards, 'redo')?.id).toBe('undo-B')
	history.reverse('undo-B', 'redo-B')
	cards.push(card('redo-B', 4, 'redo'))
	expect(history.select(cards, 'redo')).toBeUndefined()
	expect(history.select(cards, 'undo')?.id).toBe('redo-B')
})

test('keeps the submitted source unavailable while running and restores it after a full refusal', () => {
	const history = createOperationKeyboardHistory()
	const source = card('file', 1)
	history.reverse('file', 'undo-file')
	expect(history.select([source], 'undo')).toBeUndefined()
	const result = { ...card('undo-file', 2, 'undo'), active: true }
	expect(history.select([result, source], 'undo')).toBeUndefined()
	expect(history.select([{ ...result, active: false, issues: 1 }, source], 'undo')?.id).toBe('file')
})
