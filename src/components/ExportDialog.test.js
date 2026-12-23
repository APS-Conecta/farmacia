// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ExportDialog from './ExportDialog.vue'

describe('ExportDialog', () => {
	it('says one Medicamento in the singular before exporting it', async () => {
		const dialog = mount(ExportDialog, { props: { count: 1 }, attachTo: document.body })
		await flushPromises()

		expect(document.body.textContent).toContain('Descarga el medicamento activo con todas sus columnas.')
		dialog.unmount()
	})
})
