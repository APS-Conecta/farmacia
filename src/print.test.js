// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

// @vitest-environment jsdom
import { describe, expect, it } from 'vitest'
import { byCategory, fillSheets, PAPERS, tableColumns } from './print.js'

const COLUMNS = [
	{ title: 'Medicamento', width: 1, lines: (m) => [m.name] },
	{ title: 'Comentarios', width: 1, lines: (m) => [m.note] },
]

/** A sheet body that holds `limit` words under its headings: jsdom lays nothing out. */
function holds(limit) {
	return (body) => [...body.querySelectorAll('tbody tr')]
		.reduce((sum, tr) => sum + Math.max(...[...tr.cells].map((cell) => [...cell.querySelectorAll('div')]
			.flatMap((line) => line.textContent.split(/\s+/).filter(Boolean)).length || 1)), 0) <= limit
}

function fill(groups, limit) {
	const container = document.createElement('div')
	const count = fillSheets(container, { groups, columns: COLUMNS, title: 'T', filters: 'F', legend: 'L', date: 'D', paper: PAPERS.carta, fits: holds(limit) })
	const sheets = [...container.children]
	expect(sheets).toHaveLength(count)
	return sheets
}

const rows = (sheet) => [...sheet.querySelectorAll('tbody tr')].map((tr) => [...tr.cells].map((cell) => cell.textContent))
const one = (name) => ({ name, note: 'x' })

describe('the sheets of «Tabla completa»', () => {
	it('moves a Medicamento that does not fit, repeating its category and the headings', () => {
		// Heading row and two Medicamentos fill a sheet of three.
		const sheets = fill([{ label: 'Cardio', medications: ['a', 'b', 'c'].map(one) }], 3)

		expect(sheets.map(rows)).toEqual([
			[['Cardio'], ['a', 'x'], ['b', 'x']],
			[['Cardio (continuación)'], ['c', 'x']],
		])
		expect(sheets.map((sheet) => sheet.querySelector('thead').textContent)).toEqual(['MedicamentoComentarios', 'MedicamentoComentarios'])
		expect(sheets.map((sheet) => sheet.textContent.match(/Hoja \d de \d/)[0])).toEqual(['Hoja 1 de 2', 'Hoja 2 de 2'])
	})

	it('keeps a category title with its first Medicamento', () => {
		const sheets = fill([
			{ label: 'Cardio', medications: [one('a')] },
			{ label: 'Otros', medications: [one('b')] },
		], 3)

		expect(sheets.map(rows)).toEqual([
			[['Cardio'], ['a', 'x']],
			[['Otros'], ['b', 'x']],
		])
	})

	it('splits only a Medicamento longer than a sheet, and loses nothing', () => {
		const note = 'n1 n2 n3 n4 n5 n6 n7'
		const sheets = fill([{ label: 'Cardio', medications: [one('a'), { name: 'b', note }, one('c')] }], 4)

		expect(sheets.map(rows)).toEqual([
			[['Cardio'], ['a', 'x']],
			[['Cardio (continuación)'], ['b', 'n1 n2 n3']],
			[['Cardio (continuación)'], ['b (continuación)', 'n4 n5 n6']],
			[['Cardio (continuación)'], ['b (continuación)', 'n7'], ['c', 'x']],
		])
	})

	it('starts a list whose first Medicamento is longer than a sheet on the first one', () => {
		const sheets = fill([{ label: 'Cardio', medications: [{ name: 'a', note: 'n1 n2 n3' }] }], 3)

		expect(sheets.map(rows)).toEqual([
			[['Cardio'], ['a', 'n1 n2']],
			[['Cardio (continuación)'], ['a (continuación)', 'n3']],
		])
	})

	it('makes no sheet without Medicamentos', () => {
		expect(fill([], 3)).toEqual([])
	})
})

describe('what a sheet holds', () => {
	it('says the concentración under a product that has no active ingredient', () => {
		const medication = { producto: 'Suero', codigo: 'F-9', mg: '0,9', unit: null }
		const [name] = tableColumns([medication], { abastece: [], levels: [] })

		expect(name.lines(medication)).toEqual(['Suero', 'F-9 · 0,9 (falta la unidad)'])
	})

	it('keeps a Medicamento whose category the page does not know', () => {
		const lost = { categoryId: 9 }

		expect(byCategory([lost], [{ id: 1, label: 'Otros' }])).toEqual([{ label: 'Sin categoría', medications: [lost] }])
	})
})
