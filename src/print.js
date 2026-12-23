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

/**
 * A copy of a row holding, in every cell, the words from `from` to `to`.
 *
 * @param row
 * @param from
 * @param to
 */
function words(row, from, to) {
	const copy = row.cloneNode(true)
	for (const cell of copy.cells) {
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
 * The words of a row's longest cell.
 *
 * @param row
 */
function length(row) {
	return Math.max(...[...row.cells].map((cell) => [...cell.children].flatMap(wordsOf).length))
}

const overflows = (body) => body.scrollHeight <= body.clientHeight + 1

/**
 * The columns of «Tabla completa». The safety ones always print; another one only when the
 * selection has something to put in it.
 *
 * @param medications the selection
 * @param words
 * @param words.abastece the channels
 * @param words.levels the breastfeeding levels
 */
export function tableColumns(medications, { abastece, levels }) {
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
	].filter((column) => column.safety || medications.some((m) => column.lines(m).length > 0))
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
 * A row goes whole to the next sheet; only one longer than a sheet is split, between words.
 * A category that continues repeats its title, and every sheet the headings.
 *
 * @param container
 * @param options
 * @param options.groups [{label, medications}], in print order
 * @param options.columns [{title, width, lines(medication)}]; the first line of the first is the name
 * @param options.title the sheet's heading
 * @param options.filters what is printed, in words
 * @param options.legend what the pregnancy letters mean
 * @param options.date
 * @param options.paper one of PAPERS, printed sideways
 * @param options.fits whether a sheet's body holds what is in it
 */
export function fillSheets(container, { groups, columns, title, filters, legend, date, paper, fits = overflows }) {
	container.replaceChildren()
	const total = columns.reduce((sum, column) => sum + column.width, 0)
	let body
	let rows

	/**
	 *
	 */
	function newSheet() {
		const colgroup = element('colgroup', '', ...columns.map(({ width }) => {
			const col = element('col')
			col.style.width = `${width / total * 100}%`
			return col
		}))
		const head = element('thead', '', element('tr', '', ...columns.map((column) => element('th', '', column.title))))
		rows = element('tbody')
		body = element('div', 'farmacia-sheet__body', element('table', '', colgroup, head, rows))
		const sheet = element(
			'div',
			'farmacia-sheet',
			element('div', 'farmacia-sheet__header', element('strong', '', title), element('span', '', filters)),
			body,
			element('div', 'farmacia-sheet__footer', element('span', '', legend), element('span', '', `${date} · `, element('span', 'farmacia-sheet__number'))),
		)
		// Sideways: the long side is the width.
		sheet.style.width = `${paper.height}mm`
		sheet.style.height = `${paper.width}mm`
		container.append(sheet)
	}

	for (const { label, medications } of groups) {
		medications.forEach((medication, index) => {
			const heading = (continued) => {
				const cell = element('th', '', continued ? `${label} ${CONTINUED}` : label)
				cell.colSpan = columns.length
				return element('tr', 'farmacia-sheet__category', cell)
			}
			const row = element('tr', '', ...columns.map((column) => element('td', '', ...column.lines(medication).map((line) => element('div', '', line)))))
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
				newSheet()
			}
			if (add(...top, row)) {
				return
			}
			if (rows.children.length > 0) {
				newSheet()
				if (add(...(index === 0 ? top : [heading(true)]), row)) {
					return
				}
			}

			// Longer than a sheet: the most words that fit, then the rest on the next one.
			rows.append(heading(index > 0))
			const name = columns[0].lines(medication)[0]
			const end = length(row)
			const piece = (from, to) => {
				const part = words(row, from, to)
				if (from > 0) {
					part.cells[0].prepend(element('div', '', `${name} ${CONTINUED}`))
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
				newSheet()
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
