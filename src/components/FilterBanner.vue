<!--
  SPDX-FileCopyrightText: 2026 APS Conecta
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="filter-banner">
		<div class="filter-banner__top">
			<!-- type="search": the browser draws its own clear button and handles Escape. -->
			<NcTextField
				class="filter-banner__search"
				:modelValue="filter.query"
				type="search"
				label="Buscar"
				:showTrailingButton="filter.query !== ''"
				trailingButtonLabel="Limpiar la búsqueda"
				@update:modelValue="set('query', $event)"
				@trailingButtonClick="set('query', '')" />
			<NcButton
				v-if="phone"
				variant="secondary"
				:aria-expanded="String(open)"
				@click="open = !open">
				{{ activeCount(filter) ? `Filtros (${activeCount(filter)})` : 'Filtros' }}
			</NcButton>
			<NcButton variant="secondary" @click="$emit('print')">
				<template #icon>
					<PrinterIcon />
				</template>
				Imprimir
			</NcButton>
		</div>

		<div v-show="!phone || open">
			<div
				v-for="row in rows"
				:key="row.name"
				class="filter-banner__row"
				:role="row.name ? 'group' : undefined"
				:aria-label="row.name || undefined">
				<strong v-if="row.name">{{ row.name }}</strong>
				<NcSelect
					v-for="dropdown in row.dropdowns"
					:key="dropdown.key"
					class="filter-banner__dropdown"
					:class="{ 'filter-banner__dropdown--active': filter[dropdown.key] }"
					:inputLabel="dropdown.label"
					:modelValue="dropdown.options.find((option) => option.id === filter[dropdown.key]) ?? null"
					:options="dropdown.options"
					placeholder="Todos"
					@update:modelValue="set(dropdown.key, $event?.id ?? '')">
					<!-- NcSelect's own cuts the middle of a label, where the meaning is: an option wraps, the choice cuts its end, or wraps in a narrow list. -->
					<template #option="option">
						<span class="filter-banner__option">{{ option.label }}</span>
					</template>
					<template #selected-option="option">
						<span class="filter-banner__selected">{{ option.label }}</span>
					</template>
				</NcSelect>
			</div>
		</div>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import PrinterIcon from 'vue-material-design-icons/Printer.vue'
import { compareText } from '../aps/filters.js'
import { activeCount, FDA_WORST_FIRST, NO_DATA, optionCounts, pregnancyLabel, SEGMENTS } from '../filters.js'

export default {
	name: 'FilterBanner',

	components: { NcButton, NcSelect, NcTextField, PrinterIcon },

	props: {
		/** The active Medicamentos, which the options count. */
		medications: { type: Array, required: true },
		categories: { type: Array, required: true },
		abastece: { type: Array, required: true },
		/** Most risk first. */
		breastfeedingLevels: { type: Array, required: true },
		filter: { type: Object, required: true },
		phone: { type: Boolean, required: true },
	},

	emits: ['update:filter', 'print'],

	data() {
		return { open: false }
	},

	computed: {
		rows() {
			const programas = [...new Set([...this.medications.map((m) => m.programa), this.filter.programa])]
				.filter(Boolean)
				.sort(compareText)

			return [
				{
					name: '',
					dropdowns: [
						this.dropdown('category', 'Categoría', this.categories.map((c) => [String(c.id), c.label])),
						this.dropdown('segment', 'Seguimiento', Object.entries(SEGMENTS)),
						this.dropdown('channel', 'Abastece', this.abastece.map((c) => [String(c.id), c.label])),
						this.dropdown('programa', 'Programa', programas.map((p) => [p, p])),
					],
				},
				{
					name: 'Seguridad',
					dropdowns: [
						this.dropdown('pregnancy', 'Embarazo', [
							...[...FDA_WORST_FIRST].map((letter) => [letter, pregnancyLabel(letter)]),
							[NO_DATA, 'Sin dato'],
						]),
						this.dropdown('breastfeeding', 'Lactancia', [
							...this.breastfeedingLevels.map((l) => [String(l.id), l.name]),
							[NO_DATA, 'Sin dato'],
						]),
						this.dropdown('renal', 'Ajuste renal (ERC)', [['yes', 'Requiere ajuste'], [NO_DATA, 'Sin dato']]),
						this.dropdown('elderly', 'Adulto mayor', [['yes', 'Riesgo colinérgico']]),
					],
				},
			]
		},
	},

	methods: {
		activeCount,

		/**
		 * One dropdown, each option with its count of active records.
		 *
		 * @param key
		 * @param label
		 * @param options [id, text] pairs
		 */
		dropdown(key, label, options) {
			const counts = optionCounts(this.medications, key)

			return { key, label, options: options.map(([id, text]) => ({ id, label: `${text} (${counts.get(id) ?? 0})` })) }
		},

		set(key, value) {
			this.$emit('update:filter', { ...this.filter, [key]: value })
		},
	},
}
</script>

<style scoped>
.filter-banner {
	container-type: inline-size;
	padding-bottom: calc(var(--default-grid-baseline) * 2);
	border-bottom: 1px solid var(--color-border);
}

/* The start padding clears the navigation's toggle button. */
.filter-banner__top {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
	padding-top: calc(var(--default-grid-baseline) * 2);
	padding-inline-start: var(--default-clickable-area);
}

.filter-banner__search {
	flex: 1;
}

.filter-banner__row {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(200px, 100%), 1fr));
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: end;
	padding-top: calc(var(--default-grid-baseline) * 2);
}

.filter-banner__dropdown {
	width: 100%;
	min-width: 0;
	margin: 0;
}

.filter-banner__row strong {
	grid-column: 1 / -1;
}

.filter-banner__option {
	white-space: normal;
}

.filter-banner__selected {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.filter-banner__dropdown :deep(.vs__selected-options) {
	min-width: 0;
	flex-wrap: nowrap;
}

.filter-banner__dropdown :deep(.vs__selected) {
	min-width: 0;
}

/* A narrow list beside the open panel: two filters a row, and the choice wraps to stay readable. Not a phone. */
@media (min-width: 601px) {
	@container (max-width: 407px) {
		.filter-banner__row {
			grid-template-columns: repeat(2, minmax(0, 1fr));
			/* A wrapped choice grows its box downwards, under labels that stay level. */
			align-items: start;
		}

		.filter-banner__selected {
			white-space: normal;
			overflow-wrap: anywhere;
		}

		/* NcSelect fixes the choice's height to one line and pads it: here the words need both. */
		.filter-banner__row .filter-banner__dropdown :deep(.vs__selected) {
			height: auto;
			margin-inline: 0;
			padding-inline: var(--default-grid-baseline) 0;
		}

		/* NcSelect takes an open dropdown's choice out of the flow, which cuts a wrapped one. */
		.filter-banner__row .filter-banner__dropdown.vs--open :deep(.vs__selected) {
			position: static;
		}

		.filter-banner__row .filter-banner__dropdown :deep(.vs__dropdown-toggle) {
			max-height: none;
		}
	}
}

.filter-banner__dropdown--active :deep(.vs__dropdown-toggle) {
	border: 2px solid var(--color-primary-element);
	background: var(--color-primary-element-light);
	font-weight: bold;
}
</style>
