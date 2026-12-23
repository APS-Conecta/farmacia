<template>
	<div class="medication-list">
		<FilterBanner
			:medications="medications"
			:categories="categories"
			:abastece="abastece"
			:breastfeedingLevels="breastfeedingLevels"
			:filter="filter"
			:phone="phone"
			@update:filter="$emit('update:filter', $event)"
			@print="$emit('print', { medications: displayed, words })" />

		<div class="medication-list__header">
			<div class="medication-list__summary">
				<strong aria-live="polite">
					{{ displayed.length }} {{ displayed.length === 1 ? 'medicamento' : 'medicamentos' }}{{ words ? ` de ${medications.length}` : '' }}{{ words ? ':' : '' }}
				</strong>
				<span v-if="words">{{ words }}</span>
				<NcButton v-if="words" variant="secondary" @click="$emit('update:filter', emptyFilter())">
					Limpiar filtros
				</NcButton>
				<NcButton
					v-for="notice in notices"
					:key="notice.key"
					variant="secondary"
					class="medication-list__missing"
					@click="$emit('update:filter', { ...filter, [notice.key]: NO_DATA })">
					{{ notice.count }} sin dato de {{ notice.topic }}: revísalos aparte
				</NcButton>
				<NcButton
					v-if="canEdit && filter.segment === 'trazador'"
					variant="secondary"
					@click="$emit('manageTrazadores')">
					Administrar trazadores
				</NcButton>
			</div>
			<div
				v-if="!cardsOnly"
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
		</div>

		<div class="medication-list__scroll">
			<!-- "Nothing matched" is a different fact from "there is nothing here". -->
			<NcEmptyContent
				v-if="displayed.length === 0 && words"
				name="Nada coincide con lo que buscas"
				description="Prueba con menos palabras o quita un filtro.">
				<template #icon>
					<MagnifyIcon :size="64" />
				</template>
			</NcEmptyContent>

			<NcEmptyContent
				v-else-if="displayed.length === 0"
				name="Todavía no hay medicamentos"
				:description="canEdit ? 'Importa la planilla del CESFAM o agrega el primer medicamento.' : ''">
				<template #icon>
					<PillIcon :size="64" />
				</template>
			</NcEmptyContent>

			<!-- One markup for both views: «Tarjetas», every phone and a narrow list restyle the same rows as cards. -->
			<table
				v-if="displayed.length > 0"
				class="medication-list__table"
				:class="{ 'medication-list__table--cards': cardsOnly || cardsChosen }">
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
								<span v-if="m.unavailableSince" class="medication-list__tag medication-list__tag--warning">
									Sin disponibilidad
								</span>
								<span v-if="m.riesgoColinergicoAm" class="medication-list__tag medication-list__tag--warning">
									Riesgo colinérgico
								</span>
								<span v-if="m.trazador" class="medication-list__tag">Trazador</span>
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
							<template v-else-if="column.id === 'pregnancy'">
								<span v-if="m.fdaEmbarazo" class="medication-list__tag" :class="FDA_TAGS[m.fdaEmbarazo]">
									Categoría {{ m.fdaEmbarazo }}
								</span>
								<template v-else>
									{{ cellText(m, column.id) + ' ' }}
								</template>
								<small v-if="m.pregnancyNote">{{ m.pregnancyNote }}</small>
							</template>
							<template v-else-if="column.id === 'breastfeeding'">
								<span v-if="m.breastfeedingLevelId" class="medication-list__tag" :class="LEVEL_TAGS[levelsById.get(m.breastfeedingLevelId)?.colour]">
									{{ levelsById.get(m.breastfeedingLevelId)?.name }}
								</span>
								<template v-else>
									{{ cellText(m, column.id) + ' ' }}
								</template>
								<small v-if="m.breastfeedingNote">{{ m.breastfeedingNote }}</small>
							</template>
							<template v-else>
								{{ cellText(m, column.id) }}
							</template>
						</td>
					</tr>
				</tbody>
			</table>

			<NcNoteCard v-for="m in retiredShown" :key="m.id" type="warning">
				<div class="medication-list__retired">
					<span><strong>{{ medicationName(m) }}</strong> está retirado.</span>
					<NcButton variant="secondary" @click="$emit('select', m.id)">
						Ver ficha
					</NcButton>
				</div>
			</NcNoteCard>
		</div>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import MagnifyIcon from 'vue-material-design-icons/Magnify.vue'
import PillIcon from 'vue-material-design-icons/Pill.vue'
import FilterBanner from './FilterBanner.vue'
import { emptyFilter, filterMedications, filterWords, indexCategories, medicationName, missingData, NO_DATA, retiredMatches, sortMedications } from '../filters.js'

// The columns in reading order; `sort` names the order a press on the title asks for.
const COLUMNS = [
	{ id: 'name', title: 'Medicamento', sort: 'name' },
	{ id: 'use', title: 'Indicación y dosis' },
	{ id: 'pregnancy', title: 'Embarazo', sort: 'fda' },
	{ id: 'breastfeeding', title: 'Lactancia', sort: 'breastfeeding' },
	{ id: 'renal', title: 'Ajuste renal' },
	{ id: 'ges', title: 'GES', sort: 'ges' },
	{ id: 'channels', title: 'Abastece' },
	{ id: 'comments', title: 'Comentarios' },
]

const FDA_TAGS = { X: 'medication-list__tag--error', D: 'medication-list__tag--warning' }
// A breastfeeding level's colour; grey is the plain tag. The level's name says it without colour.
const LEVEL_TAGS = {
	red: 'medication-list__tag--error',
	orange: 'medication-list__tag--warning',
	green: 'medication-list__tag--success',
}

// The widest screen that counts as a phone, in CSS pixels.
const PHONE_WIDTH = 600
// The widest list that shows cards whatever view is chosen: the table's words break inside themselves there.
const NARROW_LIST_WIDTH = 440

export default {
	name: 'MedicationList',

	components: { FilterBanner, NcButton, NcEmptyContent, NcNoteCard, MagnifyIcon, PillIcon },

	props: {
		medications: { type: Array, required: true },
		retiredMedications: { type: Array, required: true },
		categories: { type: Array, required: true },
		abastece: { type: Array, required: true },
		breastfeedingLevels: { type: Array, required: true },
		filter: { type: Object, required: true },
		canEdit: { type: Boolean, required: true },
		kept: { type: Object, default: () => ({}) },
	},

	emits: ['select', 'update:filter', 'manageTrazadores', 'print'],

	data() {
		const { key, direction } = this.kept.sort ?? {}
		const sortable = COLUMNS.some((column) => column.sort && column.sort === key) && [1, -1].includes(direction)
		return {
			columns: COLUMNS,
			FDA_TAGS,
			LEVEL_TAGS,
			NO_DATA,
			sort: sortable ? { key, direction } : { key: 'name', direction: 1 },
			cardsChosen: this.kept.cards === true,
			phone: window.innerWidth <= PHONE_WIDTH,
			narrow: false,
		}
	},

	computed: {
		cardsOnly() {
			return this.phone || this.narrow
		},

		categoriesById() {
			return indexCategories(this.categories)
		},

		channelLabels() {
			return new Map(this.abastece.map((channel) => [channel.id, channel.label]))
		},

		levelsById() {
			return new Map(this.breastfeedingLevels.map((level) => [level.id, level]))
		},

		displayed() {
			return sortMedications(filterMedications(this.medications, this.filter, this.categoriesById), this.sort, this.breastfeedingLevels)
		},

		words() {
			return filterWords(this.filter, this.categoriesById, this.abastece, this.breastfeedingLevels)
		},

		notices() {
			return missingData(this.medications, this.filter, this.categoriesById)
		},

		/** Retired Medicamentos the search names: an editor's way to «Restaurar». */
		retiredShown() {
			return this.canEdit
				? retiredMatches(this.retiredMedications, this.filter.query, this.categoriesById)
				: []
		},
	},

	mounted() {
		window.addEventListener('resize', this.onResize)
		// The list's own width, not the window's: the menu and the panel take from it. jsdom has no observer.
		this.observer = window.ResizeObserver && new window.ResizeObserver(([entry]) => {
			this.narrow = entry.contentRect.width <= NARROW_LIST_WIDTH
		})
		this.observer?.observe(this.$el)
	},

	beforeUnmount() {
		window.removeEventListener('resize', this.onResize)
		this.observer?.disconnect()
	},

	methods: {
		emptyFilter,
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

/* The rows scroll under the banner and the count, so the column titles stick here; its width decides what hides. */
.medication-list__scroll {
	flex: 1;
	min-height: 0;
	overflow: auto;
	container-type: inline-size;
	padding-bottom: calc(var(--default-grid-baseline) * 6);
}

.medication-list__header {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
	padding: calc(var(--default-grid-baseline) * 2) 0;
}

.medication-list__summary {
	display: flex;
	flex: 1;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
}

.medication-list__retired {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
	justify-content: space-between;
}

.medication-list__views {
	display: flex;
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
	max-width: 100%;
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

.medication-list__tag--success {
	border: 2px solid var(--color-element-success);
}

/* «Indicación y dosis» takes what the others leave; each breakpoint below is where that stops being 10em. */
.medication-list__name { width: 16%; }
.medication-list__pregnancy { width: 10em; }
.medication-list__breastfeeding { width: 10em; }
.medication-list__renal { width: 11%; }
.medication-list__ges { width: 6%; }
.medication-list__channels { width: 10%; }
.medication-list__comments { width: 13%; }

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

/* On a phone the banner scrolls away with the list. */
@media (max-width: 600px) {
	.medication-list {
		overflow-y: auto;
	}

	.medication-list__scroll {
		flex: none;
		overflow: visible;
	}
}

/* Short of space, GES and Abastece hide first, then «Comentarios» and «Indicación y dosis»; cards keep them all. */
@container (max-width: 1024px) {
	.medication-list__table:not(.medication-list__table--cards) :is(.medication-list__ges, .medication-list__channels) {
		display: none;
	}

	.medication-list__renal { width: 13%; }
	.medication-list__comments { width: 16%; }
}

@container (max-width: 819px) {
	.medication-list__table:not(.medication-list__table--cards) :is(.medication-list__use, .medication-list__comments) {
		display: none;
	}

	/* Only the name and the safety columns are left: they share the whole width. */
	.medication-list__name { width: 27%; }
	.medication-list__pregnancy,
	.medication-list__breastfeeding { width: 26%; }
	.medication-list__renal { width: 21%; }
	.medication-list__table:not(.medication-list__table--cards) .medication-list__tag { padding-inline: var(--default-grid-baseline); }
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
