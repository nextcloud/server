/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { getArrowRange, getArrowSelectionIndex, getBoxSelectionIndexes, intersectsSelectionBox } from './selectionNavigation.ts'

describe('arrow selection', () => {
	it('starts at the first or last item without a selection', () => {
		expect(getArrowSelectionIndex(12, [], 'ArrowDown', 1)).toBe(0)
		expect(getArrowSelectionIndex(12, [], 'ArrowUp', 1)).toBe(11)
	})

	it('starts at the appropriate edge of a disjoint selection in display order', () => {
		expect(getArrowSelectionIndex(9, [6, 2, 4], 'ArrowDown', 1)).toBe(7)
		expect(getArrowSelectionIndex(9, [6, 2, 4], 'ArrowUp', 1)).toBe(1)
	})

	it('collapses the selection at the start or end of a list', () => {
		expect(getArrowSelectionIndex(8, [3, 7], 'ArrowDown', 1)).toBe(7)
		expect(getArrowSelectionIndex(8, [0, 4], 'ArrowUp', 1)).toBe(0)
	})

	it('moves vertically by a row and horizontally by one in the grid', () => {
		expect(getArrowSelectionIndex(12, [3], 'ArrowDown', 4)).toBe(7)
		expect(getArrowSelectionIndex(12, [7], 'ArrowUp', 4)).toBe(3)
		expect(getArrowSelectionIndex(12, [7], 'ArrowLeft', 4)).toBe(6)
		expect(getArrowSelectionIndex(12, [7], 'ArrowRight', 4)).toBe(8)
	})

	it('keeps the last grid row reachable when it contains fewer items', () => {
		expect(getArrowSelectionIndex(10, [7], 'ArrowDown', 4)).toBe(9)
		expect(getArrowSelectionIndex(10, [9], 'ArrowDown', 4)).toBe(9)
	})
})

describe('arrow ranges', () => {
	it('expands, shrinks, and crosses a fixed anchor', () => {
		const first = getArrowRange(10, [4], 4, -1, -1, 'ArrowUp', 1)
		expect(first).toEqual({ anchor: 4, cursor: 3 })
		const second = getArrowRange(10, [3, 4], first.anchor, first.cursor, -1, 'ArrowUp', 1)
		expect(second).toEqual({ anchor: 4, cursor: 2 })
		expect(getArrowRange(10, [2, 3, 4], 4, 2, -1, 'ArrowDown', 1)).toEqual({ anchor: 4, cursor: 3 })
		expect(getArrowRange(10, [3, 4], 4, 3, -1, 'ArrowDown', 1)).toEqual({ anchor: 4, cursor: 4 })
		expect(getArrowRange(10, [4], 4, 4, -1, 'ArrowDown', 1)).toEqual({ anchor: 4, cursor: 5 })
	})

	it('continues a mouse range or starts at the anchor of a disjoint selection', () => {
		expect(getArrowRange(12, [2, 3, 4], 2, -1, -1, 'ArrowDown', 1)).toEqual({ anchor: 2, cursor: 5 })
		expect(getArrowRange(12, [2, 3, 4], 4, -1, -1, 'ArrowUp', 1)).toEqual({ anchor: 4, cursor: 1 })
		expect(getArrowRange(12, [2, 6, 8], 6, -1, -1, 'ArrowUp', 1)).toEqual({ anchor: 6, cursor: 5 })
	})

	it('handles grid rows and starts from the focused item or the edge', () => {
		expect(getArrowRange(12, [2], 2, -1, -1, 'ArrowDown', 4)).toEqual({ anchor: 2, cursor: 6 })
		expect(getArrowRange(12, [], -1, -1, 5, 'ArrowRight', 4)).toEqual({ anchor: 5, cursor: 6 })
		expect(getArrowRange(12, [], -1, -1, -1, 'ArrowUp', 4)).toEqual({ anchor: 11, cursor: 11 })
	})
})

describe('selection rectangle', () => {
	it('requires actual overlap and excludes a grid gap', () => {
		const item = { left: 10, top: 20, right: 30, bottom: 40 }
		expect(intersectsSelectionBox({ left: 0, top: 30, right: 15, bottom: 50 }, item)).toBe(true)
		expect(intersectsSelectionBox({ left: 30, top: 30, right: 35, bottom: 50 }, item)).toBe(false)
		expect(intersectsSelectionBox({ left: 10, top: 41, right: 30, bottom: 50 }, item)).toBe(false)
	})

	it('selects the same columns across rows, including a partial last row', () => {
		const layout = { firstLeft: 5, firstTop: 10, columnStep: 30, columns: 3, width: 20, height: 40 }
		expect(getBoxSelectionIndexes({ left: 30, top: 12, right: 60, bottom: 140 }, 7, layout)).toEqual([1, 4])
		expect(getBoxSelectionIndexes({ left: 25, top: 12, right: 35, bottom: 140 }, 7, layout)).toEqual([])
	})

	it('uses visual placement in a right-to-left grid', () => {
		const layout = { firstLeft: 65, firstTop: 10, columnStep: -30, columns: 3, width: 20, height: 40 }
		expect(getBoxSelectionIndexes({ left: 5, top: 12, right: 22, bottom: 52 }, 6, layout)).toEqual([2, 5])
	})
})
