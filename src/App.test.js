import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import App from './App.vue'
import { findButton, findButtonIn, refusal } from './test-support.js'

/**
 * The app-root harness (#40): the real App with its real list, form and
 * sidebar, the network replaced by deferreds the test answers. Read only
 * through what a person sees — rows, the sidebar name, inputs, note cards,
 * disabled buttons.
 */

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))

vi.mock('@nextcloud/router', async (importOriginal) => ({
	...await importOriginal(),
	generateUrl: (path) => path,
}))

// Amoxicilina carries an FDA category, Losartán does not, so «Embarazo» tells them apart.
const A = { id: 1, codigo: 'F-001', producto: 'Amoxicilina', categoryId: 1, fdaEmbarazo: 'C', retired: false, updatedAt: '2026-12-24 10:00:00' }
const B = { id: 2, codigo: 'F-002', producto: 'Losartán', categoryId: 1, fdaEmbarazo: null, retired: false }
const C = { id: 3, codigo: 'F-003', producto: 'Clorfenamina', categoryId: 1, retired: true }

const STATE = {
	edits: true,
	establishment: 'CESFAM de prueba',
	medications: [A, B],
	retired: [C],
	categories: [{ id: 1, slug: 'otros', label: 'Otros' }],
	abastece: [{ id: 1, slug: 'cesfam', label: 'CESFAM' }],
	// In the order the pharmacy keeps them, most risk first.
	breastfeedingLevels: [
		{ id: 3, name: 'Evitar', colour: 'red' },
		{ id: 1, name: 'Precaución', colour: 'orange' },
		{ id: 2, name: 'Compatible', colour: 'green' },
	],
}

// The real loadState throws for a key it does not hold unless a fallback
// is given — NcAppContent reads ('core', 'apps', []) through it.
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) => {
		if (app === 'farmacia' && key in STATE) {
			return JSON.parse(JSON.stringify(STATE[key]))
		}
		if (fallback !== undefined) {
			return fallback
		}
		throw new Error(`Could not find initial state ${key} of ${app}`)
	},
}))

/** The server's two lists of Medicamentos: what a GET with nothing queued for it answers. */
function serve(medications = STATE.medications, retired = STATE.retired) {
	const lists = { '/apps/farmacia/medications': medications, '/apps/farmacia/medications/retired': retired }
	axios.get.mockImplementation(async (url) => ({ data: JSON.parse(JSON.stringify(lists[url] ?? null)) }))
}

/** The next call of one axios verb, held open until the test answers it. */
function hold(verb) {
	let answer
	axios[verb].mockReturnValueOnce(new Promise((resolve, reject) => {
		answer = { resolve, reject }
	}))
	return {
		resolve: async (data) => {
			answer.resolve({ data })
			await flushPromises()
		},
		reject: async (exception) => {
			answer.reject(exception)
			await flushPromises()
		},
	}
}

let wrapper

beforeEach(() => {
	vi.resetAllMocks()
	serve()
	// safeError logs every refusal on purpose; the test reads the form instead.
	vi.spyOn(console, 'error').mockImplementation(() => {})
	// The Nextcloud page template's skip-links host: NcContent teleports into it.
	document.body.innerHTML = '<div id="skip-actions"></div>'
	wrapper = mount(App)
})

afterEach(() => {
	wrapper.unmount()
})

function rowNames() {
	return wrapper.findAll('.medication-list__title').map((name) => name.text())
}

async function select(producto) {
	const name = wrapper.findAll('.medication-list__title').find((candidate) => candidate.text() === producto)
	await name.trigger('click')
}

/** An entry of the left menu, by its name. */
async function menu(name) {
	const entry = wrapper.findAll('.app-navigation a').find((candidate) => candidate.text() === name)
	await entry.trigger('click')
}

async function click(text) {
	await findButton(wrapper, text).trigger('click')
}

/** The way to a retired Medicamento: a search that names it. */
async function openRetired(producto) {
	await type({ Buscar: producto })
	await click('Ver ficha')
}

async function closeSidebar() {
	await wrapper.find('.app-sidebar__close').trigger('click')
}

/** The sidebar's heading, or null when no sidebar is open. */
function sidebarName() {
	const name = wrapper.find('.app-sidebar-header__mainname')
	return name.exists() ? name.text() : null
}

function field(label) {
	const element = wrapper.findAll('.input-field__label, .textarea__label').find((candidate) => candidate.text() === label)
	return wrapper.find(`[id="${element.attributes('for')}"]`)
}

async function type(values) {
	for (const [label, value] of Object.entries(values)) {
		await field(label).setValue(value)
	}
}

function typed(values) {
	return Object.fromEntries(Object.keys(values).map((label) => [label, field(label).element.value]))
}

function guardar() {
	return wrapper.find('form button[type="submit"]')
}

/** The Guardar button's label and, while its own write flies, the width in px of its spinner. */
function guardarShows() {
	return [
		guardar().find('.button-vue__text').text(),
		...guardar().findAll('[role="img"][aria-label="Cargando…"] svg').map((icon) => icon.attributes('width')),
	]
}

async function submit() {
	await wrapper.find('form').trigger('submit')
}

/**
 * Every editable control of the open Medicamento form, as the native
 * elements a person edits: the text fields, the checkboxes, the selects'
 * combobox inputs and the text areas. The count pins the walk (eight inputs,
 * four comboboxes, two checkboxes, six text areas): a control added to the
 * form must join the write lock, and this count goes red until it does (#98).
 */
function editableControls() {
	const form = wrapper.find('form')
	return [...form.findAll('input'), ...form.findAll('textarea')]
}

/** Names the control a lock loop stopped at, so a red names its selector. */
function controlName(control) {
	return control.element.id || `${control.element.tagName.toLowerCase()}[${control.element.type}]`
}

/** Every one of the form's controls is locked: a write flies (#98). */
function expectEveryControlLocked() {
	expect(editableControls()).toHaveLength(22)
	for (const control of editableControls()) {
		expect(control.element.matches(':disabled'), `${controlName(control)} stayed editable`).toBe(true)
	}
}

/** The answer landed: every control is editable again, whatever it said. */
function expectEveryControlFreed() {
	for (const control of editableControls()) {
		expect(control.element.matches(':disabled'), `${controlName(control)} stayed locked`).toBe(false)
	}
}

/** The three ways off the open record; while a write flies, none may move the sidebar. */
const SWITCHES = [() => select('Losartán'), () => click('Agregar medicamento'), closeSidebar]

/** Once an answer has landed the hold is gone: another record opens. */
async function expectReleased() {
	await select('Losartán')
	expect(sidebarName()).toBe('Losartán')
}

const SENTENCE = 'El código «F-002» ya existe.'
const REFUSED = refusal(SENTENCE)

function errorCard() {
	const card = wrapper.find('.app-sidebar .notecard--error')
	return card.exists() ? card.text() : null
}

describe('a Guardar in flight holds the sidebar on its record (#40)', () => {
	it.each([
		{
			verb: 'put',
			open: () => edit('Amoxicilina'),
			// The sidebar name reads the draft, so it shows what was typed.
			heading: 'Editar Amoxicilina 500 mg',
			values: { 'Producto (obligatorio)': 'Amoxicilina 500 mg ' },
			stored: { ...A, producto: 'Amoxicilina 500 mg' },
		},
		{
			verb: 'post',
			open: addMedication,
			heading: 'Agregar medicamento',
			values: { 'Código (obligatorio)': 'F-004', 'Producto (obligatorio)': 'Paracetamol ' },
			stored: { id: 4, codigo: 'F-004', producto: 'Paracetamol', categoryId: 1, retired: false },
		},
	])('a $verb answer lands on the draft it was sent for', async ({ verb, open, heading, values, stored }) => {
		await open()
		await type(values)
		const request = hold(verb)
		await submit()

		for (const attempt of SWITCHES) {
			await attempt()
			expect(sidebarName()).toBe(heading)
			expect(typed(values)).toEqual(values)
		}
		expect(guardar().attributes('disabled')).toBeDefined()
		// The write in flight is a Guardar, so its button shows the spinner (#97).
		expect(guardarShows()).toEqual(['Guardar', '20'])

		await request.resolve(stored)

		expect(sidebarName()).toBe(stored.producto)
		expect(wrapper.find('.app-sidebar form').exists()).toBe(false)
		expect(rowNames()).toContain(stored.producto)
		expect(rowNames()).toContain('Losartán')
		await expectReleased()
	})
})

describe('a refused Guardar stays on the form it was sent from (#40)', () => {
	it.each([
		{ refusal: 'a 422', exception: REFUSED, sentence: SENTENCE },
		{
			refusal: 'no response',
			exception: new Error('Network Error'),
			sentence: 'No se pudo guardar. Revisa la conexión e inténtalo de nuevo.',
		},
	])('$refusal renders only on that form', async ({ exception, sentence }) => {
		await edit('Amoxicilina')
		await type({ 'Código (obligatorio)': 'F-009' })
		const request = hold('put')
		await submit()
		await select('Losartán')

		await request.reject(exception)

		expect(sidebarName()).toBe('Editar Amoxicilina')
		expect(errorCard()).toBe(sentence)
		expect(field('Código (obligatorio)').element.value).toBe('F-009')
		await click('Cancelar')
		await click('Descartar cambios')
		await expectReleased()
		expect(errorCard()).toBeNull()
	})
})

describe('a close during a Guardar (#40)', () => {
	it('keeps the sidebar on its record until the answer lands, then closes', async () => {
		await edit('Amoxicilina')
		await type({ 'Producto (obligatorio)': 'Amoxicilina 500 mg ' })
		const request = hold('put')
		await submit()
		await closeSidebar()

		expect(sidebarName()).toBe('Editar Amoxicilina 500 mg')

		await request.resolve({ ...A, producto: 'Amoxicilina 500 mg' })

		expect(sidebarName()).toBe('Amoxicilina 500 mg')

		await closeSidebar()
		await flushPromises()

		expect(sidebarName()).toBeNull()
	})
})

describe('a Retirar in flight holds the sidebar on its record (#40)', () => {
	it('keeps the ficha open with its buttons locked until the answer lands', async () => {
		await select('Amoxicilina')
		await click('Retirar')
		const request = hold('delete')
		await click('Retirar')

		for (const attempt of SWITCHES) {
			await attempt()
			expect(sidebarName()).toBe('Amoxicilina')
		}
		expect(findButton(wrapper, 'Retirar').attributes('disabled')).toBeDefined()

		await request.resolve({ ...A, retired: true })

		expect(sidebarName()).toBeNull()
		await type({ Buscar: 'amoxi' })
		expect(wrapper.text()).toContain('Amoxicilina está retirado.')
	})
})

describe('a Restaurar in flight holds the sidebar on its record (#40)', () => {
	it('lands the restored record in the sidebar it was sent from', async () => {
		await openRetired('Clorfenamina')
		const request = hold('post')
		await click('Restaurar')

		expect(findButton(wrapper, 'Restaurar').attributes('disabled')).toBeDefined()
		await type({ Buscar: '' })
		await select('Losartán')
		expect(sidebarName()).toBe('Clorfenamina')

		await request.resolve({ ...C, retired: false })

		expect(rowNames()).toContain('Clorfenamina')
		expect(sidebarName()).toBe('Clorfenamina')
		expect(findButton(wrapper, 'Editar').attributes('disabled')).toBeUndefined()
	})
})

// Green before #40 too: a guard against writeMedication drifting from what
// each write did on its own.
describe('with no switching, the Medicamento writes behave as before (#40)', () => {
	it('Guardar reads the stored record', async () => {
		await edit('Amoxicilina')
		await type({ 'Producto (obligatorio)': 'Amoxicilina 500 mg ' })
		const request = hold('put')
		await submit()
		await request.resolve({ ...A, producto: 'Amoxicilina 500 mg' })

		expect(sidebarName()).toBe('Amoxicilina 500 mg')
		await expectReleased()
	})

	it('a refusal shows on the form', async () => {
		await edit('Amoxicilina')
		const request = hold('put')
		await submit()
		await request.reject(REFUSED)

		expect(errorCard()).toBe(SENTENCE)
		expect(guardar().attributes('disabled')).toBeUndefined()
		await expectReleased()
	})
})

/**
 * The #98 lock: while any Medicamento write flies, every editable control of
 * the form is disabled. The answer rebuilds the draft from what the server
 * stored, so anything typed after the click would otherwise be silently
 * replaced — and on a new draft the POST's answer changes the id, which
 * remounts the keyed sidebar and loses the typed text that way too.
 */
describe('a write in flight locks the form controls (#98)', () => {
	it.each([
		{
			verb: 'put',
			open: () => edit('Amoxicilina'),
			values: { 'Producto (obligatorio)': 'Amoxicilina 500 mg ' },
			stored: { ...A, producto: 'Amoxicilina 500 mg', mg: '500' },
		},
		{
			verb: 'post',
			open: addMedication,
			values: { 'Código (obligatorio)': 'F-004', 'Producto (obligatorio)': 'Paracetamol' },
			stored: { id: 4, codigo: 'F-004', producto: 'Paracetamol', mg: '250', categoryId: 1, retired: false },
		},
	])('locks every editable control while a $verb flies, then reads the stored answer', async ({ verb, open, values, stored }) => {
		await open()
		await type(values)
		const request = hold(verb)
		await submit()

		// While the write flies, no control of the form is editable.
		expectEveryControlLocked()
		expect(findButton(wrapper, 'Cancelar').attributes('disabled')).toBeDefined()

		await request.resolve(stored)

		// The ficha shows what the server kept, not anything typed after the click.
		expect(wrapper.find('.app-sidebar form').exists()).toBe(false)
		expect(wrapper.find('.medication-ficha').text()).toContain(stored.mg)
	})

	it.each([
		{ refusal: 'a 422', exception: REFUSED, sentence: SENTENCE },
		{
			refusal: 'no response',
			exception: new Error('Network Error'),
			sentence: 'No se pudo guardar. Revisa la conexión e inténtalo de nuevo.',
		},
	])('a refused Guardar ($refusal) frees the controls with the typed edits kept', async ({ exception, sentence }) => {
		await edit('Amoxicilina')
		await type({ Concentración: '500' })
		await chooseUnit('mg')
		const request = hold('put')
		await submit()

		expectEveryControlLocked()

		await request.reject(exception)

		// The refusal frees the form with the person's edits still in place: a
		// refused Guardar never replaces what was typed.
		expectEveryControlFreed()
		expect(field('Concentración').element.value).toBe('500')
		expect(errorCard()).toBe(sentence)
	})
})

describe('the section lock (#179)', () => {
	it('carries the lock once on each section that holds editable controls', async () => {
		await edit('Amoxicilina')
		const request = hold('put')
		await submit()

		const sections = wrapper.findAll('fieldset').filter((section) => section.find('input, textarea').exists())
		expect(sections).toHaveLength(5)
		for (const section of sections) {
			expect(section.attributes('disabled'), `${section.find('legend').text()} is unlocked`).toBeDefined()
		}
		await request.resolve(A)
	})

	// A disabled fieldset does not stop these two: a checkbox toggles from a
	// click on its text, and a select opens from a mousedown on its value.
	it('lets no checkbox toggle and no select open until the write answers', async () => {
		await edit('Amoxicilina')
		const request = hold('put')
		await submit()

		/** Clicks every checkbox's text and reads which are ticked. */
		const clickCheckboxes = async () => {
			for (const text of wrapper.findAll('form .checkbox-radio-switch__content')) {
				await text.trigger('click')
			}
			return wrapper.findAll('form input[type="checkbox"]').map((box) => box.element.checked)
		}
		/** Opens each select in turn and counts the options it offers. */
		const openSelects = async () => {
			const offered = []
			for (const select of wrapper.findAll('form .v-select')) {
				await select.find('.vs__selected-options').trigger('mousedown')
				// NcSelect places its open list after a tick; let it, before closing.
				await flushPromises()
				offered.push(document.querySelectorAll('[role="option"]').length)
				await select.find('input').trigger('blur')
				await flushPromises()
			}
			return offered
		}

		expect(await clickCheckboxes()).toEqual([false, false])
		expect(await openSelects()).toEqual([0, 0, 0, 0, 0])

		await request.reject(REFUSED)

		expect(await clickCheckboxes()).toEqual([true, true])
		const offered = await openSelects()
		expect(offered).toHaveLength(5)
		expect(Math.min(...offered)).toBeGreaterThan(0)
	})
})

/** A batch as ImportService::batches() serves it. */
function batch(fields) {
	return {
		actor: 'admin',
		startedAt: '2026-10-26 10:00:00',
		appliedAt: '2026-10-26 10:01:00',
		originalFilename: 'arsenal.csv',
		fileHash: 'abc',
		created: 0,
		updated: 0,
		skipped: 0,
		duplicates: 0,
		unsupported: 0,
		unchanged: 0,
		revertsId: null,
		isRevert: false,
		undone: false,
		state: 'applied',
		...fields,
	}
}

const BACK = '← Volver a medicamentos'
const APPLIED = batch({ id: 12, updated: 40 })
const REVERT = batch({ id: 13, isRevert: true, revertsId: 12, updated: 37, skipped: 3 })
const ALREADY_UNDONE = 'Ese lote ya está deshecho.'

/** The import page's buttons are in the wrapper; NcDialog teleports the export's into the document. */
function buttonOrDialog(text) {
	return findButton(wrapper, text)?.element ?? findButtonIn(text)
}

async function clickInDialog(text) {
	buttonOrDialog(text).click()
	await flushPromises()
}

/** Opens the import on a list of runs — lote 12's undo list by default. */
async function openImport(batches = [APPLIED]) {
	axios.get.mockResolvedValueOnce({ data: batches })
	await click('Importar planilla')
	await flushPromises()
}

describe('App lote undo (#43)', () => {
	beforeEach(() => {
		vi.stubGlobal('location', { reload: vi.fn() })
	})

	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('keeps the page open on the refreshed list after an undo, and never reloads', async () => {
		await openImport()
		axios.post.mockResolvedValueOnce({ data: REVERT })
		axios.get.mockResolvedValueOnce({ data: [REVERT, { ...APPLIED, undone: true }] })

		await clickInDialog('Deshacer')

		expect(axios.post).toHaveBeenCalledWith('/apps/farmacia/import/12/revert')
		expect(window.location.reload).not.toHaveBeenCalled()
		expect(wrapper.find('.import-page').exists()).toBe(true)
		expect(wrapper.text()).toContain('37 deshechos')
		expect(wrapper.text()).toContain('3 sin deshacer')
		expect(buttonOrDialog('Deshacer')).toBeUndefined()
		expect(importBusy()).toBe(false)

		await clickInDialog(BACK)

		expect(window.location.reload).not.toHaveBeenCalled()
	})

	it('leaves the «Configuración» page on opening the import, so Volver shows the list', async () => {
		await menu('Categorías')
		await openImport()
		await clickInDialog(BACK)

		expect(wrapper.find('.vocabulary-page').exists()).toBe(false)
		expect(wrapper.find('.medication-list').element.style.display).not.toBe('none')
	})

	it('shows a refused undo and never reloads', async () => {
		await openImport()
		axios.post.mockRejectedValueOnce(refusal(ALREADY_UNDONE))

		await clickInDialog('Deshacer')

		expect(wrapper.text()).toContain(ALREADY_UNDONE)
		expect(window.location.reload).not.toHaveBeenCalled()

		await clickInDialog(BACK)

		expect(window.location.reload).not.toHaveBeenCalled()
	})

	it('replaces the list when the undo lands after Volver', async () => {
		await openImport()
		const request = hold('post')

		await clickInDialog('Deshacer')
		await clickInDialog(BACK)
		serve([B])
		await request.resolve(REVERT)

		expect(rowNames()).toEqual(['Losartán'])
		expect(window.location.reload).not.toHaveBeenCalled()
	})

	it('an undo that lands on an open draft keeps the typed edits and never reloads', async () => {
		const undo = hold('post')
		await openImport()
		await clickInDialog('Deshacer')
		await clickInDialog(BACK)
		await edit('Amoxicilina')
		await type({ 'Producto (obligatorio)': 'Amoxicilina 500 EDITADA' })

		serve([{ ...A, producto: 'Amoxicilina devuelta' }, B])
		await undo.resolve(REVERT)

		expect(field('Producto (obligatorio)').element.value).toBe('Amoxicilina 500 EDITADA')
		await closeSidebar()
		await click('Descartar cambios')
		expect(window.location.reload).not.toHaveBeenCalled()
	})
})

describe('the import is a page (#213)', () => {
	const listShown = () => wrapper.find('.medication-list').element.style.display !== 'none'

	it.each([
		['«Medicamentos»', () => wrapper.find('.app-navigation a').trigger('click')],
		['«Agregar medicamento»', () => click('Agregar medicamento')],
		['«Volver a medicamentos»', () => click('← Volver a medicamentos')],
	])('takes the place of the list, and %s leaves it', async (_, leave) => {
		await openImport()
		expect(listShown()).toBe(false)
		expect(wrapper.find('.import-page').exists()).toBe(true)

		await leave()

		expect(wrapper.find('.import-page').exists()).toBe(false)
		expect(listShown()).toBe(true)
	})

	it('importing over typed edits asks first, and discarding them opens the page', async () => {
		await click('Agregar medicamento')
		await type({ 'Código (obligatorio)': 'F-004' })
		await click('Importar planilla')

		expect(wrapper.find('.import-page').exists()).toBe(false)
		axios.get.mockResolvedValueOnce({ data: [APPLIED] })
		await click('Descartar cambios')
		await flushPromises()

		expect(wrapper.find('.import-page').exists()).toBe(true)
		expect(wrapper.find('.app-sidebar').exists()).toBe(false)
	})
})

const LISTS_UNREAD = 'No se pudo volver a leer los medicamentos. Recarga la página.'

describe('an apply or an undo reads both lists again (#274)', () => {
	let reload

	beforeEach(() => {
		reload = vi.fn()
		vi.stubGlobal('location', { reload })
		window.sessionStorage.clear()
	})

	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('keeps the import page busy until both lists land, then shows them', async () => {
		await openImport()
		axios.post.mockResolvedValueOnce({ data: REVERT })
		axios.get.mockResolvedValueOnce({ data: [REVERT] })
		const live = hold('get')
		const retired = hold('get')
		await clickInDialog('Deshacer')

		expect(importBusy()).toBe(true)
		// A page opened again meanwhile is busy too.
		await reopenImport([REVERT])
		expect(importBusy()).toBe(true)
		await live.resolve([B])
		expect(importBusy()).toBe(true)
		await retired.resolve([C, { ...A, retired: true }])

		expect(importBusy()).toBe(false)
		await clickInDialog(BACK)
		expect(rowNames()).toEqual(['Losartán'])
		await type({ Buscar: 'Amoxicilina' })
		expect(findButton(wrapper, 'Ver ficha')).toBeDefined()
		expect(reload).not.toHaveBeenCalled()
	})

	it('reloads at once when a list cannot be read, keeping the page busy', async () => {
		await openImport()
		axios.post.mockResolvedValueOnce({ data: REVERT })
		axios.get.mockResolvedValueOnce({ data: [REVERT] })
		axios.get.mockRejectedValueOnce(REFUSED)

		await clickInDialog('Deshacer')

		expect(reload).toHaveBeenCalledTimes(1)
		expect(importBusy()).toBe(true)
		// The stubbed reload returns, as a cancelled leave question does.
		expect(importError()).toBe(LISTS_UNREAD)
		await reopenImport([REVERT])
		expect(importBusy()).toBe(true)
		expect(importError()).toBe(LISTS_UNREAD)
	})

	/** An undo held in flight, with Amoxicilina opened from the list before its answer lands. */
	async function undoUnder(open) {
		await openImport()
		const undo = hold('post')
		await clickInDialog('Deshacer')
		await clickInDialog(BACK)
		await open('Amoxicilina')
		return undo
	}

	it('after a cancelled reload an open form is locked and says why, until a later read lands', async () => {
		const undo = await undoUnder(edit)
		await type({ 'Producto (obligatorio)': 'EDITADA' })
		const write = hold('put')
		await submit()
		axios.get.mockRejectedValueOnce(REFUSED)
		await undo.resolve(REVERT)

		expect(errorCard()).toBe(LISTS_UNREAD)

		serve([{ ...A, producto: 'EDITADA' }, B])
		await write.resolve({ ...A, producto: 'EDITADA' })
		await flushPromises()

		expect(errorCard()).toBeNull()
		expect(findButton(wrapper, 'Editar').element.disabled).toBe(false)
	})

	it.each([
		['the form', edit, async () => {}],
		['the ficha, then edited', select, () => click('Editar')],
	])('saves the new stored values from %s open when the answer lands', async (_, open, thenEdit) => {
		const undo = await undoUnder(open)
		serve([{ ...A, producto: 'Devuelta', fdaEmbarazo: 'B' }, B])
		await undo.resolve(REVERT)
		await thenEdit()
		hold('put')
		await submit()

		expect(axios.put.mock.lastCall[1]).toMatchObject({ producto: 'Devuelta', fdaEmbarazo: 'B' })
	})

	it('keeps what the person typed, takes the rest, and Cancelar shows the new stored record', async () => {
		const undo = await undoUnder(edit)
		await type({ 'Producto (obligatorio)': 'ESCRITA' })
		const live = hold('get')
		const retired = hold('get')
		await undo.resolve(REVERT)

		// Between the answer and the lists, the form still holds the old values.
		expect(guardar().element.disabled).toBe(true)
		// The write in flight is not a Guardar: no spinner (#97).
		expect(guardarShows()).toEqual(['Guardar'])
		await live.resolve([{ ...A, producto: 'Devuelta', fdaEmbarazo: 'B', updatedAt: '2026-12-24 11:00:00' }, B])
		await retired.resolve([C])

		hold('put').reject(REFUSED)
		await submit()
		// Both changed the producto: the older openedAt makes the server refuse the save (#324).
		expect(axios.put.mock.lastCall[1]).toMatchObject({ producto: 'ESCRITA', fdaEmbarazo: 'B', openedAt: A.updatedAt })
		await click('Cancelar')
		await click('Descartar cambios')
		expect(sidebarName()).toBe('Devuelta')
	})

	it.each([
		['another field', { Dosificación: 'ESCRITA' }],
		['the same field, to the same value', { 'Producto (obligatorio)': 'Devuelta' }],
	])('saves over the new stored record when the person changed %s (#324)', async (_, typed) => {
		const undo = await undoUnder(edit)
		await type(typed)
		serve([{ ...A, producto: 'Devuelta', updatedAt: '2026-12-24 11:00:00' }, B])
		await undo.resolve(REVERT)
		hold('put')
		await submit()

		expect(axios.put.mock.lastCall[1]).toMatchObject({ producto: 'Devuelta', openedAt: '2026-12-24 11:00:00' })
	})

	it('leaves a new Medicamento form as typed when the answer lands', async () => {
		const undo = await undoUnder(() => click('Agregar medicamento'))
		await type({ 'Código (obligatorio)': 'F-004' })
		await undo.resolve(REVERT)

		expect(field('Código (obligatorio)').element.value).toBe('F-004')
		expect(errorCard()).toBeNull()
		expect(guardar().element.disabled).toBe(false)
	})

	it('leaves a new Medicamento form open to save after a cancelled reload', async () => {
		const undo = await undoUnder(() => click('Agregar medicamento'))
		await type({ 'Código (obligatorio)': 'F-004' })
		axios.get.mockRejectedValueOnce(REFUSED)
		await undo.resolve(REVERT)

		expect(reload).toHaveBeenCalledOnce()
		expect(guardar().element.disabled).toBe(false)
		expect(errorCard()).toBeNull()
	})

	it('a Medicamento the undo retired reads as retired after Cancelar', async () => {
		const undo = await undoUnder(edit)
		serve([B], [C, { ...A, retired: true }])
		await undo.resolve(REVERT)
		await click('Cancelar')

		expect(wrapper.find('.app-sidebar').text()).toContain('Está retirado')
	})

	it('drops the answer of a read a later undo has replaced', async () => {
		await openImport([APPLIED, batch({ id: 11 })])
		const first = hold('post')
		await clickInDialog('Deshacer')
		await reopenImport([batch({ id: 11 })])
		const second = hold('post')
		await clickInDialog('Deshacer')
		axios.get.mockResolvedValueOnce({ data: [REVERT, batch({ id: 11 })] })
		const stale = hold('get')
		const staleRetired = hold('get')
		await first.resolve(REVERT)
		serve([B])
		axios.get.mockResolvedValueOnce({ data: [REVERT] })
		await second.resolve(REVERT)
		expect(axios.post).toHaveBeenCalledTimes(2)

		await stale.resolve([A, B])
		await staleRetired.resolve([C])

		await clickInDialog(BACK)
		expect(rowNames()).toEqual(['Losartán'])
	})

	it('a Medicamento saved while both lists are being read keeps its saved value', async () => {
		const undo = await undoUnder(edit)
		await type({ 'Producto (obligatorio)': 'EDITADA' })
		const write = hold('put')
		await submit()
		const live = hold('get')
		const retired = hold('get')
		await undo.resolve(REVERT)

		serve([{ ...A, producto: 'EDITADA' }, B])
		await write.resolve({ ...A, producto: 'EDITADA' })
		await live.resolve([A, B])
		await retired.resolve([C])

		expect(rowNames()).toContain('EDITADA')
		expect(rowNames()).not.toContain('Amoxicilina')
		expect(reload).not.toHaveBeenCalled()
	})
})

// #96: the page reopens on the list from its last opening while its
// own read flies — an undo in that window starts a second read, so the
// open-time read's answer is superseded and lands nowhere.
const REFRESHED = [REVERT, { ...APPLIED, undone: true }]
const LIST_SENTENCE = 'No se pudo leer la lista de lotes. Revisa la conexión e inténtalo de nuevo.'

/** Reopens the page on a held list read, then undoes lote 12 on it. */
async function undoOnAHeldListRead() {
	await openImport()
	await clickInDialog(BACK)
	// The reopened page's own list read, held open past the undo.
	const stale = hold('get')
	await click('Importar planilla')
	axios.post.mockResolvedValueOnce({ data: REVERT })
	axios.get.mockResolvedValueOnce({ data: REFRESHED })
	await clickInDialog('Deshacer')
	return stale
}

describe('a late list read does not undo the undo (#96)', () => {
	it('keeps the undo row and its counts when the open-time read answers last', async () => {
		const stale = await undoOnAHeldListRead()

		expect(wrapper.text()).toContain('37 deshechos')
		expect(buttonOrDialog('Deshacer')).toBeUndefined()

		// The list from before the undo answers the open-time read.
		await stale.resolve([APPLIED])

		expect(wrapper.text()).toContain('37 deshechos')
		expect(wrapper.text()).toContain('3 sin deshacer')
		expect(buttonOrDialog('Deshacer')).toBeUndefined()
	})

	it('drops the refusal sentence of a superseded read, keeping the log line', async () => {
		const stale = await undoOnAHeldListRead()

		await stale.reject(new Error('the line went down'))

		// isCurrent's own doctrine: the sentence is dropped, the log line stays.
		expect(importError()).toBe('')
		expect(wrapper.text()).not.toContain(LIST_SENTENCE)
		expect(wrapper.text()).toContain('37 deshechos')
		expect(console.error).toHaveBeenCalledWith('farmacia: could not read the import batches (sin respuesta)', 'the line went down')
	})

	it('shows the sentence of a read no later read supersedes', async () => {
		const read = hold('get')
		await click('Importar planilla')

		await read.reject(new Error('the line went down'))

		expect(importError()).toBe(LIST_SENTENCE)
		expect(wrapper.text()).toContain(LIST_SENTENCE)
	})
})

// #72: «Volver» is never disabled, so a Revisar request can fly while its
// opening of the page ends — the answer lands only in the opening that
// asked for it.
const STAGED = batch({ id: 7, state: 'staged', appliedAt: null, updated: 40 })
const REVIEW = { batch: STAGED, rows: [] }
/** A review with a row to apply, so «Aplicar» takes the press. */
const APPLIABLE = { batch: STAGED, rows: [{ id: 1, batchId: 7, lineNumber: 2, codigo: 'F-009', payload: {}, disposition: 'create', status: 'staged', notes: null }] }
const UPLOAD_SENTENCE = 'El archivo no tiene filas debajo del encabezado.'
const UPLOAD_REFUSAL = refusal(UPLOAD_SENTENCE)

/** The step the import page shows as current: «1. Elegir archivo» while picking, «2. Revisar» on a review. */
const PICKING = '1. Elegir archivo'
const REVIEWING = '2. Revisar'
function importStep() {
	return wrapper.find('.import-page__steps [aria-current]').text()
}

/** The page stands down while a request flies: the picker's file input, or a review's «Descartar», is disabled. */
function importBusy() {
	const picker = wrapper.find('.import-page input[type="file"]')
	return (picker.exists() ? picker : findButton(wrapper, 'Descartar')).element.disabled
}

/** The refusal sentence the import page shows at its top, or '' when it shows none. */
function importError() {
	const card = wrapper.find('.import-page .notecard--error')
	return card.exists() ? card.text() : ''
}

/** The titles of the listed lotes, in the order shown. */
function batchTitles() {
	return wrapper.findAll('.import-page__batch strong').map((title) => title.text())
}

/** The listed runs a person sees, filtered to what one lote's row says. */
function batchEntries(what) {
	return [...wrapper.element.querySelectorAll('.import-page__batch')]
		.filter((entry) => entry.textContent.includes(what))
}

/** Picks a planilla and presses the picker's Revisar, holding the upload open. */
async function heldUpload() {
	const request = hold('post')
	const picker = wrapper.find('.import-page input[type="file"]')
	Object.defineProperty(picker.element, 'files', { value: [new window.File(['código,producto\n'], 'planilla.csv')], configurable: true })
	await picker.trigger('change')
	await wrapper.find('button.import-page__review').trigger('click')
	return request
}

/** Presses a listed lote's Revisar and holds the reopen open. */
async function heldReopen(id) {
	const request = hold('get')
	findButtonIn('Revisar', batchEntries(`Lote #${id}`)[0]).click()
	await flushPromises()
	return request
}

/** Volver, then Importar planilla again on the list the server serves now. */
async function reopenImport(batches) {
	await clickInDialog(BACK)
	await openImport(batches)
}

describe('a late Revisar answer lands only in the page that asked (#72)', () => {
	it('an upload answered after a close and reopen stays out of the new picker', async () => {
		await openImport()
		const request = await heldUpload()
		await reopenImport([APPLIED, STAGED])

		await request.resolve(REVIEW)

		expect(importStep()).toBe(PICKING)
		expect(wrapper.text()).not.toContain('Lote #7 en revisión')
		// The reopened list already read the lote the upload staged.
		expect(batchTitles()).toEqual(['Lote #12', 'Lote #7'])
		expect(batchEntries('Lote #7')).toHaveLength(1)
	})

	it('a refused upload answered after a reopen leaves the new picker with no error', async () => {
		await openImport()
		const request = await heldUpload()
		await reopenImport([APPLIED])

		await request.reject(UPLOAD_REFUSAL)

		expect(importError()).toBe('')
		expect(wrapper.text()).not.toContain(UPLOAD_SENTENCE)
		// isCurrent's own doctrine: the sentence is dropped, the log line stays.
		expect(console.error).toHaveBeenCalledWith('farmacia: could not stage the planilla (422)', expect.anything())
	})

	it('a reopen of a listed lote answered after a close and reopen stays out of the new picker', async () => {
		await openImport([STAGED])
		const request = await heldReopen(7)
		await reopenImport([APPLIED, STAGED])

		await request.resolve(REVIEW)

		expect(importStep()).toBe(PICKING)
		expect(wrapper.text()).not.toContain('Lote #7 en revisión')
	})

	it('the reopened picker is not busy while the old answer is still held', async () => {
		await openImport()
		const request = await heldUpload()
		await reopenImport([APPLIED, STAGED])

		// The stale flight's busy never reaches the new opening's picker.
		expect(importBusy()).toBe(false)

		await request.resolve(REVIEW)
	})

	it('answering the old request leaves the reopened page busy until its own flight answers', async () => {
		await openImport()
		const request = await heldUpload()
		await reopenImport([APPLIED, STAGED])
		const fresh = await heldReopen(7)

		await request.resolve(REVIEW)

		// The new opening's own flight is still in the air.
		expect(importBusy()).toBe(true)

		await fresh.resolve(REVIEW)

		expect(importBusy()).toBe(false)
		expect(importStep()).toBe(REVIEWING)
	})

	it('an apply answered after a reopen leaves the new page busy until its own flight answers', async () => {
		vi.stubGlobal('location', { reload: vi.fn() })
		await openImport()
		const upload = await heldUpload()
		await upload.resolve(APPLIABLE)
		const apply = hold('post')
		await clickInDialog('Aplicar')
		await reopenImport([APPLIED, STAGED])
		const fresh = await heldReopen(7)

		// The apply re-reads the list of runs.
		axios.get.mockResolvedValueOnce({ data: [APPLIED] })
		await apply.resolve({ batch: { ...STAGED, state: 'applied' }, rows: [] })

		expect(importStep()).toBe(PICKING)
		expect(importBusy()).toBe(true)

		await fresh.resolve(REVIEW)

		expect(importBusy()).toBe(false)
		expect(importStep()).toBe(REVIEWING)
		vi.unstubAllGlobals()
	})

	it('a discard answered after a reopen leaves the second review open and busy until its own flight answers', async () => {
		vi.stubGlobal('location', { reload: vi.fn() })
		await openImport()
		await (await heldUpload()).resolve(APPLIABLE)
		const discard = hold('post')
		await clickInDialog('Descartar')
		await reopenImport([APPLIED, STAGED])
		await (await heldReopen(7)).resolve(APPLIABLE)
		const apply = hold('post')
		await clickInDialog('Aplicar')

		// The discard re-reads the list of runs.
		axios.get.mockResolvedValueOnce({ data: [APPLIED] })
		await discard.resolve({})

		expect(importStep()).toBe(REVIEWING)
		expect(importBusy()).toBe(true)

		axios.get.mockResolvedValueOnce({ data: [APPLIED] })
		await apply.resolve({ batch: { ...STAGED, state: 'applied' }, rows: [] })

		// The applied review has no Descartar left: its own answer landed, and the page shows it.
		expect(wrapper.text()).toContain('Lote aplicado.')
		vi.unstubAllGlobals()
	})

	it('an undo answered after a reopen leaves the new page busy until its own flight answers', async () => {
		vi.stubGlobal('location', { reload: vi.fn() })
		await openImport()
		const undo = hold('post')
		await clickInDialog('Deshacer')
		await reopenImport([APPLIED, STAGED])
		await (await heldReopen(7)).resolve(APPLIABLE)
		const discard = hold('post')
		await clickInDialog('Descartar')

		axios.get.mockResolvedValueOnce({ data: [REVERT, APPLIED] })
		await undo.resolve(REVERT)

		expect(importBusy()).toBe(true)

		axios.get.mockResolvedValueOnce({ data: [REVERT, APPLIED] })
		await discard.resolve({})

		expect(importBusy()).toBe(false)
		expect(window.location.reload).not.toHaveBeenCalled()
		vi.unstubAllGlobals()
	})

	it.each(['Aplicar', 'Descartar', 'Deshacer'])('a refused «%s» answered after a reopen leaves the new picker with no error', async (action) => {
		await openImport()
		if (action !== 'Deshacer') {
			await (await heldUpload()).resolve(APPLIABLE)
		}
		const request = hold('post')
		await clickInDialog(action)
		await reopenImport([APPLIED, STAGED])

		await request.reject(UPLOAD_REFUSAL)

		expect(importError()).toBe('')
	})

	it('an upload answered while its page is open lands its review and lists its lote', async () => {
		await openImport()
		const request = await heldUpload()

		await request.resolve(REVIEW)

		expect(importStep()).toBe(REVIEWING)
		expect(wrapper.text()).toContain('Lote #7 en revisión')
		// Its own answer still releases the busy its flight set.
		expect(importBusy()).toBe(false)
		// The upload's own lote joined the top of the list of runs: Descartar goes back to the picker, whose re-read answers nothing.
		axios.post.mockResolvedValueOnce({ data: {} })
		await clickInDialog('Descartar')
		expect(batchTitles()).toEqual(['Lote #7', 'Lote #12'])
	})

	it('a discard answered while its page is open shows its refusal, then closes its review', async () => {
		await openImport()
		await (await heldUpload()).resolve(APPLIABLE)
		const refused = hold('post')
		await clickInDialog('Descartar')
		await refused.reject(UPLOAD_REFUSAL)

		expect(importError()).toBe(UPLOAD_SENTENCE)
		expect(importBusy()).toBe(false)

		axios.post.mockResolvedValueOnce({ data: {} })
		axios.get.mockResolvedValueOnce({ data: [APPLIED] })
		await clickInDialog('Descartar')

		expect(importStep()).toBe(PICKING)
		expect(importBusy()).toBe(false)
	})

	it('a reopen answered while its page is open lands its review', async () => {
		await openImport([STAGED])
		const request = await heldReopen(7)

		await request.resolve(REVIEW)

		expect(importStep()).toBe(REVIEWING)
		expect(wrapper.text()).toContain('Lote #7 en revisión')
	})

	it('a refusal answered while its page is open shows its sentence', async () => {
		await openImport()
		const request = await heldUpload()

		await request.reject(UPLOAD_REFUSAL)

		expect(importError()).toBe(UPLOAD_SENTENCE)
		expect(wrapper.text()).toContain(UPLOAD_SENTENCE)
	})
})

const KEPT = 'farmacia.view'
const PREGNANCY_C = 'Embarazo: C · Riesgo no descartado (1)'
const DEFAULTS = { query: '', category: '', segment: '', channel: '', programa: '', pregnancy: '', breastfeeding: '', renal: '', elderly: '' }
function fails(name) {
	return () => {
		throw new window.DOMException(name, name)
	}
}

/** The banner's dropdown with this label, as a person finds it: by the label above it. */
function dropdownBox(label) {
	return wrapper.findAll('.filter-banner__dropdown').find((box) => box.find('label').text() === label)
}

/** Opens a dropdown as a person does, and returns the options it then offers. */
async function openSelect(select) {
	await select.find('input').trigger('focus')
	await select.find('.vs__selected-options').trigger('mousedown')
	// NcSelect places its open list after a tick; let it, before reading.
	await flushPromises()
	return [...document.querySelectorAll('[role="option"]')]
}

/** An option as a person reads it. */
function optionText(option) {
	return option.textContent.replace(/\s+/g, ' ').trim()
}

/** The texts of the options a dropdown offers; the list is closed again after. */
async function optionsOf(select) {
	const texts = (await openSelect(select)).map(optionText)
	await select.find('input').trigger('blur')
	await flushPromises()
	return texts
}

/** Chooses the option of a dropdown whose text `matches`. */
async function pickFrom(select, matches) {
	const option = (await openSelect(select)).find((candidate) => matches(optionText(candidate)))
	option.click()
	await flushPromises()
}

/** Chooses an option of a banner dropdown, by the option's text. */
async function choose(label, text) {
	await pickFrom(dropdownBox(label), (candidate) => candidate.startsWith(`${text} (`))
}

/** Chooses the option of the dropdown `label` that reads `text`, ignoring the kind some options add after it. */
async function chooseOption(label, text, within = wrapper) {
	await pickFrom(selectNamed(label, within), (option) => option === text || option.startsWith(`${text} `))
}

/** The dropdown a person finds by its label above it, or by the name a screen reader gives it, in the wrapper or within `within`. */
function selectNamed(label, within = wrapper) {
	return within.findAll('.v-select').find((select) => {
		const input = select.find('input')
		const labelled = within.findAll('label').find((candidate) => candidate.attributes('for') === input.attributes('id'))
		return input.attributes('aria-label') === label || labelled?.text() === label
	})
}

/** What a dropdown shows as chosen: its selected text, trimmed. */
function chosenIn(select) {
	return select.find('.vs__selected').text()
}

/** What the person sees: the search field and each dropdown that shows a choice, as «label: choice». */
function view() {
	const chosen = wrapper.findAll('.filter-banner__dropdown')
		.filter((box) => box.find('.filter-banner__selected').exists())
		.map((box) => `${box.find('label').text()}: ${box.find('.filter-banner__selected').text()}`)
	return { query: field('Buscar').element.value, chosen }
}

const NOTHING_CHOSEN = { query: '', chosen: [] }

/** The app mounted over a server that stores `stored` (its state keys) in place of the fixtures' values. */
function mountStoring(stored) {
	const kept = { ...STATE }
	Object.assign(STATE, stored)
	wrapper.unmount()
	wrapper = mount(App)
	Object.assign(STATE, kept)
}

/** The page the focus-reload loads: the app root mounted again. */
async function remount() {
	wrapper.unmount()
	wrapper = mount(App)
	await flushPromises()
}

/** The list's headers, a sort from a title, and which header says it is sorted. */
function headers() {
	return wrapper.findAll('thead th')
}

async function sortBy(title) {
	await headers().find((th) => th.text().startsWith(title)).find('button').trigger('click')
}

function sorted() {
	return headers().filter((th) => th.attributes('aria-sort'))
		.map((th) => `${th.text().replace(/[↑↓]/g, '').trim()} ${th.attributes('aria-sort')}`)
}

/** Alt-tab away and back: the blur/focus pair the app reloads on. */
function returnToWindow() {
	window.dispatchEvent(new window.Event('blur'))
	window.dispatchEvent(new window.Event('focus'))
}

describe('the focus-reload keeps the view (#42)', () => {
	let reload

	beforeEach(() => {
		reload = vi.fn()
		vi.stubGlobal('location', { reload })
		window.sessionStorage.clear()
	})

	afterEach(() => {
		vi.restoreAllMocks()
		vi.unstubAllGlobals()
	})

	it('keeps the filters and search across the focus-reload, once', async () => {
		await choose('Embarazo', 'C · Riesgo no descartado')
		await type({ Buscar: 'amoxi' })
		returnToWindow()
		expect(reload).toHaveBeenCalledTimes(1)

		await remount()
		expect(view()).toEqual({ query: 'amoxi', chosen: [PREGNANCY_C] })
		await remount()
		expect(view()).toEqual(NOTHING_CHOSEN)
	})

	const listShown = () => ({
		sorted: sorted(),
		cards: wrapper.find('table').classes().includes('medication-list__table--cards'),
	})
	const FRESH = { sorted: ['Medicamento ascending'], cards: false }

	it('keeps «Tarjetas» and the sort across the focus-reload, once', async () => {
		await sortBy('Embarazo')
		await sortBy('Embarazo')
		await click('Tarjetas')
		returnToWindow()

		await remount()
		expect(listShown()).toEqual({ sorted: ['Embarazo descending'], cards: true })
		await remount()
		expect(listShown()).toEqual(FRESH)
	})

	it.each([
		['a column that does not sort', { sort: { key: 'renal', direction: 1 } }],
		['a direction that is neither way', { sort: { key: 'ges', direction: 0 } }],
		['a sort that is not an object', { sort: 'ges', cards: 'yes' }],
	])('opens the table by name over %s', async (_, kept) => {
		window.sessionStorage.setItem(KEPT, JSON.stringify({ ...DEFAULTS, ...kept }))
		await remount()
		expect(listShown()).toEqual(FRESH)
	})

	const keep = (value) => () => window.sessionStorage.setItem(KEPT, value)
	it.each([
		['nothing kept', () => {}],
		['accessor throws', () => vi.spyOn(window, 'sessionStorage', 'get').mockImplementation(fails('SecurityError'))],
		['malformed', keep('{')],
		['a view from before the dropdowns', keep('{"lens":"renal","query":"x","showRetired":true}')],
		['a choice that is not a string', keep(JSON.stringify({ ...DEFAULTS, renal: 5 }))],
	])('mounts the defaults and throws nothing: %s', async (_, arrange) => {
		const blocked = arrange()
		await remount()
		expect(view()).toEqual(NOTHING_CHOSEN)
		expect(wrapper.find('.farmacia__state-failed').exists()).toBe(false)
		if (blocked) {
			expect(blocked).toHaveBeenCalled()
			blocked.mockRestore()
		}
		expect(window.sessionStorage.getItem(KEPT)).toBeNull()
	})

	it('keeps the filters on a page that never showed the list', async () => {
		const { medications } = STATE
		STATE.medications = null
		await remount()
		returnToWindow()
		STATE.medications = medications

		expect(wrapper.find('.farmacia__state-failed').exists()).toBe(true)
		expect(JSON.parse(window.sessionStorage.getItem(KEPT))).toEqual(DEFAULTS)
	})

	it('a save that throws still reloads', async () => {
		const full = vi.spyOn(Object.getPrototypeOf(window.sessionStorage), 'setItem').mockImplementation(fails('QuotaExceededError'))
		returnToWindow()
		expect(full).toHaveBeenCalled()
		expect(reload).toHaveBeenCalledTimes(1)
	})

	it.each(['Agregar medicamento', 'Importar planilla', 'Exportar planilla', 'Categorías'])('a guarded focus neither reloads nor keeps a view: %s', async (text) => {
		await (text === 'Categorías' ? menu(text) : click(text))
		returnToWindow()
		expect(reload).not.toHaveBeenCalled()
		expect(window.sessionStorage.getItem(KEPT)).toBeNull()
	})
})

describe('the import reloads keep the view (#94)', () => {
	let reload

	beforeEach(() => {
		reload = vi.fn()
		vi.stubGlobal('location', { reload })
		window.sessionStorage.clear()
		// Nothing queued for a GET answers: the lists can't be read again.
		axios.get.mockImplementation(async () => {
			throw REFUSED
		})
	})

	afterEach(() => {
		vi.restoreAllMocks()
		vi.unstubAllGlobals()
	})

	/** The view each reload below owes the next mount: a filter and a search. */
	async function pickTheView() {
		await choose('Embarazo', 'C · Riesgo no descartado')
		await type({ Buscar: 'amoxi' })
	}

	it('keeps the page open on the applied lote after Aplicar, and never reloads', async () => {
		serve()
		await openImport()
		const upload = await heldUpload()
		await upload.resolve(APPLIABLE)
		axios.post.mockResolvedValueOnce({ data: { batch: { ...STAGED, state: 'applied' }, rows: [] } })

		await clickInDialog('Aplicar')

		expect(wrapper.text()).toContain('Lote aplicado.')
		await clickInDialog(BACK)
		expect(reload).not.toHaveBeenCalled()
	})

	/** Each import reload, driven the way a person drives it: the lists can't be read. */
	const importReloads = [
		['a Deshacer', async () => {
			axios.post.mockResolvedValueOnce({ data: REVERT })
			axios.get.mockResolvedValueOnce({ data: [REVERT, { ...APPLIED, undone: true }] })
			await clickInDialog('Deshacer')
		}],
		['an undo that lands after Volver', async () => {
			const undo = hold('post')
			await clickInDialog('Deshacer')
			await clickInDialog(BACK)
			await undo.resolve(REVERT)
		}],
		['a successful Aplicar', async () => {
			const upload = await heldUpload()
			await upload.resolve(APPLIABLE)
			axios.post.mockResolvedValueOnce({ data: { batch: APPLIED, rows: [] } })
			await clickInDialog('Aplicar')
		}],
		['an Aplicar that lands after Volver', async () => {
			const upload = await heldUpload()
			await upload.resolve(APPLIABLE)
			const apply = hold('post')
			await clickInDialog('Aplicar')
			await clickInDialog(BACK)
			await apply.resolve({ batch: APPLIED, rows: [] })
		}],
	]

	it.each(importReloads)('keeps the filters and search across %s', async (_, drive) => {
		await pickTheView()
		await openImport()
		await drive()

		expect(reload).toHaveBeenCalledTimes(1)
		await remount()
		expect(view()).toEqual({ query: 'amoxi', chosen: [PREGNANCY_C] })
	})

	it.each(importReloads)('still reloads when the storage save throws: %s', async (_, drive) => {
		const full = vi.spyOn(Object.getPrototypeOf(window.sessionStorage), 'setItem').mockImplementation(fails('QuotaExceededError'))
		await pickTheView()
		await openImport()
		await drive()

		expect(full).toHaveBeenCalled()
		expect(reload).toHaveBeenCalledTimes(1)
		await remount()
		expect(view()).toEqual(NOTHING_CHOSEN)
	})

	/** Each import refusal, driven the way a person drives it. */
	const refusedImports = [
		['a refused Deshacer, also after Volver', async () => {
			axios.post.mockRejectedValueOnce(refusal(ALREADY_UNDONE))
			await clickInDialog('Deshacer')
			await clickInDialog(BACK)
		}],
		['a refused Aplicar', async () => {
			const upload = await heldUpload()
			await upload.resolve(APPLIABLE)
			axios.post.mockRejectedValueOnce(REFUSED)
			await clickInDialog('Aplicar')
		}],
	]

	it.each(refusedImports)('%s neither reloads nor keeps a view', async (_, drive) => {
		await pickTheView()
		await openImport()
		await drive()

		expect(reload).not.toHaveBeenCalled()
		expect(window.sessionStorage.getItem(KEPT)).toBeNull()
	})
})

describe('the filter banner (#196)', () => {
	const summary = () => [...wrapper.get('.medication-list__summary').element.children].map((child) => child.textContent.trim()).join(' ')
	const active = () => wrapper.findAll('.filter-banner__dropdown--active').length

	it('lists by the chosen dropdowns, says so in words and clears them', async () => {
		expect(summary()).toBe('2 medicamentos')
		expect(await optionsOf(dropdownBox('Embarazo'))).toEqual([
			'X · Contraindicado (0)',
			'D · Riesgo demostrado (0)',
			'C · Riesgo no descartado (1)',
			'B · Sin riesgo en animales (0)',
			'A · Sin riesgo en estudios (0)',
			'Sin dato (1)',
		])

		await choose('Categoría', 'Otros')
		await choose('Embarazo', 'C · Riesgo no descartado')

		expect(rowNames()).toEqual(['Amoxicilina'])
		expect(summary()).toContain('1 medicamento de 2: Otros + Embarazo: categoría C')
		expect(active()).toBe(2)

		await click('Limpiar filtros')

		expect(rowNames()).toEqual(['Amoxicilina', 'Losartán'])
		expect(active()).toBe(0)
	})

	it('filters by each breastfeeding level and «Sin dato», with counts and the notice (#210)', async () => {
		STATE.medications = [{ ...A, breastfeedingLevelId: 1 }, B]
		wrapper.unmount()
		wrapper = mount(App)
		STATE.medications = [A, B]

		expect(await optionsOf(dropdownBox('Lactancia')))
			.toEqual(['Evitar (0)', 'Precaución (1)', 'Compatible (0)', 'Sin dato (1)'])
		await choose('Lactancia', 'Precaución')
		expect(rowNames()).toEqual(['Amoxicilina'])
		expect(summary()).toContain('1 medicamento de 2: Lactancia: Precaución')

		await click('1 sin dato de lactancia: revísalos aparte')
		expect(rowNames()).toEqual(['Losartán'])
		expect(summary()).toContain('Lactancia: sin dato')
	})

	it('counts the records without data, and lists them on a press', async () => {
		await choose('Embarazo', 'C · Riesgo no descartado')
		await click('1 sin dato de embarazo: revísalos aparte')

		expect(rowNames()).toEqual(['Losartán'])
		expect(summary()).toContain('Embarazo: sin dato')
		expect(wrapper.find('.medication-list__missing').exists()).toBe(false)
	})

	it('keeps a chosen Programa in its dropdown after the last record leaves it', async () => {
		wrapper.unmount()
		window.sessionStorage.setItem(KEPT, JSON.stringify({ ...DEFAULTS, programa: 'Salud mental' }))
		wrapper = mount(App)

		expect(chosenIn(dropdownBox('Programa'))).toBe('Salud mental (0)')
	})

	it('says a chosen Categoría that left its vocabulary, and clears it', async () => {
		wrapper.unmount()
		window.sessionStorage.setItem(KEPT, JSON.stringify({ ...DEFAULTS, category: '99' }))
		wrapper = mount(App)

		expect(summary()).toContain('0 medicamentos de 2: Categoría: ya no existe')
		expect(wrapper.text()).toContain('Nada coincide con lo que buscas')
		expect(wrapper.text()).not.toContain('Todavía no hay medicamentos')

		await click('Limpiar filtros')

		expect(rowNames()).toEqual(['Amoxicilina', 'Losartán'])
	})

	it('says nothing matched when the choices list nothing', async () => {
		await choose('Adulto mayor', 'Riesgo colinérgico')

		expect(wrapper.text()).toContain('Nada coincide con lo que buscas')
	})

	it('shows a retired Medicamento only under a search that matches it, and opens its ficha', async () => {
		expect(wrapper.text()).not.toContain('Clorfenamina')
		await type({ Buscar: 'losar' })
		expect(wrapper.text()).not.toContain('Clorfenamina')

		await type({ Buscar: 'clorfe' })
		expect(wrapper.text()).toContain('Clorfenamina está retirado.')
		expect(rowNames()).toEqual([])
		await click('Ver ficha')

		expect(sidebarName()).toBe('Clorfenamina')
		expect(findButton(wrapper, 'Restaurar')).toBeDefined()
	})

	it('folds the dropdowns behind «Filtros» on a phone, which says how many are chosen', async () => {
		const width = window.innerWidth
		wrapper.unmount()
		window.innerWidth = 400
		wrapper = mount(App, { attachTo: document.body })
		window.innerWidth = width
		const shown = () => dropdownBox('Categoría').isVisible()

		expect(shown()).toBe(false)
		await click('Filtros')
		expect(shown()).toBe(true)
		await choose('Categoría', 'Otros')
		await click('Filtros (1)')
		expect(shown()).toBe(false)
	})
})

// Both vocabularies use id 1, as the real tables can: a list stored under the
// wrong vocabulary would save the wrong ids silently.
const CATEGORIES_BUTTON = 'Categorías'
const ABASTECE_BUTTON = 'Canales de abastece'
const ADDED = { id: 2, slug: 'antibioticos', label: 'Antibióticos' }
const CATEGORIES_AFTER = [...STATE.categories, ADDED]
const ABASTECE_AFTER = [...STATE.abastece, ADDED]
const TAKEN = 'Ya existe una categoría con ese nombre.'
const TAKEN_REFUSAL = refusal(TAKEN)

/** The left menu's «Configuración» entries open either vocabulary. */
async function openVocabulary(entry) {
	await menu(entry)
}

async function closeVocabulary() {
	await click(BACK)
}

/** The words of the open vocabulary page, as its rows show them. */
function vocabularyRows() {
	return wrapper.findAll('.vocabulary-page__name').map((row) => row.text())
}

/** The note card the open vocabulary page shows, or null when it shows none. */
function vocabularyError() {
	const card = wrapper.find('.vocabulary-page .notecard--error')
	return card.exists() ? card.text() : null
}

/** Each vocabulary's rows, read by opening its page. */
async function vocabularies() {
	const rows = {}
	for (const entry of [CATEGORIES_BUTTON, ABASTECE_BUTTON]) {
		await openVocabulary(entry)
		rows[entry] = vocabularyRows()
	}
	return rows
}

const ADD_FIELD = { [CATEGORIES_BUTTON]: 'Nueva categoría', [ABASTECE_BUTTON]: 'Nuevo canal' }

/** Adds a word with the POST held open until the test answers it. */
async function heldWrite(buttonLabel) {
	await openVocabulary(buttonLabel)
	const request = hold('post')
	await type({ [ADD_FIELD[buttonLabel]]: ADDED.label })
	await click('Agregar')
	return request
}

describe('App vocabulary writes (#41)', () => {
	it('a categories answer that lands after leaving the page replaces categories, not abastece', async () => {
		const request = await heldWrite(CATEGORIES_BUTTON)
		await closeVocabulary()

		await request.resolve(CATEGORIES_AFTER)

		expect(axios.post).toHaveBeenCalledWith('/apps/farmacia/categories', { label: 'Antibióticos' })
		expect(await vocabularies()).toEqual({ [CATEGORIES_BUTTON]: ['Otros', 'Antibióticos'], [ABASTECE_BUTTON]: ['CESFAM'] })
	})

	it('an abastece answer that lands in the Categorías page replaces abastece', async () => {
		const request = await heldWrite(ABASTECE_BUTTON)
		await closeVocabulary()
		await openVocabulary(CATEGORIES_BUTTON)

		await request.resolve(ABASTECE_AFTER)

		expect(vocabularyRows()).toEqual(['Otros'])
		expect(await vocabularies()).toEqual({ [CATEGORIES_BUTTON]: ['Otros'], [ABASTECE_BUTTON]: ['CESFAM', 'Antibióticos'] })
	})

	it('a categories refusal does not show in the Abastece page', async () => {
		const request = await heldWrite(CATEGORIES_BUTTON)
		await closeVocabulary()
		await openVocabulary(ABASTECE_BUTTON)

		await request.reject(TAKEN_REFUSAL)

		expect(vocabularyError()).toBeNull()
		expect(document.body.textContent).not.toContain(TAKEN)
		expect(console.error).toHaveBeenCalledWith('farmacia: could not write the vocabulary (422)', expect.anything())
	})

	it('with the page left open, a write replaces its own list and shows its own refusal', async () => {
		const answered = await heldWrite(CATEGORIES_BUTTON)
		await answered.resolve(CATEGORIES_AFTER)

		expect(vocabularyRows()).toEqual(['Otros', 'Antibióticos'])
		expect(field('Nueva categoría').element.value).toBe('')

		const refused = await heldWrite(CATEGORIES_BUTTON)
		await refused.reject(TAKEN_REFUSAL)

		expect(vocabularyError()).toBe(TAKEN)
		expect(await vocabularies()).toEqual({ [CATEGORIES_BUTTON]: ['Otros', 'Antibióticos'], [ABASTECE_BUTTON]: ['CESFAM'] })
	})
})

/** The key a person presses in the open vocabulary's add field. */
async function pressEnterToAdd(label) {
	await field(label).trigger('keyup', { key: 'Enter' })
}

const vocabularyAgregar = () => findButton(wrapper, 'Agregar').element

describe('App vocabulary writes: one at a time (#71)', () => {
	it('a second write while one is pending never leaves, and the one that flew lands', async () => {
		const request = await heldWrite(CATEGORIES_BUTTON)

		await pressEnterToAdd('Nueva categoría')

		// One write at a time: the second create never left, and the page stands down.
		expect(axios.post).toHaveBeenCalledTimes(1)
		expect(vocabularyAgregar().disabled).toBe(true)

		await request.resolve(CATEGORIES_AFTER)

		// The write that flew is the one that lands, and the hold is gone.
		expect(vocabularyRows()).toEqual(['Otros', 'Antibióticos'])
		await type({ 'Nueva categoría': 'Vitaminas' })
		expect(vocabularyAgregar().disabled).toBe(false)

		// A removal asked for before a write flies waits for it: its confirm button is held too.
		await wrapper.find('[aria-label="Quitar «Antibióticos»"]').trigger('click')
		const confirm = () => wrapper.find('.vocabulary-page__confirm + button')
		const next = hold('post')
		await click('Agregar')
		expect(confirm().element.disabled).toBe(true)
		await confirm().trigger('click')
		expect(axios.delete).not.toHaveBeenCalled()
		await next.resolve(CATEGORIES_AFTER)

		const removal = hold('delete')
		await confirm().trigger('click')

		expect(axios.delete).toHaveBeenCalledWith('/apps/farmacia/categories/antibioticos')
		await removal.resolve(STATE.categories)

		expect(vocabularyRows()).toEqual(['Otros'])
	})

	it('a refusal releases the hold: the sentence shows and the next write is sent', async () => {
		const refused = await heldWrite(CATEGORIES_BUTTON)
		await refused.reject(TAKEN_REFUSAL)

		expect(vocabularyError()).toBe(TAKEN)
		expect(vocabularyAgregar().disabled).toBe(false)

		const next = hold('post')
		await click('Agregar')

		expect(axios.post).toHaveBeenCalledTimes(2)
		await next.resolve(CATEGORIES_AFTER)

		expect(vocabularyRows()).toEqual(['Otros', 'Antibióticos'])
	})
})

describe('App vocabulary writes: a late answer after leaving the page (#87)', () => {
	it('a refusal that lands after the same vocabulary is reopened does not show in it', async () => {
		const request = await heldWrite(CATEGORIES_BUTTON)
		await closeVocabulary()
		await openVocabulary(CATEGORIES_BUTTON)

		await request.reject(TAKEN_REFUSAL)

		expect(vocabularyError()).toBeNull()
		expect(document.body.textContent).not.toContain(TAKEN)
		expect(console.error).toHaveBeenCalledWith('farmacia: could not write the vocabulary (422)', expect.anything())
	})

	it('an answer that lands after the same vocabulary is reopened still replaces the list it was sent for', async () => {
		const request = await heldWrite(CATEGORIES_BUTTON)
		await closeVocabulary()
		await openVocabulary(CATEGORIES_BUTTON)

		await request.resolve(CATEGORIES_AFTER)

		expect(vocabularyRows()).toEqual(['Otros', 'Antibióticos'])
		expect(await vocabularies()).toEqual({ [CATEGORIES_BUTTON]: ['Otros', 'Antibióticos'], [ABASTECE_BUTTON]: ['CESFAM'] })
	})
})

describe('the focus-reload waits for a write still in flight after leaving the page (#95)', () => {
	let reload

	beforeEach(() => {
		reload = vi.fn()
		vi.stubGlobal('location', { reload })
		window.sessionStorage.clear()
	})

	afterEach(() => {
		vi.restoreAllMocks()
		vi.unstubAllGlobals()
	})

	it('a vocabulary write still unanswered after leaving the page holds the reload, then replaces its own list', async () => {
		const request = await heldWrite(CATEGORIES_BUTTON)
		await closeVocabulary()

		returnToWindow()
		expect(reload).not.toHaveBeenCalled()

		await request.resolve(CATEGORIES_AFTER)

		await openVocabulary(CATEGORIES_BUTTON)
		expect(vocabularyRows()).toEqual(['Otros', 'Antibióticos'])
		await closeVocabulary()

		// Nothing is in flight any more: the next return reloads, the
		// focus-reload's own doctrine (#42).
		returnToWindow()
		expect(reload).toHaveBeenCalledTimes(1)
	})

	it('an import write still unanswered after leaving the page holds the reload until it is answered', async () => {
		const undo = hold('post')
		await openImport()
		await clickInDialog('Deshacer')
		await clickInDialog(BACK)

		returnToWindow()
		expect(reload).not.toHaveBeenCalled()

		await undo.resolve(REVERT)

		expect(reload).not.toHaveBeenCalled()
		returnToWindow()
		expect(reload).toHaveBeenCalledTimes(1)
	})

	it('two writes still in flight after leaving the page hold the reload until the last one lands', async () => {
		const undo = hold('post')
		await openImport()
		await clickInDialog('Deshacer')
		await clickInDialog(BACK)
		// A second write can still leave: «Volver» ends the import's opening,
		// never its flight. (Two vocabulary writes cannot fly together —
		// writeWord refuses the second while one is pending, #71 — so the
		// overlapping pair the product allows is an import write and a
		// vocabulary write.)
		const word = await heldWrite(CATEGORIES_BUTTON)
		await closeVocabulary()

		returnToWindow()
		expect(reload).not.toHaveBeenCalled()

		// Only the first answer landed: the vocabulary write still flies.
		await undo.resolve(REVERT)
		returnToWindow()
		expect(reload).not.toHaveBeenCalled()

		await word.resolve(CATEGORIES_AFTER)

		await openVocabulary(CATEGORIES_BUTTON)
		expect(vocabularyRows()).toEqual(['Otros', 'Antibióticos'])
		await closeVocabulary()

		returnToWindow()
		expect(reload).toHaveBeenCalledTimes(1)
	})
})

describe('App, for a person who does not edit', () => {
	beforeEach(() => {
		wrapper.unmount()
		STATE.edits = false
		wrapper = mount(App)
	})

	afterEach(() => {
		STATE.edits = true
	})

	it.each([1280, 390])('shows no left menu at %i px', async (screen) => {
		await resize(screen)

		expect(wrapper.find('.app-navigation').exists()).toBe(false)
		expect(findButton(wrapper, 'Menú')).toBeUndefined()
	})

	it('shows no write or export action', () => {
		expect(rowNames()).toEqual(['Amoxicilina', 'Losartán'])
		for (const text of ['Importar planilla', 'Exportar planilla', 'Agregar medicamento']) {
			expect(findButton(wrapper, text)).toBeUndefined()
		}
	})

	it('lists no retired Medicamento, whatever the search', async () => {
		await type({ Buscar: 'clorfe' })

		expect(wrapper.text()).not.toContain('está retirado')
	})

	it.each(['edits', 'breastfeedingLevels'])('shows the failure card when the page does not say %s', (key) => {
		wrapper.unmount()
		const value = STATE[key]
		delete STATE[key]
		wrapper = mount(App)
		STATE[key] = value

		expect(wrapper.text()).toContain('No se pudieron cargar los datos')
	})

	it('asks a reader of an empty list for nothing', () => {
		wrapper.unmount()
		const medications = STATE.medications
		STATE.medications = []
		wrapper = mount(App)
		STATE.medications = medications

		expect(wrapper.text()).toContain('Todavía no hay medicamentos')
		expect(wrapper.text()).not.toContain('agrega')
	})
})

describe('the Medicamentos table (#194)', () => {
	const FULL = {
		id: 7,
		codigo: 'F-007',
		producto: 'Marca',
		farmaco: 'Sertralina',
		mg: '50',
		unit: 'mg',
		presentacion: 'Comprimido',
		categoryId: 1,
		indicacion: 'Depresión',
		dosificacion: '1 al día',
		restricciones: ['Solo con receta'],
		fdaEmbarazo: 'X',
		pregnancyNote: 'Nota ficticia',
		breastfeedingLevelId: 1,
		breastfeedingNote: 'Aviso ficticio',
		ajusteRenal: 'Reducir dosis',
		ges: [34, 85],
		abastece: [1],
		observaciones: 'Comprar en CESFAM',
		riesgoColinergicoAm: true,
		trazador: true,
		retired: false,
	}
	const EMPTY = { id: 8, codigo: 'F-008', producto: 'Aerocámara', categoryId: 1, fdaEmbarazo: null, ges: [], abastece: [], restricciones: [], retired: false }
	const medications = STATE.medications
	const width = window.innerWidth

	function show(viewport = width) {
		wrapper.unmount()
		window.innerWidth = viewport
		STATE.medications = [EMPTY, FULL]
		wrapper = mount(App)
	}

	afterEach(() => {
		STATE.medications = medications
		window.innerWidth = width
		vi.unstubAllGlobals()
	})

	const cells = (row) => wrapper.findAll('tbody tr')[row].findAll('td').map((cell) => cell.text())

	it('shows every field without opening the Medicamento, in one table ordered by name', () => {
		show()

		expect(headers().map((th) => th.text().replace('↑', '').trim()))
			.toEqual(['Medicamento', 'Indicación y dosis', 'Embarazo', 'Lactancia', 'Ajuste renal', 'GES', 'Abastece', 'Comentarios'])
		expect(rowNames()).toEqual(['Aerocámara', 'Sertralina 50 mg'])
		const [name, use, pregnancy, breastfeeding, renal, ges, channels, comments] = cells(1)
		for (const text of ['Comprimido · F-007', 'Riesgo colinérgico', 'Trazador']) {
			expect(name).toContain(text)
		}
		for (const text of ['Depresión', '1 al día', 'Solo con receta']) {
			expect(use).toContain(text)
		}
		expect(wrapper.findAll('tbody tr')[1].findAll('td')[2].find('small').text()).toBe('Nota ficticia')
		expect([pregnancy, breastfeeding, renal, ges, channels, comments]).toEqual(['Categoría XNota ficticia', 'PrecauciónAviso ficticio', 'Reducir dosis', '34, 85', 'CESFAM', 'Comprar en CESFAM'])
		expect(cells(0).slice(2, 5)).toEqual(['Sin dato', 'Sin dato', 'Sin dato'])
		expect(wrapper.findAll('tbody tr')[0].findAll('td')[1].element.children.length).toBe(0)
		expect(cells(0)[0]).not.toContain('Trazador')
		expect(cells(0)[0]).not.toContain('Riesgo colinérgico')
	})

	it('shows a note without a letter under «Sin dato», in the table and the ficha (#209)', async () => {
		STATE.medications = [{ ...EMPTY, pregnancyNote: 'Nota ficticia' }]
		wrapper.unmount()
		wrapper = mount(App)

		expect(cells(0)[2]).toBe('Sin dato Nota ficticia')
		await select('Aerocámara')

		expect(ficha().find('dd').text()).toBe('Sin dato\nNota ficticia')
	})

	it('sorts by Medicamento, Embarazo and GES from their titles, and says which to a screen reader', async () => {
		show()
		expect(sorted()).toEqual(['Medicamento ascending'])

		await sortBy('Medicamento')
		expect(sorted()).toEqual(['Medicamento descending'])
		expect(rowNames()).toEqual(['Sertralina 50 mg', 'Aerocámara'])

		await sortBy('Embarazo')
		expect(sorted()).toEqual(['Embarazo ascending'])
		expect(rowNames()).toEqual(['Sertralina 50 mg', 'Aerocámara'])

		await sortBy('GES')
		expect(sorted()).toEqual(['GES ascending'])
		expect(headers().filter((th) => th.find('button').exists())).toHaveLength(4)
	})

	it('sorts «Lactancia» in the levels\' order, records without data last (#210)', async () => {
		STATE.medications = [
			EMPTY,
			{ ...FULL, id: 10, codigo: 'F-010', farmaco: 'Acido', breastfeedingLevelId: 2 },
			{ ...FULL, id: 11, codigo: 'F-011', farmaco: 'Zinc', breastfeedingLevelId: 3 },
		]
		wrapper.unmount()
		wrapper = mount(App)

		await sortBy('Lactancia')
		expect(rowNames()).toEqual(['Zinc 50 mg', 'Acido 50 mg', 'Aerocámara'])
		await sortBy('Lactancia')
		expect(rowNames()).toEqual(['Acido 50 mg', 'Zinc 50 mg', 'Aerocámara'])
	})

	it('names the level in words and marks each colour apart (#210)', () => {
		const tag = () => wrapper.findAll('tbody tr')[1].findAll('td')[3].find('.medication-list__tag')
		for (const [breastfeedingLevelId, name, mark] of [[3, 'Evitar', 'error'], [1, 'Precaución', 'warning'], [2, 'Compatible', 'success']]) {
			STATE.medications = [EMPTY, { ...FULL, breastfeedingLevelId }]
			wrapper.unmount()
			wrapper = mount(App)

			expect(tag().text()).toBe(name)
			expect(tag().classes()).toContain(`medication-list__tag--${mark}`)
		}

		const levels = STATE.breastfeedingLevels
		STATE.breastfeedingLevels = [{ id: 4, name: 'Nivel ficticio', colour: 'grey' }]
		STATE.medications = [EMPTY, { ...FULL, breastfeedingLevelId: 4 }]
		wrapper.unmount()
		wrapper = mount(App)
		STATE.breastfeedingLevels = levels

		expect(tag().classes()).toEqual(['medication-list__tag'])
	})

	it('reads «Lactancia» and its note in the ficha, «Sin dato» when empty (#210)', async () => {
		show()
		const lactation = () => ficha().findAll('dd')[1].text()

		await select('Sertralina 50 mg')
		expect(lactation()).toBe('Precaución\nAviso ficticio')
		await closeSidebar()
		await select('Aerocámara')
		expect(lactation()).toBe('Sin dato')
	})

	it('shows the same as cards from «Tarjetas», and back with «Tabla»', async () => {
		show()
		const table = () => wrapper.find('table')
		const fields = cells(1)

		await click('Tarjetas')
		expect(table().classes()).toContain('medication-list__table--cards')
		expect(findButton(wrapper, 'Tarjetas').attributes('aria-pressed')).toBe('true')
		expect(cells(1)).toEqual(fields)

		await click('Tabla')
		expect(table().classes()).not.toContain('medication-list__table--cards')
	})

	it.each([[390, true], [600, true], [601, false]])('a %ipx screen shows cards: %s', (viewport, cards) => {
		show(viewport)

		expect(wrapper.find('table').classes().includes('medication-list__table--cards')).toBe(cards)
		expect(findButton(wrapper, 'Tarjetas') === undefined).toBe(cards)
	})

	it('follows a screen that turns into a phone', async () => {
		show(601)
		window.innerWidth = 390
		window.dispatchEvent(new window.Event('resize'))
		await nextTick()

		expect(wrapper.find('table').classes()).toContain('medication-list__table--cards')
	})

	it('shows cards, offering no view, while the list is too narrow for the table (#288)', async () => {
		let resize
		let observed
		const disconnect = vi.fn()
		vi.stubGlobal('ResizeObserver', class {
			constructor(callback) {
				resize = async (width) => {
					callback([{ contentRect: { width } }])
					await nextTick()
				}
			}

			observe(element) {
				observed = element
			}

			disconnect = disconnect
		})
		show(1024)
		const cards = () => wrapper.find('table').classes().includes('medication-list__table--cards')
		expect(observed.classList.contains('medication-list')).toBe(true)

		await resize(440)
		expect(cards()).toBe(true)
		expect([findButton(wrapper, 'Tabla'), findButton(wrapper, 'Tarjetas')]).toEqual([undefined, undefined])

		await resize(441)
		expect(cards()).toBe(false)
		expect(findButton(wrapper, 'Tabla').attributes('aria-pressed')).toBe('true')

		await click('Tarjetas')
		await resize(440)
		await resize(441)
		expect(cards()).toBe(true)

		show(1024)
		expect(disconnect).toHaveBeenCalledOnce()
	})

	it('marks X apart from D and leaves the other categories unmarked', async () => {
		show()
		const tag = () => wrapper.findAll('tbody tr')[1].findAll('td')[2].find('.medication-list__tag').classes()
		expect(tag()).toContain('medication-list__tag--error')

		for (const [fdaEmbarazo, classes] of [['D', ['medication-list__tag', 'medication-list__tag--warning']], ['C', ['medication-list__tag']]]) {
			STATE.medications = [EMPTY, { ...FULL, fdaEmbarazo }]
			wrapper.unmount()
			wrapper = mount(App)
			expect(tag()).toEqual(classes)
		}
	})

	it('finds a Medicamento by its indication, código or Programa from «Buscar»', async () => {
		STATE.medications = [EMPTY, { ...FULL, programa: 'Salud mental' }]
		wrapper.unmount()
		wrapper = mount(App)

		for (const query of ['depresion', 'f-007', 'salud mental']) {
			await type({ Buscar: query })
			expect(rowNames()).toEqual(['Sertralina 50 mg'])
		}
	})

	it('opens the panel from a press anywhere on the row', async () => {
		show()
		await wrapper.findAll('tbody tr')[1].findAll('td')[2].trigger('click')

		expect(sidebarName()).toBe('Sertralina 50 mg')
	})
})

async function edit(producto) {
	await select(producto)
	await click('Editar')
}

/** A new form with its category chosen, the one field a test cannot type. */
async function addMedication() {
	await click('Agregar medicamento')
	await chooseOption('Categoría terapéutica (obligatoria)', STATE.categories[0].label)
}

/** Both presses of Retirar on Amoxicilina, answered. */
async function retireAmoxicilina() {
	await select('Amoxicilina')
	await click('Retirar')
	const request = hold('delete')
	await click('Retirar')
	await request.resolve({ ...A, retired: true })
}

/** The screen a person reads on: Nextcloud's own narrow-screen rule reads this width. */
async function resize(width) {
	Object.defineProperty(document.documentElement, 'clientWidth', { configurable: true, value: width })
	window.dispatchEvent(new window.Event('resize'))
	await nextTick()
}

function ficha() {
	return wrapper.find('.medication-ficha')
}

function fieldError(label) {
	return field(label).element.closest('.input-field').querySelector('.input-field__helper-text-message')?.textContent.trim()
}

describe('the panel opens to read, and one form serves adding and editing (#197)', () => {
	it.each([true, false])('opens a ficha with no control that changes a value, editor: %s', async (edits) => {
		wrapper.unmount()
		STATE.edits = edits
		wrapper = mount(App)
		STATE.edits = true
		await select('Amoxicilina')

		expect(wrapper.find('.app-sidebar form').exists()).toBe(false)
		expect(wrapper.findAll('.app-sidebar input, .app-sidebar textarea')).toHaveLength(0)
		expect(findButton(wrapper, 'Editar') !== undefined).toBe(edits)
		expect(findButton(wrapper, 'Retirar') !== undefined).toBe(edits)
		expect(findButton(wrapper, 'Restaurar')).toBeUndefined()
	})

	it('reads safety first, leaves empty fields out and says «Sin dato» for pregnancy and renal adjustment', async () => {
		await select('Losartán')

		expect(ficha().findAll('h3').map((h) => h.text())).toEqual(['Seguridad', 'Identificación'])
		expect(ficha().findAll('dt').map((dt) => dt.text())).toEqual(['Embarazo', 'Lactancia', 'Ajuste renal', 'Código', 'Categoría'])
		expect(ficha().findAll('dd').map((dd) => dd.text())).toEqual(['Sin dato', 'Sin dato', 'Sin dato', 'F-002', 'Otros'])
	})

	it('holds each label with its own value alone, in every section (#339)', async () => {
		STATE.medications = [{ ...A, breastfeedingLevelId: 1, ajusteRenal: 'Evitar bajo 30 mL/min', dosificacion: '1 cada 8 h', ges: [34] }]
		wrapper.unmount()
		wrapper = mount(App)
		STATE.medications = [A, B]
		await select('Amoxicilina')

		const pairs = ficha().findAll('dt').map(({ element }) => [element.textContent, ...[...element.parentElement.querySelectorAll('dd')].map((dd) => dd.textContent)])
		expect(pairs).toEqual([
			['Embarazo', 'Categoría C'],
			['Lactancia', 'Precaución'],
			['Ajuste renal', 'Evitar bajo 30 mL/min'],
			['Dosificación', '1 cada 8 h'],
			['GES', '34'],
			['Código', 'F-001'],
			['Categoría', 'Otros'],
		])
	})

	it('says when the form was opened, and a refused save keeps what the person wrote (#324)', async () => {
		await edit('Amoxicilina')
		await type({ 'Nota de embarazo': 'Nota ficticia' })
		axios.put.mockRejectedValueOnce(refusal('Este medicamento cambió.'))
		await submit()

		expect(axios.put.mock.calls[0][1].openedAt).toBe(A.updatedAt)
		expect(errorCard()).toBe('Este medicamento cambió.')
		expect(field('Nota de embarazo').element.value).toBe('Nota ficticia')
	})

	it('sends the pregnancy note typed in the form (#209)', async () => {
		await edit('Losartán')
		await type({ 'Nota de embarazo': 'Nota ficticia' })
		await submit()

		expect(axios.put.mock.calls[0][1].pregnancyNote).toBe('Nota ficticia')
	})

	it('offers the breastfeeding levels in order and sends the chosen one with its note (#210)', async () => {
		await edit('Losartán')
		expect(await optionsOf(selectNamed('Lactancia', wrapper.find('.app-sidebar')))).toEqual(['Evitar', 'Precaución', 'Compatible'])

		await chooseOption('Lactancia', 'Precaución', wrapper.find('.app-sidebar'))
		await type({ 'Nota de lactancia': 'Aviso ficticio' })
		await submit()

		expect(axios.put.mock.calls[0][1]).toMatchObject({ breastfeedingLevelId: 1, breastfeedingNote: 'Aviso ficticio' })
	})

	it('shows each missing or wrong value beside its field and focuses the first one', async () => {
		document.body.appendChild(wrapper.element)
		await click('Agregar medicamento')
		await type({ 'Números GES, separados por coma': '80, x' })
		await submit()

		expect(fieldError('Producto (obligatorio)')).toBe('Escribe el producto.')
		expect(fieldError('Código (obligatorio)')).toBe('Escribe el código.')
		expect(wrapper.find('.app-sidebar form').text()).toContain('Elige una categoría.')
		expect(fieldError('Números GES, separados por coma')).toBe('«x» no es un número GES.')
		expect(document.activeElement).toBe(field('Producto (obligatorio)').element)
		expect(axios.post).not.toHaveBeenCalled()
	})

	it.each(['F-002', ' F-003 '])('says beside the field that the código %s is taken, retired records included', async (codigo) => {
		await edit('Amoxicilina')
		await type({ 'Código (obligatorio)': codigo })
		await submit()

		expect(fieldError('Código (obligatorio)')).toBe(`El código «${codigo.trim()}» ya existe.`)
		expect(axios.put).not.toHaveBeenCalled()
	})

	it('sends the GES numbers split at commas and the restricciones split at lines, then reads what was stored', async () => {
		await edit('Amoxicilina')
		await type({
			'Números GES, separados por coma': '34, 85,',
			'Restricciones, una por línea': 'Solo con receta\n\n Uso en urgencia ',
		})
		const request = hold('put')
		await submit()

		expect(axios.put.mock.calls[0][1]).toMatchObject({ ges: ['34', '85'], restricciones: ['Solo con receta', 'Uso en urgencia'] })

		await request.resolve({ ...A, ges: [34], observaciones: 'Guardado así' })

		expect(wrapper.find('.app-sidebar form').exists()).toBe(false)
		expect(ficha().text()).toContain('Guardado así')
		expect(ficha().text()).not.toContain('85')
	})

	it.each([
		['closing the panel', () => closeSidebar(), () => expect(sidebarName()).toBeNull()],
		['opening another record', () => select('Losartán'), () => expect(sidebarName()).toBe('Losartán')],
		['adding one', () => click('Agregar medicamento'), () => expect(sidebarName()).toBe('Agregar medicamento')],
		['Cancelar', () => click('Cancelar'), () => expect(ficha().exists()).toBe(true)],
	])('asks before %s drops unsaved changes', async (_, leave, left) => {
		await edit('Amoxicilina')
		await type({ Concentración: '500' })

		await leave()
		expect(wrapper.text()).toContain('Tienes cambios sin guardar.')
		await submit()
		expect(axios.put).not.toHaveBeenCalled()
		await click('Seguir editando')
		expect(field('Concentración').element.value).toBe('500')
		expect(wrapper.text()).not.toContain('Tienes cambios sin guardar.')

		await leave()
		await click('Descartar cambios')
		left()
		expect(wrapper.text()).not.toContain('Tienes cambios sin guardar.')
	})

	it('closes a new form on Cancelar, for it has no ficha to go back to', async () => {
		await click('Agregar medicamento')
		await click('Cancelar')

		expect(sidebarName()).toBeNull()
	})

	it('names the panel by the active ingredient, the product under it', async () => {
		await edit('Amoxicilina')
		await type({ 'Fármaco (DCI)': 'Amoxicilina', Concentración: '500' })
		await chooseUnit('mg')
		const request = hold('put')
		await submit()
		await request.resolve({ ...A, farmaco: 'Amoxicilina', mg: '500', unit: 'mg' })

		expect(sidebarName()).toBe('Amoxicilina 500 mg')
		expect(wrapper.find('.app-sidebar-header__subname').text()).toBe('Amoxicilina')
		expect(ficha().findAll('dt').map((dt) => dt.text())).not.toContain('Concentración')
	})

	it.each([
		['Retirar', 'delete', async () => {
			await select('Amoxicilina')
			await click('Retirar')
		}],
		['Restaurar', 'post', async () => {
			await openRetired('Clorfenamina')
		}],
	])('keeps the ficha and says why when %s is refused', async (text, verb, open) => {
		await open()
		const request = hold(verb)
		await click(text)
		await request.reject(REFUSED)

		expect(errorCard()).toBe(SENTENCE)
		expect(ficha().exists()).toBe(true)
		expect(wrapper.find('.farmacia__notice').exists()).toBe(false)
	})

	it.each([() => select('Losartán'), () => click('Agregar medicamento')])('drops the notice once something else opens', async (open) => {
		await retireAmoxicilina()

		await open()

		expect(wrapper.find('.farmacia__notice').exists()).toBe(false)
	})

	it('asks nothing when nothing changed', async () => {
		await edit('Amoxicilina')
		await select('Losartán')

		expect(sidebarName()).toBe('Losartán')
		expect(ficha().exists()).toBe(true)
	})

	it('asks the browser to hold the page only while changes are unsaved', async () => {
		const unload = () => {
			const event = new Event('beforeunload', { cancelable: true })
			window.dispatchEvent(event)
			return event.defaultPrevented
		}
		await edit('Amoxicilina')
		expect(unload()).toBe(false)
		await type({ Concentración: '500' })
		expect(unload()).toBe(true)
	})

	it('retires on the second press, and «Deshacer» in the notice brings it back', async () => {
		await select('Amoxicilina')
		await click('Retirar')
		expect(axios.delete).not.toHaveBeenCalled()
		const retire = hold('delete')
		await click('Retirar')
		await retire.resolve({ ...A, retired: true })

		expect(sidebarName()).toBeNull()
		expect(rowNames()).not.toContain('Amoxicilina')
		expect(wrapper.find('.farmacia__notice').text()).toContain('Amoxicilina se retiró.')

		const restore = hold('post')
		await click('Deshacer')
		await restore.resolve(A)

		expect(axios.post.mock.calls[0][0]).toBe('/apps/farmacia/medications/1/restore')
		expect(rowNames()).toContain('Amoxicilina')
		expect(wrapper.find('.farmacia__notice').exists()).toBe(false)
	})

	// jsdom has no layout, so this reads which box the notice is laid out against.
	it('places the retire notice against the content area, not the whole window', async () => {
		wrapper.unmount()
		wrapper = mount(App, { attachTo: document.body })
		await retireAmoxicilina()

		let box = wrapper.find('.farmacia__notice').element.parentElement
		while (box && !['relative', 'absolute', 'fixed', 'sticky'].includes(getComputedStyle(box).position)) {
			box = box.parentElement
		}

		expect(box?.tagName).toBe('MAIN')
	})

	it('keeps the notice and says why when «Deshacer» is refused', async () => {
		await retireAmoxicilina()
		const restore = hold('post')
		await click('Deshacer')
		await restore.reject(REFUSED)

		expect(wrapper.find('.farmacia__notice').text()).toContain(SENTENCE)
		expect(findButton(wrapper, 'Deshacer').exists()).toBe(true)
	})

	it.each([['Excel', 'xlsx'], ['CSV', 'csv']])('downloads the planilla as %s by a link, so a changed form is not held', async (label, format) => {
		const clicked = []
		const anchorClick = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function() {
			clicked.push(this)
		})
		await edit('Amoxicilina')
		await type({ Concentración: '500' })
		await click('Exportar planilla')
		expect(document.body.textContent).toContain(`Descarga los ${STATE.medications.length} medicamentos activos con todas sus columnas.`)
		expect(document.body.textContent).toContain('Los retirados no van.')
		await clickInDialog(label)

		expect(clicked).toHaveLength(1)
		expect(clicked[0].hasAttribute('download')).toBe(true)
		expect(clicked[0].getAttribute('href')).toBe(`/apps/farmacia/export?format=${format}`)
		expect(typed({ Concentración: '500' })).toEqual({ Concentración: '500' })
		anchorClick.mockRestore()
	})

	it('closes the retire notice on «Cerrar» and restores nothing', async () => {
		await retireAmoxicilina()
		await click('Cerrar')

		expect(wrapper.find('.farmacia__notice').exists()).toBe(false)
		expect(axios.post).not.toHaveBeenCalled()
		expect(rowNames()).not.toContain('Amoxicilina')
	})
})

describe('the left menu is the editors\' workplace (#198)', () => {
	beforeEach(async () => {
		wrapper.unmount()
		document.body.innerHTML = '<div id="skip-actions"></div>'
		wrapper = mount(App, { attachTo: document.body })
		await resize(1280)
	})

	afterEach(async () => {
		await resize(0)
	})

	const nav = () => wrapper.find('.app-navigation nav')
	const isOpen = () => nav().attributes('aria-hidden') === 'false'
	const entries = () => wrapper.findAll('.app-navigation li').map((entry) => entry.text().replace(/\s+/g, ' '))
	const uses = () => wrapper.findAll('.vocabulary-page__row').map((row) => ({
		word: row.find('.vocabulary-page__name').text(),
		uses: row.find('.vocabulary-page__uses').text(),
		removable: row.find('[aria-label^="Quitar"]').attributes('disabled') === undefined,
	}))

	it('offers the list, the three actions and the Configuración pages with their counts', () => {
		expect(entries()).toEqual(['Medicamentos2', 'Agregar medicamento', 'Importar planilla', 'Exportar planilla', 'Configuración', 'Trazadores0', 'Categorías1', 'Niveles de lactancia3', 'Canales de abastece1'])
		for (const text of ['Agregar medicamento', 'Importar planilla', 'Exportar planilla']) {
			expect(findButton(wrapper, text).find('svg').exists(), text).toBe(true)
		}
		expect(findButton(wrapper, 'Agregar medicamento').classes()).toContain('button-vue--primary')
		expect(findButton(wrapper, 'Menú')).toBeUndefined()
	})

	it('says how many Medicamentos use each word, retired ones included, and offers to remove only an unused one', async () => {
		await menu('Categorías')
		expect(uses()).toEqual([{ word: 'Otros', uses: '3 medicamentos', removable: false }])
		expect(wrapper.find('table').isVisible()).toBe(false)

		await menu('Canales de abastece')
		expect(uses()).toEqual([{ word: 'CESFAM', uses: '0 medicamentos', removable: true }])

		await click('← Volver a medicamentos')
		expect(wrapper.find('table').isVisible()).toBe(true)
	})

	it('counts the Medicamentos of a canal de abastece and keeps a used one', async () => {
		wrapper.unmount()
		const medications = STATE.medications
		STATE.medications = [{ ...A, abastece: [1] }]
		wrapper = mount(App, { attachTo: document.body })
		STATE.medications = medications

		await menu('Canales de abastece')
		expect(uses()).toEqual([{ word: 'CESFAM', uses: '1 medicamento', removable: false }])
	})

	it('shows a refusal of the server on the page it came from', async () => {
		await menu('Canales de abastece')
		const request = hold('delete')
		await wrapper.find('[aria-label="Quitar «CESFAM»"]').trigger('click')
		await click('Quitar')
		await request.reject(TAKEN_REFUSAL)

		expect(wrapper.find('.vocabulary-page .notecard--error').text()).toBe(TAKEN)
	})

	it.each(['Medicamentos', 'Categorías'])('asks before «%s» leaves a changed form', async (entry) => {
		await edit('Amoxicilina')
		await type({ 'Producto (obligatorio)': 'Amoxi' })
		await menu(entry)

		expect(sidebarName()).toBe('Editar Amoxi')
		await click('Descartar cambios')
		expect(sidebarName()).toBeNull()
		expect(wrapper.find('.vocabulary-page').exists()).toBe(entry === 'Categorías')
	})

	it('goes back to the list for «Agregar medicamento»', async () => {
		await menu('Categorías')
		await click('Agregar medicamento')

		expect(wrapper.find('.vocabulary-page').exists()).toBe(false)
		expect(sidebarName()).toBe('Agregar medicamento')
	})

	it.each([
		['choosing a page', () => menu('Categorías')],
		['choosing an action', () => click('Exportar planilla')],
		['pressing outside', async () => {
			document.body.dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true }))
			await nextTick()
		}],
		// From «Menú» itself: the focus need not be inside the menu.
		['Escape', () => findButton(wrapper, 'Menú').trigger('keydown', { key: 'Escape' })],
	])('on a narrow screen «Menú» opens it and %s closes it', async (_, close) => {
		await resize(390)
		expect(isOpen()).toBe(false)
		await click('Menú')
		expect(isOpen()).toBe(true)

		await close()
		await flushPromises()

		expect(isOpen()).toBe(false)
	})
})

describe('«Sin disponibilidad» is one button in the ficha (#200)', () => {
	const URL = '/apps/farmacia/medications/1/unavailable'

	function row(name) {
		return wrapper.findAll('tbody tr').find((line) => line.text().includes(name)).text()
	}

	it('marks and unmarks, with the date in the ficha and the mark in the row', async () => {
		process.env.TZ = 'America/Santiago'
		await select('Amoxicilina')
		const mark = hold('post')
		await click('Marcar sin disponibilidad')
		// The server stamps UTC: 01:00 on the 21st is still the 20th in Chile.
		await mark.resolve({ ...A, unavailableSince: '2026-12-21 01:00:00' })

		expect(axios.post.mock.calls[0][0]).toBe(URL)
		expect(wrapper.find('.medication-ficha .notecard--warning').text()).toBe('Sin disponibilidad desde el 20-12-2026')
		expect(row('Amoxicilina')).toContain('Sin disponibilidad')
		expect(row('Losartán')).not.toContain('Sin disponibilidad')

		const unmark = hold('delete')
		await click('Marcar disponible')
		await unmark.resolve({ ...A, unavailableSince: null })

		expect(axios.delete.mock.calls[0][0]).toBe(URL)
		expect(wrapper.find('.medication-ficha').text()).not.toContain('Sin disponibilidad desde')
		expect(row('Amoxicilina')).not.toContain('Sin disponibilidad')
		expect(findButton(wrapper, 'Marcar sin disponibilidad').exists()).toBe(true)
	})

	it('says why when the mark is refused, and leaves the record unmarked', async () => {
		await select('Amoxicilina')
		const mark = hold('post')
		await click('Marcar sin disponibilidad')
		await mark.reject(REFUSED)

		expect(errorCard()).toContain(SENTENCE)
		expect(row('Amoxicilina')).not.toContain('Sin disponibilidad')
	})
})

describe('the Trazadores page keeps the list the pharmacy follows (#201)', () => {
	const medications = STATE.medications

	beforeEach(() => {
		wrapper.unmount()
		STATE.medications = [{ ...A, presentacion: 'Cápsula' }, { ...B, trazador: true }]
		wrapper = mount(App)
	})

	afterEach(() => {
		STATE.medications = medications
		STATE.edits = true
	})

	const listed = () => wrapper.findAll('.trazadores-page__name').map((name) => name.text())
	const selector = () => selectNamed('Medicamento para agregar como trazador')
	const options = () => optionsOf(selector())
	const counter = () => wrapper.findAll('.app-navigation-entry-wrapper')
		.find((entry) => entry.find('a').text() === 'Trazadores').find('.app-navigation-entry__counter-wrapper').text()
	const filterOption = async () => (await optionsOf(dropdownBox('Seguimiento'))).find((option) => option.startsWith('Trazadores'))

	const pick = (name) => pickFrom(selector(), (option) => option.startsWith(name))

	it('adds one to the list, the filter\'s count and the ficha, sending only the mark', async () => {
		await menu('Trazadores')
		expect(listed()).toEqual(['Losartán'])
		expect(await options()).toEqual(['Amoxicilina · F-001 · Cápsula'])
		expect(findButton(wrapper, 'Agregar').element.disabled).toBe(true)

		await pick('Amoxicilina')
		const request = hold('put')
		await click('Agregar')
		expect(findButton(wrapper, 'Quitar').element.disabled).toBe(true)
		await request.resolve({ ...A, trazador: true })

		expect(axios.put.mock.calls).toEqual([['/apps/farmacia/medications/1', { trazador: true }]])
		expect(listed()).toEqual(['Amoxicilina', 'Losartán'])
		expect(await options()).toEqual([])
		expect(selector().find('.vs__selected').exists()).toBe(false)
		expect(counter()).toBe('2')

		await menu('Medicamentos')
		expect(await filterOption()).toBe('Trazadores (2)')
		await select('Amoxicilina')
		expect(ficha().text()).toMatch(/Trazador\s*Sí/)
	})

	it('«Quitar» takes one off the list, the filter\'s count and the ficha', async () => {
		await menu('Trazadores')
		const request = hold('put')
		await click('Quitar')
		await request.resolve({ ...B, trazador: false })

		expect(axios.put.mock.calls).toEqual([['/apps/farmacia/medications/2', { trazador: false }]])
		expect(listed()).toEqual([])
		expect(wrapper.find('.trazadores-page').text()).toContain('Todavía no hay trazadores.')
		expect(counter()).toBe('0')

		await menu('Medicamentos')
		expect(await filterOption()).toBe('Trazadores (0)')
		await select('Losartán')
		expect(ficha().text()).not.toContain('Trazador')
	})

	it('says why a change is refused, keeps the list and the choice, and forgets it on the next visit', async () => {
		await menu('Trazadores')
		await pick('Amoxicilina')
		const request = hold('put')
		await click('Agregar')
		await request.reject(REFUSED)

		expect(wrapper.find('.trazadores-page .notecard--error').text()).toBe(SENTENCE)
		expect(listed()).toEqual(['Losartán'])
		expect(chosenIn(selector())).toBe('Amoxicilina · F-001 · Cápsula')

		await menu('Medicamentos')
		await menu('Trazadores')
		expect(wrapper.find('.trazadores-page .notecard--error').exists()).toBe(false)
	})

	it('holds «← Volver a medicamentos» while a write is in flight, so a refusal is read', async () => {
		await menu('Trazadores')
		const request = hold('put')
		await click('Quitar')
		await click('← Volver a medicamentos')
		await request.reject(REFUSED)

		expect(wrapper.find('.trazadores-page .notecard--error').text()).toBe(SENTENCE)
	})

	it('offers «Administrar trazadores» beside the count only under the Trazadores filter', async () => {
		expect(findButton(wrapper, 'Administrar trazadores')).toBeUndefined()
		await choose('Seguimiento', 'Trazadores')
		await click('Administrar trazadores')

		expect(listed()).toEqual(['Losartán'])

		await click('← Volver a medicamentos')
		expect(wrapper.find('.trazadores-page').exists()).toBe(false)
		expect(rowNames()).toEqual(['Losartán'])
	})

	it('offers no «Administrar trazadores» to someone who does not edit', async () => {
		wrapper.unmount()
		STATE.edits = false
		wrapper = mount(App)
		await choose('Seguimiento', 'Trazadores')

		expect(rowNames()).toEqual(['Losartán'])
		expect(findButton(wrapper, 'Administrar trazadores')).toBeUndefined()
	})
})

describe('every concentración carries its unit (#202)', () => {
	const WITH = { id: 7, codigo: 'F-007', producto: 'Marca', farmaco: 'Sertralina', mg: '50', unit: 'mg/parche', categoryId: 1, retired: false }
	const LEGACY = { id: 8, codigo: 'F-008', producto: 'Otra', farmaco: 'Losartán', mg: '100', unit: null, categoryId: 1, retired: false }
	const BRAND = { id: 9, codigo: 'F-009', producto: 'Jarabe', mg: '5', unit: null, categoryId: 1, retired: false }
	const medications = STATE.medications

	beforeEach(() => {
		wrapper.unmount()
		STATE.medications = [WITH, LEGACY, BRAND]
		wrapper = mount(App)
		STATE.medications = medications
	})

	const unitSelect = () => selectNamed('Unidad')

	/** Types in «Unidad» as a person does, with its list open. */
	async function search(text) {
		await unitSelect().find('.vs__selected-options').trigger('mousedown')
		await unitSelect().find('input').setValue(text)
		// NcSelect places its open list after a tick; let it, before closing.
		await flushPromises()
	}

	async function leaveUnit() {
		await unitSelect().find('input').trigger('blur')
		await flushPromises()
	}

	it('reads the unit, or «falta la unidad», in the table, the cards, the ficha and the panel title', async () => {
		expect(rowNames()).toEqual(['Jarabe', 'Losartán 100 (falta la unidad)', 'Sertralina 50 mg/parche'])
		await click('Tarjetas')
		expect(rowNames()).toContain('Losartán 100 (falta la unidad)')

		await select('Sertralina 50 mg/parche')
		expect(sidebarName()).toBe('Sertralina 50 mg/parche')

		await select('Jarabe')
		expect(ficha().findAll('dt').map((dt) => dt.text())).toContain('Concentración')
		expect(ficha().findAll('dd').map((dd) => dd.text())).toContain('5 (falta la unidad)')
	})

	it('offers the units, the ones only the records use last, each with its kind', async () => {
		await edit('Losartán 100 (falta la unidad)')

		const options = await optionsOf(unitSelect())
		expect(options[0]).toMatch(/^mg /)
		expect(options.at(-1)).toMatch(/^mg\/parche /)
		await search('mm')
		expect([...document.querySelectorAll('[role="option"]')].map((option) => option.textContent.replace(/\s+/g, ' ').trim()))
			.toContain('mmol Actividad')
		await leaveUnit()
	})

	it('does not save a value without a unit, then saves the unit an editor types', async () => {
		await edit('Losartán 100 (falta la unidad)')
		await submit()
		expect(wrapper.find('.app-sidebar form').text()).toContain('Elige la unidad.')
		expect(axios.put).not.toHaveBeenCalled()

		await search('mg/sobre')
		await unitSelect().find('input').trigger('keydown', { key: 'Enter', keyCode: 13 })
		await leaveUnit()
		const request = hold('put')
		await submit()

		expect(axios.put.mock.calls[0][1]).toMatchObject({ mg: '100', unit: 'mg/sobre' })
		await request.resolve({ ...LEGACY, unit: 'mg/sobre' })
		expect(sidebarName()).toBe('Losartán 100 mg/sobre')
	})

	it.each([
		['a unit without a value', '', 'mg', 'Escribe la concentración o borra la unidad.'],
		['a lone U', '10', 'U', 'Escribe «UI»: una «U» sola se puede leer como un cero.'],
	])('refuses %s and says what is wrong', async (_, concentration, unit, sentence) => {
		await edit('Sertralina 50 mg/parche')
		await type({ Concentración: concentration })
		await chooseUnit(unit)
		await submit()

		expect(wrapper.find('.app-sidebar form').text()).toContain(sentence)
		expect(axios.put).not.toHaveBeenCalled()
	})

	it('saves a Medicamento with neither a value nor a unit', async () => {
		await edit('Sertralina 50 mg/parche')
		await type({ Concentración: '' })
		await chooseUnit(null)
		await submit()

		expect(axios.put.mock.calls[0][1]).toMatchObject({ mg: '', unit: '' })
	})
})

/** Picks a unit in a unit selector, the form's «Unidad» by default; null clears it. */
async function chooseUnit(unit, label = 'Unidad') {
	const units = selectNamed(label)
	if (unit === null) {
		await units.find('.vs__clear').trigger('click')
		return
	}
	// A unit the list does not offer is typed, and Enter takes it as the select's own tag.
	if (!(await optionsOf(units)).some((option) => option.startsWith(`${unit} `))) {
		await units.find('input').setValue(unit)
		await units.find('input').trigger('keydown', { key: 'Enter', keyCode: 13 })
		await flushPromises()
		return
	}
	await chooseOption(label, unit)
}

describe('«Falta la unidad» lists what to complete (#204)', () => {
	const ONE = { id: 7, codigo: 'F-007', producto: 'Otra', farmaco: 'Losartán', mg: '100', unit: null, presentacion: 'Comprimido', categoryId: 1, retired: false }
	const TWO = { id: 8, codigo: 'F-008', producto: 'Jarabe', mg: '5', unit: null, categoryId: 1, retired: false }
	const THREE = { id: 9, codigo: 'F-009', producto: 'Gotas', mg: '2', unit: null, categoryId: 1, retired: false }
	const COMPLETE = { id: 10, codigo: 'F-010', producto: 'Completa', mg: '50', unit: 'mg', categoryId: 1, retired: false }
	const RETIRED = { id: 11, codigo: 'F-011', producto: 'Antigua', mg: '1', unit: null, categoryId: 1, retired: true }
	const { medications, retired } = STATE

	function open(rows) {
		wrapper.unmount()
		STATE.medications = rows
		STATE.retired = [RETIRED]
		wrapper = mount(App)
		STATE.medications = medications
		STATE.retired = retired
	}

	const listed = () => wrapper.findAll('.unidad-page__name').map((name) => name.text())
	const entry = () => wrapper.findAll('.app-navigation li').map((li) => li.text().replace(/\s+/g, ' '))
		.find((text) => text.startsWith('Falta la unidad'))
	const assign = (name, unit) => chooseUnit(unit, `Unidad de ${name}`)

	async function tick(name) {
		await wrapper.findAll('.unidad-page__row').find((row) => row.text().includes(name)).find('input[type="checkbox"]').setValue(true)
	}

	it('is offered only while an active Medicamento has a value without its unit', async () => {
		open([COMPLETE])
		expect(entry()).toBeUndefined()
		expect(wrapper.find('.app-navigation').text()).not.toContain('Por completar')

		open([ONE, TWO, COMPLETE])
		expect(wrapper.find('.app-navigation').text()).toContain('Por completar')
		expect(entry()).toBe('Falta la unidad2')
		await menu('Falta la unidad')
		expect(listed()).toEqual(['Jarabe 5', 'Losartán 100'])
	})

	it('completes one row, which leaves the list, and the entry goes at zero', async () => {
		open([ONE, TWO])
		await menu('Falta la unidad')

		const first = hold('put')
		await assign('Losartán 100', 'mg')
		expect(axios.put.mock.calls[0]).toEqual(['/apps/farmacia/medications/7', { unit: 'mg' }])
		await first.resolve({ ...ONE, unit: 'mg' })
		expect(listed()).toEqual(['Jarabe 5'])
		expect(entry()).toBe('Falta la unidad1')

		const second = hold('put')
		await assign('Jarabe 5', 'mL')
		await second.resolve({ ...TWO, unit: 'mL' })
		expect(listed()).toEqual([])
		expect(entry()).toBeUndefined()
		expect(wrapper.find('.unidad-page').text()).toContain('Todos los medicamentos tienen su unidad.')
	})

	it('assigns one unit to every ticked row, and says which could not be saved', async () => {
		open([ONE, TWO, THREE])
		await menu('Falta la unidad')
		expect(findButton(wrapper, 'Asignar a los marcados').element.disabled).toBe(true)

		await tick('Jarabe')
		await tick('Losartán')
		expect(findButton(wrapper, 'Asignar a los marcados').element.disabled).toBe(true)
		await assign('Gotas 2', null)
		expect(axios.put).not.toHaveBeenCalled()
		await chooseUnit('mg', 'Unidad para los marcados')
		const first = hold('put')
		const second = hold('put')
		await click('Asignar a los marcados')
		expect(findButton(wrapper, 'Asignar a los marcados').element.disabled).toBe(true)
		// A second choice while the writes fly sends nothing and reports nothing.
		await assign('Gotas 2', 'g')
		await first.resolve({ ...TWO, unit: 'mg' })
		await second.reject(refusal('El registro está retirado.'))

		expect(axios.put.mock.calls).toEqual([
			['/apps/farmacia/medications/8', { unit: 'mg' }],
			['/apps/farmacia/medications/7', { unit: 'mg' }],
		])
		expect(wrapper.find('.unidad-page .notecard--error').text()).toBe('No se guardó: «Losartán 100» (F-007): El registro está retirado.')
		expect(listed()).toEqual(['Gotas 2', 'Losartán 100'])
		expect(entry()).toBe('Falta la unidad2')
	})
})

describe('Presentación suggests the pharmaceutical forms (#205)', () => {
	const suggestions = () => [...field('Presentación').element.list?.options ?? []].map((o) => [o.value, o.label])
	const values = () => suggestions().map(([value]) => value)

	it('offers each form once, under its route, and then the ones only the records use', async () => {
		await edit('Amoxicilina')
		await type({ Presentación: 'comprimido recubierto' })
		const request = hold('put')
		await submit()
		await request.resolve({ ...A, presentacion: 'comprimido recubierto' })
		await edit('Losartán')

		expect(suggestions()).toContainEqual(['Comprimido recubierto', 'Comprimido recubierto · Sólida oral'])
		expect(suggestions()).toContainEqual(['Jarabe', 'Jarabe · Líquida oral'])
		expect(suggestions()).toContainEqual(['Anillo vaginal', 'Anillo vaginal · Mucosa, rectal y vaginal'])
		expect(values()).not.toContain('comprimido recubierto')
		expect(new Set(values()).size).toBe(values().length)
	})

	it('saves a form that is not on the list and suggests it the next time', async () => {
		await edit('Amoxicilina')
		await type({ Presentación: 'Tira reactiva' })
		const request = hold('put')
		await submit()
		expect(axios.put.mock.calls[0][1].presentacion).toBe('Tira reactiva')
		await request.resolve({ ...A, presentacion: 'Tira reactiva' })
		await edit('Losartán')

		expect(suggestions()).toContainEqual(['Tira reactiva', 'Tira reactiva · En uso'])
	})

	it.each(['Tableta', 'gragea recubierta', 'PASTILLAS'])('points «%s» to «comprimido» and still saves it', async (text) => {
		await edit('Amoxicilina')
		await type({ Presentación: text })

		expect(wrapper.find('form').text()).toContain('El ISP usa «comprimido».')
		const request = hold('put')
		await submit()
		expect(axios.put.mock.calls[0][1].presentacion).toBe(text)
		await request.resolve({ ...A, presentacion: text })
	})

	it('says nothing about «comprimido» for any other form', async () => {
		await edit('Amoxicilina')
		await type({ Presentación: 'Comprimido' })

		expect(wrapper.find('form').text()).not.toContain('El ISP usa')
	})
})

describe('the form warns when the same Medicamento already exists (#206)', () => {
	const TWIN = { id: 7, codigo: 'F-007', producto: 'Marca', farmaco: 'Ácido acetilsalicílico', mg: '100', unit: 'mg', presentacion: 'Comprimido', categoryId: 1, retired: false }
	// No active ingredient, concentración or presentación: a blank form reads the same.
	const BARE = { id: 8, codigo: 'F-008', producto: 'Aerocámara', categoryId: 1, retired: false }
	const RETIRED = { ...TWIN, id: 9, codigo: 'F-009', farmaco: 'Losartán', retired: true }
	const { medications, retired } = STATE

	beforeEach(() => {
		wrapper.unmount()
		Object.assign(STATE, { medications: [TWIN, BARE], retired: [RETIRED] })
		wrapper = mount(App)
		Object.assign(STATE, { medications, retired })
	})

	function warning() {
		const card = wrapper.find('.app-sidebar form .notecard--warning')
		return card.exists() ? card.text() : null
	}

	/** Types what TWIN has, with other accents and case. */
	async function typeTwin() {
		await type({ 'Fármaco (DCI)': 'ACIDO acetilsalicilico', Concentración: '100', Presentación: 'comprimido' })
		await chooseUnit('mg')
	}

	const SAME = 'Ya existe uno igual: Ácido acetilsalicílico 100 mg, comprimido, código F-007. Puedes guardarlo si es otro producto.'

	it('appears and goes as the four fields change', async () => {
		await addMedication()
		await typeTwin()
		expect(warning()).toBe(SAME)

		for (const [label, other] of [['Fármaco (DCI)', 'Paracetamol'], ['Concentración', '500'], ['Presentación', 'Jarabe']]) {
			await type({ [label]: other })
			expect(warning(), label).toBeNull()
			await typeTwin()
			expect(warning(), label).toBe(SAME)
		}

		await chooseUnit('g')
		expect(warning()).toBeNull()
	})

	it('saves with the warning on screen', async () => {
		await addMedication()
		await typeTwin()
		await type({ 'Producto (obligatorio)': 'Otra marca', 'Código (obligatorio)': 'F-010' })
		const request = hold('post')
		await submit()

		expect(warning()).toBe(SAME)
		expect(axios.post.mock.calls[0][1]).toMatchObject({ codigo: 'F-010', mg: '100', unit: 'mg' })
		await request.resolve({ ...TWIN, id: 10, codigo: 'F-010' })
		expect(sidebarName()).toBe('Ácido acetilsalicílico 100 mg')
	})

	it('names a Medicamento that has no presentación without one', async () => {
		await addMedication()
		await type({ 'Fármaco (DCI)': 'Losartán', Concentración: '50' })
		await chooseUnit('mg')
		const request = hold('post')
		await type({ 'Producto (obligatorio)': 'Cozaar', 'Código (obligatorio)': 'F-010' })
		await submit()
		await request.resolve({ id: 10, codigo: 'F-010', producto: 'Cozaar', farmaco: 'Losartán', mg: '50', unit: 'mg', presentacion: null, categoryId: 1, retired: false })
		await addMedication()
		await type({ 'Fármaco (DCI)': 'losartan', Concentración: '50' })
		await chooseUnit('mg')

		expect(warning()).toBe('Ya existe uno igual: Losartán 50 mg, código F-010. Puedes guardarlo si es otro producto.')
	})

	it('does not warn without an active ingredient', async () => {
		await addMedication()

		expect(warning()).toBeNull()
	})

	it('does not warn a record about itself', async () => {
		await edit('Ácido acetilsalicílico 100 mg')

		expect(warning()).toBeNull()
	})

	it('does not count a retired Medicamento', async () => {
		await addMedication()
		await type({ 'Fármaco (DCI)': 'Losartán', Concentración: '100', Presentación: 'Comprimido' })
		await chooseUnit('mg')

		expect(warning()).toBeNull()
	})
})

describe('App Niveles de lactancia (#212)', () => {
	const LEVELS_BUTTON = 'Niveles de lactancia'
	const AFTER = [{ id: 9, name: 'Nivel ficticio', colour: 'grey' }, ...STATE.breastfeedingLevels]
	// A removal's answer no longer holds the removed level, so its row leaves the page.
	const AFTER_REMOVAL = AFTER.filter((level) => level.name !== 'Precaución')
	const RENAMED = 'Nivel ficticio'
	const rowControl = (name) => wrapper.find(`.vocabulary-page [aria-label="${name}"]`)
	const press = (name) => rowControl(name).trigger('click')
	const confirmRemoval = (name) => press(`Quitar «${name}»`).then(() => wrapper.find('.vocabulary-page__confirm + button').trigger('click'))

	it('the menu opens the levels in order, counting the Medicamentos of each', async () => {
		const { medications } = STATE
		STATE.medications = [{ ...A, breastfeedingLevelId: 1 }, B]
		wrapper.unmount()
		wrapper = mount(App)
		STATE.medications = medications
		await openVocabulary(LEVELS_BUTTON)

		expect(vocabularyRows()).toEqual(['Evitar', 'Precaución', 'Compatible'])
		expect(wrapper.findAll('.vocabulary-page__uses').map((uses) => uses.text())).toEqual(['0 medicamentos', '1 medicamento', '0 medicamentos'])
		expect(wrapper.find('.vocabulary-page').text()).toContain('El embarazo usa las categorías FDA (A, B, C, D y X). Esa clasificación es fija.')
	})

	it.each([
		['create', 'post', async () => {
			await type({ 'Nuevo nivel': RENAMED })
			await click('Agregar')
		}, ['/apps/farmacia/levels', { label: RENAMED }]],
		['rename', 'put', async () => {
			await press('Renombrar «Precaución»')
			await type({ 'Nuevo nombre del nivel': RENAMED })
			await click('Guardar')
		}, ['/apps/farmacia/levels/1', { label: RENAMED }]],
		['recolour', 'put', () => pickFrom(selectNamed('Color de «Precaución»'), (option) => option === 'Rojo'), ['/apps/farmacia/levels/1', { colour: 'red' }]],
		['move up', 'put', () => press('Subir «Precaución»'), ['/apps/farmacia/levels/1', { move: -1 }]],
		['remove', 'delete', () => confirmRemoval('Precaución'), ['/apps/farmacia/levels/1']],
	])('«%s» sends its write and the answer becomes the levels the list and the form read', async (_, verb, act, sent) => {
		await openVocabulary(LEVELS_BUTTON)
		const request = hold(verb)
		await act()
		const answer = verb === 'delete' ? AFTER_REMOVAL : AFTER
		await request.resolve(answer)

		expect(axios[verb]).toHaveBeenCalledWith(...sent)
		expect(vocabularyRows()).toEqual(answer.map((level) => level.name))
		await closeVocabulary()
		expect(await optionsOf(dropdownBox('Lactancia'))).toEqual([...answer.map((level) => `${level.name} (0)`), 'Sin dato (2)'])
		expect(await vocabularies()).toMatchObject({ [CATEGORIES_BUTTON]: ['Otros'], [ABASTECE_BUTTON]: ['CESFAM'] })
	})

	it('a refused removal shows its sentence on the page and keeps the levels', async () => {
		const sentence = 'No se puede quitar «Evitar»: hay 1 medicamento con este nivel.'
		await openVocabulary(LEVELS_BUTTON)
		const request = hold('delete')
		await confirmRemoval('Evitar')
		await request.reject(refusal(sentence))

		expect(wrapper.find('.vocabulary-page').text()).toContain(sentence)
		// The row stays on its question, where the sentence was read.
		expect(wrapper.find('.vocabulary-page__confirm').text()).toBe('¿Quitar «Evitar»?')
		expect(vocabularyRows()).toEqual(['Precaución', 'Compatible'])
	})
})

describe('a row of the review is corrected with the same form (#214)', () => {
	const staged = (rows) => ({ batch: batch({ id: 21, state: 'staged' }), rows })
	const stagedRow = (id, payload, fields = {}) => ({
		id,
		batchId: 21,
		lineNumber: id + 1,
		codigo: payload.codigo,
		payload: { pending: {}, problems: {}, ...payload },
		disposition: 'unsupported',
		status: 'invalid',
		notes: null,
		...fields,
	})
	const NEW = stagedRow(1, {
		codigo: 'F-009',
		producto: 'Producto ficticio',
		categoria: 'Categoría ficticia',
		categoryId: null,
		mg: '500',
		problems: { categoryId: 'la categoría «Categoría ficticia» no existe: declárala en la revisión', ges: 'la celda GES trae «siete»: un número de problema GES' },
		ges: ['siete'],
	})
	const CATEGORY = { id: 9, slug: 'categoria_ficticia', label: 'Categoría ficticia' }

	async function openReview(rows) {
		await openImport([batch({ id: 21, state: 'staged' })])
		await reviewStaged(rows)
	}

	async function reviewStaged(rows) {
		axios.get.mockResolvedValueOnce({ data: staged(rows) })
		await wrapper.findAll('button').filter((b) => b.text() === 'Revisar').at(-1).trigger('click')
		await flushPromises()
	}

	const problems = () => wrapper.find('form').text()
	const cellsSent = () => axios.put.mock.calls[0][1].cells
	const moved = (row, fields) => ({ ...row, disposition: 'create', status: 'staged', ...fields, payload: { ...row.payload, problems: {} } })

	it('shows each problem beside its field, creates the category there and saves the row into the lote', async () => {
		await openReview([NEW])
		await click('Corregir')

		expect(sidebarName()).toBe('Corregir fila 2')
		expect(problems()).toContain(NEW.payload.problems.ges)
		expect(problems()).toContain(NEW.payload.problems.categoryId)
		axios.post.mockResolvedValueOnce({ data: [...STATE.categories, CATEGORY] })
		await click('Crear la categoría «Categoría ficticia»')
		await flushPromises()
		expect(axios.post).toHaveBeenLastCalledWith('/apps/farmacia/categories', { label: 'Categoría ficticia' })
		expect(findButton(wrapper, 'Crear la categoría «Categoría ficticia»')).toBeUndefined()

		await type({ 'Números GES, separados por coma': '7' })
		await chooseUnit('mg')
		const saved = hold('put')
		await submit()
		await saved.resolve(staged([moved(NEW)]))

		expect(axios.put).toHaveBeenCalledWith('/apps/farmacia/import/rows/1', expect.anything())
		// The Planilla's columns and the unit the person chose: nothing else is overwritten.
		expect(cellsSent()).toEqual({
			codigo: 'F-009',
			producto: 'Producto ficticio',
			categoria: 'Categoría ficticia',
			mg: '500',
			unit: 'mg',
			ges: ['7'],
		})
		expect(sidebarName()).toBeNull()
		expect(wrapper.find('.import-page__groups').text()).toContain('Nuevos (1)')
	})

	it('keeps the form open on a row that still has a problem, and says which', async () => {
		await openReview([NEW])
		await click('Corregir')
		await type({ 'Números GES, separados por coma': '7' })
		await chooseUnit('mg')
		await chooseOption('Categoría terapéutica (obligatoria)', STATE.categories[0].label)
		const sentence = 'el código «F-009» ya apareció en la línea 1'
		axios.put.mockResolvedValueOnce({ data: staged([stagedRow(1, { ...NEW.payload, problems: { codigo: sentence } }, { disposition: 'duplicate', status: 'staged' })]) })
		await submit()
		await flushPromises()

		expect(sidebarName()).toBe('Corregir fila 2')
		expect(problems()).toContain(sentence)
		expect(problems()).not.toContain(NEW.payload.problems.ges)
	})

	it('fills a row of a narrow Planilla from the stored Medicamento and sends its columns only', async () => {
		const row = stagedRow(1, { codigo: 'F-001', producto: 'Amoxicilina nueva' }, { disposition: 'update', status: 'staged', changes: [] })
		mountStoring({ medications: [{ ...A, farmaco: 'Amoxicilina' }, B] })
		await openReview([row])
		await click('Cambian (1)')
		await click('Editar')

		// The row updates the Medicamento with its código: it is not a second one.
		expect(problems()).not.toContain('Ya existe uno igual')
		expect(typed({ 'Producto (obligatorio)': '' })).toEqual({ 'Producto (obligatorio)': 'Amoxicilina nueva' })
		axios.put.mockResolvedValueOnce({ data: staged([row]) })
		await submit()
		await flushPromises()

		expect(cellsSent()).toEqual({ codigo: 'F-001', producto: 'Amoxicilina nueva', categoria: 'Otros' })
	})

	it('warns on a new row that repeats a Medicamento, and applies it like any other (#218)', async () => {
		const same = { codigo: 'F-009', producto: 'Otra marca', farmaco: 'AMOXICILINA', mg: '500', unit: 'mg', presentacion: 'comprimido' }
		const rows = [
			same,
			{ ...same, codigo: 'F-010', unit: 'g' },
			// Added since the upload with this código: the row is not a second one.
			{ ...same, codigo: 'F-001' },
			// Only a retired Medicamento reads like this one.
			{ ...same, codigo: 'F-011', farmaco: 'Losartán' },
			// A Planilla without the «Fármaco (DCI)» column.
			{ codigo: 'F-012', producto: 'Aerocámara' },
		].map((cells, i) => stagedRow(i + 1, cells, { disposition: 'create', status: 'staged' }))
		rows.push(stagedRow(6, { ...same, codigo: 'F-002' }, { disposition: 'update', status: 'staged', changes: [] }))
		const stored = { ...A, farmaco: 'Amoxicilina', mg: '500', unit: 'mg', presentacion: 'Comprimido' }
		mountStoring({ medications: [stored, B], retired: [{ ...stored, id: 9, codigo: 'F-009', farmaco: 'Losartán' }] })
		await openReview(rows)
		await click('Nuevos (5)')

		const warnings = () => wrapper.findAll('.import-page__row').map((row) => row.find('.notecard--warning').exists() ? row.find('.notecard--warning').text() : null)
		expect(warnings()).toEqual(['Ya existe uno igual: Amoxicilina 500 mg, comprimido, código F-001. Puedes guardarlo si es otro producto.', null, null, null, null])
		await click('Cambian (1)')
		expect(warnings()).toEqual([null])

		await click('Nuevos (5)')
		axios.post.mockResolvedValueOnce({ data: { batch: { ...STAGED, id: 21, state: 'applied' }, rows } })
		axios.get.mockResolvedValueOnce({ data: [APPLIED] })
		await click('Aplicar')
		await flushPromises()

		expect(axios.post).toHaveBeenLastCalledWith('/apps/farmacia/import/21/apply', { retire: [], shown: [], restore: [], marks: {} })
		expect(wrapper.find('.import-page').text()).toContain('Lote aplicado.')
		// Applied: nothing is left to save.
		expect(warnings()).toEqual([null, null, null, null, null])
	})

	/** Opens the form of one row of a Planilla, the stored Medicamentos filled in first. */
	async function correct(payload, stored = {}, fields = { disposition: 'update', status: 'staged', changes: [] }, categories = STATE.categories) {
		const row = stagedRow(1, payload, fields)
		mountStoring({ medications: STATE.medications.map((medication, index) => ({ ...medication, ...stored[index] })), categories })
		await openReview([row])
		if (fields.status === 'staged') {
			await click('Cambian (1)')
			await click('Editar')
		} else {
			await click('Corregir')
		}
		axios.put.mockResolvedValue({ data: staged([row]) })
	}

	const save = async () => {
		await submit()
		await flushPromises()
	}
	const pick = (label, text) => chooseOption(label, text)
	const HELD = { 0: { mg: '500', unit: 'mg' } }

	it('opens the unit blank for a concentración of the Planilla that differs from the stored one', async () => {
		await correct({ codigo: 'F-001', producto: 'PA', mg: '250' }, HELD)
		await save()

		expect(axios.put).not.toHaveBeenCalled()
		expect(problems()).toContain('Elige la unidad.')

		await pick('Unidad', 'mg')
		await save()

		expect(cellsSent()).toMatchObject({ mg: '250', unit: 'mg' })
	})

	it('sends the shown unit with a concentración the person changes', async () => {
		await correct({ codigo: 'F-001', producto: 'PA', mg: '500' }, HELD)
		await type({ Concentración: '250' })
		await save()

		expect(cellsSent()).toMatchObject({ mg: '250', unit: 'mg' })
	})

	it('sends no unit with the stored concentración', async () => {
		await correct({ codigo: 'F-001', producto: 'PA', mg: '500' }, HELD)
		await save()

		expect(cellsSent()).toEqual({ codigo: 'F-001', producto: 'PA', categoria: 'Otros', mg: '500' })
	})

	const UNREADABLE = {
		codigo: 'F-009',
		producto: 'PA',
		mg: '500',
		unit: 'mg',
		categoria: 'Otros',
		ges: ['siete'],
		breastfeedingLevel: 'Contraindicado',
		riesgoColinergicoAm: '?',
		trazador: '?',
		abastece: ['X'],
		problems: { ges: 'problema de ges.', breastfeedingLevelId: 'problema de lactancia.', riesgoColinergicoAm: 'problema de riesgo.', trazador: 'problema de trazador.', abastece: 'problema de abastece.' },
	}

	it('sends a cell with a problem as written while its control is not operated', async () => {
		await correct(UNREADABLE, {}, {})
		await type({ 'Números GES, separados por coma': '7' })
		await save()

		expect(cellsSent()).toMatchObject({ ges: ['7'], breastfeedingLevel: 'Contraindicado', riesgoColinergicoAm: '?', trazador: '?', abastece: ['X'] })
	})

	it('sends what an operated control shows, even the value it opened with', async () => {
		await correct(UNREADABLE, {}, {})
		await type({ 'Números GES, separados por coma': '7' })
		const trazador = wrapper.findAll('input[type="checkbox"]').at(-1)
		await trazador.setValue(true)
		await trazador.setValue(false)
		await save()

		expect(cellsSent()).toMatchObject({ trazador: 'No', riesgoColinergicoAm: '?' })
	})

	it('keeps the review\'s sentences when the browser refuses the row', async () => {
		await correct({ codigo: 'F-009', producto: 'PA', categoria: 'Otros', mg: '500', trazador: '?', problems: { trazador: 'problema de trazador.' } }, {}, {})
		await save()

		expect(problems()).toContain('Elige la unidad.')
		expect(problems()).toContain('problema de trazador.')
		expect(axios.put).not.toHaveBeenCalled()
	})

	const TWO = { 0: { farmaco: 'Fármaco A', mg: '500', unit: 'mg' }, 1: { farmaco: 'Fármaco B', mg: '20', unit: 'mg', categoryId: 2 } }
	const SECOND = { id: 2, slug: 'dos', label: 'Dos' }
	const changeCode = async () => {
		await correct({ codigo: 'F-001', producto: 'PB' }, TWO, undefined, [...STATE.categories, SECOND])
		await type({ 'Código (obligatorio)': 'F-002' })
	}

	it('fills the form from the Medicamento of a changed código', async () => {
		await changeCode()

		expect(typed({ 'Fármaco (DCI)': '', Concentración: '', 'Producto (obligatorio)': '' }))
			.toEqual({ 'Fármaco (DCI)': 'Fármaco B', Concentración: '20', 'Producto (obligatorio)': 'PB' })
		await save()

		expect(cellsSent()).toEqual({ codigo: 'F-002', producto: 'PB', categoria: 'Dos' })
	})

	it('keeps the category the person chose across a changed código', async () => {
		await correct({ codigo: 'F-001', producto: 'PB' }, TWO, undefined, [...STATE.categories, SECOND])
		await pick('Categoría terapéutica (obligatoria)', SECOND.label)
		await type({ 'Código (obligatorio)': 'F-009' })
		await save()

		expect(cellsSent()).toEqual({ codigo: 'F-009', producto: 'PB', categoria: 'Dos' })
	})

	it('blanks the form for a código no Medicamento has', async () => {
		await correct({ codigo: 'F-001', producto: 'PB' }, TWO)
		await type({ 'Código (obligatorio)': 'F-009' })

		expect(typed({ 'Fármaco (DCI)': '', Concentración: '' })).toEqual({ 'Fármaco (DCI)': '', Concentración: '' })
		await save()

		expect(problems()).toContain('Elige una categoría.')
		expect(axios.put).not.toHaveBeenCalled()
	})

	it('opens the unit blank against the Medicamento of a changed código', async () => {
		await correct({ codigo: 'F-001', producto: 'PB', mg: '500' }, TWO)
		await type({ 'Código (obligatorio)': 'F-002' })
		await save()

		expect(problems()).toContain('Elige la unidad.')
		expect(axios.put).not.toHaveBeenCalled()
	})

	/** A row of a Planilla with no «Producto» column, for the Medicamento F-001. */
	const NARROW = stagedRow(1, { codigo: 'F-001', categoria: 'Otros' }, { disposition: 'update', status: 'staged', changes: [] })
	const RENAMED = [{ ...A, producto: 'Amoxicilina renombrada' }, B]

	/** Corrects the narrow row's form, as opened, and answers what «Guardar fila» sent. */
	async function sentFromTheForm() {
		axios.put.mockResolvedValueOnce({ data: staged([NARROW]) })
		await submit()
		await flushPromises()
		return cellsSent()
	}

	async function openNarrowRow() {
		await click('Cambian (1)')
		await click('Editar')
	}

	it.each(['Aplicar', 'Deshacer'])('after «%s», a row of the next Planilla sends what the server holds', async (action) => {
		if (action === 'Aplicar') {
			await openReview([NARROW])
		} else {
			await openImport()
		}
		serve(RENAMED)
		axios.post.mockResolvedValueOnce({ data: action === 'Aplicar' ? staged([NARROW]) : REVERT })
		await clickInDialog(action)

		await reopenImport([batch({ id: 21, state: 'staged' })])
		await reviewStaged([NARROW])
		await openNarrowRow()

		expect(await sentFromTheForm()).toMatchObject({ codigo: 'F-001', producto: 'Amoxicilina renombrada' })
	})

	it('a row form already open when the apply answers takes the values the server holds, and keeps what was typed', async () => {
		await openReview([NARROW])
		const apply = hold('post')
		await clickInDialog('Aplicar')
		await reopenImport([batch({ id: 21, state: 'staged' })])
		await reviewStaged([NARROW])
		await openNarrowRow()
		await type({ Comentarios: 'escrito' })

		serve(RENAMED)
		axios.get.mockResolvedValueOnce({ data: [APPLIED] })
		await apply.resolve(staged([NARROW]))
		await closeSidebar()
		expect(findButton(wrapper, 'Descartar cambios')).toBeDefined()
		await click('Seguir editando')

		expect(await sentFromTheForm()).toMatchObject({ producto: 'Amoxicilina renombrada', observaciones: 'escrito' })
	})

	/** A row form opened while «Aplicar» flies, then the apply answering with both list reads held. */
	async function rowFormOverHeldLists() {
		await openReview([NARROW])
		const apply = hold('post')
		await clickInDialog('Aplicar')
		await reopenImport([batch({ id: 21, state: 'staged' })])
		await reviewStaged([NARROW])
		await openNarrowRow()
		axios.get.mockResolvedValueOnce({ data: [APPLIED] })
		const live = hold('get')
		const retired = hold('get')
		await apply.resolve(staged([NARROW]))
		return { live, retired }
	}

	it('a row form already open is not sent until both lists land', async () => {
		const { live, retired } = await rowFormOverHeldLists()
		await submit()

		expect(guardar().attributes('disabled')).toBeDefined()
		await live.resolve(RENAMED)
		await submit()
		expect(guardar().attributes('disabled')).toBeDefined()
		expect(axios.put).not.toHaveBeenCalled()
		await retired.resolve([C])

		expect(guardar().attributes('disabled')).toBeUndefined()
		expect(await sentFromTheForm()).toMatchObject({ producto: 'Amoxicilina renombrada' })
	})

	it('a row form nobody typed in closes without asking after the lists land', async () => {
		const { live, retired } = await rowFormOverHeldLists()
		await live.resolve(RENAMED)
		await retired.resolve([C])

		await closeSidebar()

		expect(findButton(wrapper, 'Descartar cambios')).toBeUndefined()
		expect(sidebarName()).toBeNull()
	})

	it('asks before «Aplicar» drops a correction not yet saved', async () => {
		await openReview([moved(NEW, { id: 2 }), NEW])
		await click('Corregir')
		await type({ 'Producto (obligatorio)': 'Otro' })
		await click('Aplicar')

		expect(problems()).toContain('Tienes cambios sin guardar.')
		expect(axios.post).not.toHaveBeenCalled()
		axios.post.mockResolvedValueOnce({ data: staged([]) })
		await click('Descartar cambios')
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith('/apps/farmacia/import/21/apply', { retire: [], shown: [], restore: [], marks: {} })
		expect(sidebarName()).toBeNull()
	})

	it('sends the ticked ones with «Aplicar» and reads the review again when one moved', async () => {
		const gone = { id: 7, codigo: 'F-007', producto: 'Ficticio siete', farmaco: null, mg: null, unit: null }
		await openImport([batch({ id: 21, state: 'staged' })])
		axios.get.mockResolvedValueOnce({ data: { ...staged([]), missing: [gone] } })
		await wrapper.findAll('button').filter((b) => b.text() === 'Revisar').at(-1).trigger('click')
		await flushPromises()
		await wrapper.find('.import-page__row input[type="checkbox"]').setValue(true)

		const moved = 'No se aplicó nada, porque la lista cambió desde la revisión: «Ficticio siete» ya está retirado.'
		axios.post.mockRejectedValueOnce(refusal(moved))
		axios.get.mockResolvedValueOnce({ data: { ...staged([]), missing: [] } })
		await click('Aplicar')
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith('/apps/farmacia/import/21/apply', { retire: [{ id: 7, codigo: 'F-007' }], shown: [7], restore: [], marks: {} })
		expect(wrapper.text()).toContain(moved)
		expect(wrapper.text()).toContain('No vienen en la planilla (0)')
	})

	it('sends back what each changing row was compared with, and the new one on the second try (#310)', async () => {
		const changing = (mark) => stagedRow(2, { codigo: 'F-002', producto: 'Ficticio dos' }, { disposition: 'update', status: 'staged', changes: [], mark })
		await openReview([changing('antes')])
		axios.post.mockRejectedValueOnce(refusal('No se aplicó nada.'))
		axios.get.mockResolvedValueOnce({ data: staged([changing('después')]) })
		await click('Aplicar')
		await flushPromises()
		axios.post.mockRejectedValueOnce(refusal('No se aplicó nada.'))
		axios.get.mockResolvedValueOnce({ data: staged([changing('después')]) })
		await click('Aplicar')
		await flushPromises()

		expect(axios.post.mock.calls.map(([, body]) => body.marks)).toEqual([{ 2: 'antes' }, { 2: 'después' }])
	})

	it('keeps the refusal of «Aplicar» when the review cannot be read again', async () => {
		await openReview([moved(NEW, { id: 2 })])
		axios.post.mockRejectedValueOnce(refusal('No se aplicó nada.'))
		axios.get.mockRejectedValueOnce(new Error('the line went down'))
		await click('Aplicar')
		await flushPromises()

		expect(wrapper.text()).toContain('No se aplicó nada.')
		expect(wrapper.text()).toContain('Lote #21 en revisión')
	})

	it('drops the review read again after «Aplicar» when the page was closed meanwhile', async () => {
		await openReview([moved(NEW, { id: 2 })])
		const read = hold('get')
		axios.post.mockRejectedValueOnce(refusal('No se aplicó nada.'))
		await click('Aplicar')
		await flushPromises()
		expect(axios.post).toHaveBeenCalledTimes(1)
		await clickInDialog(BACK)
		await click('Importar planilla')

		await read.resolve(staged([NEW]))

		expect(wrapper.text()).not.toContain('en revisión ·')
		expect(wrapper.find('[aria-current="step"]').text()).toBe('1. Elegir archivo')
	})

	it('says every field\'s problem in the form', async () => {
		const fields = ['codigo', 'producto', 'farmaco', 'mg', 'unit', 'presentacion', 'categoryId', 'fdaEmbarazo', 'breastfeedingLevelId', 'riesgoColinergicoAm', 'restricciones', 'ges', 'programa', 'abastece', 'trazador']
		await openReview([stagedRow(1, { ...NEW.payload, problems: Object.fromEntries(fields.map((key) => [key, `problema de ${key}.`])) })])
		await click('Corregir')

		expect(fields.filter((key) => !problems().includes(`problema de ${key}.`))).toEqual([])
	})

	it.each([
		['post', 'Crear la categoría «Categoría ficticia»'],
		['put', 'Guardar fila'],
	])('keeps the form and says why a %s is refused', async (verb, action) => {
		await openReview([NEW])
		await click('Corregir')
		await type({ 'Números GES, separados por coma': '7' })
		await chooseUnit('mg')
		if (verb === 'put') {
			await chooseOption('Categoría terapéutica (obligatoria)', STATE.categories[0].label)
		}
		const request = hold(verb)
		if (verb === 'put') {
			await submit()
			expect(guardar().element.disabled).toBe(true)
		} else {
			await click(action)
		}
		expect(guardarShows()).toEqual(verb === 'put' ? ['Guardar fila', '20'] : ['Guardar fila'])
		await request.reject(REFUSED)

		expect(guardarShows()).toEqual(['Guardar fila'])
		expect(sidebarName()).toBe('Corregir fila 2')
		expect(problems()).toContain(SENTENCE)
		expect(findButton(wrapper, action).attributes('disabled')).toBeUndefined()
	})
})

/** A Medicamento with every field filled in, but the unit. */
const FULL = {
	...A,
	farmaco: 'Amoxicilina',
	mg: '500',
	unit: null,
	presentacion: 'Comprimido',
	programa: 'PSCV',
	ges: [7, 21],
	restricciones: ['Solo médico'],
	abastece: [1],
	indicacion: 'Infección',
	dosificacion: 'Cada 8 horas',
	precauciones: 'Alergia',
	observaciones: 'Con comida',
	riesgoColinergicoAm: true,
	trazador: true,
	unavailableSince: '2026-01-01',
	pregnancyNote: 'Nota e',
	breastfeedingLevelId: 1,
	breastfeedingNote: 'Nota l',
	ajusteRenal: 'Reducir dosis',
}

describe('«Imprimir»', () => {
	/** The sheets of the open preview. */
	function sheets() {
		return [...document.querySelectorAll('.farmacia-preview .farmacia-sheet')]
	}

	const headings = () => [...sheets()[0].querySelectorAll('thead th')].map((th) => th.textContent)

	async function print() {
		await click('Imprimir')
		await flushPromises()
	}

	it('previews every filtered Medicamento once, under its category, with what each sheet carries', async () => {
		await type({ Buscar: 'amox' })
		await print()

		expect(sheets()).toHaveLength(1)
		const [sheet] = sheets()
		expect([...sheet.querySelectorAll('tbody tr')].map((tr) => tr.cells[0].textContent)).toEqual(['Otros', 'AmoxicilinaF-001'])
		for (const text of [
			'Medicamentos · CESFAM de prueba',
			'«amox»',
			new Date().toLocaleDateString('es-CL'),
			'Hoja 1 de 1',
			'Embarazo: X contraindicado · D riesgo demostrado · C riesgo no descartado · B sin riesgo en animales · A sin riesgo en estudios',
		]) {
			expect(sheet.textContent).toContain(text)
		}
		expect(document.body.textContent).toContain('1 hoja tamaño carta, horizontal, con 1 medicamento. Se imprime lo que tienes filtrado.')
	})

	it('leaves out a column with no data and keeps the safety columns, which read «Sin dato»', async () => {
		await print()

		expect(headings()).toEqual(['Medicamento', 'Embarazo', 'Lactancia', 'Ajuste renal'])
		const losartan = [...sheets()[0].querySelectorAll('tbody tr')].find((tr) => tr.textContent.startsWith('Losartán'))
		expect([...losartan.cells].slice(1).map((td) => td.textContent)).toEqual(['Sin dato', 'Sin dato', 'Sin dato'])
		expect(sheets()[0].textContent).toContain('Todos los medicamentos')
	})

	const show = async (medication) => {
		const plain = STATE.medications
		STATE.medications = [medication]
		await remount()
		STATE.medications = plain
	}

	it('prints every column that has data, and says a missing unit', async () => {
		await show(FULL)
		await print()

		expect(headings()).toEqual(['Medicamento', 'Indicación y dosis', 'Precauciones', 'Embarazo', 'Lactancia', 'Ajuste renal', 'GES', 'Programa', 'Abastece', 'Comentarios'])
		const cells = [...sheets()[0].querySelectorAll('tbody tr')[1].cells].map((td) => [...td.children].map((line) => line.textContent))
		expect(cells).toEqual([
			['Amoxicilina 500 (falta la unidad)', 'Comprimido · F-001', 'Sin disponibilidad', 'Riesgo colinérgico', 'Trazador'],
			['Infección', 'Cada 8 horas', 'Solo médico'],
			['Alergia'],
			['Categoría C', 'Nota e'],
			['Precaución', 'Nota l'],
			['Reducir dosis'],
			['7, 21'],
			['PSCV'],
			['CESFAM'],
			['Con comida'],
		])
	})

	const choose = async (value) => {
		[...document.querySelectorAll('input[type="radio"]')].find((radio) => radio.value === value).click()
		await flushPromises()
	}
	const cardLines = () => [...sheets()[0].querySelectorAll('.farmacia-sheet__card > div')]
		.map((cell) => [...cell.children].map((line) => [line.dataset.term, line.textContent].filter(Boolean).join(': ')))

	it.each([
		['tarjetas', 2, [[
			'Amoxicilina 500 (falta la unidad)',
			'Comprimido · F-001',
			'Sin disponibilidad',
			'Riesgo colinérgico',
			'Trazador',
			'Infección',
			'Cada 8 horas',
			'Solo médico',
			'Embarazo: Categoría C',
			'Nota e',
			'Lactancia: Precaución',
			'Nota l',
			'Ajuste renal: Reducir dosis',
			'GES: 7, 21',
			'Abastece: CESFAM',
			'Comentarios: Con comida',
		]]],
		['fichas', 1, [
			['Amoxicilina 500 (falta la unidad)', 'Comprimido · F-001', 'Sin disponibilidad', 'Riesgo colinérgico', 'Trazador'],
			['Producto: Amoxi', 'Indicación: Infección', 'Dosificación: Cada 8 horas', 'Precauciones: Alergia', 'Restricciones: Solo médico', 'Comentarios: Con comida'],
			['Embarazo: Categoría C', 'Nota e', 'Lactancia: Precaución', 'Nota l', 'Ajuste renal: Reducir dosis', 'GES: 7, 21', 'Programa: PSCV', 'Abastece: CESFAM'],
		]],
	])('previews «%s» upright, on either paper', async (layout, perSheet, expected) => {
		await show({ ...FULL, producto: 'Amoxi' })
		await print()
		await choose(layout)

		expect(cardLines()).toEqual(expected)
		expect(sheets()[0].querySelectorAll('.farmacia-sheet__column')).toHaveLength(perSheet)
		for (const [paper, height] of [['carta', '279.4mm'], ['oficio', '330.2mm']]) {
			await choose(paper)
			expect([sheets()[0].style.width, sheets()[0].style.height]).toEqual(['215.9mm', height])
			expect(document.head.textContent).toContain(`@page { size: 215.9mm ${height}; margin: 0 }`)
			expect(document.body.textContent).toContain(`1 hoja tamaño ${paper}, vertical, con 1 medicamento.`)
		}
		await choose('tabla')
		expect(sheets()[0].style.width).toBe('330.2mm')
	})

	it('offers Carta first and Oficio, sets the page size and prints a copy of the sheets', async () => {
		const pageRule = () => [...document.head.querySelectorAll('style')].map((style) => style.textContent).find((css) => css.startsWith('@page'))
		window.print = vi.fn(() => window.dispatchEvent(new Event('beforeprint')))
		await print()

		expect(pageRule()).toBe('@page { size: 279.4mm 215.9mm; margin: 0 }')
		expect(sheets()[0].style.width).toBe('279.4mm')
		await choose('oficio')
		expect(pageRule()).toBe('@page { size: 330.2mm 215.9mm; margin: 0 }')
		expect(sheets()[0].style.width).toBe('330.2mm')

		// Shrunk to fit the preview; while the browser prints it has no width, and the sheets stay as they were.
		const preview = document.querySelector('.farmacia-print-dialog__preview')
		const shrunk = document.querySelector('.farmacia-preview')
		Object.defineProperty(shrunk, 'offsetWidth', { value: 1000 })
		let width = 500
		Object.defineProperty(preview, 'clientWidth', { get: () => width })
		window.dispatchEvent(new Event('resize'))
		expect(shrunk.style.transform).toBe('scale(0.5)')
		width = 0
		window.dispatchEvent(new Event('resize'))
		expect(shrunk.style.transform).toBe('scale(0.5)')

		const imprimir = findButtonIn('Imprimir', document.querySelector('.farmacia-print-dialog__options'))
		imprimir.click()
		expect(window.print).toHaveBeenCalled()
		expect(document.querySelectorAll('body > .farmacia-print .farmacia-sheet')).toHaveLength(1)
		window.dispatchEvent(new Event('afterprint'))
		expect(document.querySelector('.farmacia-print')).toBeNull()

		wrapper.unmount()
		expect(pageRule()).toBeUndefined()
		expect(document.body.classList.contains('farmacia-printing')).toBe(false)
		wrapper = mount(App)
	})

	it('is offered to an account that does not edit', async () => {
		wrapper.unmount()
		STATE.edits = false
		wrapper = mount(App)
		STATE.edits = true

		expect(findButton(wrapper, 'Imprimir')).toBeDefined()
	})

	it('does not reload under an open preview when the window comes back', async () => {
		const reload = vi.fn()
		vi.stubGlobal('location', { reload })
		await print()

		window.dispatchEvent(new Event('blur'))
		window.dispatchEvent(new Event('focus'))

		expect(reload).not.toHaveBeenCalled()
		vi.unstubAllGlobals()
	})
})
