import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { blankDraft, draftFrom, draftFromRow, FDA_OPTIONS, mergeMedication, payload, problemsOf, rowCells, twinOf, unitKind, unitOptions } from '../src/payload.js'

// fileURLToPath, not .pathname — territorio's twins.test.js note, still true.
// '../', not '../../': farmacia's js suite lives IN src/ (one level deep);
// territorio's twins sit two levels down, which is why theirs reads '../..'.
const ROOT = fileURLToPath(new URL('../', import.meta.url))

describe('FDA_OPTIONS (payload.js) against MedicationService::FDA_CATEGORIES', () => {
	it('is the same five letters the server refuses by', () => {
		// The twins doctrine: read the PHP, assert against what is there — a
		// sixth letter added server-side breaks this before the picker offers
		// a value the save refuses.
		const php = readFileSync(`${ROOT}lib/Service/MedicationService.php`, 'utf8')
		// [^\]] — in JavaScript a bare [^]] is the any-char class plus a
		// literal ']': the negated class needs the escaped bracket.
		const found = php.match(/FDA_CATEGORIES = \[([^\]]+)\]/)
		expect(found, 'FDA_CATEGORIES could not be read from MedicationService').not.toBeNull()

		const letters = [...found[1].matchAll(/'([ABCDX])'/g)].map((m) => m[1])
		expect(FDA_OPTIONS).toEqual(letters)
	})
})

describe('mergeMedication', () => {
	const saved = { id: 7, producto: 'Nuevo', retired: false }

	it('unshifts a new record — newest first, never invisible', () => {
		const sets = mergeMedication({ medications: [{ id: 1 }], retired: [] }, saved)
		expect(sets.medications.map((m) => m.id)).toEqual([7, 1])
	})

	it('replaces in place on edit', () => {
		const sets = mergeMedication(
			{ medications: [{ id: 1, producto: 'uno' }, { id: 7, producto: 'Viejo' }], retired: [] },
			saved,
		)
		expect(sets.medications.map((m) => m.producto)).toEqual(['uno', 'Nuevo'])
	})

	it('crosses sets on retire and takes the survivor out of the other', () => {
		const retired = { ...saved, retired: true }
		const sets = mergeMedication({ medications: [saved], retired: [{ id: 3 }] }, retired)
		expect(sets.medications).toEqual([])
		expect(sets.retired.map((m) => m.id)).toEqual([7, 3])
	})

	it('restores back the other way', () => {
		const sets = mergeMedication({ medications: [{ id: 3 }], retired: [saved] }, saved)
		expect(sets.retired).toEqual([])
		expect(sets.medications.map((m) => m.id)).toEqual([7, 3])
	})

	it('never mutates the sets it was given', () => {
		const medications = [{ id: 1 }]
		mergeMedication({ medications, retired: [] }, saved)
		expect(medications).toEqual([{ id: 1 }])
	})
})

describe('blankDraft', () => {
	it('starts as a new record with empty child lists', () => {
		const draft = blankDraft()
		expect(draft.id).toBeNull()
		expect(draft.codigo).toBe('')
		expect(draft.categoryId).toBeNull()
		expect(draft.ges).toBe('')
		expect(draft.restricciones).toBe('')
		expect(draft.abastece).toEqual([])
		expect(draft.trazador).toBe(false)
		expect(draft.fdaEmbarazo).toBe('')
		expect(draft.updatedAt).toBeNull()
		expect(draft.retired).toBe(false)
	})
})

describe('draftFrom', () => {
	it('keeps a stored restriction with a line break as one', () => {
		const draft = draftFrom({ id: 1, restricciones: ['solo \r\n con receta', 'otra'] })

		expect(payload(draft).restricciones).toEqual(['solo con receta', 'otra'])
	})

	it('normalizes nulls to empty strings and coerces flags', () => {
		const draft = draftFrom({
			id: 5,
			codigo: 'F-001',
			producto: 'Paracetamol 500 mg',
			farmaco: null,
			categoryId: 3,
			trazador: 1,
			fdaEmbarazo: 'B',
			pregnancyNote: null,
			ges: [1, 17],
			restricciones: ['Solo receta retenida'],
			abastece: [2],
		})

		expect(draft.id).toBe(5)
		expect(draft.farmaco).toBe('')
		expect(draft.trazador).toBe(true)
		expect(draft.fdaEmbarazo).toBe('B')
		expect(draft.pregnancyNote).toBe('')
		expect(draft.ges).toBe('1, 17')
	})

	it('reads restricciones one per line and copies the channels', () => {
		const row = { id: 1, restricciones: ['a', 'b'], abastece: [3] }

		const draft = draftFrom(row)
		draft.abastece.push(4)

		expect(draft.restricciones).toBe('a\nb')
		expect(row.abastece).toEqual([3])
	})

	it('carries retired and updatedAt for display', () => {
		const draft = draftFrom({ id: 1, retired: true, updatedAt: '2026-09-18 10:00:00' })
		expect(draft.retired).toBe(true)
		expect(draft.updatedAt).toBe('2026-09-18 10:00:00')
	})
})

describe('payload', () => {
	it('carries the editable content and the three child arrays', () => {
		const draft = {
			...blankDraft(),
			codigo: 'F-001',
			producto: 'Paracetamol',
			categoryId: 3,
			ges: ' 17, 34,, ',
			restricciones: 'Con receta, retenida\n\n',
			abastece: [1, 2],
		}

		const sent = payload(draft)

		expect(sent.codigo).toBe('F-001')
		expect(sent.categoryId).toBe(3)
		expect(sent.ges).toEqual(['17', '34'])
		expect(sent.abastece).toEqual([1, 2])
		expect(sent.restricciones).toEqual(['Con receta, retenida'])
	})

	it('never sends id, key, updatedAt, updatedBy, unavailableSince or retired', () => {
		const sent = payload(draftFrom({
			id: 9,
			retired: true,
			updatedAt: '2026-09-18 10:00:00',
			unavailableSince: '2026-12-20 10:00:00',
			codigo: 'F-009',
			producto: 'P',
		}))

		expect(sent).not.toHaveProperty('id')
		expect(sent).not.toHaveProperty('key')
		expect(sent).not.toHaveProperty('updatedAt')
		expect(sent).not.toHaveProperty('updatedBy')
		expect(sent).not.toHaveProperty('unavailableSince')
		expect(sent).not.toHaveProperty('retired')
	})
})

describe('unitOptions', () => {
	it('lists the common units first, then by kind, then the ones only the records use', () => {
		const options = unitOptions(['mg', 'mg/parche', null, 'mg/parche'])

		expect(options.slice(0, 9)).toEqual(['mg', 'mcg', 'g', 'mg/mL', 'mg/5 mL', 'mcg/dosis', 'UI', 'UI/mL', '%'])
		expect(options.slice(9)).toEqual([
			'ng',
			'L',
			'mL',
			'gotas',
			'mcg/mL',
			'g/100 mL',
			'% p/v',
			'% p/p',
			'% v/v',
			'dilución',
			'mEq',
			'mmol',
			'UFC',
			'MBq',
			'mCi',
			'mg/h',
			'mcg/h',
			'mcg/kg/min',
			'mg/kg/h',
			'mcg/inhalación',
			'mg/parche',
		])
		expect(unitKind('mg')).toBe('Frecuentes')
		expect(unitKind('mEq')).toBe('Actividad')
		expect(unitKind('mg/parche')).toBe('Otras')
	})
})

describe('problemsOf', () => {
	const whole = { ...blankDraft(), codigo: 'F-001', producto: 'P', categoryId: 1, ges: '1, 080' }

	it('says nothing about a record Guardar can send', () => {
		expect(problemsOf(whole, ['F-002'])).toEqual({})
		expect(problemsOf({ ...whole, ges: '' }, [])).toEqual({})
	})

	it('names a blank producto, código and category, in the form\'s order', () => {
		const problems = problemsOf({ ...whole, codigo: '  ', producto: ' ', categoryId: null }, [''])

		expect(Object.entries(problems)).toEqual([
			['producto', 'Escribe el producto.'],
			['codigo', 'Escribe el código.'],
			['categoryId', 'Elige una categoría.'],
		])
	})

	it.each(['0', 'x', '1.5', '-1', '3 4'])('refuses «%s» as a GES number', (entry) => {
		expect(problemsOf({ ...whole, ges: `7, ${entry}` }, [])).toEqual({ ges: `«${entry}» no es un número GES.` })
	})

	it.each([
		['500', '', { unit: 'Elige la unidad.' }],
		['', 'mg', { mg: 'Escribe la concentración o borra la unidad.' }],
		['1', ' u ', { unit: 'Escribe «UI»: una «U» sola se puede leer como un cero.' }],
		['500', 'mg', {}],
		['  ', '', {}],
	])('pairs the concentración «%s» with the unit «%s»', (mg, unit, problems) => {
		expect(problemsOf({ ...whole, mg, unit }, [])).toEqual(problems)
	})
})

describe('twinOf', () => {
	it.each([
		['mcg', 'µg'],
		['mL', 'cc'],
		['mcg/mL', 'μg/cc'],
	])('reads a stored «%s» and a typed «%s» as one unit, as the server stores it', (stored, typed) => {
		const twin = { id: 1, farmaco: 'Fentanilo', mg: '50', unit: stored, presentacion: null }
		const draft = { ...blankDraft(), farmaco: 'Fentanilo', mg: '50', unit: typed }

		expect(twinOf(draft, [twin])).toBe(twin)
	})
})

describe('a staged row in the form (#214)', () => {
	const WORDS = {
		medications: [],
		categories: [{ id: 1, label: 'Otros' }],
		abastece: [{ id: 2, label: 'CESFAM' }],
		breastfeedingLevels: [{ id: 3, name: 'Evitar' }],
	}
	const cells = {
		codigo: 'F-001',
		producto: 'Producto ficticio',
		farmaco: 'Fármaco ficticio',
		mg: '500',
		unit: 'mg',
		presentacion: 'comprimido',
		categoria: 'Otros',
		trazador: 'Sí',
		ges: ['7', '8'],
		restricciones: ['solo adultos'],
		abastece: ['CESFAM'],
		programa: 'Programa ficticio',
		indicacion: 'Indicación ficticia',
		dosificacion: 'Dosis ficticia',
		precauciones: 'Precaución ficticia',
		observaciones: 'Comentario ficticio',
		riesgoColinergicoAm: 'No',
		fdaEmbarazo: 'B',
		pregnancyNote: 'Nota ficticia',
		breastfeedingLevel: 'Evitar',
		breastfeedingNote: 'Otra nota',
		ajusteRenal: 'Ajuste ficticio',
	}

	it('sends back every column of the Planilla as the row brought it', () => {
		// A repeated row carries the Planilla's own cells, no ids resolved.
		const draft = draftFromRow({ id: 5, lineNumber: 2, payload: cells }, WORDS)

		expect([draft.categoryId, draft.abastece, draft.breastfeedingLevelId, draft.trazador, draft.riesgoColinergicoAm])
			.toEqual([1, [2], 3, true, false])
		expect(rowCells(draft, draft, WORDS)).toEqual(cells)
		expect(payload(draft)).not.toHaveProperty('row')
		expect(payload(draft)).not.toHaveProperty('rowProblems')
	})
})
