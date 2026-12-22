import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import App from './App.vue'
import ImportDialog from './components/ImportDialog.vue'
import MedicationList from './components/MedicationList.vue'
import VocabularyDialog from './components/VocabularyDialog.vue'

/**
 * The app-root harness (#40): the real App with its real list, form and
 * sidebar, the network replaced by deferreds the test answers. Read only
 * through what a person sees — rows, the sidebar name, inputs, note cards,
 * disabled buttons. #41, #42 and #43 extend this file.
 */

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))

vi.mock('@nextcloud/router', async (importOriginal) => ({
	...await importOriginal(),
	generateUrl: (path) => path,
}))

// Amoxicilina carries an FDA category, Losartán does not: the embarazo
// Lente narrows the arsenal to the row that has one (#73).
const A = { id: 1, codigo: 'F-001', producto: 'Amoxicilina', categoryId: 1, fdaEmbarazo: 'C', retired: false }
const B = { id: 2, codigo: 'F-002', producto: 'Losartán', categoryId: 1, fdaEmbarazo: null, retired: false }
const C = { id: 3, codigo: 'F-003', producto: 'Clorfenamina', categoryId: 1, retired: true }

const STATE = {
	edits: true,
	medications: [A, B],
	retired: [C],
	categories: [{ id: 1, slug: 'otros', label: 'Otros' }],
	abastece: [{ id: 1, slug: 'cesfam', label: 'CESFAM' }],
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

function button(text) {
	return wrapper.findAll('button').find((candidate) => candidate.text() === text)
}

async function click(text) {
	await button(text).trigger('click')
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
	const element = wrapper.findAll('.input-field__label').find((candidate) => candidate.text() === label)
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

async function submit() {
	await wrapper.find('form').trigger('submit')
}

/**
 * Every editable control of the open Medicamento form, as the native
 * elements a person edits: the text fields, the adders' inputs, the
 * checkboxes, the selects' combobox inputs and the text areas. The count
 * pins the walk (eight inputs, three comboboxes, two checkboxes, five text
 * areas): a control added to the form must join the write lock, and this
 * count goes red until it does (#98).
 */
function editableControls() {
	const form = wrapper.find('form')
	return [...form.findAll('input'), ...form.findAll('textarea')]
}

/** The GES and Restricción adders' buttons: «Agregar» and each row's «Quitar». */
function adderButtons() {
	return wrapper.find('form').findAll('button')
		.filter((button) => ['Agregar', 'Quitar'].includes(button.text()))
}

/** A GES row to «Quitar» and text left in both adders: every adder button acts. */
async function armTheAdder() {
	await field('Agregar número GES').setValue('80')
	await field('Agregar número GES').trigger('keydown.enter')
	await field('Agregar número GES').setValue('90')
	await field('Agregar restricción').setValue('Solo con receta')
}

/** Names the control a lock loop stopped at, so a red names its selector. */
function controlName(control) {
	return control.element.id || `${control.element.tagName.toLowerCase()}[${control.element.type}]`
}

/** Every one of the form's `count` controls is locked: a write flies (#98), or a reader looks. */
function expectEveryControlLocked(count = 18) {
	expect(editableControls()).toHaveLength(count)
	for (const control of editableControls()) {
		expect(control.element.matches(':disabled'), `${controlName(control)} stayed editable`).toBe(true)
	}
}

/** The GES and Restricción adders' buttons join the lock, Agregar and Quitar both. */
function expectAdderButtonsLocked() {
	expect(adderButtons()).toHaveLength(3)
	for (const button of adderButtons()) {
		expect(button.element.matches(':disabled'), 'an adder button stayed clickable').toBe(true)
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
const REFUSED = { response: { status: 422, data: { message: SENTENCE } } }

function errorCard() {
	const card = wrapper.find('.app-sidebar .notecard--error')
	return card.exists() ? card.text() : null
}

describe('a Guardar in flight holds the sidebar on its record (#40)', () => {
	it.each([
		{
			verb: 'put',
			open: () => select('Amoxicilina'),
			// The sidebar name reads the draft, so it shows what was typed.
			heading: 'Amoxicilina 500 mg',
			values: { Producto: 'Amoxicilina 500 mg ' },
			stored: { ...A, producto: 'Amoxicilina 500 mg' },
		},
		{
			verb: 'post',
			open: () => click('Agregar medicamento'),
			heading: 'Nuevo medicamento',
			values: { Código: 'F-004', Producto: 'Paracetamol ' },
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
		// The write in flight is a Guardar, so the label says so (#97).
		expect(guardar().text()).toBe('Guardando…')

		await request.resolve(stored)

		expect(sidebarName()).toBe(stored.producto)
		expect(field('Producto').element.value).toBe(stored.producto)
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
		await select('Amoxicilina')
		await type({ Código: 'F-002' })
		const request = hold('put')
		await submit()
		await select('Losartán')

		await request.reject(exception)

		expect(sidebarName()).toBe('Amoxicilina')
		expect(errorCard()).toBe(sentence)
		expect(field('Código').element.value).toBe('F-002')
		await expectReleased()
		expect(errorCard()).toBeNull()
	})
})

describe('a close during a Guardar (#40)', () => {
	it('keeps the sidebar on its record until the answer lands, then closes', async () => {
		await select('Amoxicilina')
		await type({ Producto: 'Amoxicilina 500 mg ' })
		const request = hold('put')
		await submit()
		await closeSidebar()

		expect(sidebarName()).toBe('Amoxicilina 500 mg')

		await request.resolve({ ...A, producto: 'Amoxicilina 500 mg' })

		expect(sidebarName()).toBe('Amoxicilina 500 mg')
		expect(field('Producto').element.value).toBe('Amoxicilina 500 mg')

		await closeSidebar()
		await flushPromises()

		expect(sidebarName()).toBeNull()
	})
})

describe('a Retirar in flight holds the sidebar on its record (#40)', () => {
	it('lands the retired record in the sidebar it was sent from', async () => {
		await select('Amoxicilina')
		await click('Retirar del arsenal')
		const request = hold('delete')
		await click('Retirar')

		for (const attempt of SWITCHES) {
			await attempt()
			expect(sidebarName()).toBe('Amoxicilina')
		}
		expect(button('Retirar').attributes('disabled')).toBeDefined()
		// A Retirar holds Guardar, but it is not one: the label must not
		// promise a save that is not happening (#97).
		expect(guardar().attributes('disabled')).toBeDefined()
		expect(guardar().text()).toBe('Guardar')
		await submit()
		expect(axios.put).not.toHaveBeenCalled()

		await request.resolve({ ...A, retired: true })

		expect(rowNames()).not.toContain('Amoxicilina')
		expect(sidebarName()).toBe('Amoxicilina')
		expect(wrapper.find('.app-sidebar .notecard--warning').text()).toContain('Este registro está retirado')
		expect(button('Restaurar').exists()).toBe(true)

		await click('Ver retirados')

		expect(rowNames()).toContain('Amoxicilina')
	})
})

describe('a Restaurar in flight holds the sidebar on its record (#40)', () => {
	it('lands the restored record in the sidebar it was sent from', async () => {
		await click('Ver retirados')
		await select('Clorfenamina')
		const request = hold('post')
		await click('Restaurar')

		expect(button('Restaurar').attributes('disabled')).toBeDefined()
		await click('Ver activos')
		await select('Losartán')
		expect(sidebarName()).toBe('Clorfenamina')

		await request.resolve({ ...C, retired: false })

		expect(rowNames()).toContain('Clorfenamina')
		expect(sidebarName()).toBe('Clorfenamina')
		expect(guardar().text()).toBe('Guardar')
	})
})

// Green before #40 too: a guard against writeMedication drifting from what
// each write did on its own.
describe('with no switching, the Medicamento writes behave as before (#40)', () => {
	it('Guardar rebuilds the form from the stored record', async () => {
		await select('Amoxicilina')
		await type({ Producto: 'Amoxicilina 500 mg ' })
		const request = hold('put')
		await submit()
		await request.resolve({ ...A, producto: 'Amoxicilina 500 mg' })

		expect(field('Producto').element.value).toBe('Amoxicilina 500 mg')
		expect(guardar().attributes('disabled')).toBeUndefined()
		await expectReleased()
	})

	it('a refusal shows on the form', async () => {
		await select('Amoxicilina')
		const request = hold('put')
		await submit()
		await request.reject(REFUSED)

		expect(errorCard()).toBe(SENTENCE)
		expect(guardar().attributes('disabled')).toBeUndefined()
		await expectReleased()
	})

	it('Retirar keeps the sidebar open on the retired record', async () => {
		await select('Amoxicilina')
		await click('Retirar del arsenal')
		const request = hold('delete')
		await click('Retirar')
		await request.resolve({ ...A, retired: true })

		expect(sidebarName()).toBe('Amoxicilina')
		expect(button('Restaurar').attributes('disabled')).toBeUndefined()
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
			open: () => select('Amoxicilina'),
			values: { Producto: 'Amoxicilina 500 mg ' },
			stored: { ...A, producto: 'Amoxicilina 500 mg', mg: '500' },
		},
		{
			verb: 'post',
			open: () => click('Agregar medicamento'),
			values: { Código: 'F-004', Producto: 'Paracetamol' },
			stored: { id: 4, codigo: 'F-004', producto: 'Paracetamol', mg: '250', categoryId: 1, retired: false },
		},
	])('locks every editable control while a $verb flies, then frees them on the stored answer', async ({ verb, open, values, stored }) => {
		await open()
		await type(values)
		await armTheAdder()
		const request = hold(verb)
		await submit()

		// While the write flies, no control of the form is editable.
		expectEveryControlLocked()
		expectAdderButtonsLocked()

		await request.resolve(stored)

		// The answer landed: every control is editable again, and Mg shows the
		// stored value — what the server kept, not anything typed after the click.
		expectEveryControlFreed()
		expect(field('Mg').element.value).toBe(stored.mg)
	})

	it('locks every editable control while a Retirar flies', async () => {
		await select('Amoxicilina')
		await type({ Mg: '500' })
		await armTheAdder()
		const request = hold('delete')
		await click('Retirar del arsenal')
		await click('Retirar')

		// A Retirar is not a Guardar — the label stays «Guardar» (#97) — but it
		// is the same write: its answer rebuilds the draft the same way.
		expectEveryControlLocked()
		expectAdderButtonsLocked()

		await request.resolve({ ...A, retired: true, mg: '500' })

		// The retired record landed: the controls are editable again.
		expect(wrapper.find('.app-sidebar .notecard--warning').text()).toContain('Este registro está retirado')
		expectEveryControlFreed()
	})

	it.each([
		{ refusal: 'a 422', exception: REFUSED, sentence: SENTENCE },
		{
			refusal: 'no response',
			exception: new Error('Network Error'),
			sentence: 'No se pudo guardar. Revisa la conexión e inténtalo de nuevo.',
		},
	])('a refused Guardar ($refusal) frees the controls with the typed edits kept', async ({ exception, sentence }) => {
		await select('Amoxicilina')
		await type({ Mg: '500' })
		const request = hold('put')
		await submit()

		expectEveryControlLocked()

		await request.reject(exception)

		// The refusal frees the form with the person's edits still in place: a
		// refused Guardar never replaces what was typed.
		expectEveryControlFreed()
		expect(field('Mg').element.value).toBe('500')
		expect(errorCard()).toBe(sentence)
	})
})

describe('the section lock (#179)', () => {
	it('carries the lock once on each section that holds editable controls', async () => {
		await select('Amoxicilina')
		const request = hold('put')
		await submit()

		const sections = wrapper.findAll('fieldset').filter((section) => section.find('input, textarea').exists())
		expect(sections).toHaveLength(4)
		for (const section of sections) {
			expect(section.attributes('disabled'), `${section.find('legend').text()} is unlocked`).toBeDefined()
		}
		await request.resolve(A)
	})

	// A disabled fieldset does not stop these two: a checkbox toggles from a
	// click on its text, and a select opens from a mousedown on its value.
	it('lets no checkbox toggle and no select open until the write answers', async () => {
		await select('Amoxicilina')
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
		expect(await openSelects()).toEqual([0, 0, 0])

		await request.resolve(A)

		expect(await clickCheckboxes()).toEqual([true, true])
		const offered = await openSelects()
		expect(offered).toHaveLength(3)
		expect(Math.min(...offered)).toBeGreaterThan(0)
	})
})

describe('a new draft over an open new draft (#76)', () => {
	it('opens the second draft with an empty adder', async () => {
		await click('Agregar medicamento')
		await field('Agregar número GES').setValue('80')
		expect(field('Agregar número GES').element.value).toBe('80')

		await click('Agregar medicamento')

		expect(field('Agregar número GES').element.value).toBe('')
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

const APPLIED = batch({ id: 12, updated: 40 })
const REVERT = batch({ id: 13, isRevert: true, revertsId: 12, updated: 37, skipped: 3 })
const ALREADY_UNDONE = 'Ese lote ya está deshecho.'

/** NcDialog teleports out of the wrapper's tree, so its buttons are found in the document. */
function dialogButton(text) {
	return [...document.querySelectorAll('button')]
		.find((candidate) => candidate.textContent.trim() === text)
}

async function clickInDialog(text) {
	dialogButton(text).click()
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

	it('keeps the dialog open on the refreshed list after an undo, and reloads on Cerrar', async () => {
		await openImport()
		axios.post.mockResolvedValueOnce({ data: REVERT })
		axios.get.mockResolvedValueOnce({ data: [REVERT, { ...APPLIED, undone: true }] })

		await clickInDialog('Deshacer')

		expect(axios.post).toHaveBeenCalledWith('/apps/farmacia/import/12/revert')
		expect(window.location.reload).not.toHaveBeenCalled()
		expect(document.querySelector('.import-dialog')).not.toBeNull()
		expect(document.body.textContent).toContain('37 deshechos')
		expect(document.body.textContent).toContain('3 sin deshacer')
		expect(dialogButton('Deshacer')).toBeUndefined()

		await clickInDialog('Cerrar')

		expect(window.location.reload).toHaveBeenCalledTimes(1)
	})

	it('shows a refused undo and never reloads', async () => {
		await openImport()
		axios.post.mockRejectedValueOnce({ response: { status: 422, data: { message: ALREADY_UNDONE } } })

		await clickInDialog('Deshacer')

		expect(document.body.textContent).toContain(ALREADY_UNDONE)
		expect(window.location.reload).not.toHaveBeenCalled()

		await clickInDialog('Cerrar')

		expect(window.location.reload).not.toHaveBeenCalled()
	})

	it('reloads when the undo lands after Cerrar', async () => {
		await openImport()
		const request = hold('post')

		await clickInDialog('Deshacer')
		await clickInDialog('Cerrar')

		expect(window.location.reload).not.toHaveBeenCalled()

		await request.resolve(REVERT)

		expect(window.location.reload).toHaveBeenCalledTimes(1)
	})
})

describe('the undo reload waits for what the person is holding (#90)', () => {
	beforeEach(() => {
		vi.stubGlobal('location', { reload: vi.fn() })
	})

	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('an undo that lands on an open draft keeps the typed edits, and reloads once the sidebar closes', async () => {
		const undo = hold('post')
		await openImport()
		await clickInDialog('Deshacer')
		await clickInDialog('Cerrar')
		await select('Amoxicilina')
		await type({ Producto: 'Amoxicilina 500 EDITADA' })

		await undo.resolve(REVERT)

		expect(window.location.reload).not.toHaveBeenCalled()
		expect(field('Producto').element.value).toBe('Amoxicilina 500 EDITADA')

		await closeSidebar()

		expect(window.location.reload).toHaveBeenCalledTimes(1)
	})

	it('an undo that lands while a Guardar flies waits for the write, then for the sidebar', async () => {
		const undo = hold('post')
		await openImport()
		await clickInDialog('Deshacer')
		await clickInDialog('Cerrar')
		await select('Amoxicilina')
		await type({ Producto: 'Amoxicilina 500 EDITADA' })
		const write = hold('put')
		await submit()

		await undo.resolve(REVERT)

		expect(window.location.reload).not.toHaveBeenCalled()
		expect(guardar().attributes('disabled')).toBeDefined()

		await write.resolve({ ...A, producto: 'Amoxicilina 500 EDITADA' })

		expect(window.location.reload).not.toHaveBeenCalled()
		expect(sidebarName()).toBe('Amoxicilina 500 EDITADA')

		await closeSidebar()

		expect(window.location.reload).toHaveBeenCalledTimes(1)
	})

	it('a draft behind the import dialog survives the undo and its Cerrar, and reloads once the sidebar closes', async () => {
		await click('Agregar medicamento')
		await type({ Código: 'F-004', Producto: 'Paracetamol' })
		await openImport()
		axios.post.mockResolvedValueOnce({ data: REVERT })
		axios.get.mockResolvedValueOnce({ data: [REVERT, { ...APPLIED, undone: true }] })

		await clickInDialog('Deshacer')
		await clickInDialog('Cerrar')

		expect(window.location.reload).not.toHaveBeenCalled()
		expect(sidebarName()).toBe('Nuevo medicamento')
		expect(typed({ Código: 'F-004', Producto: 'Paracetamol' })).toEqual({ Código: 'F-004', Producto: 'Paracetamol' })

		await closeSidebar()

		expect(window.location.reload).toHaveBeenCalledTimes(1)
	})
})

// #96: the dialog reopens on the list from its last opening while its
// own read flies — an undo in that window starts a second read, so the
// open-time read's answer is superseded and lands nowhere.
const REFRESHED = [REVERT, { ...APPLIED, undone: true }]
const LIST_SENTENCE = 'No se pudo leer la lista de lotes. Revisa la conexión e inténtalo de nuevo.'

/** Reopens the dialog on a held list read, then undoes lote 12 on it. */
async function undoOnAHeldListRead() {
	await openImport()
	await clickInDialog('Cerrar')
	// The reopened dialog's own list read, held open past the undo.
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

		expect(document.body.textContent).toContain('37 deshechos')
		expect(dialogButton('Deshacer')).toBeUndefined()

		// The list from before the undo answers the open-time read.
		await stale.resolve([APPLIED])

		expect(document.body.textContent).toContain('37 deshechos')
		expect(document.body.textContent).toContain('3 sin deshacer')
		expect(dialogButton('Deshacer')).toBeUndefined()
	})

	it('drops the refusal sentence of a superseded read, keeping the log line', async () => {
		const stale = await undoOnAHeldListRead()

		await stale.reject(new Error('the line went down'))

		// isCurrent's own doctrine: the sentence is dropped, the log line stays.
		expect(importDialog().props('error')).toBe('')
		expect(document.body.textContent).not.toContain(LIST_SENTENCE)
		expect(document.body.textContent).toContain('37 deshechos')
		expect(console.error).toHaveBeenCalledWith('farmacia: could not read the import batches (sin respuesta)', 'the line went down')
	})

	it('shows the sentence of a read no later read supersedes', async () => {
		const read = hold('get')
		await click('Importar planilla')

		await read.reject(new Error('the line went down'))

		expect(importDialog().props('error')).toBe(LIST_SENTENCE)
		expect(document.body.textContent).toContain(LIST_SENTENCE)
	})
})

// #72: Cerrar is never disabled, so a Revisar request can fly while its
// opening of the dialog ends — the answer lands only in the opening that
// asked for it.
const STAGED = batch({ id: 7, state: 'staged', appliedAt: null, updated: 40 })
const REVIEW = { batch: STAGED, rows: [] }
const UPLOAD_SENTENCE = 'El archivo no tiene filas debajo del encabezado.'
const UPLOAD_REFUSAL = { response: { status: 422, data: { message: UPLOAD_SENTENCE } } }

/** The import dialog, remounted on every open (v-if). */
function importDialog() {
	return wrapper.findComponent(ImportDialog)
}

/** The listed runs a person sees, filtered to what one lote's row says. */
function batchEntries(what) {
	return [...document.querySelectorAll('.import-dialog__batch')]
		.filter((entry) => entry.textContent.includes(what))
}

/** Sends the picker's Revisar and holds the upload open. */
async function heldUpload() {
	const request = hold('post')
	importDialog().vm.$emit('upload', new window.File(['código,producto\n'], 'planilla.csv'))
	return request
}

/** Sends a listed lote's Revisar and holds the reopen open. */
async function heldReopen(id) {
	const request = hold('get')
	importDialog().vm.$emit('openBatch', id)
	return request
}

/** Cerrar, then Importar planilla again on the list the server serves now. */
async function reopenImport(batches) {
	await clickInDialog('Cerrar')
	await openImport(batches)
}

describe('a late Revisar answer lands only in the dialog that asked (#72)', () => {
	it('an upload answered after a close and reopen stays out of the new picker', async () => {
		await openImport()
		const request = await heldUpload()
		await reopenImport([APPLIED, STAGED])

		await request.resolve(REVIEW)

		expect(importDialog().props('review')).toBe(null)
		expect(document.body.textContent).not.toContain('Lote #7 en revisión')
		// The reopened list already read the lote the upload staged.
		expect(importDialog().props('batches')).toEqual([APPLIED, STAGED])
		expect(batchEntries('Lote #7')).toHaveLength(1)
	})

	it('a refused upload answered after a reopen leaves the new picker with no error', async () => {
		await openImport()
		const request = await heldUpload()
		await reopenImport([APPLIED])

		await request.reject(UPLOAD_REFUSAL)

		expect(importDialog().props('error')).toBe('')
		expect(document.body.textContent).not.toContain(UPLOAD_SENTENCE)
		// isCurrent's own doctrine: the sentence is dropped, the log line stays.
		expect(console.error).toHaveBeenCalledWith('farmacia: could not stage the planilla (422)', expect.anything())
	})

	it('a reopen of a listed lote answered after a close and reopen stays out of the new picker', async () => {
		await openImport([STAGED])
		const request = await heldReopen(7)
		await reopenImport([APPLIED, STAGED])

		await request.resolve(REVIEW)

		expect(importDialog().props('review')).toBe(null)
		expect(document.body.textContent).not.toContain('Lote #7 en revisión')
	})

	it('the reopened picker is not busy while the old answer is still held', async () => {
		await openImport()
		const request = await heldUpload()
		await reopenImport([APPLIED, STAGED])

		// The stale flight's busy never reaches the new opening's picker.
		expect(importDialog().props('busy')).toBe(false)

		await request.resolve(REVIEW)
	})

	it('answering the old request leaves the reopened dialog busy until its own flight answers', async () => {
		await openImport()
		const request = await heldUpload()
		await reopenImport([APPLIED, STAGED])
		const fresh = await heldReopen(7)

		await request.resolve(REVIEW)

		// The new opening's own flight is still in the air.
		expect(importDialog().props('busy')).toBe(true)

		await fresh.resolve(REVIEW)

		expect(importDialog().props('busy')).toBe(false)
		expect(importDialog().props('review')).toEqual(REVIEW)
	})

	it('an upload answered while its dialog is open lands its review and lists its lote', async () => {
		await openImport()
		const request = await heldUpload()

		await request.resolve(REVIEW)

		expect(importDialog().props('review')).toEqual(REVIEW)
		expect(document.body.textContent).toContain('Lote #7 en revisión')
		// The upload's own lote joins the top of the list of runs.
		expect(importDialog().props('batches')).toEqual([STAGED, APPLIED])
		// Its own answer still releases the busy its flight set.
		expect(importDialog().props('busy')).toBe(false)
	})

	it('a reopen answered while its dialog is open lands its review', async () => {
		await openImport([STAGED])
		const request = await heldReopen(7)

		await request.resolve(REVIEW)

		expect(importDialog().props('review')).toEqual(REVIEW)
		expect(document.body.textContent).toContain('Lote #7 en revisión')
	})

	it('a refusal answered while its dialog is open shows its sentence', async () => {
		await openImport()
		const request = await heldUpload()

		await request.reject(UPLOAD_REFUSAL)

		expect(importDialog().props('error')).toBe(UPLOAD_SENTENCE)
		expect(document.body.textContent).toContain(UPLOAD_SENTENCE)
	})
})

const KEPT = 'farmacia.view'
const DEFAULTS = { lens: 'arsenal', query: '', showRetired: false, active: ['Arsenal Farmacológico'] }
function fails(name) {
	return () => {
		throw new window.DOMException(name, name)
	}
}

function navItems() {
	return wrapper.findAllComponents({ name: 'NcAppNavigationItem' })
}

/** Picks a lente the way a person does: its navigation entry's link. */
async function pickLens(name) {
	const item = navItems().find((candidate) => candidate.props('name') === name)
	await item.get('.app-navigation-entry-link').trigger('click')
}

/** What the person sees: the list's lente, search and Ver retirados, and the highlighted lente. */
function view() {
	const { filter, showRetired } = wrapper.getComponent(MedicationList).props()
	const active = navItems().filter((item) => item.props('active')).map((item) => item.props('name'))
	return { ...filter, showRetired, active }
}

/** The page the focus-reload loads: the app root mounted again. */
async function remount() {
	wrapper.unmount()
	wrapper = mount(App)
	await flushPromises()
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

	it('keeps the lente, search and Ver retirados across the focus-reload, once', async () => {
		await pickLens('Fármacos en embarazo')
		wrapper.getComponent(MedicationList).vm.$emit('update:query', 'amoxi')
		wrapper.getComponent(MedicationList).vm.$emit('update:showRetired', true)
		returnToWindow()
		expect(reload).toHaveBeenCalledTimes(1)

		await remount()
		expect(view()).toMatchObject({ lens: 'embarazo', query: 'amoxi', showRetired: true })
		expect(view().active).toEqual([])
		await remount()
		expect(view()).toEqual(DEFAULTS)
	})

	const keep = (value) => () => window.sessionStorage.setItem(KEPT, value)
	it.each([
		['nothing kept', () => {}],
		['accessor throws', () => vi.spyOn(window, 'sessionStorage', 'get').mockImplementation(fails('SecurityError'))],
		['malformed', keep('{')],
		['unknown lens', keep('{"lens":"pediatria","query":"x","showRetired":true}')],
		['query not a string', keep('{"lens":"renal","query":5,"showRetired":true}')],
		['showRetired not a boolean', keep('{"lens":"renal","query":"x","showRetired":"yes"}')],
	])('mounts the defaults and throws nothing: %s', async (_, arrange) => {
		const blocked = arrange()
		await remount()
		expect(view()).toEqual(DEFAULTS)
		expect(wrapper.find('.farmacia__state-failed').exists()).toBe(false)
		if (blocked) {
			expect(blocked).toHaveBeenCalled()
			blocked.mockRestore()
		}
		expect(window.sessionStorage.getItem(KEPT)).toBeNull()
	})

	it('a save that throws still reloads', async () => {
		const full = vi.spyOn(Object.getPrototypeOf(window.sessionStorage), 'setItem').mockImplementation(fails('QuotaExceededError'))
		returnToWindow()
		expect(full).toHaveBeenCalled()
		expect(reload).toHaveBeenCalledTimes(1)
	})

	it.each(['Agregar medicamento', 'Importar planilla', 'Exportar planilla', 'Categorías'])('a guarded focus neither reloads nor keeps a view: %s', async (text) => {
		await click(text)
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
	})

	afterEach(() => {
		vi.restoreAllMocks()
		vi.unstubAllGlobals()
	})

	/** The view each reload below owes the next mount: a lente, a search and Ver retirados. */
	async function pickTheView() {
		await pickLens('Fármacos en embarazo')
		wrapper.getComponent(MedicationList).vm.$emit('update:query', 'amoxi')
		wrapper.getComponent(MedicationList).vm.$emit('update:showRetired', true)
	}

	/** Each import reload, driven the way a person drives it. */
	const importReloads = [
		['the Cerrar of a Deshacer', async () => {
			axios.post.mockResolvedValueOnce({ data: REVERT })
			axios.get.mockResolvedValueOnce({ data: [REVERT, { ...APPLIED, undone: true }] })
			await clickInDialog('Deshacer')
			await clickInDialog('Cerrar')
		}],
		['an undo that lands after Cerrar', async () => {
			const undo = hold('post')
			await clickInDialog('Deshacer')
			await clickInDialog('Cerrar')
			await undo.resolve(REVERT)
		}],
		['a successful Aplicar', async () => {
			const upload = await heldUpload()
			await upload.resolve(REVIEW)
			axios.post.mockResolvedValueOnce({ data: APPLIED })
			await clickInDialog('Aplicar')
		}],
	]

	it.each(importReloads)('keeps the lente, search and Ver retirados across %s', async (_, drive) => {
		await pickTheView()
		await openImport()
		await drive()

		expect(reload).toHaveBeenCalledTimes(1)
		await remount()
		expect(view()).toMatchObject({ lens: 'embarazo', query: 'amoxi', showRetired: true })
	})

	it.each(importReloads)('still reloads when the storage save throws: %s', async (_, drive) => {
		const full = vi.spyOn(Object.getPrototypeOf(window.sessionStorage), 'setItem').mockImplementation(fails('QuotaExceededError'))
		await pickTheView()
		await openImport()
		await drive()

		expect(full).toHaveBeenCalled()
		expect(reload).toHaveBeenCalledTimes(1)
		await remount()
		expect(view()).toEqual(DEFAULTS)
	})

	/** Each import refusal, driven the way a person drives it. */
	const refusedImports = [
		['a refused Deshacer, also after Cerrar', async () => {
			axios.post.mockRejectedValueOnce({ response: { status: 422, data: { message: ALREADY_UNDONE } } })
			await clickInDialog('Deshacer')
			await clickInDialog('Cerrar')
		}],
		['a refused Aplicar', async () => {
			const upload = await heldUpload()
			await upload.resolve(REVIEW)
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

describe('the lente highlight over the retired screen (#73)', () => {
	it('no lente is highlighted while Ver retirados is on; both come back with Ver activos', async () => {
		await pickLens('Fármacos en embarazo')
		expect(view()).toEqual({ lens: 'embarazo', query: '', showRetired: false, active: ['Fármacos en embarazo'] })
		expect(rowNames()).toEqual(['Amoxicilina'])

		await click('Ver retirados')
		expect(view()).toEqual({ lens: 'embarazo', query: '', showRetired: true, active: [] })
		expect(rowNames()).toEqual(['Clorfenamina'])

		await click('Ver activos')
		expect(view()).toEqual({ lens: 'embarazo', query: '', showRetired: false, active: ['Fármacos en embarazo'] })
		expect(rowNames()).toEqual(['Amoxicilina'])
	})

	it('picking a lente while Ver retirados is on returns to the active list, highlighted', async () => {
		await pickLens('Fármacos en embarazo')
		await click('Ver retirados')
		await pickLens('Arsenal Farmacológico')
		expect(view()).toEqual(DEFAULTS)
		expect(rowNames()).toEqual(['Amoxicilina', 'Losartán'])
	})
})

// Both vocabularies use id 1, as the real tables can: a list stored under the
// wrong vocabulary would save the wrong ids silently.
const CATEGORIES_BUTTON = 'Gestionar categorías terapéuticas'
const ABASTECE_BUTTON = 'Gestionar canales de abastece'
const ADDED = { id: 2, slug: 'antibioticos', label: 'Antibióticos' }
const CATEGORIES_AFTER = [...STATE.categories, ADDED]
const ABASTECE_AFTER = [...STATE.abastece, ADDED]
const TAKEN = 'Ya existe una categoría con ese nombre.'
const TAKEN_REFUSAL = { response: { status: 422, data: { message: TAKEN } } }

/** The footer buttons are how a person opens either vocabulary. */
async function openVocabulary(buttonLabel) {
	await wrapper.get(`button[aria-label="${buttonLabel}"]`).trigger('click')
}

/** The dialog remounts on every open (v-if), so it is looked up fresh. */
function vocabularyDialog() {
	return wrapper.findComponent(VocabularyDialog)
}

async function closeVocabulary() {
	vocabularyDialog().vm.$emit('close')
	await nextTick()
}

/** Adds a word with the POST held open until the test answers it. */
async function heldWrite(buttonLabel) {
	await openVocabulary(buttonLabel)
	const request = hold('post')
	vocabularyDialog().vm.$emit('create', 'Antibióticos')
	return request
}

describe('App vocabulary writes (#41)', () => {
	it('a categories answer that lands after Cerrar replaces categories, not abastece', async () => {
		const request = await heldWrite(CATEGORIES_BUTTON)
		await closeVocabulary()

		await request.resolve(CATEGORIES_AFTER)

		expect(axios.post).toHaveBeenCalledWith('/apps/farmacia/categories', { label: 'Antibióticos' })
		expect(wrapper.vm.categories).toEqual(CATEGORIES_AFTER)
		expect(wrapper.vm.abastece).toEqual(STATE.abastece)
	})

	it('an abastece answer that lands in the Categorías dialog replaces abastece', async () => {
		const request = await heldWrite(ABASTECE_BUTTON)
		await closeVocabulary()
		await openVocabulary(CATEGORIES_BUTTON)

		await request.resolve(ABASTECE_AFTER)

		expect(wrapper.vm.abastece).toEqual(ABASTECE_AFTER)
		expect(wrapper.vm.categories).toEqual(STATE.categories)
		expect(vocabularyDialog().props('entries')).toEqual(STATE.categories)
	})

	it('a categories refusal does not show in the Abastece dialog', async () => {
		const request = await heldWrite(CATEGORIES_BUTTON)
		await closeVocabulary()
		await openVocabulary(ABASTECE_BUTTON)

		await request.reject(TAKEN_REFUSAL)

		expect(vocabularyDialog().props('error')).toBe('')
		expect(document.body.textContent).not.toContain(TAKEN)
		expect(console.error).toHaveBeenCalledWith('farmacia: could not write the vocabulary (422)', expect.anything())
	})

	it('with the dialog left open, a write replaces its own list and shows its own refusal', async () => {
		const answered = await heldWrite(CATEGORIES_BUTTON)
		await answered.resolve(CATEGORIES_AFTER)

		expect(wrapper.vm.categories).toEqual(CATEGORIES_AFTER)
		expect(vocabularyDialog().props('entries')).toEqual(CATEGORIES_AFTER)
		expect(wrapper.vm.abastece).toEqual(STATE.abastece)

		const refused = await heldWrite(CATEGORIES_BUTTON)
		await refused.reject(TAKEN_REFUSAL)

		expect(vocabularyDialog().props('error')).toBe(TAKEN)
	})
})

describe('App vocabulary writes: one at a time (#71)', () => {
	it('a second write while one is pending never leaves, and the one that flew lands', async () => {
		const request = await heldWrite(CATEGORIES_BUTTON)

		vocabularyDialog().vm.$emit('create', 'Antibióticos')
		vocabularyDialog().vm.$emit('remove', 'otros')
		await flushPromises()

		// One write at a time: the second create and the removal never left.
		expect(axios.post).toHaveBeenCalledTimes(1)
		expect(axios.delete).not.toHaveBeenCalled()
		expect(vocabularyDialog().props('busy')).toBe(true)

		await request.resolve(CATEGORIES_AFTER)

		// The write that flew is the one that lands, and the hold is gone.
		expect(wrapper.vm.categories).toEqual(CATEGORIES_AFTER)
		expect(vocabularyDialog().props('busy')).toBe(false)

		const removal = hold('delete')
		vocabularyDialog().vm.$emit('remove', 'otros')

		expect(axios.delete).toHaveBeenCalledWith('/apps/farmacia/categories/otros')
		await removal.resolve([])

		expect(wrapper.vm.categories).toEqual([])
		expect(vocabularyDialog().props('entries')).toEqual([])
	})

	it('a refusal releases the hold: the sentence shows and the next write is sent', async () => {
		const refused = await heldWrite(CATEGORIES_BUTTON)
		await refused.reject(TAKEN_REFUSAL)

		expect(vocabularyDialog().props('error')).toBe(TAKEN)
		expect(vocabularyDialog().props('busy')).toBe(false)

		const next = hold('post')
		vocabularyDialog().vm.$emit('create', 'Antibióticos')

		expect(axios.post).toHaveBeenCalledTimes(2)
		await next.resolve(CATEGORIES_AFTER)

		expect(wrapper.vm.categories).toEqual(CATEGORIES_AFTER)
	})
})

describe('App vocabulary writes: a late answer after Cerrar (#87)', () => {
	it('a refusal that lands after the same vocabulary is reopened does not show in it', async () => {
		const request = await heldWrite(CATEGORIES_BUTTON)
		await closeVocabulary()
		await openVocabulary(CATEGORIES_BUTTON)

		await request.reject(TAKEN_REFUSAL)

		expect(vocabularyDialog().props('error')).toBe('')
		expect(document.body.textContent).not.toContain(TAKEN)
		expect(console.error).toHaveBeenCalledWith('farmacia: could not write the vocabulary (422)', expect.anything())
	})

	it('an answer that lands after the same vocabulary is reopened still replaces the list it was sent for', async () => {
		const request = await heldWrite(CATEGORIES_BUTTON)
		await closeVocabulary()
		await openVocabulary(CATEGORIES_BUTTON)

		await request.resolve(CATEGORIES_AFTER)

		expect(wrapper.vm.categories).toEqual(CATEGORIES_AFTER)
		expect(vocabularyDialog().props('entries')).toEqual(CATEGORIES_AFTER)
		expect(wrapper.vm.abastece).toEqual(STATE.abastece)
	})
})

describe('the focus-reload waits for a write still in flight after Cerrar (#95)', () => {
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

	it('a vocabulary write still unanswered after Cerrar holds the reload, then replaces its own list', async () => {
		const request = await heldWrite(CATEGORIES_BUTTON)
		await closeVocabulary()

		returnToWindow()
		expect(reload).not.toHaveBeenCalled()

		await request.resolve(CATEGORIES_AFTER)

		expect(wrapper.vm.categories).toEqual(CATEGORIES_AFTER)

		// Nothing is in flight any more: the next return reloads, the
		// focus-reload's own doctrine (#42).
		returnToWindow()
		expect(reload).toHaveBeenCalledTimes(1)
	})

	it('an import write still unanswered after Cerrar holds the reload until the undo answer lands', async () => {
		const undo = hold('post')
		await openImport()
		await clickInDialog('Deshacer')
		await clickInDialog('Cerrar')

		returnToWindow()
		expect(reload).not.toHaveBeenCalled()

		await undo.resolve(REVERT)

		expect(reload).toHaveBeenCalledTimes(1)
	})

	it('two writes still in flight after Cerrar hold the reload until the last one lands', async () => {
		const undo = hold('post')
		await openImport()
		await clickInDialog('Deshacer')
		await clickInDialog('Cerrar')
		// A second write can still leave: Cerrar ends the import's opening,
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

		expect(wrapper.vm.categories).toEqual(CATEGORIES_AFTER)
		// The undo's owed reload ran the moment the last flight landed.
		expect(reload).toHaveBeenCalledTimes(1)

		returnToWindow()
		expect(reload).toHaveBeenCalledTimes(2)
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

	it('shows no write or export action', () => {
		expect(rowNames()).toEqual(['Amoxicilina', 'Losartán'])
		for (const text of ['Importar planilla', 'Exportar planilla', 'Agregar medicamento', 'Categorías', 'Abastece', 'Ver retirados']) {
			expect(button(text)).toBeUndefined()
		}
	})

	it('opens a record read-only', async () => {
		await select('Amoxicilina')

		expect(sidebarName()).toBe('Amoxicilina')
		expect(guardar().exists()).toBe(false)
		for (const text of ['Retirar del arsenal', 'Agregar', 'Restaurar']) {
			expect(button(text)).toBeUndefined()
		}
		const sections = wrapper.findAll('form fieldset')
		expect(sections).toHaveLength(5)
		expect(sections.slice(0, 4).every((section) => section.element.disabled)).toBe(true)
		// NcSelect and the checkboxes keep their own lock, outside the fieldsets'.
		expectEveryControlLocked(16)
	})

	it('ignores a kept retired view', () => {
		wrapper.unmount()
		window.sessionStorage.setItem('farmacia.view', JSON.stringify({ lens: 'arsenal', query: '', showRetired: true }))
		wrapper = mount(App)

		expect(rowNames()).toEqual(['Amoxicilina', 'Losartán'])
	})

	it('shows the failure card when the page does not say who is viewing', () => {
		wrapper.unmount()
		delete STATE.edits
		wrapper = mount(App)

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
		mg: '50 mg',
		presentacion: 'Comprimido',
		categoryId: 1,
		indicacion: 'Depresión',
		dosificacion: '1 al día',
		restricciones: ['Solo con receta'],
		fdaEmbarazo: 'X',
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
	})

	const cells = (row) => wrapper.findAll('tbody tr')[row].findAll('td').map((cell) => cell.text())
	const headers = () => wrapper.findAll('thead th')
	const sortBy = (title) => headers().find((th) => th.text().startsWith(title)).find('button').trigger('click')
	const sorted = () => headers().filter((th) => th.attributes('aria-sort'))
		.map((th) => `${th.text().replace(/[↑↓]/g, '').trim()} ${th.attributes('aria-sort')}`)

	it('shows every field without opening the Medicamento, in one table ordered by name', () => {
		show()

		expect(headers().map((th) => th.text().replace('↑', '').trim()))
			.toEqual(['Medicamento', 'Indicación y dosis', 'Embarazo', 'Ajuste renal', 'GES', 'Abastece', 'Comentarios'])
		expect(rowNames()).toEqual(['Aerocámara', 'Sertralina 50 mg'])
		const [name, use, pregnancy, renal, ges, channels, comments] = cells(1)
		for (const text of ['Comprimido · F-007', 'Riesgo colinérgico', 'Trazador']) {
			expect(name).toContain(text)
		}
		for (const text of ['Depresión', '1 al día', 'Solo con receta']) {
			expect(use).toContain(text)
		}
		expect([pregnancy, renal, ges, channels, comments]).toEqual(['Categoría X', 'Reducir dosis', '34, 85', 'CESFAM', 'Comprar en CESFAM'])
		expect(cells(0).slice(2, 4)).toEqual(['Sin dato', 'Sin dato'])
		expect(wrapper.findAll('tbody tr')[0].findAll('td')[1].element.children.length).toBe(0)
		expect(cells(0)[0]).not.toContain('Trazador')
		expect(cells(0)[0]).not.toContain('Riesgo colinérgico')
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
		expect(headers().filter((th) => th.find('button').exists())).toHaveLength(3)
	})

	it('shows the same as cards from «Tarjetas», and back with «Tabla»', async () => {
		show()
		const table = () => wrapper.find('table')
		const fields = cells(1)

		await click('Tarjetas')
		expect(table().classes()).toContain('medication-list__table--cards')
		expect(button('Tarjetas').attributes('aria-pressed')).toBe('true')
		expect(cells(1)).toEqual(fields)

		await click('Tabla')
		expect(table().classes()).not.toContain('medication-list__table--cards')
	})

	it.each([[390, true], [600, true], [601, false]])('a %ipx screen shows cards: %s', (viewport, cards) => {
		show(viewport)

		expect(wrapper.find('table').classes().includes('medication-list__table--cards')).toBe(cards)
		expect(button('Tarjetas') === undefined).toBe(cards)
	})

	it('follows a screen that turns into a phone', async () => {
		show(601)
		window.innerWidth = 390
		window.dispatchEvent(new window.Event('resize'))
		await nextTick()

		expect(wrapper.find('table').classes()).toContain('medication-list__table--cards')
	})

	it('marks X apart from D, leaves the other categories unmarked, and tags a retired row', async () => {
		show()
		const tag = () => wrapper.findAll('tbody tr')[1].findAll('td')[2].find('.medication-list__tag').classes()
		expect(tag()).toContain('medication-list__tag--error')

		for (const [fdaEmbarazo, classes] of [['D', ['medication-list__tag', 'medication-list__tag--warning']], ['C', ['medication-list__tag']]]) {
			STATE.medications = [EMPTY, { ...FULL, fdaEmbarazo }]
			wrapper.unmount()
			wrapper = mount(App)
			expect(tag()).toEqual(classes)
		}

		expect(wrapper.text()).not.toContain('Retirado')
		await click('Ver retirados')
		expect(cells(0)[0]).toContain('Retirado')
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

		expect(sidebarName()).toBe('Marca')
	})
})
