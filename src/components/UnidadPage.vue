<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="unidad-page">
		<div class="unidad-page__head">
			<h2>Falta la unidad</h2>
			<NcButton variant="secondary" @click="$emit('close')">
				← Volver a medicamentos
			</NcButton>
		</div>
		<p v-if="rows.length > 0">
			Elige la unidad de cada uno, o marca varios y asígnales la misma.
		</p>

		<NcNoteCard v-if="error !== ''" type="error">
			{{ error }}
		</NcNoteCard>

		<template v-if="rows.length > 0">
			<div class="unidad-page__bulk">
				<UnitSelect
					v-model="unit"
					class="unidad-page__select"
					inputLabel="Unidad para los marcados"
					:recordedUnits="recordedUnits"
					:disabled="busy" />
				<NcButton
					variant="primary"
					:disabled="busy || !unit || tickedIds.length === 0"
					@click="$emit('assign', { ids: tickedIds, unit })">
					Asignar a los marcados
				</NcButton>
			</div>

			<ul class="unidad-page__list">
				<li v-for="m in rows" :key="m.id" class="unidad-page__row">
					<NcCheckboxRadioSwitch
						v-model="ticked"
						class="unidad-page__text"
						name="unidad-ticked"
						:value="String(m.id)"
						:disabled="busy">
						<span class="unidad-page__name">{{ unitlessName(m) }}</span>
						<small class="unidad-page__detail">{{ [m.codigo, m.presentacion].filter(Boolean).join(' · ') }}</small>
					</NcCheckboxRadioSwitch>
					<UnitSelect
						class="unidad-page__select"
						:modelValue="null"
						:ariaLabelCombobox="`Unidad de ${unitlessName(m)}`"
						placeholder="Elige la unidad"
						:recordedUnits="recordedUnits"
						:disabled="busy"
						@update:modelValue="$event && $emit('assign', { ids: [m.id], unit: $event })" />
				</li>
			</ul>
		</template>

		<p v-else>
			Todos los medicamentos tienen su unidad.
		</p>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import UnitSelect from './UnitSelect.vue'
import { unitlessName } from '../filters.js'

export default {
	name: 'UnidadPage',

	components: { NcButton, NcCheckboxRadioSwitch, NcNoteCard, UnitSelect },

	props: {
		/** The active Medicamentos whose value has no unit, in the order shown. */
		rows: { type: Array, required: true },
		recordedUnits: { type: Array, required: true },
		/** Why the last writes were refused. */
		error: { type: String, default: '' },
		/** Whether App.vue's write is in flight: the write controls stay disabled. */
		busy: { type: Boolean, default: false },
	},

	emits: ['close', 'assign'],

	data() {
		// NcCheckboxRadioSwitch's group model holds strings.
		return { ticked: [], unit: null }
	},

	computed: {
		/** The ticked rows still listed: a completed one has left. */
		tickedIds() {
			return this.rows.filter((m) => this.ticked.includes(String(m.id))).map((m) => m.id)
		},
	},

	methods: { unitlessName },
}
</script>

<style scoped>
.unidad-page {
	max-width: 48rem;
	padding: calc(var(--default-grid-baseline) * 4);
}

.unidad-page__head,
.unidad-page__bulk,
.unidad-page__row {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
	justify-content: space-between;
}

.unidad-page__bulk {
	align-items: end;
	margin-bottom: calc(var(--default-grid-baseline) * 2);
}

.unidad-page__text {
	flex: 1 1 12rem;
	overflow-wrap: anywhere;
}

.unidad-page__select {
	flex: 0 1 16rem;
}

.unidad-page__list {
	list-style: none;
	padding: 0;
	margin: 0;
}

.unidad-page__detail {
	display: block;
	color: var(--color-text-maxcontrast);
}
</style>
