import { enableAutoUnmount, mount } from '@vue/test-utils'
// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { nextTick, reactive } from 'vue'
import ImportPage from './ImportPage.vue'

enableAutoUnmount(afterEach)

/** One staged row as the review serves it, owing what `pending` says. */
function row(id, pending) {
	return {
		id,
		lineNumber: 2,
		codigo: 'F-009',
		payload: { producto: 'Producto de prueba', categoryId: null, abasteceIds: [], pending },
		status: 'unresolved-vocabulary',
		disposition: 'create',
		notes: null,
	}
}

const CATEGORIES = [
	{ id: 1, slug: 'otros', label: 'Otros' },
	{ id: 2, slug: 'salud_mental', label: 'Salud mental' },
]

/** A staged review of batch `id` holding `rows`. */
function staged(rows, id = 11) {
	return reactive({ batch: { id, state: 'staged' }, rows })
}

function dialog(rows, props = {}) {
	return mount(ImportPage, {
		props: {
			batches: [],
			review: rows === null ? null : staged(rows),
			categories: CATEGORIES,
			abastece: [],
			breastfeedingLevels: [],
			...props,
		},
		// The assertions that read the DOM go through the document below.
		attachTo: document.body,
	})
}

/** The button labelled `label`, or undefined. */
function findButton(label) {
	return [...document.querySelectorAll('button')]
		.find((button) => button.textContent.trim() === label)
}

/** A planilla of `bytes` bytes; every pick shares one name, as a same-path re-pick does. */
function planillaBytes(bytes) {
	return new window.File(['x'.repeat(bytes)], 'planilla.csv')
}

/** A planilla of `kb` KB. */
function planilla(kb) {
	return planillaBytes(kb * 1024)
}

/** Makes the file input hold `file` and fires `type` on it. */
async function choose(file, type = 'change') {
	const input = document.querySelector('input[type="file"]')
	Object.defineProperty(input, 'files', { value: [file], configurable: true })
	input.dispatchEvent(new window.Event(type))
	await nextTick()
}

/** The picked file's name and size hint, or undefined when none is shown. */
function fileHint() {
	return [...document.querySelectorAll('.import-page__hint')]
		.find((hint) => hint.textContent.includes(' KB'))?.textContent.trim()
}

describe('ImportPage picking step', () => {
	it('offers Excel beside CSV', () => {
		dialog(null)
		expect(document.querySelector('input[type="file"]').accept).toContain('.xlsx')
		expect(document.body.textContent).toContain('Un Excel (.xlsx, se lee la primera hoja) o un CSV')
	})

	it('shows no stray comment marker as text', () => {
		expect(dialog(null).text()).not.toContain('-->')
	})

	it('offers the empty template as a download', () => {
		dialog(null)

		const link = [...document.querySelectorAll('a')].find((a) => a.textContent.trim() === 'Descargar plantilla vacía')
		expect(link.getAttribute('href')).toMatch(/\/apps\/farmacia\/export\/template$/)
		expect(link.hasAttribute('download')).toBe(true)
	})
})

describe('ImportPage picked file', () => {
	let wrapper
	beforeEach(() => {
		wrapper = dialog(null)
	})

	it('uploads the file a same-path re-pick reported as cancel', async () => {
		const edited = planilla(3)
		await choose(planilla(1))
		await choose(edited, 'cancel')
		findButton('Revisar').click()

		expect(wrapper.emitted('upload')[0][0]).toBe(edited)
		expect(fileHint()).toBe('planilla.csv · 3 KB')
	})

	it('rounds a 300-byte planilla up to 1 KB, never down to 0 KB', async () => {
		await choose(planillaBytes(300))

		expect(fileHint()).toBe('planilla.csv · 1 KB')
	})

	it('shows 0 KB for an empty planilla', async () => {
		await choose(planillaBytes(0))

		expect(fileHint()).toBe('planilla.csv · 0 KB')
	})

	it('starts with no file after Descartar', async () => {
		await choose(planilla(1))
		await wrapper.setProps({ review: staged([]) })
		await wrapper.setProps({ review: null })

		expect(fileHint()).toBeUndefined()
		expect(findButton('Revisar').disabled).toBe(true)
	})

	it('keeps the pick through a refusal, and a new pick replaces it', async () => {
		const first = planilla(1)
		const second = planilla(2)
		await choose(first)
		await wrapper.setProps({ error: 'El archivo no tiene filas debajo del encabezado.' })
		expect(fileHint()).toBe('planilla.csv · 1 KB')
		findButton('Revisar').click()
		await choose(second)
		findButton('Revisar').click()

		const [[sentFirst], [sentSecond]] = wrapper.emitted('upload')
		expect(sentFirst).toBe(first)
		expect(sentSecond).toBe(second)
		expect(fileHint()).toBe('planilla.csv · 2 KB')
	})
})

describe('ImportPage recent batches', () => {
	it('says what an undo did on its row, and leaves the other rows as they were', async () => {
		const revert = {
			id: 13,
			originalFilename: 'arsenal.csv',
			startedAt: '2026-10-26 10:05',
			state: 'applied',
			isRevert: true,
			revertsId: 12,
			undone: false,
			updated: 37,
			skipped: 3,
		}
		const applied = {
			id: 12,
			originalFilename: 'arsenal.csv',
			startedAt: '2026-10-26 10:00',
			state: 'applied',
			isRevert: false,
			undone: true,
			updated: 40,
			skipped: 0,
		}
		const wrapper = dialog(null, { batches: [revert, applied] })
		await nextTick()

		const [revertRow, appliedRow] = document.querySelectorAll('.import-page__batch')
		expect(appliedRow.querySelector('.import-page__hint').textContent.replace(/\s+/g, ' ').trim())
			.toBe('arsenal.csv · 2026-10-26 10:00 · aplicado')
		expect(revertRow.textContent).toContain('37 deshechos · 3 sin deshacer: cambiaron después del lote o su categoría o canal ya no existe')
		wrapper.unmount()
	})
})

/** The row as a correction answers it: staged, owing nothing. */
function decided(theRow) {
	return { ...theRow, status: 'staged', payload: { ...theRow.payload, pending: {} } }
}

/** A staged row the review asks nothing about. */
function judged(id, disposition, fields = {}) {
	return { ...decided(row(id, {})), disposition, ...fields }
}

function listed(selector = '.import-page__row') {
	return document.querySelectorAll(selector).length
}

/** The group buttons as a person reads them. */
function groups() {
	return [...document.querySelectorAll('.import-page__groups button')].map((b) => b.textContent.trim())
}

async function openGroup(label) {
	findButton(label).click()
	await nextTick()
}

const OWED = { categoria: 'Desconocida' }

/** One row per disposition, and one that owes a category. */
const MIXED = [
	row(1, OWED),
	judged(2, 'unsupported', { status: 'invalid' }),
	judged(3, 'duplicate'),
	judged(4, 'create'),
	judged(5, 'update', {
		changes: [
			{ field: 'mg', before: '250', after: '500' },
			{ field: 'trazador', before: false, after: true },
			{ field: 'categoryId', before: 1, after: 2 },
			{ field: 'ges', before: [], after: [2, 3] },
			{ field: 'indicacion', before: 'Dolor', after: null },
		],
	}),
	judged(6, 'skipped'),
	judged(7, 'unchanged'),
]

describe('ImportPage groups', () => {
	it('groups the rows, each group with its count', async () => {
		dialog(MIXED)
		await nextTick()

		expect(groups()).toEqual(['Con problemas (3)', 'Nuevos (1)', 'Cambian (1)', 'Están retirados (1)', 'No vienen en la planilla (0)', 'Sin cambios (1)'])
		expect(listed()).toBe(3)
		await openGroup('Cambian (1)')
		expect(listed()).toBe(1)
	})

	it('shows every field that changes, before → after', async () => {
		dialog(MIXED)
		await openGroup('Cambian (1)')

		const said = [...document.querySelectorAll('.import-page__changes dt')]
			.map((dt) => `${dt.textContent.trim()}: ${dt.nextElementSibling.textContent.replace(/\s+/g, ' ').trim()}`)
		expect(said).toEqual([
			'Concentración: 250 → 500',
			'Trazador: No → Sí',
			'Categoría: Otros → Salud mental',
			'GES: vacío → 2, 3',
			'Indicación: Dolor → vacío',
		])
	})

	it('opens on the first group that has rows', async () => {
		dialog([judged(1, 'unchanged')])
		await nextTick()

		expect(listed()).toBe(1)
		expect(document.querySelector('[aria-pressed="true"]').textContent.trim()).toBe('Sin cambios (1)')
	})

	it('says what applying does, and how many rows it leaves out', async () => {
		dialog(MIXED)
		await nextTick()

		const bar = document.querySelector('.import-page__bar').textContent.replace(/\s+/g, ' ')
		expect(bar).toContain('Nuevos: 1 · Cambian: 1')
		expect(bar).toContain('3 con problemas: no entran.')
		expect(bar).not.toContain('No hay nada que aplicar.')
		expect(findButton('Aplicar').disabled).toBe(false)
	})

	it('keeps the group when the same lote is handed over again (#107)', async () => {
		const wrapper = dialog(MIXED)
		await openGroup('Sin cambios (1)')
		await wrapper.setProps({ review: staged([...MIXED]) })

		expect(document.querySelector('[aria-pressed="true"]').textContent.trim()).toBe('Sin cambios (1)')
	})

	it('starts another lote fresh (#107)', async () => {
		const wrapper = dialog(MIXED)
		await openGroup('Sin cambios (1)')
		await wrapper.setProps({ review: staged(MIXED, 12) })

		expect(document.querySelector('[aria-pressed="true"]').textContent.trim()).toBe('Con problemas (3)')
	})

	it('moves a row out of «Con problemas» once its correction lands', async () => {
		const wrapper = dialog([row(1, OWED), judged(2, 'create')])
		await nextTick()
		wrapper.props('review').rows.splice(0, 1, judged(1, 'create'))
		await nextTick()

		expect(groups().slice(0, 2)).toEqual(['Con problemas (0)', 'Nuevos (2)'])
		expect(document.body.textContent).toContain('Nada en este grupo.')
	})

	it('names a row with no product, and says why a changing row shows nothing', async () => {
		dialog([
			judged(1, 'unsupported', { status: 'invalid', payload: {} }),
			judged(2, 'update', { changes: [] }),
			judged(3, 'update', { changes: null }),
		])
		await nextTick()

		expect(document.querySelector('.import-page__row').textContent).toContain('sin producto')
		await openGroup('Cambian (2)')
		const said = [...document.querySelectorAll('.import-page__notes')].map((p) => p.textContent.trim())
		expect(said).toEqual(['Hoy no cambia nada en este medicamento.', 'Este registro ya no admite el cambio: vuelve a subir la planilla.'])
	})

	it('can\'t apply a lote with no row to apply, and says so', async () => {
		dialog([row(1, OWED), judged(2, 'unchanged'), judged(3, 'skipped')])
		await nextTick()

		const bar = document.querySelector('.import-page__bar').textContent
		expect(bar).toContain('No hay nada que aplicar.')
		expect(findButton('Aplicar').disabled).toBe(true)
	})

	it('says how many rows did not enter an applied lote', async () => {
		dialog(null, { review: { batch: { id: 3, state: 'applied' }, rows: MIXED } })
		await nextTick()

		expect(document.body.textContent).toContain('Lote aplicado. 3 con problemas: no entraron.')
		expect(document.body.textContent).toContain('Lote #3 aplicado')
		// The applied screen offers no «Corregir», so nothing tells the person to correct there.
		expect(document.body.textContent).not.toContain('Corrige aquí mismo')
	})

	it('says to correct «Con problemas» rows while the lote is in review', async () => {
		dialog(MIXED)
		await nextTick()

		expect(document.body.textContent).toContain('Corrige aquí mismo')
	})

	it('says nothing is left out when nothing is', async () => {
		dialog([judged(1, 'unchanged')])
		await nextTick()

		const bar = document.querySelector('.import-page__bar').textContent
		expect(bar).toContain('Ningún cambio')
		expect(bar).not.toContain('no entran')
		expect(findButton('Aplicar').disabled).toBe(true)
	})

	it('marks the step on screen, and offers nothing to apply on a lote no longer in review', async () => {
		const current = () => document.querySelector('[aria-current="step"]').textContent.trim()
		const wrapper = dialog(null)
		expect(current()).toBe('1. Elegir archivo')

		await wrapper.setProps({ review: { batch: { id: 3, state: 'applied' }, rows: [] } })

		expect(current()).toBe('2. Revisar')
		expect(document.querySelector('[aria-pressed="true"]').textContent.trim()).toBe('Con problemas (0)')
		expect(findButton('Aplicar')).toBeUndefined()
		expect(findButton('Descartar')).toBeUndefined()
	})

	it.each([
		['Con problemas (3)', 'Corregir', 3],
		['Nuevos (1)', 'Editar', 1],
		['Cambian (1)', 'Editar', 1],
		['Están retirados (1)', null, 0],
		['Sin cambios (1)', null, 0],
	])('«%s» offers %s on each row and hands the row over', async (label, action, rows) => {
		const wrapper = dialog(MIXED)
		await openGroup(label)

		const offered = [...document.querySelectorAll('.import-page__row button')]
		expect(offered.map((b) => b.textContent.trim())).toEqual(Array(rows).fill(action))
		offered[0]?.click()
		expect(wrapper.emitted('correct')?.[0][0]).toBe(wrapper.vm.shown.rows.filter(() => action !== null)[0])
	})

	it('offers no correction on a lote no longer in review', async () => {
		dialog(null, { review: { batch: { id: 3, state: 'applied' }, rows: MIXED } })
		await nextTick()

		expect(document.querySelectorAll('.import-page__row button')).toHaveLength(0)
	})
})

/** A Medicamento the Planilla does not bring, as the review serves it. */
function absent(id, codigo, producto) {
	return { id, codigo, producto, farmaco: null, mg: null, unit: null }
}

const MISSING = [absent(7, 'F-007', 'Ficticio siete'), absent(8, 'F-008', 'Ficticio ocho')]

/** A review whose only row changes nothing, so only a tick gives it something to apply. */
function withMissing(missing = MISSING) {
	return reactive({ batch: { id: 11, state: 'staged', retirements: [] }, rows: [judged(1, 'unchanged')], missing })
}

async function tick(name) {
	[...document.querySelectorAll('.import-page__row input[type="checkbox"]')]
		.find((box) => box.closest('.import-page__row').textContent.includes(name))
		.click()
	await nextTick()
}

describe('ImportPage and what the Planilla no longer brings', () => {
	it('lists them in their own group, none ticked, before «Sin cambios»', async () => {
		dialog(null, { review: withMissing() })
		await openGroup('No vienen en la planilla (2)')

		expect(groups().slice(-2)).toEqual(['No vienen en la planilla (2)', 'Sin cambios (1)'])
		expect([...document.querySelectorAll('.import-page__row')].map((li) => [...li.querySelectorAll('strong, .import-page__hint')].map((part) => part.textContent.trim()))).toEqual([['Ficticio siete', 'F-007'], ['Ficticio ocho', 'F-008']])
		expect([...document.querySelectorAll('.import-page__row input')].map((box) => box.checked)).toEqual([false, false])
		expect(findButton('Aplicar').disabled).toBe(true)
	})

	it('applies a Lote with nothing to create or change and one ticked', async () => {
		const wrapper = dialog(null, { review: withMissing() })
		await openGroup('No vienen en la planilla (2)')
		await tick('Ficticio ocho')

		expect(document.querySelector('.import-page__bar strong').textContent).toBe('Se retiran: 1')
		findButton('Aplicar').click()
		expect(wrapper.emitted('apply')).toEqual([[11, [{ id: 8, codigo: 'F-008' }], [7, 8], []]])
	})

	it('unticks one whose código changed or that left the list', async () => {
		const wrapper = dialog(null, { review: withMissing() })
		await openGroup('No vienen en la planilla (2)')
		await tick('Ficticio siete')
		await tick('Ficticio ocho')

		await wrapper.setProps({ review: withMissing([absent(8, 'F-008B', 'Ficticio ocho')]) })

		expect(document.querySelector('.import-page__row input').checked).toBe(false)
		expect(findButton('Aplicar').disabled).toBe(true)
	})

	it('says which ones an applied Lote retired, with nothing to tick', async () => {
		dialog(null, { review: { batch: { id: 3, state: 'applied', retirements: [MISSING[0]] }, rows: [], missing: [] } })
		await openGroup('No vienen en la planilla (1)')

		expect(document.querySelector('.import-page__row').textContent).toContain('Ficticio siete')
		expect(document.querySelectorAll('.import-page__row input')).toHaveLength(0)
	})
})

/** A retired Medicamento's row, as the review serves it. */
function back(id) {
	return judged(id, 'skipped', { codigo: `F-00${id}`, lineNumber: id })
}

describe('ImportPage and the retired Medicamentos the Planilla brings back', () => {
	const retired = () => reactive({ batch: { id: 12, state: 'staged', retirements: [] }, rows: [back(4), back(5)], missing: [] })

	it('lists them unticked, and applies a Lote with nothing but one ticked', async () => {
		const wrapper = dialog(null, { review: retired() })
		await openGroup('Están retirados (2)')

		expect([...document.querySelectorAll('.import-page__row input')].map((box) => box.checked)).toEqual([false, false])
		expect(findButton('Aplicar').disabled).toBe(true)

		await tick('línea 5')

		expect(document.querySelector('.import-page__bar strong').textContent).toBe('Se restauran: 1')
		findButton('Aplicar').click()
		expect(wrapper.emitted('apply')).toEqual([[12, [], [], [{ id: 5, codigo: 'F-005' }]]])
	})

	it('unticks one that the review no longer offers to restore', async () => {
		const wrapper = dialog(null, { review: retired() })
		await openGroup('Están retirados (2)')
		await tick('línea 5')

		await wrapper.setProps({ review: reactive({ batch: { id: 12, state: 'staged', retirements: [] }, rows: [judged(5, 'create')], missing: [] }) })

		expect(document.querySelector('.import-page__bar strong').textContent).toBe('Nuevos: 1')
	})

	it('shows the restored ones of an applied Lote with nothing to tick', async () => {
		dialog(null, { review: { batch: { id: 12, state: 'applied', retirements: [] }, rows: [judged(4, 'restore', { notes: 'restaurado con los valores de la planilla' })], missing: [] } })
		await openGroup('Están retirados (1)')

		expect(document.querySelector('.import-page__row').textContent).toContain('restaurado con los valores de la planilla')
		expect(document.querySelectorAll('.import-page__row input')).toHaveLength(0)
	})
})
