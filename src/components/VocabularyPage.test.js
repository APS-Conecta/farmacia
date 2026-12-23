import { mount } from '@vue/test-utils'
// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import VocabularyPage from './VocabularyPage.vue'

const ENTRIES = [{ id: 1, slug: 'renombrable', label: 'Renombrable' }]
const RENAMED = [{ id: 1, slug: 'renombrable', label: 'Nuevo nombre' }]

function page(entries = ENTRIES, extra = {}) {
	return mount(VocabularyPage, {
		props: {
			which: 'categories',
			entries,
			uses: {},
			error: '',
			...extra,
		},
		// Some reads below go through the document.
		attachTo: document.body,
	})
}

/** Opens the rename field on the first row, the way a person does. */
async function openRename() {
	const name = [...document.querySelectorAll('.vocabulary-page__name')][0]
	name.click()
	await nextTick()
}

// The reads below go through the document: unmount here so a failing test
// cannot leave its DOM for the next one to query.
let wrapper
afterEach(() => wrapper?.unmount())

describe('VocabularyPage rename (L2-20)', () => {
	it('keeps the field open and the typed label when the write is refused', async () => {
		const wrapper = page()
		await openRename()

		wrapper.vm.draftLabel = 'Corrección escritada'
		await wrapper.vm.commitRename(ENTRIES[0])

		// The parent answered nothing new (a refusal): the entries prop did
		// not change, so the watcher stays silent and the text stays.
		expect(wrapper.vm.editing).toBe('renombrable')
		expect(wrapper.vm.draftLabel).toBe('Corrección escritada')
		wrapper.unmount()
	})

	it('closes the field when the rename lands — the fresh entries prop', async () => {
		const wrapper = page()
		await openRename()

		wrapper.vm.draftLabel = 'Nuevo nombre'
		await wrapper.vm.commitRename(ENTRIES[0])
		expect(wrapper.vm.editing).toBe('renombrable')

		// Success is observable: the write answers with the whole fresh
		// list down the prop, and THAT closes the field.
		await wrapper.setProps({ entries: RENAMED })
		await nextTick()

		expect(wrapper.vm.editing).toBeNull()
		wrapper.unmount()
	})

	it('still closes a rename to the same name — a close, not a round trip', async () => {
		const wrapper = page()
		await openRename()

		await wrapper.vm.commitRename(ENTRIES[0])

		expect(wrapper.vm.editing).toBeNull()
		expect(wrapper.emitted('update')).toBeUndefined()
		wrapper.unmount()
	})

	it('clears the adder text when the add lands — the fresh entries prop', async () => {
		const wrapper = page()
		wrapper.vm.newLabel = 'Nueva categoría'
		await wrapper.vm.commitAdd()

		expect(wrapper.vm.newLabel).toBe('Nueva categoría')
		expect(wrapper.emitted('create')).toEqual([['Nueva categoría']])

		await wrapper.setProps({ entries: [...ENTRIES, { id: 2, slug: 'nueva', label: 'Nueva categoría' }] })
		await nextTick()

		expect(wrapper.vm.newLabel).toBe('')
		wrapper.unmount()
	})
})

describe('VocabularyPage landed writes', () => {
	it('keeps unsent adder text when a rename lands', async () => {
		wrapper = page()
		wrapper.vm.newLabel = 'Antihipertensivos'
		await openRename()
		wrapper.vm.draftLabel = 'Nuevo nombre'
		await wrapper.vm.commitRename(ENTRIES[0])

		await wrapper.setProps({ entries: RENAMED })

		expect(wrapper.vm.newLabel).toBe('Antihipertensivos')
		expect(wrapper.vm.editing).toBeNull()
	})

	it('keeps an open rename and its text when an add lands', async () => {
		wrapper = page()
		await openRename()
		wrapper.vm.draftLabel = 'Corrección'
		wrapper.vm.newLabel = '  X  '
		await wrapper.vm.commitAdd()
		expect(wrapper.emitted('create')).toEqual([['X']])

		await wrapper.setProps({ entries: [...ENTRIES, { id: 2, slug: 'x', label: 'X' }] })

		expect(wrapper.vm.editing).toBe('renombrable')
		expect(wrapper.vm.draftLabel).toBe('Corrección')
		expect(wrapper.vm.newLabel).toBe('')
	})

	it('keeps adder text typed after sending when the earlier add lands', async () => {
		wrapper = page()
		wrapper.vm.newLabel = 'A'
		await wrapper.vm.commitAdd()
		wrapper.vm.newLabel = 'B'

		await wrapper.setProps({ entries: [...ENTRIES, { id: 2, slug: 'a', label: 'A' }] })

		expect(wrapper.vm.newLabel).toBe('B')
	})

	it('keeps refused adder text when a later removal lands', async () => {
		wrapper = page()
		wrapper.vm.newLabel = 'Antihipertensivos'
		await wrapper.vm.commitAdd()

		await wrapper.setProps({ error: 'Ya existe una categoría con ese nombre.' })
		await wrapper.setProps({ entries: [] })

		expect(wrapper.vm.newLabel).toBe('Antihipertensivos')
	})

	it('shows a word added again after its removal landed unarmed', async () => {
		wrapper = page()
		document.querySelector('[aria-label="Quitar «Renombrable»"]').click()
		await nextTick()
		const row = document.querySelector('.vocabulary-page__confirm').closest('li')
		;[...row.querySelectorAll('button')].find((button) => button.textContent.trim() === 'Quitar').click()
		expect(wrapper.emitted('remove')).toEqual([['renombrable']])

		await wrapper.setProps({ entries: [] })
		await wrapper.setProps({ entries: [{ ...ENTRIES[0] }] })

		expect(document.querySelector('.vocabulary-page__confirm')).toBeNull()
		expect(document.querySelector('.vocabulary-page__name').textContent.trim()).toBe('Renombrable')
		expect(document.querySelector('[aria-label="Quitar «Renombrable»"]')).not.toBeNull()
	})

	it('keeps Quitar armed on a row still listed when an add lands', async () => {
		wrapper = page()
		document.querySelector('[aria-label="Quitar «Renombrable»"]').click()
		await nextTick()
		wrapper.vm.newLabel = 'X'
		await wrapper.vm.commitAdd()

		await wrapper.setProps({ entries: [...ENTRIES, { id: 2, slug: 'x', label: 'X' }] })

		expect(wrapper.vm.confirming).toBe('renombrable')
		expect(document.querySelector('.vocabulary-page__confirm')).not.toBeNull()
	})
})

describe('VocabularyPage busy writes (#71)', () => {
	/** The button the page shows, by its text. */
	function buttonInPage(text) {
		return [...document.querySelectorAll('button')]
			.find((candidate) => candidate.textContent.trim() === text)
	}

	/** The Enter key a person presses in one of the page's fields. */
	async function pressEnter(field) {
		field.dispatchEvent(new window.KeyboardEvent('keyup', { key: 'Enter', bubbles: true }))
		await nextTick()
	}

	it('a busy page disarms Agregar, Guardar and the confirm-row Quitar, and Enter emits nothing', async () => {
		wrapper = page(ENTRIES, { busy: true })
		wrapper.vm.newLabel = 'Nueva categoría'
		await nextTick()

		// The adder: Agregar stays disabled with text in it, Enter emits nothing.
		expect(buttonInPage('Agregar').disabled).toBe(true)
		await pressEnter(document.querySelector('.vocabulary-page__add input'))
		expect(wrapper.emitted('create')).toBeUndefined()

		// The confirm row: its Quitar stays disabled while the removal flies.
		document.querySelector('[aria-label="Quitar «Renombrable»"]').click()
		await nextTick()
		expect(buttonInPage('Quitar').disabled).toBe(true)
		buttonInPage('Cancelar').click()
		await nextTick()

		// The rename field: Guardar stays disabled with text in it, Enter
		// emits nothing and the field stays open on its typed text.
		await openRename()
		wrapper.vm.draftLabel = 'Nuevo nombre'
		await nextTick()
		expect(buttonInPage('Guardar').disabled).toBe(true)
		await pressEnter(document.querySelector('.vocabulary-page__row input'))
		expect(wrapper.emitted('update')).toBeUndefined()
		expect(wrapper.vm.editing).toBe('renombrable')
		expect(wrapper.vm.draftLabel).toBe('Nuevo nombre')
	})

	it('once the parent clears busy, the adder still holds its refused text and sends again', async () => {
		wrapper = page(ENTRIES, { busy: true })
		wrapper.vm.newLabel = 'Antibióticos'

		// Enter while a write flies: nothing is sent, nothing is lost.
		await pressEnter(document.querySelector('.vocabulary-page__add input'))
		expect(wrapper.emitted('create')).toBeUndefined()

		// The write was refused: busy clears, the sentence shows, the text stays.
		await wrapper.setProps({ busy: false, error: 'Ya existe una categoría con ese nombre.' })
		expect(wrapper.vm.newLabel).toBe('Antibióticos')

		await pressEnter(document.querySelector('.vocabulary-page__add input'))
		expect(wrapper.emitted('create')).toEqual([['Antibióticos']])
	})
})

describe('VocabularyPage Niveles de lactancia (#212)', () => {
	const LEVELS = [
		{ id: 3, slug: 3, label: 'Evitar', colour: 'red' },
		{ id: 2, slug: 2, label: 'Compatible', colour: 'green' },
	]
	const button = (label) => document.querySelector(`[aria-label="${label}"]`)

	it('moves a level up or down, and not past either end', async () => {
		wrapper = page(LEVELS, { which: 'levels' })

		expect(button('Subir «Evitar»').disabled).toBe(true)
		expect(button('Bajar «Compatible»').disabled).toBe(true)
		button('Bajar «Evitar»').click()
		button('Subir «Compatible»').click()
		await nextTick()

		expect(wrapper.emitted('update')).toEqual([[{ slug: 3, move: 1 }], [{ slug: 2, move: -1 }]])
	})

	it('recolours a level among the four colours, only when the colour changes', async () => {
		wrapper = page(LEVELS, { which: 'levels' })
		const select = wrapper.findAllComponents({ name: 'NcSelect' })[0]

		expect(select.props('options').map((o) => o.label)).toEqual(['Rojo', 'Naranja', 'Verde', 'Gris'])
		select.vm.$emit('update:modelValue', select.props('options')[0])
		select.vm.$emit('update:modelValue', select.props('options')[3])

		expect(wrapper.emitted('update')).toEqual([[{ slug: 3, colour: 'grey' }]])
	})

	it('a vocabulary of words offers neither colour nor order', () => {
		wrapper = page()

		expect(wrapper.findAllComponents({ name: 'NcSelect' })).toHaveLength(0)
		expect(document.body.textContent).not.toContain('FDA')
	})
})
