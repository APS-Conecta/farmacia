<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- The unit selector the form and «Falta la unidad» share: by kind, and one that is missing can be typed. -->
<template>
	<NcSelect :options="options" taggable>
		<template #option="{ label }">
			{{ label }}
			<small class="unit-select__kind">{{ unitKind(label) }}</small>
		</template>
	</NcSelect>
</template>

<script>
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { unitKind, unitOptions } from '../payload.js'

export default {
	name: 'UnitSelect',

	components: { NcSelect },

	props: {
		/** The unit of every stored Medicamento: the ones an editor typed are suggested again. */
		recordedUnits: { type: Array, default: () => [] },
	},

	computed: {
		options() {
			return unitOptions(this.recordedUnits)
		},
	},

	methods: { unitKind },
}
</script>

<style scoped>
.unit-select__kind {
	color: var(--color-text-maxcontrast);
}
</style>
