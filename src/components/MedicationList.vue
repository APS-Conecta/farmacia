<template>
	<div class="medication-list">
		<div class="medication-list__header">
			<span class="medication-list__count">
				{{ displayed.length }} {{ displayed.length === 1 ? 'medicamento' : 'medicamentos' }}
			</span>
			<div
				v-if="!phone"
				role="group"
				aria-label="Vista"
				class="medication-list__views">
				<NcButton variant="tertiary" :pressed="!cardsChosen" @click="cardsChosen = false">
					Tabla
				</NcButton>
				<NcButton variant="tertiary" :pressed="cardsChosen" @click="cardsChosen = true">
					Tarjetas
				</NcButton>
			</div>
			<NcButton
				v-if="canEdit"
				variant="tertiary"
				:pressed="showRetired"
				@click="$emit('update:showRetired', !showRetired)">
				{{ showRetired ? 'Ver activos' : 'Ver retirados' }}
			</NcButton>
		</div>

		<!--
			type="search", not a plain text field: the browser draws its own clear
			button and handles Escape, two behaviours not written here — territorio's
			FeatureList comment, copied because the reason is not territorio's alone.
		-->
		<div class="medication-list__search">
			<NcTextField
				:modelValue="filter.query"
				type="search"
				label="Buscar"
				:showTrailingButton="filter.query !== ''"
				trailingButtonLabel="Limpiar la búsqueda"
				@update:modelValue="$emit('update:query', $event)"
				@trailingButtonClick="$emit('update:query', '')" />
		</div>

		<div class="medication-list__scroll">
			<!-- Three empty states: search with no results, genuinely empty arsenal,
			     empty retired list. "Nothing matched" is a different fact from "there
			     is nothing here" — territorio's FeatureList lesson. -->
			<NcEmptyContent
				v-if="displayed.length === 0 && filter.query !== ''"
				:name="`Nada coincide con «${filter.query}»`"
				description="Prueba con menos palabras, o limpia la búsqueda.">
				<template #icon>
					<MagnifyIcon :size="64" />
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else-if="displayed.length === 0 && !showRetired"
				name="Todavía no hay medicamentos"
				:description="canEdit ? 'Importa la planilla del CESFAM o agrega el primer medicamento.' : ''">
				<template #icon>
					<PillIcon :size="64" />
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else-if="displayed.length === 0"
				name="No hay medicamentos retirados"
				description="Lo que se retira del arsenal aparece aquí y se puede restaurar.">
				<template #icon>
					<PillIcon :size="64" />
				</template>
			</NcEmptyContent>

			<!-- One markup for both views: «Tarjetas», and every phone, restyle the same rows as cards. -->
			<table
				v-if="displayed.length > 0"
				class="medication-list__table"
				:class="{ 'medication-list__table--cards': phone || cardsChosen }">
				<thead>
					<tr>
						<th
							v-for="column in columns"
							:key="column.id"
							scope="col"
							:class="`medication-list__${column.id}`"
							:aria-sort="ariaSort(column)">
							<NcButton
								v-if="column.sort"
								variant="tertiary-no-background"
								alignment="start"
								class="medication-list__plain"
								@click="sortBy(column.sort)">
								{{ column.title }}
								<span v-if="sort.key === column.sort" aria-hidden="true">{{ sort.direction > 0 ? '↑' : '↓' }}</span>
							</NcButton>
							<template v-else>
								{{ column.title }}
							</template>
						</th>
					</tr>
				</thead>
				<tbody>
					<!-- A press anywhere on the row opens it; the name's button is the keyboard's way in,
					     and its click reaches the row. -->
					<tr v-for="m in displayed" :key="m.id" @click="$emit('select', m.id)">
						<td
							v-for="column in columns"
							:key="column.id"
							:class="`medication-list__${column.id}`"
							:data-label="column.title">
							<template v-if="column.id === 'name'">
								<NcButton
									variant="tertiary-no-background"
									alignment="start"
									class="medication-list__plain medication-list__title">
									{{ medicationName(m) }}
								</NcButton>
								<small>{{ [m.presentacion, m.codigo].filter(Boolean).join(' · ') }}</small>
								<span v-if="m.riesgoColinergicoAm" class="medication-list__tag medication-list__tag--warning">
									Riesgo colinérgico
								</span>
								<span v-if="m.trazador" class="medication-list__tag">Trazador</span>
								<span v-if="m.retired" class="medication-list__tag medication-list__tag--warning">Retirado</span>
							</template>
							<template v-else-if="column.id === 'use'">
								<div v-if="m.indicacion">
									{{ m.indicacion }}
								</div>
								<strong v-if="m.dosificacion">{{ m.dosificacion }}</strong>
								<div v-for="restriction in m.restricciones" :key="restriction">
									{{ restriction }}
								</div>
							</template>
							<span
								v-else-if="column.id === 'pregnancy' && m.fdaEmbarazo"
								class="medication-list__tag"
								:class="FDA_TAGS[m.fdaEmbarazo]">
								Categoría {{ m.fdaEmbarazo }}
							</span>
							<template v-else>
								{{ cellText(m, column.id) }}
							</template>
						</td>
					</tr>
				</tbody>
			</table>
		</div>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import MagnifyIcon from 'vue-material-design-icons/Magnify.vue'
import PillIcon from 'vue-material-design-icons/Pill.vue'
import { indexCategories, listFor, medicationName, sortMedications } from '../filters.js'

// The columns in reading order; `sort` names the order a press on the title asks for.
const COLUMNS = [
	{ id: 'name', title: 'Medicamento', sort: 'name' },
	{ id: 'use', title: 'Indicación y dosis' },
	{ id: 'pregnancy', title: 'Embarazo', sort: 'fda' },
	{ id: 'renal', title: 'Ajuste renal' },
	{ id: 'ges', title: 'GES', sort: 'ges' },
	{ id: 'channels', title: 'Abastece' },
	{ id: 'comments', title: 'Comentarios' },
]

const FDA_TAGS = { X: 'medication-list__tag--error', D: 'medication-list__tag--warning' }

// The widest screen that counts as a phone, in CSS pixels.
const PHONE_WIDTH = 600

export default {
	name: 'MedicationList',

	components: { NcButton, NcEmptyContent, NcTextField, MagnifyIcon, PillIcon },

	props: {
		medications: { type: Array, required: true },
		retiredMedications: { type: Array, required: true },
		categories: { type: Array, required: true },
		abastece: { type: Array, required: true },
		filter: { type: Object, required: true },
		showRetired: { type: Boolean, required: true },
		canEdit: { type: Boolean, required: true },
	},

	emits: ['select', 'update:query', 'update:showRetired'],

	data() {
		return {
			columns: COLUMNS,
			FDA_TAGS,
			sort: { key: 'name', direction: 1 },
			cardsChosen: false,
			phone: window.innerWidth <= PHONE_WIDTH,
		}
	},

	computed: {
		categoriesById() {
			return indexCategories(this.categories)
		},

		channelLabels() {
			return new Map(this.abastece.map((channel) => [channel.id, channel.label]))
		},

		displayed() {
			return sortMedications(listFor({
				medications: this.medications,
				retiredMedications: this.retiredMedications,
				showRetired: this.showRetired,
				filter: this.filter,
				categoriesById: this.categoriesById,
			}), this.sort)
		},
	},

	mounted() {
		window.addEventListener('resize', this.onResize)
	},

	beforeUnmount() {
		window.removeEventListener('resize', this.onResize)
	},

	methods: {
		medicationName,

		onResize() {
			this.phone = window.innerWidth <= PHONE_WIDTH
		},

		sortBy(key) {
			this.sort = { key, direction: this.sort.key === key ? -this.sort.direction : 1 }
		},

		ariaSort(column) {
			if (column.sort !== this.sort.key) {
				return undefined
			}
			return this.sort.direction > 0 ? 'ascending' : 'descending'
		},

		/**
		 * The columns that are plain text. An empty safety cell says so: it does not mean safe.
		 *
		 * @param medication
		 * @param column
		 */
		cellText(medication, column) {
			switch (column) {
				case 'ges':
					return medication.ges?.join(', ')
				case 'channels':
					return medication.abastece?.map((id) => this.channelLabels.get(id)).join(', ')
				case 'comments':
					return medication.observaciones
				case 'renal':
					return medication.ajusteRenal || 'Sin dato'
				default:
					return 'Sin dato'
			}
		},
	},
}
</script>

<style scoped>
.medication-list {
	display: flex;
	flex-direction: column;
	height: 100%;
	padding: 0 calc(var(--default-grid-baseline) * 3);
}

/* The rows scroll under the count and the search, so the column titles stick here; its width decides what hides. */
.medication-list__scroll {
	flex: 1;
	min-height: 0;
	overflow: auto;
	container-type: inline-size;
	padding-bottom: calc(var(--default-grid-baseline) * 6);
}

/* The start padding clears the navigation's toggle button. */
.medication-list__header {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
	padding: calc(var(--default-grid-baseline) * 2) 0;
	padding-inline-start: var(--default-clickable-area);
}

.medication-list__count {
	flex: 1;
	color: var(--color-text-maxcontrast);
}

.medication-list__views {
	display: flex;
}

.medication-list__search {
	padding-bottom: calc(var(--default-grid-baseline) * 2);
}

.medication-list__table {
	width: 100%;
	table-layout: fixed;
	border-collapse: separate;
	border-spacing: 0;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
	overflow-wrap: break-word;
}

.medication-list__table th {
	position: sticky;
	top: 0;
	z-index: 1;
	background: var(--color-background-hover);
	font-weight: bold;
	text-align: start;
}

.medication-list__table th,
.medication-list__table td {
	padding: calc(var(--default-grid-baseline) * 2);
	border-bottom: 1px solid var(--color-border);
	vertical-align: top;
	white-space: normal;
}

.medication-list__table th + th,
.medication-list__table td + td {
	border-inline-start: 1px solid var(--color-border);
}

.medication-list__table tbody tr:last-child td {
	border-bottom: 0;
}

.medication-list__table tbody tr,
.medication-list__table tbody tr * {
	cursor: pointer;
}

.medication-list__table tbody tr:hover {
	background: var(--color-background-hover);
}

.medication-list__table small {
	display: block;
	color: var(--color-text-maxcontrast);
}

.medication-list__tag {
	display: inline-block;
	margin-inline-end: var(--default-grid-baseline);
	padding: 0 calc(var(--default-grid-baseline) * 2);
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
}

.medication-list__tag--error {
	border: 2px solid var(--color-element-error);
	font-weight: bold;
}

.medication-list__tag--warning {
	border: 2px solid var(--color-element-warning);
}

.medication-list__name { width: 20%; }
.medication-list__pregnancy { width: 10em; }
.medication-list__renal { width: 14%; }
.medication-list__ges { width: 7%; }
.medication-list__channels { width: 10%; }
.medication-list__comments { width: 17%; }

/* NcButton draws itself as a button; these two read as text, and a long name breaks inside its cell. */
button.button-vue.medication-list__plain {
	width: auto;
	max-width: 100%;
	min-width: 0;
	min-height: 0;
	padding: 0;
	border: 0;
	/* The button's rounded corner would cut the first letter. */
	border-radius: 0;
	color: inherit;
	text-align: start;
}

button.button-vue.medication-list__plain :deep(.button-vue__wrapper .button-vue__text) {
	margin: 0;
	padding: 0;
	overflow-wrap: anywhere;
	white-space: normal;
}

/* Short of space, GES and Abastece hide first, then «Comentarios» and «Indicación y dosis»; cards keep them all. */
@container (max-width: 940px) {
	.medication-list__table:not(.medication-list__table--cards) :is(.medication-list__ges, .medication-list__channels) {
		display: none;
	}
}

@container (max-width: 700px) {
	.medication-list__table:not(.medication-list__table--cards) :is(.medication-list__use, .medication-list__comments) {
		display: none;
	}
}

.medication-list__table--cards,
.medication-list__table--cards tbody {
	display: block;
	border: 0;
}

.medication-list__table--cards thead {
	display: none;
}

.medication-list__table--cards tbody {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(min(280px, 100%), 1fr));
	gap: calc(var(--default-grid-baseline) * 3);
}

.medication-list__table--cards tr {
	display: block;
	min-width: 0;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large);
	padding: calc(var(--default-grid-baseline) * 2);
}

.medication-list__table--cards td,
.medication-list__table--cards td + td {
	display: block;
	width: auto;
	border: 0;
	padding: var(--default-grid-baseline) 0;
}

.medication-list__table--cards td:empty {
	display: none;
}

.medication-list__table--cards td:not(.medication-list__name)::before {
	content: attr(data-label);
	display: block;
	color: var(--color-text-maxcontrast);
}
</style>
