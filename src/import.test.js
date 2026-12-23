import { describe, expect, it } from 'vitest'
import { BATCH_STATE_LABELS, changeValue, groupOf, GROUPS, pendingRows, revertCounters } from '../src/import.js'

describe('revertCounters', () => {
	it('says how many records the undo put back and how many it left as they were', () => {
		expect(revertCounters({ updated: 37, skipped: 3 }))
			.toBe('37 deshechos · 3 sin deshacer: cambiaron después del lote o su categoría o canal ya no existe')
	})

	it('drops the left-alone count when the undo reached every record', () => {
		expect(revertCounters({ updated: 37, skipped: 0 })).toBe('37 deshechos')
	})

	it('keeps the put-back count when the undo reached none', () => {
		expect(revertCounters({ updated: 0, skipped: 3 })).toMatch(/^0 deshechos · /)
	})

	it('is never an empty line', () => {
		expect(revertCounters({ updated: 0, skipped: 0 })).toBe('0 deshechos')
	})
})

describe('pendingRows', () => {
	it('keeps only the rows that owe a decision, in planilla order', () => {
		const rows = [
			{ id: 1, status: 'staged' },
			{ id: 2, status: 'unresolved-vocabulary' },
			{ id: 3, status: 'invalid' },
			{ id: 4, status: 'unresolved-vocabulary' },
		]

		expect(pendingRows(rows).map((row) => row.id)).toEqual([2, 4])
	})
})

describe('the labels the backend owns', () => {
	it('puts every disposition the backend owns in a group', () => {
		for (const disposition of ['create', 'update', 'unchanged', 'skipped', 'duplicate', 'unsupported']) {
			expect(GROUPS.map((g) => g.id)).toContain(groupOf({ status: 'staged', disposition }))
		}
		expect(groupOf({ status: 'unresolved-vocabulary', disposition: 'update' })).toBe('problems')
	})

	it('cover every batch state the lifecycle writes', () => {
		expect(Object.keys(BATCH_STATE_LABELS).sort()).toEqual(['applied', 'discarded', 'staged'])
	})
})

describe('changeValue', () => {
	const words = { categories: [], abastece: [{ id: 4, label: 'CESFAM' }], breastfeedingLevels: [{ id: 3, name: 'Evitar' }] }

	it('reads ids by their name and lists joined', () => {
		expect(changeValue('abastece', [4], words)).toBe('CESFAM')
		expect(changeValue('breastfeedingLevelId', 3, words)).toBe('Evitar')
		expect(changeValue('restricciones', ['A', 'B'], words)).toBe('A · B')
	})

	it('says an emptied value is empty, never blank', () => {
		for (const value of [null, '', []]) {
			expect(changeValue('indicacion', value, words)).toBe('vacío')
		}
	})
})
