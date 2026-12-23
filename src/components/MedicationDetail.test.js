import { mount } from '@vue/test-utils'
// @vitest-environment jsdom
import { describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import MedicationDetail from './MedicationDetail.vue'
import { blankDraft, draftFrom, FDA_OPTIONS } from '../payload.js'

/**
 * The L2-16 pin, tested the way the app achieves it: the key lives on
 * App.vue's sidebar, so an ISOLATED setProps would never remount. The host
 * below carries :key="draft.key" — the same key the app's sidebar has — and
 * a refactor that drops the keyed mount goes red here, not in a person's
 * face two records later.
 */
const Host = defineComponent({
	components: { MedicationDetail },
	data() {
		return { draft: draftFrom({ id: 1, producto: 'A', retired: false }) }
	},
	render() {
		return h(MedicationDetail, {
			key: this.draft.key,
			draft: this.draft,
			canEdit: true,
			categories: [],
			abastece: [],
			breastfeedingLevels: [],
		})
	},
})

function detailOf(wrapper) {
	return wrapper.getComponent(MedicationDetail)
}

function buttonNamed(wrapper, name) {
	return wrapper.findAll('button').find((button) => button.text() === name)
}

describe('MedicationDetail inside a keyed host (L2-16)', () => {
	it('resets an armed Retirar when the record changes', async () => {
		const wrapper = mount(Host)

		// Arm the two-step confirm on record A.
		await buttonNamed(detailOf(wrapper), 'Retirar').trigger('click')
		expect(detailOf(wrapper).text()).toContain('Sale de la lista')

		// Select record B: the key changes, the sidebar remounts, the armed
		// confirm must not cross records.
		wrapper.vm.draft = draftFrom({ id: 2, producto: 'B', retired: false })
		await nextTick()

		expect(detailOf(wrapper).text()).not.toContain('Sale de la lista')
		expect(buttonNamed(detailOf(wrapper), 'Editar')).toBeDefined()
	})

	it('offers each FDA letter of payload.js with its meaning (L2-18)', () => {
		const wrapper = mount(MedicationDetail, {
			props: { draft: blankDraft(), categories: [], abastece: [], breastfeedingLevels: [], editing: true },
		})

		const fda = wrapper.findAllComponents({ name: 'NcSelect' })
			.find((select) => select.props('inputLabel') === 'Categoría FDA en embarazo')
		expect(fda.props('options').map((option) => option.label)).toEqual([
			'A · Sin riesgo en estudios',
			'B · Sin riesgo en animales',
			'C · Riesgo no descartado',
			'D · Riesgo demostrado',
			'X · Contraindicado',
		])
		expect(fda.props('options').map((option) => option.id)).toEqual(FDA_OPTIONS)
	})

	it('disarms Retirar when the same record is retired and restored', async () => {
		const wrapper = mount(Host)
		const detail = detailOf(wrapper)

		await buttonNamed(detail, 'Retirar').trigger('click')
		expect(buttonNamed(detail, 'Cancelar')).toBeDefined()

		// A fresh draft with the same id, so the keyed sidebar patches this
		// instance instead of remounting it.
		wrapper.vm.draft = draftFrom({ id: 1, producto: 'A', retired: true })
		await nextTick()
		expect(buttonNamed(detail, 'Restaurar')).toBeDefined()
		expect(buttonNamed(detail, 'Editar')).toBeUndefined()
		expect(detail.text()).toContain('Está retirado: no aparece en la lista.')
		wrapper.vm.draft = draftFrom({ id: 1, producto: 'A', retired: false })
		await nextTick()

		expect(detailOf(wrapper).vm).toBe(detail.vm)
		expect(buttonNamed(detail, 'Editar')).toBeDefined()
		expect(buttonNamed(detail, 'Cancelar')).toBeUndefined()
	})

	it('disarms on Cancelar and emits retire once on the second Retirar', async () => {
		const wrapper = mount(Host)
		const detail = detailOf(wrapper)

		await buttonNamed(detail, 'Retirar').trigger('click')
		await buttonNamed(detail, 'Cancelar').trigger('click')
		expect(buttonNamed(detail, 'Cancelar')).toBeUndefined()

		await buttonNamed(detail, 'Retirar').trigger('click')
		expect(detail.emitted('retire')).toBeUndefined()
		await buttonNamed(detail, 'Retirar').trigger('click')
		expect(detail.emitted('retire')).toHaveLength(1)
	})

	it('shows every filled-in field of a full record on the ficha, grouped', () => {
		const draft = draftFrom({
			id: 1,
			codigo: 'F-001',
			producto: 'Marca',
			mg: '50',
			unit: 'mg',
			presentacion: 'Comprimido',
			categoryId: 1,
			programa: 'Salud mental',
			trazador: true,
			ges: [34, 85],
			restricciones: ['Uno', 'Dos'],
			abastece: [2],
			indicacion: 'Ind',
			dosificacion: 'Dos al día',
			precauciones: 'Pre',
			observaciones: 'Obs',
			riesgoColinergicoAm: true,
			fdaEmbarazo: 'X',
			ajusteRenal: 'Reducir',
		})
		const wrapper = mount(MedicationDetail, {
			props: { draft, categories: [{ id: 1, label: 'Otros' }], abastece: [{ id: 2, label: 'CESFAM' }], breastfeedingLevels: [] },
		})

		expect(wrapper.findAll('h3').map((h) => h.text()))
			.toEqual(['Seguridad', 'Uso clínico', 'Comentarios de farmacia', 'Cobertura', 'Identificación'])
		expect(wrapper.findAll('dd').map((dd) => dd.element.textContent.trim())).toEqual([
			'Categoría X',
			'Sin dato',
			'Reducir',
			'Riesgo colinérgico',
			'Ind',
			'Dos al día',
			'Pre',
			'Uno\nDos',
			'Obs',
			'34, 85',
			'Salud mental',
			'CESFAM',
			'Sí',
			'F-001',
			'50 mg',
			'Comprimido',
			'Otros',
		])
		expect(wrapper.text()).not.toContain('Está retirado')
	})

	it.each([
		['Ana Prueba', 'Actualizado el 22-12-2026 por Ana Prueba'],
		[null, 'Actualizado el 22-12-2026'],
	])('ends the ficha with the day of the last change and its person (%s)', (updatedBy, line) => {
		process.env.TZ = 'America/Santiago'
		// The server stamps UTC: 01:00 on the 23rd is still the 22nd in Chile.
		const draft = draftFrom({ id: 1, updatedAt: '2026-12-23 01:00:00', updatedBy })
		const wrapper = mount(MedicationDetail, { props: { draft, categories: [], abastece: [], breastfeedingLevels: [] } })

		expect(wrapper.find('.medication-detail__hint').text()).toBe(line)
	})

	it.each([
		['a reader', false, false],
		['a retired record', true, true],
	])('shows %s the mark without its button', (_, canEdit, retired) => {
		const draft = draftFrom({ id: 1, retired, unavailableSince: '2026-12-20 12:00:00' })
		const wrapper = mount(MedicationDetail, { props: { draft, canEdit, categories: [], abastece: [], breastfeedingLevels: [] } })

		expect(wrapper.text()).toContain('Sin disponibilidad desde el 20-12-2026')
		expect(wrapper.text()).not.toContain('Marcar')
	})
})
