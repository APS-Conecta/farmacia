<!--
  SPDX-FileCopyrightText: 2026 APS Conecta
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog name="Imprimir" size="full" @closing="$emit('close')">
		<div class="farmacia-print-dialog">
			<div class="farmacia-print-dialog__options">
				<fieldset>
					<legend>Diseño</legend>
					<NcCheckboxRadioSwitch
						v-for="(option, key) in LAYOUTS"
						:key="key"
						v-model="layout"
						type="radio"
						name="farmacia-layout"
						:value="key">
						{{ option.label }} ({{ option.hint.toLowerCase() }})
					</NcCheckboxRadioSwitch>
				</fieldset>
				<fieldset>
					<legend>Tamaño de hoja</legend>
					<NcCheckboxRadioSwitch
						v-for="(option, key) in PAPERS"
						:key="key"
						v-model="paper"
						type="radio"
						name="farmacia-paper"
						:value="key">
						{{ option.label }} ({{ option.size }})
					</NcCheckboxRadioSwitch>
				</fieldset>
				<p role="status">
					<strong>{{ count }} {{ count === 1 ? 'hoja' : 'hojas' }}</strong> tamaño {{ PAPERS[paper].label.toLowerCase() }}, {{ LAYOUTS[layout].perSheet ? 'vertical' : 'horizontal' }}, con {{ medications.length }} {{ medications.length === 1 ? 'medicamento' : 'medicamentos' }}. Se imprime lo que tienes filtrado.
				</p>
				<NcButton variant="primary" :disabled="count === 0" @click="print">
					Imprimir
				</NcButton>
			</div>
			<div
				ref="preview"
				class="farmacia-print-dialog__preview"
				tabindex="0"
				aria-label="Vista previa">
				<!-- Shrunk whole to fit the width: the sheets keep their real size, so their text does not re-wrap. -->
				<div ref="shrunk">
					<div ref="sheets" class="farmacia-preview" />
				</div>
			</div>
		</div>
	</NcDialog>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import { FDA_MEANINGS, FDA_OPTIONS } from '../payload.js'
import { byCategory, cardCells, fillSheets, LAYOUTS, PAPERS, sheetSize, tableColumns } from '../print.js'

const LEGEND = 'Embarazo: ' + [...FDA_OPTIONS].reverse().map((letter) => `${letter} ${FDA_MEANINGS[letter].toLowerCase()}`).join(' · ')

export default {
	name: 'PrintDialog',

	components: { NcButton, NcCheckboxRadioSwitch, NcDialog },

	props: {
		/** The filtered Medicamentos, as the list orders them. */
		medications: { type: Array, required: true },
		/** The active filters in words; empty when nothing narrows. */
		words: { type: String, required: true },
		establishment: { type: String, required: true },
		categories: { type: Array, required: true },
		abastece: { type: Array, required: true },
		breastfeedingLevels: { type: Array, required: true },
	},

	emits: ['close'],

	data() {
		return { LAYOUTS, PAPERS, layout: 'tabla', paper: 'carta', count: 0 }
	},

	watch: {
		layout() {
			this.fill()
		},

		paper() {
			this.fill()
		},
	},

	async mounted() {
		this.pageRule = document.head.appendChild(document.createElement('style'))
		// Only while this is open does printing the page mean printing the sheets.
		document.body.classList.add('farmacia-printing')
		window.addEventListener('beforeprint', this.copySheets)
		window.addEventListener('afterprint', this.removeCopy)
		window.addEventListener('resize', this.shrink)
		// The dialog puts its content in the page after it mounts.
		await this.$nextTick()
		await this.$nextTick()
		this.fill()
	},

	beforeUnmount() {
		window.removeEventListener('beforeprint', this.copySheets)
		window.removeEventListener('afterprint', this.removeCopy)
		window.removeEventListener('resize', this.shrink)
		this.removeCopy()
		this.pageRule.remove()
		document.body.classList.remove('farmacia-printing')
	},

	methods: {
		fill() {
			const paper = PAPERS[this.paper]
			const [width, height] = sheetSize(paper, this.layout)
			const words = { abastece: this.abastece, levels: this.breastfeedingLevels }
			this.pageRule.textContent = `@page { size: ${width}mm ${height}mm; margin: 0 }`
			this.count = fillSheets(this.$refs.sheets, {
				groups: byCategory(this.medications, this.categories),
				layout: this.layout,
				columns: tableColumns(this.medications, words),
				cells: cardCells(this.layout, words),
				title: `Medicamentos · ${this.establishment}`,
				filters: this.words || 'Todos los medicamentos',
				legend: LEGEND,
				date: new Date().toLocaleDateString('es-CL'),
				paper,
			})
			this.shrink()
		},

		/** CSS zoom re-wraps the text and cuts rows; transform does not. It keeps the box's size, so set that too. */
		shrink() {
			const { preview, shrunk, sheets } = this.$refs
			// Hidden, as while the browser prints: there is no width to fit.
			if (!preview.clientWidth) {
				return
			}
			const scale = Math.min(1, preview.clientWidth / sheets.offsetWidth)
			sheets.style.transform = `scale(${scale})`
			shrunk.style.height = `${sheets.offsetHeight * scale}px`
		},

		copySheets() {
			this.removeCopy()
			const copy = this.$refs.sheets.cloneNode(true)
			copy.className = 'farmacia-print'
			copy.removeAttribute('style')
			document.body.append(copy)
		},

		removeCopy() {
			document.querySelector('body > .farmacia-print')?.remove()
		},

		print() {
			window.print()
		},
	},
}
</script>

<style scoped>
.farmacia-print-dialog {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 4);
	height: 100%;
}

.farmacia-print-dialog__options {
	flex: 0 0 280px;
}

.farmacia-print-dialog__preview {
	flex: 1;
	min-width: 0;
	overflow: auto;
}

@media (max-width: 760px) {
	.farmacia-print-dialog {
		flex-direction: column;
		height: auto;
	}

	.farmacia-print-dialog__options {
		flex: none;
	}

	.farmacia-print-dialog__preview {
		flex: none;
		overflow: hidden;
	}
}
</style>

<!-- Not scoped: print.js builds the sheets, and the printed copy hangs from <body>. -->
<style>
.farmacia-preview {
	width: max-content;
	transform-origin: top left;
}

/* Paper is black on white in every theme: the system colours of a light scheme. */
.farmacia-sheet {
	color-scheme: light;
	color: CanvasText;
	background: Canvas;
	box-sizing: border-box;
	display: flex;
	flex-direction: column;
	margin-bottom: 6mm;
	padding: 9mm 10mm 7mm;
	overflow: hidden;
	font-size: 8pt;
	line-height: 1.25;
	outline: 1px solid var(--color-border-dark);
}

.farmacia-sheet__header,
.farmacia-sheet__footer {
	display: flex;
	flex: none;
	gap: 6mm;
	justify-content: space-between;
	align-items: flex-end;
}

.farmacia-sheet__header {
	margin-bottom: 2mm;
	padding-bottom: 1.5mm;
	border-bottom: .5mm solid;
}

.farmacia-sheet__header strong {
	font-size: 12pt;
}

.farmacia-sheet__footer {
	margin-top: 2mm;
	padding-top: 1.2mm;
	border-top: .2mm solid;
	font-size: 7pt;
}

.farmacia-sheet__body {
	flex: 1;
	min-height: 0;
	overflow: hidden;
}

.farmacia-sheet__columns {
	display: flex;
	gap: 5mm;
}

.farmacia-sheet__column {
	flex: 1;
	min-width: 0;
	overflow: hidden;
	overflow-wrap: break-word;
	hyphens: none;
}

.farmacia-sheet h2.farmacia-sheet__category {
	margin: 0 0 1.5mm;
	padding: 1mm 0 .5mm;
	border-bottom: .3mm solid;
	color: inherit;
	font-size: 10.5pt;
	line-height: 1.25;
}

.farmacia-sheet__card {
	display: grid;
	grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
	gap: 1mm 5mm;
	align-content: start;
	margin-bottom: 2mm;
	padding: 1.6mm 2mm;
	border: .2mm solid;
	border-radius: 1.5mm;
}

/* The name's cell spans the card; a card of «Tarjetas» has no other. */
.farmacia-sheet__card > :first-child {
	grid-column: 1 / -1;
}

.farmacia-sheet [data-term]::before {
	content: attr(data-term) ': ';
	font-weight: bold;
}

.farmacia-sheet table {
	width: 100%;
	margin: 0;
	table-layout: fixed;
	border-collapse: collapse;
}

.farmacia-sheet th,
.farmacia-sheet td {
	height: auto;
	padding: .8mm 1.2mm;
	border: .2mm solid;
	color: inherit;
	text-align: start;
	vertical-align: top;
	white-space: normal;
	overflow-wrap: break-word;
	hyphens: none;
}

.farmacia-sheet th {
	font-weight: bold;
}

.farmacia-sheet td:first-child div:first-child,
.farmacia-sheet__card > :first-child > :first-child {
	font-weight: bold;
}

@media print {
	body.farmacia-printing {
		position: static !important;
		display: block !important;
		width: auto !important;
		height: auto !important;
		min-height: 0 !important;
		margin: 0 !important;
		overflow: visible !important;
		background: Canvas !important;
	}

	html:has(body.farmacia-printing) {
		height: auto !important;
		overflow: visible !important;
	}

	body.farmacia-printing > :not(.farmacia-print) {
		display: none !important;
	}

	.farmacia-print .farmacia-sheet {
		margin: 0;
		outline: 0;
		break-after: page;
	}

	.farmacia-print .farmacia-sheet:last-child {
		break-after: auto;
	}
}

body > .farmacia-print {
	display: none;
}

@media print {
	body > .farmacia-print {
		display: block;
	}
}
</style>
