// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

// @vitest-environment jsdom
import { describe, expect, it } from 'vitest'
import { byCategory, cardCells, fillSheets, PAPERS, tableColumns } from './print.js'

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

/** A column that holds `limit` words of its titles and cards. */
function columnHolds(limit) {
	return (column) => [...column.querySelectorAll('h2, [data-line]')]
		.flatMap((node) => node.textContent.split(/\s+/).filter(Boolean)).length <= limit
}

function fill(groups, limit, options = { columns: COLUMNS, fits: holds(limit) }) {
	const container = document.createElement('div')
	const count = fillSheets(container, { groups, title: 'T', filters: 'F', legend: 'L', date: 'D', paper: PAPERS.carta, ...options })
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

describe('the sheets of «Tarjetas» and «Fichas completas»', () => {
	const cells = (m) => [[m.name], [{ term: 'Nota', text: m.note }]]
	const columns = (sheet) => [...sheet.querySelectorAll('.farmacia-sheet__column')]
		.map((column) => [...column.children].map((node) => node.matches('h2')
			? node.textContent
			: [...node.querySelectorAll('[data-line]')].map((line) => [line.dataset.term, line.textContent].filter(Boolean).join(': '))))
	const cards = (groups, limit) => fill(groups, limit, { layout: 'tarjetas', cells, fits: columnHolds(limit) })

	it('fills one upright column and then the other, repeating the category', () => {
		// A repeated title of two words and a card of two fill a column of four.
		const sheets = cards([{ label: 'Cardio', medications: ['a', 'b', 'c'].map(one) }], 4)

		expect(sheets.map(columns)).toEqual([
			[['Cardio', ['a', 'Nota: x']], ['Cardio (continuación)', ['b', 'Nota: x']]],
			[['Cardio (continuación)', ['c', 'Nota: x']], []],
		])
		expect(sheets.map((sheet) => [sheet.style.width, sheet.style.height])).toEqual([['215.9mm', '279.4mm'], ['215.9mm', '279.4mm']])
		expect(sheets[1].textContent).toContain('Hoja 2 de 2')
	})

	it('splits only a card longer than a column, keeps its terms and loses nothing', () => {
		const sheets = cards([{ label: 'Cardio', medications: [one('a'), { name: 'b', note: 'n1 n2 n3 n4 n5' }] }], 6)

		expect(sheets.map(columns)).toEqual([
			[['Cardio', ['a', 'Nota: x']], ['Cardio (continuación)', ['b', 'Nota: n1 n2 n3']]],
			[['Cardio (continuación)', ['b (continuación)', 'Nota: n4 n5']], []],
		])
	})
})

describe('what a sheet holds', () => {
	it('says the concentración under a product that has no active ingredient', () => {
		const medication = { producto: 'Suero', codigo: 'F-9', mg: '0,9', unit: null }
		const [name] = tableColumns([medication], { abastece: [], levels: [] })

		expect(name.lines(medication)).toEqual(['Suero', 'F-9 · 0,9 (falta la unidad)'])
	})

	it('leaves an empty field out of a card, but not the safety ones', () => {
		const cells = cardCells('fichas', { abastece: [], levels: [] })

		expect(cells({ producto: 'Suero', codigo: 'F-9', restricciones: [] })).toEqual([
			['Suero', 'F-9'],
			[],
			[{ term: 'Embarazo', text: 'Sin dato' }, { term: 'Lactancia', text: 'Sin dato' }, { term: 'Ajuste renal', text: 'Sin dato' }],
		])
	})

	it('keeps a Medicamento whose category the page does not know', () => {
		const lost = { categoryId: 9 }

		expect(byCategory([lost], [{ id: 1, label: 'Otros' }])).toEqual([{ label: 'Sin categoría', medications: [lost] }])
	})
})
