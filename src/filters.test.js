import { describe, expect, it } from 'vitest'
import { emptyFilter, filterMedications, filterWords, fold, indexCategories, matches, medicationName, missingData, NO_DATA, optionCounts, retiredMatches, sortMedications } from '../src/filters.js'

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

const CHANNELS = [{ id: 1, label: 'CESFAM' }, { id: 2, label: 'URGENCIAS' }]

// One row per combination the dropdowns tell apart.
const ROWS = [
	{ codigo: 'a', producto: 'Uno', categoryId: 1, fdaEmbarazo: 'X', ajusteRenal: 'Reducir', riesgoColinergicoAm: true, ges: [7], trazador: false, abastece: [1], programa: 'Cardio' },
	{ codigo: 'b', producto: 'Dos', categoryId: 1, fdaEmbarazo: 'B', ajusteRenal: null, riesgoColinergicoAm: false, ges: [], trazador: true, abastece: [1, 2], programa: null },
	{ codigo: 'c', producto: 'Tres', categoryId: 3, fdaEmbarazo: null, pregnancyNote: 'Nota ficticia', ajusteRenal: '', riesgoColinergicoAm: false, ges: [], trazador: false, abastece: [], programa: 'Salud mental', unavailableSince: '2026-12-20 12:00:00' },
]

const chosen = (choices) => ({ ...emptyFilter(), ...choices })
const codes = (choices) => filterMedications(ROWS, chosen(choices), byId).map((m) => m.codigo)

describe('filterMedications', () => {
	it.each([
		['nothing', {}, ['a', 'b', 'c']],
		['Categoría', { category: '1' }, ['a', 'b']],
		['Seguimiento GES', { segment: 'ges' }, ['a']],
		['Seguimiento Trazadores', { segment: 'trazador' }, ['b']],
		['Seguimiento Sin disponibilidad', { segment: 'unavailable' }, ['c']],
		['Abastece', { channel: '2' }, ['b']],
		['Programa', { programa: 'Cardio' }, ['a']],
		['Embarazo X', { pregnancy: 'X' }, ['a']],
		['Embarazo sin dato', { pregnancy: NO_DATA }, ['c']],
		['Ajuste renal', { renal: 'yes' }, ['a']],
		['Ajuste renal sin dato', { renal: NO_DATA }, ['b', 'c']],
		['Adulto mayor', { elderly: 'yes' }, ['a']],
		['two dropdowns and the search', { category: '1', channel: '1', query: 'dos' }, ['b']],
	])('lists only what answers to %s', (_, choices, expected) => {
		expect(codes(choices)).toEqual(expected)
	})
})

describe('optionCounts', () => {
	it('counts the records under each option', () => {
		expect(Object.fromEntries(optionCounts(ROWS, 'channel'))).toEqual({ 1: 2, 2: 1 })
		expect(Object.fromEntries(optionCounts(ROWS, 'renal'))).toEqual({ yes: 1, [NO_DATA]: 2 })
	})
})

describe('missingData', () => {
	it('counts, under the other filters, what choosing «Sin dato» lists', () => {
		const filter = chosen({ pregnancy: 'B', category: '1' })
		expect(missingData(ROWS, filter, byId)).toEqual([])

		const others = chosen({ renal: 'yes', channel: '1' })
		expect(missingData(ROWS, others, byId)).toEqual([{ key: 'renal', topic: 'ajuste renal', count: 1 }])
		expect(codes({ channel: '1', renal: NO_DATA })).toHaveLength(1)
	})

	it('says nothing while «Sin dato» itself or no level is chosen', () => {
		expect(missingData(ROWS, chosen({ pregnancy: NO_DATA }), byId)).toEqual([])
		expect(missingData(ROWS, emptyFilter(), byId)).toEqual([])
	})
})

describe('retiredMatches', () => {
	it('lists the retired a search names, and none without a search', () => {
		expect(retiredMatches([MEDICATIONS[2]], 'diaze', byId).map((m) => m.codigo)).toEqual(['F-003'])
		expect(retiredMatches([MEDICATIONS[2]], 'zzz', byId)).toEqual([])
		expect(retiredMatches([MEDICATIONS[2]], '  ', byId)).toEqual([])
	})
})

describe('filterWords', () => {
	it('says in words every choice and the search', () => {
		const filter = chosen({ category: '1', pregnancy: 'X', renal: NO_DATA, elderly: 'yes', segment: 'ges', channel: '2', programa: 'Cardio', query: ' uno ' })
		expect(filterWords(filter, byId, CHANNELS)).toBe('Analgésicos + Embarazo: categoría X + Ajuste renal: sin dato + Adulto mayor: riesgo colinérgico + GES + URGENCIAS + Cardio + «uno»')
		expect(filterWords(chosen({ pregnancy: NO_DATA, renal: 'yes' }), byId, CHANNELS)).toBe('Embarazo: sin dato + Ajuste renal: requiere ajuste')
		expect(filterWords(emptyFilter(), byId, CHANNELS)).toBe('')
	})

	it('says a chosen Categoría or Abastece that left its vocabulary', () => {
		expect(filterWords(chosen({ category: '99' }), byId, CHANNELS)).toBe('Categoría: ya no existe')
		expect(filterWords(chosen({ channel: '99' }), byId, CHANNELS)).toBe('Abastece: ya no existe')
		expect(filterWords(chosen({ breastfeeding: '99' }), byId, CHANNELS, [])).toBe('Lactancia: el nivel ya no existe')
	})
})

describe('medicationName', () => {
	it('reads the active ingredient and concentración, and the product without an active ingredient', () => {
		expect(medicationName({ producto: 'Panadol', farmaco: 'Paracetamol', mg: '500', unit: 'mg' })).toBe('Paracetamol 500 mg')
		expect(medicationName({ producto: 'Panadol', farmaco: 'Paracetamol', mg: '500', unit: null })).toBe('Paracetamol 500 (falta la unidad)')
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
