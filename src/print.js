// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The printed sheets: real-size pages in the DOM, filled row by row and measured by the browser,
 * so the preview, the count and the paper are the same thing. No PDF library.
 */

import { concentration, medicationName } from './filters.js'

/** The paper sizes, in millimetres, upright. */
export const PAPERS = {
	carta: { label: 'Carta', size: '21,6 × 27,9 cm', width: 215.9, height: 279.4 },
	oficio: { label: 'Oficio', size: '21,6 × 33 cm', width: 215.9, height: 330.2 },
}

/** The layouts the preview offers. One with `perSheet` is upright cards, that many columns a sheet; the table is sideways. */
export const LAYOUTS = {
	tabla: { label: 'Tabla completa', hint: 'Todas las columnas, hoja horizontal' },
	tarjetas: { label: 'Tarjetas', hint: 'Lo esencial, en dos columnas', perSheet: 2 },
	fichas: { label: 'Fichas completas', hint: 'Todos los datos de cada medicamento', perSheet: 1 },
}

/**
 * A sheet's sides as it comes out, in millimetres.
 *
 * @param paper one of PAPERS
 * @param layout a key of LAYOUTS
 */
export function sheetSize(paper, layout) {
	return LAYOUTS[layout].perSheet ? [paper.width, paper.height] : [paper.height, paper.width]
}

const CONTINUED = '(continuación)'

/**
 * @param tag
 * @param className
 * @param children nodes or text
 */
function element(tag, className, ...children) {
	const node = document.createElement(tag)
	if (className) {
		node.className = className
	}
	node.append(...children)
	return node
}

/** @param line a cell's line */
const wordsOf = (line) => line.textContent.split(/\s+/).filter(Boolean)

/** @param item a table row or a card; either way its cells hold its lines */
const cellsOf = (item) => [...item.children]

/**
 * A copy of a row or card holding, in every cell, the words from `from` to `to`.
 *
 * @param row
 * @param from
 * @param to
 */
function words(row, from, to) {
	const copy = row.cloneNode(true)
	for (const cell of cellsOf(copy)) {
		let count = 0
		for (const line of [...cell.children]) {
			const kept = wordsOf(line)
				.filter(() => {
					const at = count++
					return at >= from && at < to
				})
			if (kept.length === 0) {
				line.remove()
			} else {
				line.textContent = kept.join(' ')
			}
		}
	}
	return copy
}

/**
 * The words of the longest cell of a row or card.
 *
 * @param row
 */
function length(row) {
	return Math.max(...cellsOf(row).map((cell) => [...cell.children].flatMap(wordsOf).length))
}

const holdsItsContent = (body) => body.scrollHeight <= body.clientHeight + 1

/**
 * Every column of «Tabla completa», which the cards read their lines from too.
 *
 * @param words
 * @param words.abastece the channels
 * @param words.levels the breastfeeding levels
 */
function allColumns({ abastece, levels }) {
	const channels = new Map(abastece.map((channel) => [channel.id, channel.label]))
	const levelNames = new Map(levels.map((level) => [level.id, level.name]))
	const list = (...values) => values.filter(Boolean)

	return [
		{
			title: 'Medicamento',
			width: 20,
			lines: (m) => list(
				medicationName(m),
				// Without an active ingredient the name is the product, so the concentración is said here.
				list(m.presentacion, m.codigo, m.farmaco ? '' : concentration(m)).join(' · '),
				m.unavailableSince && 'Sin disponibilidad',
				m.riesgoColinergicoAm && 'Riesgo colinérgico',
				m.trazador && 'Trazador',
			),
		},
		{ title: 'Indicación y dosis', width: 19, lines: (m) => list(m.indicacion, m.dosificacion, ...m.restricciones ?? []) },
		{ title: 'Precauciones', width: 13, lines: (m) => list(m.precauciones) },
		{ title: 'Embarazo', width: 11, safety: true, lines: (m) => list(m.fdaEmbarazo ? `Categoría ${m.fdaEmbarazo}` : 'Sin dato', m.pregnancyNote) },
		{ title: 'Lactancia', width: 12.5, safety: true, lines: (m) => list(levelNames.get(m.breastfeedingLevelId) ?? 'Sin dato', m.breastfeedingNote) },
		{ title: 'Ajuste renal', width: 12, safety: true, lines: (m) => [m.ajusteRenal || 'Sin dato'] },
		{ title: 'GES', width: 6, lines: (m) => list(m.ges?.join(', ')) },
		{ title: 'Programa', width: 10, lines: (m) => list(m.programa) },
		{ title: 'Abastece', width: 10, lines: (m) => list(m.abastece?.map((id) => channels.get(id)).join(', ')) },
		{ title: 'Comentarios', width: 11, lines: (m) => list(m.observaciones) },
	]
}

/**
 * The columns of «Tabla completa». The safety ones always print; another one only when the
 * selection has something to put in it.
 *
 * @param medications the selection
 * @param words as allColumns takes them
 */
export function tableColumns(medications, words) {
	return allColumns(words).filter((column) => column.safety || medications.some((m) => column.lines(m).length > 0))
}

/**
 * What the card of one Medicamento holds: cells of lines, the first line of the first being the name.
 * A line is text, or a term with its text. An empty field is left out.
 *
 * @param layout 'tarjetas', the essentials, or 'fichas', every filled-in field
 * @param words as allColumns takes them
 */
export function cardCells(layout, words) {
	const columns = new Map(allColumns(words).map((column) => [column.title, column.lines]))
	const termed = (term, [first, ...rest]) => first ? [{ term, text: first }, ...rest] : []
	const field = (m, title) => termed(title, columns.get(title)(m))

	return (m) => {
		const name = columns.get('Medicamento')(m)
		const safety = ['Embarazo', 'Lactancia', 'Ajuste renal', 'GES'].flatMap((title) => field(m, title))
		if (layout === 'tarjetas') {
			return [[...name, ...columns.get('Indicación y dosis')(m), ...safety, ...field(m, 'Abastece'), ...field(m, 'Comentarios')]]
		}
		const use = [
			// Without an active ingredient the name is already the product.
			['Producto', m.farmaco && m.producto],
			['Indicación', m.indicacion],
			['Dosificación', m.dosificacion],
			['Precauciones', m.precauciones],
			['Restricciones', m.restricciones?.join('; ')],
			['Comentarios', m.observaciones],
		].flatMap(([term, value]) => termed(term, [value]))
		return [name, use, [...safety, ...field(m, 'Programa'), ...field(m, 'Abastece')]]
	}
}

/** @param line text, or a term with its text */
function lineElement(line) {
	const node = element('div', '', line.text ?? line)
	node.dataset.line = ''
	// The term is drawn from the attribute, so splitting the words keeps it.
	if (line.term) {
		node.dataset.term = line.term
	}
	return node
}

/**
 * The selection by category, in the pharmacy's order of categories; inside one, the order it came in.
 *
 * @param medications
 * @param categories
 */
export function byCategory(medications, categories) {
	const groups = new Map(categories.map((c) => [c.id, { label: c.label, medications: [] }]))
	for (const medication of medications) {
		if (!groups.has(medication.categoryId)) {
			groups.set(medication.categoryId, { label: 'Sin categoría', medications: [] })
		}
		groups.get(medication.categoryId).medications.push(medication)
	}
	return [...groups.values()].filter((group) => group.medications.length > 0)
}

/**
 * Fills `container`, which must be in the document, with the sheets and says how many there are.
 * A row or card goes whole to the next sheet or column; only one longer than that is split,
 * between words. A category that continues repeats its title, and every table its headings.
 *
 * @param container
 * @param options
 * @param options.groups [{label, medications}], in print order
 * @param options.layout a key of LAYOUTS
 * @param options.columns for the table: [{title, width, lines(medication)}]; the first line of the first is the name
 * @param options.cells for the cards: what cardCells answers
 * @param options.title the sheet's heading
 * @param options.filters what is printed, in words
 * @param options.legend what the pregnancy letters mean
 * @param options.date
 * @param options.paper one of PAPERS
 * @param options.fits whether a sheet's body or column holds what is in it
 */
export function fillSheets(container, { groups, layout = 'tabla', columns, cells, title, filters, legend, date, paper, fits = holdsItsContent }) {
	container.replaceChildren()
	const { perSheet } = LAYOUTS[layout]
	const [width, height] = sheetSize(paper, layout)
	// The places still empty on the last sheet: the table's one, or its columns of cards.
	let slots = []
	let body
	let rows

	/** The sheet's body of «Tabla completa», and the place to fill in it. */
	function table() {
		const total = columns.reduce((sum, column) => sum + column.width, 0)
		const colgroup = element('colgroup', '', ...columns.map(({ width }) => {
			const col = element('col')
			col.style.width = `${width / total * 100}%`
			return col
		}))
		const head = element('thead', '', element('tr', '', ...columns.map((column) => element('th', '', column.title))))
		const tbody = element('tbody')
		const whole = element('div', 'farmacia-sheet__body', element('table', '', colgroup, head, tbody))
		slots = [{ body: whole, rows: tbody }]
		return whole
	}

	/** The sheet's body of the cards. */
	function cardColumns() {
		slots = Array.from({ length: perSheet }, () => {
			const column = element('div', 'farmacia-sheet__column')
			return { body: column, rows: column }
		})
		return element('div', 'farmacia-sheet__body farmacia-sheet__columns', ...slots.map((slot) => slot.body))
	}

	/** Moves on to the next empty place, on a new sheet when this one has none. */
	function next() {
		if (slots.length === 0) {
			newSheet()
		}
		({ body, rows } = slots.shift())
	}

	/**
	 *
	 */
	function newSheet() {
		const sheet = element(
			'div',
			'farmacia-sheet',
			element('div', 'farmacia-sheet__header', element('strong', '', title), element('span', '', filters)),
			perSheet ? cardColumns() : table(),
			element('div', 'farmacia-sheet__footer', element('span', '', legend), element('span', '', `${date} · `, element('span', 'farmacia-sheet__number'))),
		)
		sheet.style.width = `${width}mm`
		sheet.style.height = `${height}mm`
		container.append(sheet)
	}

	for (const { label, medications } of groups) {
		medications.forEach((medication, index) => {
			const heading = (continued) => {
				const text = continued ? `${label} ${CONTINUED}` : label
				if (perSheet) {
					return element('h2', 'farmacia-sheet__category', text)
				}
				const cell = element('th', '', text)
				cell.colSpan = columns.length
				return element('tr', 'farmacia-sheet__category', cell)
			}
			const content = perSheet ? cells(medication) : columns.map((column) => column.lines(medication))
			const [cellTag, rowTag, rowClass] = perSheet ? ['div', 'article', 'farmacia-sheet__card'] : ['td', 'tr', '']
			const row = element(rowTag, rowClass, ...content.map((lines) => element(cellTag, '', ...lines.map(lineElement))))
			const add = (...added) => {
				rows.append(...added)
				if (fits(body)) {
					return true
				}
				added.forEach((node) => node.remove())
				return false
			}
			const top = index === 0 ? [heading(false)] : []

			if (!body) {
				next()
			}
			if (add(...top, row)) {
				return
			}
			if (rows.children.length > 0) {
				next()
				if (add(...(index === 0 ? top : [heading(true)]), row)) {
					return
				}
			}

			// Longer than a sheet or column: the most words that fit, then the rest on the next one.
			rows.append(heading(index > 0))
			const name = content[0][0]
			const end = length(row)
			const piece = (from, to) => {
				const part = words(row, from, to)
				if (from > 0) {
					cellsOf(part)[0].prepend(lineElement(`${name} ${CONTINUED}`))
				}
				return part
			}
			for (let from = 0; !add(piece(from, end));) {
				let low = from + 1
				let high = end - 1
				while (low < high) {
					const middle = Math.ceil((low + high) / 2)
					if (add(piece(from, middle))) {
						rows.lastChild.remove()
						low = middle
					} else {
						high = middle - 1
					}
				}
				rows.append(piece(from, low))
				from = low
				next()
				rows.append(heading(true))
			}
		})
	}

	const sheets = container.querySelectorAll('.farmacia-sheet__number')
	sheets.forEach((node, i) => {
		node.textContent = `Hoja ${i + 1} de ${sheets.length}`
	})
	return sheets.length
}
