<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="trazadores-page">
		<div class="trazadores-page__head">
			<h2>Trazadores</h2>
			<NcButton variant="secondary" @click="$emit('close')">
				← Volver a medicamentos
			</NcButton>
		</div>
		<p>Tú decides cuáles sigue tu farmacia: agrega o quita cuando quieras.</p>

		<NcNoteCard v-if="error !== ''" type="error">
			{{ error }}
		</NcNoteCard>

		<div class="trazadores-page__add">
			<NcSelect
				v-model="chosen"
				class="trazadores-page__select"
				inputLabel="Medicamento para agregar como trazador"
				placeholder="Elige un medicamento"
				:options="options" />
			<NcButton
				variant="primary"
				:disabled="busy || chosen === null"
				@click="$emit('mark', { id: chosen.id, trazador: true })">
				Agregar
			</NcButton>
		</div>

		<ul class="trazadores-page__list">
			<li v-for="m in trazadores" :key="m.id" class="trazadores-page__row">
				<span class="trazadores-page__text">
					<span class="trazadores-page__name">{{ medicationName(m) }}</span>
					<small>{{ detail(m) }}</small>
				</span>
				<NcButton
					variant="tertiary"
					:aria-label="`Quitar «${medicationName(m)}» de los trazadores`"
					:disabled="busy"
					@click="$emit('mark', { id: m.id, trazador: false })">
					Quitar
				</NcButton>
			</li>
		</ul>

		<p v-if="trazadores.length === 0" class="trazadores-page__empty">
			Todavía no hay trazadores.
		</p>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { medicationName } from '../filters.js'

export default {
	name: 'TrazadoresPage',

	components: { NcButton, NcNoteCard, NcSelect },

	props: {
		/** The active Medicamentos. */
		medications: { type: Array, required: true },
		/** Why the last write was refused. */
		error: { type: String, default: '' },
		/** Whether App.vue's write is in flight: the write controls stay disabled. */
		busy: { type: Boolean, default: false },
	},

	emits: ['close', 'mark'],

	data() {
		return { chosen: null }
	},

	computed: {
		trazadores() {
			return this.medications.filter((m) => m.trazador)
		},

		options() {
			return this.medications.filter((m) => !m.trazador)
				.map((m) => ({ id: m.id, label: `${medicationName(m)} · ${this.detail(m)}` }))
		},
	},

	watch: {
		// The chosen one was added: the selector empties. A refusal keeps it.
		options(options) {
			if (this.chosen !== null && !options.some((option) => option.id === this.chosen.id)) {
				this.chosen = null
			}
		},
	},

	methods: {
		medicationName,

		detail(m) {
			return [m.codigo, m.presentacion].filter(Boolean).join(' · ')
		},
	},
}
</script>

<style scoped>
.trazadores-page {
	max-width: 48rem;
	padding: calc(var(--default-grid-baseline) * 4);
}

.trazadores-page__head,
.trazadores-page__add,
.trazadores-page__row {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
	justify-content: space-between;
}

.trazadores-page__add {
	align-items: end;
	margin-bottom: calc(var(--default-grid-baseline) * 2);
}

.trazadores-page__select,
.trazadores-page__text {
	flex: 1 1 12rem;
}

.trazadores-page__list {
	list-style: none;
	padding: 0;
	margin: 0;
}

.trazadores-page__text {
	display: flex;
	flex-direction: column;
	overflow-wrap: anywhere;
}

.trazadores-page__text small,
.trazadores-page__empty {
	color: var(--color-text-maxcontrast);
}
</style>
