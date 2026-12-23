<template>
	<!--
		Said before the download runs — the import page's own doctrine,
		mirrored: the person knows what the file carries before the browser
		opens a save box. The download itself stays App.vue's (the S5
		doctrine: App.vue owns every request), so this component only says
		what the file is and emits the format picked.
	-->
	<NcDialog name="Exportar medicamentos" @closing="$emit('close')">
		<p class="export-dialog__hint">
			Descarga {{ count === 1 ? 'el medicamento activo' : `los ${count} medicamentos activos` }} con todas sus columnas.
			Los retirados no van. Puedes editar el archivo y volver a importarlo.
		</p>

		<template #actions>
			<NcButton variant="tertiary" @click="$emit('close')">
				Cancelar
			</NcButton>
			<NcButton variant="secondary" @click="$emit('download', 'csv')">
				CSV
			</NcButton>
			<NcButton variant="primary" @click="$emit('download', 'xlsx')">
				Excel
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'

export default {
	name: 'ExportDialog',

	components: { NcButton, NcDialog },

	props: {
		/** The active Medicamentos the file will carry. */
		count: { type: Number, required: true },
	},

	emits: ['close', 'download'],
}
</script>

<style scoped>
.export-dialog__hint {
	color: var(--color-text-maxcontrast);
	margin: 0;
}
</style>
