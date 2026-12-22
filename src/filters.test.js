import { describe, expect, it } from 'vitest'
import { emptyFilter, filterMedications, fold, indexCategories, lensPredicate, listFor, matches, medicationName, sortMedications } from '../src/filters.js'

const CATEGORIES = [
	{ id: 1, slug: 'analgesicos', label: 'Analgésicos' },
	{ id: 3, slug: 'salud_mental', label: 'Salud mental' },
]

const byId = indexCategories(CATEGORIES)

const MEDICATIONS = [
	{ id: 1, codigo: 'F-001', producto: 'Paracetamol 500 mg', farmaco: 'paracetamol', categoryId: 1, fdaEmbarazo: 'B', ajusteRenal: null, retired: false },
	{ id: 2, codigo: 'F-002', producto: 'Fluoxetina 20 mg', farmaco: 'fluoxetina', categoryId: 3, fdaEmbarazo: null, ajusteRenal: 'Reducir dosis al 50%', retired: false },
	{ id: 3, codigo: 'F-003', producto: 'Diazepam 10 mg', farmaco: null, categoryId: 3, fdaEmbarazo: 'D', ajusteRenal: null, retired: true },
]

describe('fold', () => {
	it('lower-cases', () => {
		expect(fold('Paracetamol')).toBe('paracetamol')
	})

	it('drops accents', () => {
		expect(fold('Analgésicos')).toBe('analgesicos')
	})

	it('handles null and undefined', () => {
		expect(fold(null)).toBe('')
		expect(fold(undefined)).toBe('')
	})
})

describe('matches', () => {
	it('matches on producto', () => {
		expect(matches(MEDICATIONS[0], 'paracetamol', null)).toBe(true)
	})

	it('matches on farmaco', () => {
		expect(matches(MEDICATIONS[0], 'paracetamol', null)).toBe(true)
	})

	it('matches on category label', () => {
		expect(matches(MEDICATIONS[0], 'analgésico', 'Analgésicos')).toBe(true)
	})

	it('matches on código, indication and Programa', () => {
		const enalapril = { codigo: 'FAR-0042', producto: 'Enalapril 10 mg', farmaco: 'enalapril', indicacion: 'Hipertensión arterial', programa: 'Salud Cardiovascular' }
		expect(matches(enalapril, 'far-0042', null)).toBe(true)
		expect(matches(enalapril, 'hipertension', null)).toBe(true)
		expect(matches(enalapril, 'SALUD CARDIO', null)).toBe(true)
		expect(matches(enalapril, 'diabetes', null)).toBe(false)
	})

	it('returns true for empty query', () => {
		expect(matches(MEDICATIONS[0], '', null)).toBe(true)
	})

	it('is accent-insensitive', () => {
		expect(matches(MEDICATIONS[1], 'fluoxetina', null)).toBe(true)
	})

	it('answers a spacing acute the way ?search= does, so the two searches agree', () => {
		// «Agua D´Alibour» writes its apostrophe as a spacing acute (U+00B4):
		// the fold keeps it, as Text::fold does server-side, so the query the
		// API misses («dalibour») is missed in the app too (#82).
		const alibour = { id: 4, codigo: 'F-004', producto: 'Agua D´Alibour', farmaco: null, categoryId: 1, fdaEmbarazo: null, ajusteRenal: null, retired: false }
		expect(matches(alibour, 'dalibour', null)).toBe(false)
		expect(matches(alibour, 'd´alibour', null)).toBe(true)
	})
})

describe('emptyFilter', () => {
	it('is the browsing default: the whole arsenal, nothing typed', () => {
		expect(emptyFilter()).toEqual({ lens: 'arsenal', query: '' })
	})
})

describe('filterMedications', () => {
	it('composes the lens predicate and the search over its own fixtures', () => {
		// The lens semantics through the composition the App actually calls
		// (L2-21): embarazo keeps the fdaEmbarazo set, renal keeps ajusteRenal,
		// and the query narrows inside what the lens kept.
		const embarazo = filterMedications(MEDICATIONS, { lens: 'embarazo', query: '' }, byId)
		expect(embarazo.map((m) => m.codigo)).toEqual(['F-001', 'F-003'])

		const renal = filterMedications(MEDICATIONS, { lens: 'renal', query: '' }, byId)
		expect(renal.map((m) => m.codigo)).toEqual(['F-002'])

		const both = filterMedications(MEDICATIONS, { lens: 'embarazo', query: 'paracet' }, byId)
		expect(both.map((m) => m.codigo)).toEqual(['F-001'])
	})
})

describe('lensPredicate', () => {
	it('arsenal keeps everything', () => {
		const p = lensPredicate('arsenal')
		expect(MEDICATIONS.every(p)).toBe(true)
	})

	it('embarazo keeps only FDA set', () => {
		const p = lensPredicate('embarazo')
		expect(p(MEDICATIONS[0])).toBe(true) // B
		expect(p(MEDICATIONS[1])).toBe(false) // null
		expect(p(MEDICATIONS[2])).toBe(true) // D
	})

	it('renal keeps only renal-adjusted', () => {
		const p = lensPredicate('renal')
		expect(p(MEDICATIONS[0])).toBe(false) // null
		expect(p(MEDICATIONS[1])).toBe(true) // "Reducir dosis..."
		expect(p(MEDICATIONS[2])).toBe(false) // null
	})
})

describe('listFor', () => {
	it('retired list ignores lens but honors query', () => {
		const f = { lens: 'embarazo', query: 'diazepam' }
		const result = listFor({
			medications: MEDICATIONS,
			retiredMedications: [MEDICATIONS[2]],
			showRetired: true,
			filter: f,
			categoriesById: byId,
		})
		expect(result).toHaveLength(1)
		expect(result[0].codigo).toBe('F-003')
	})

	it('retired list returns empty when query does not match', () => {
		const result = listFor({
			medications: MEDICATIONS,
			retiredMedications: [MEDICATIONS[2]],
			showRetired: true,
			filter: { lens: 'arsenal', query: 'zzz' },
			categoriesById: byId,
		})
		expect(result).toHaveLength(0)
	})
})

describe('medicationName', () => {
	it('reads the active ingredient and concentración, and the product without an active ingredient', () => {
		expect(medicationName({ producto: 'Panadol', farmaco: 'Paracetamol', mg: '500 mg' })).toBe('Paracetamol 500 mg')
		expect(medicationName({ producto: 'Panadol', farmaco: 'Paracetamol', mg: null })).toBe('Paracetamol')
		expect(medicationName({ producto: 'Aerocámara', farmaco: null, mg: '' })).toBe('Aerocámara')
	})
})

describe('sortMedications', () => {
	const rows = [
		{ producto: 'Zinc', fdaEmbarazo: 'A', ges: [] },
		{ producto: 'Árnica', fdaEmbarazo: null, ges: [21, 7] },
		{ producto: 'Bupropión', fdaEmbarazo: 'X', ges: [80] },
		{ producto: 'Amoxicilina', fdaEmbarazo: 'B', ges: [] },
		{ producto: 'Diazepam', fdaEmbarazo: 'D', ges: [] },
		{ producto: 'Clorfenamina', fdaEmbarazo: 'C', ges: [] },
	]
	const sorted = (key, direction) => sortMedications(rows, { key, direction }).map((m) => m.producto)

	it('orders names as Spanish does, both ways', () => {
		const names = ['Amoxicilina', 'Árnica', 'Bupropión', 'Clorfenamina', 'Diazepam', 'Zinc']
		expect(sorted('name', 1)).toEqual(names)
		expect(sorted('name', -1)).toEqual([...names].reverse())
	})

	it('orders pregnancy worst first, and no data last in both directions', () => {
		expect(sorted('fda', 1)).toEqual(['Bupropión', 'Diazepam', 'Clorfenamina', 'Amoxicilina', 'Zinc', 'Árnica'])
		expect(sorted('fda', -1)).toEqual(['Zinc', 'Amoxicilina', 'Clorfenamina', 'Diazepam', 'Bupropión', 'Árnica'])
	})

	it('orders by the lowest GES number, the ones without GES last and by name', () => {
		expect(sorted('ges', 1)).toEqual(['Árnica', 'Bupropión', 'Amoxicilina', 'Clorfenamina', 'Diazepam', 'Zinc'])
		expect(sorted('ges', -1)).toEqual(['Bupropión', 'Árnica', 'Amoxicilina', 'Clorfenamina', 'Diazepam', 'Zinc'])
	})

	it('leaves the list it was given as it was', () => {
		sortMedications(rows, { key: 'name', direction: 1 })
		expect(rows[0].producto).toBe('Zinc')
	})
})
