<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<!--
		The two-phase import as a page: choose the file, review what the staging judged, apply.
		Nothing here writes a medication until «Aplicar».
	-->
	<div class="import-page">
		<div class="import-page__head">
			<h2>Importar planilla</h2>
			<NcButton variant="secondary" @click="$emit('close')">
				← Volver a medicamentos
			</NcButton>
		</div>

		<ol class="import-page__steps">
			<li :aria-current="review === null ? 'step' : undefined">
				1. Elegir archivo
			</li>
			<li :aria-current="review !== null ? 'step' : undefined">
				2. Revisar
			</li>
			<li>3. Aplicar</li>
		</ol>

		<!-- App.vue owns every request in this app (the S5 doctrine), so a
			refusal arrives as one prop and is said once, at the top —
			the 422-with-a-sentence discipline.
		-->
		<NcNoteCard v-if="error !== ''" type="error">
			{{ error }}
		</NcNoteCard>

		<!-- ======== Picking: the file, and the way back to a batch staged
			before the page closed. ======== -->
		<template v-if="review === null">
			<!--
				Said before the upload runs, not after — territorio's import
				dialog doctrine: a planilla somebody else sent is checked
				against what the reader will read while the person can
				still choose a different file.
			-->
			<p class="import-page__hint">
				Un Excel (.xlsx, se lee la primera hoja) o un CSV, con encabezado.
				Cada fila se revisa por separado y nada se escribe hasta que el lote se
				aplique: una fila con problemas no cuesta las demás.
			</p>
			<p class="import-page__hint">
				Las columnas que se leen son: Código, Producto, Fármaco (DCI), Mg, Unidad,
				Presentación, Categoría, Trazador, GES, Restricciones, Abastece,
				Programa, Indicación, Dosificación, Precauciones, Observaciones,
				Riesgo colinérgico AM, FDA embarazo, Embarazo nota, Lactancia, Lactancia nota
				y Ajuste renal. Las demás se ignoran.
			</p>

			<label class="import-page__file">
				<span>Archivo</span>
				<!-- pick() also runs on cancel: Chromium reports a re-pick of the same path as cancel. -->
				<input
					type="file"
					accept=".xlsx,.csv,text/csv"
					:disabled="busy"
					@change="pick"
					@cancel="pick">
			</label>

			<!-- Ceil, not round: a non-empty planilla must never show the empty file's 0 KB. -->
			<p v-if="file !== null" class="import-page__hint">
				{{ file.name }} · {{ Math.ceil(file.size / 1024) }} KB
			</p>

			<NcButton
				class="import-page__review"
				variant="primary"
				:disabled="file === null || busy"
				@click="$emit('upload', file)">
				Revisar
			</NcButton>

			<!-- A download link, like the export's: the page never leaves. -->
			<NcButton
				class="import-page__review"
				variant="tertiary"
				:href="templateUrl"
				:download="true">
				Descargar plantilla vacía
			</NcButton>

			<!--
				Not an audit log — a batch staged before lunch reopens here
				after the page closed (ImportBatchMapper::findRecent's own
				words), with every correction already saved still in it.
			-->
			<section v-if="batches.length > 0" class="import-page__batches">
				<h4>Lotes recientes</h4>
				<ul>
					<li v-for="batch in batches" :key="batch.id" class="import-page__batch">
						<span class="import-page__batch-what">
							<strong>Lote #{{ batch.id }}</strong>
							<span class="import-page__hint">
								{{ batch.originalFilename }} · {{ batch.startedAt }} ·
								{{ BATCH_STATE_LABELS[batch.state] }}<template v-if="batch.isRevert"> · deshace el lote #{{ batch.revertsId }} · {{ revertCounters(batch) }}</template>
							</span>
						</span>
						<NcButton
							v-if="batch.state === 'staged'"
							variant="tertiary"
							:disabled="busy"
							@click="$emit('openBatch', batch.id)">
							Revisar
						</NcButton>
						<!-- The undo door (territorio's ImportDialog shape):
							an applied batch no other batch has already
							undone. A revert batch offers nothing — undoing
							an undo is importing the planilla again, which
							the server's own sentence says.
						-->
						<NcButton
							v-else-if="batch.state === 'applied' && !batch.undone && !batch.isRevert"
							variant="tertiary"
							:disabled="busy"
							@click="$emit('revert', batch.id)">
							Deshacer
						</NcButton>
					</li>
				</ul>
			</section>
		</template>

		<!-- ======== Review: the staged judgement, in groups. ======== -->
		<template v-else>
			<p class="import-page__hint">
				<strong>{{ review.batch.originalFilename }}</strong> · {{ review.rows.length }} filas ·
				Lote #{{ review.batch.id }} {{ BATCH_STATE_LABELS[review.batch.state] }}
			</p>

			<NcNoteCard v-if="review.batch.state === 'applied'" type="success">
				{{ leftOut > 0 ? `Lote aplicado. ${leftOut} con problemas: no entraron.` : 'Lote aplicado.' }}
			</NcNoteCard>

			<div class="import-page__groups" role="group" aria-label="Grupos">
				<NcButton
					v-for="g in groups"
					:key="g.id"
					:variant="group === g.id ? 'primary' : 'secondary'"
					:aria-pressed="group === g.id ? 'true' : 'false'"
					@click="group = g.id">
					{{ g.label }} ({{ g.rows.length }})
				</NcButton>
			</div>

			<p v-if="shown.hint !== '' && review.batch.state === 'staged'" class="import-page__hint">
				{{ shown.hint }}
			</p>
			<p v-if="shown.rows.length === 0" class="import-page__hint">
				Nada en este grupo.
			</p>

			<!-- No line of the file names these: the review's `missing`, or what the apply retired. -->
			<ul v-if="group === 'missing'" class="import-page__rows">
				<li v-for="m in shown.rows" :key="m.id" class="import-page__row">
					<p class="import-page__row-head">
						<strong>{{ medicationName(m) }}</strong>
						<span class="import-page__hint">{{ [m.codigo, m.presentacion].filter(Boolean).join(' · ') }}</span>
					</p>
					<NcCheckboxRadioSwitch
						v-if="review.batch.state === 'staged'"
						v-model="ticked"
						name="import-retire"
						:value="tickKey(m)"
						:disabled="busy">
						Retirar
					</NcCheckboxRadioSwitch>
				</li>
			</ul>

			<ul v-else class="import-page__rows">
				<li
					v-for="row in shown.rows"
					:key="row.id"
					class="import-page__row"
					:class="{ 'import-page__row--owing': row.status !== 'staged' }">
					<p class="import-page__row-head">
						<strong>{{ medicationName(row.payload) || 'sin producto' }}</strong>
						<span class="import-page__hint">
							línea {{ row.lineNumber }} · {{ row.codigo || 'sin código' }}
						</span>
					</p>

					<!--
						The sentence the staging wrote: which cell would not
						parse, which word did not match, why a row will not be
						touched. The review's own words, never re-derived here.
					-->
					<p v-if="row.notes !== null" class="import-page__notes">
						{{ row.notes }}
					</p>

					<NcNoteCard v-if="twins[row.id]" type="warning">
						{{ twins[row.id] }}
					</NcNoteCard>

					<NcCheckboxRadioSwitch
						v-if="group === 'skipped' && review.batch.state === 'staged'"
						v-model="restoreTicked"
						name="import-restore"
						:value="tickKey(row)"
						:disabled="busy">
						Restaurar
					</NcCheckboxRadioSwitch>

					<dl v-if="row.changes?.length > 0" class="import-page__changes">
						<template v-for="change in row.changes" :key="change.field">
							<dt>{{ FIELD_LABELS[change.field] }}</dt>
							<dd>
								<del>{{ changeValue(change.field, change.before, words) }}</del>
								→
								<ins>{{ changeValue(change.field, change.after, words) }}</ins>
							</dd>
						</template>
					</dl>
					<p v-else-if="row.changes !== undefined" class="import-page__notes">
						{{ row.changes === null
							? 'Este registro ya no admite el cambio: vuelve a subir la planilla.'
							: 'Hoy no cambia nada en este medicamento.' }}
					</p>

					<NcButton
						v-if="action !== null && review.batch.state === 'staged'"
						variant="tertiary"
						:disabled="busy"
						@click="$emit('correct', row)">
						{{ action }}
					</NcButton>
				</li>
			</ul>

			<div v-if="review.batch.state === 'staged'" class="import-page__bar">
				<p>
					<strong>{{ summary }}</strong>
					<span v-if="!appliable">No hay nada que aplicar.</span>
					<span v-if="leftOut > 0">{{ leftOut }} con problemas: no entran.</span>
				</p>
				<NcButton variant="tertiary" :disabled="busy" @click="$emit('discard', review.batch.id)">
					Descartar
				</NcButton>
				<NcButton variant="primary" :disabled="busy || !appliable" @click="$emit('apply', review.batch.id, retiring, (review.missing ?? []).map((m) => m.id), restoring, marks)">
					Aplicar
				</NcButton>
			</div>
		</template>
	</div>
</template>

<script>
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { medicationName, twinWarning } from '../filters.js'
import { BATCH_STATE_LABELS, changeValue, FIELD_LABELS, groupOf, GROUPS, revertCounters } from '../import.js'

export default {
	name: 'ImportPage',

	components: { NcButton, NcCheckboxRadioSwitch, NcNoteCard },

	props: {
		/** The recent runs, as `import#batches` served them. */
		batches: { type: Array, required: true },
		/** The open review document — `{ batch, rows }` — or null while picking. */
		review: { type: Object, default: null },
		categories: { type: Array, required: true },
		/** The active Medicamentos: a new row warns when one reads the same. */
		medications: { type: Array, default: () => [] },
		abastece: { type: Array, required: true },
		breastfeedingLevels: { type: Array, required: true },
		/** One request in flight — every input and button stands down. */
		busy: { type: Boolean, default: false },
		/** Why the last request was refused, shown at the top of the body. */
		error: { type: String, default: '' },
	},

	emits: ['close', 'upload', 'openBatch', 'correct', 'apply', 'discard', 'revert'],

	data() {
		return {
			// Options-API: imported bindings are not template bindings (S5's
			// FDA_OPTIONS doctrine) — the label maps ride data.
			FIELD_LABELS,
			BATCH_STATE_LABELS,
			templateUrl: generateUrl('/apps/farmacia/export/template'),
			file: null,
			/** The GROUPS id on screen. */
			group: 'problems',
			/** The tickKey()s of the Medicamentos to retire: none until a person ticks. */
			ticked: [],
			/** The tickKey()s of the retired rows to restore: none until a person ticks. */
			restoreTicked: [],
		}
	},

	computed: {
		/** Every group with its rows, in planilla order. */
		groups() {
			const rows = this.review?.rows ?? []
			const missing = (this.review?.batch.state === 'staged' ? this.review.missing : this.review?.batch.retirements) ?? []
			return GROUPS.map((g) => ({ ...g, rows: g.id === 'missing' ? missing : rows.filter((row) => groupOf(row) === g.id) }))
		},

		shown() {
			return this.groups.find((g) => g.id === this.group)
		},

		/** By row id, what each new row of a Lote under review repeats. */
		twins() {
			const rows = this.review?.batch.state === 'staged' ? this.groups.find((g) => g.id === 'create').rows : []

			// The one with the row's own código is the same Medicamento, not a second one.
			return Object.fromEntries(rows.map((row) => [row.id, twinWarning(row.payload, this.medications.filter((m) => m.codigo !== row.codigo))]))
		},

		/** What a row of the group on screen offers; null for one the Lote leaves as it is. */
		action() {
			return { problems: 'Corregir', create: 'Editar', update: 'Editar' }[this.group] ?? null
		},

		/** The groups applying writes, when they have rows. */
		landing() {
			return this.groups.filter((g) => ['create', 'update'].includes(g.id) && g.rows.length > 0)
		},

		/** The ticked ones still listed: one that left the list or changed código is unticked. */
		retiring() {
			return (this.review?.missing ?? [])
				.filter((m) => this.ticked.includes(this.tickKey(m)))
				.map(({ id, codigo }) => ({ id, codigo }))
		},

		/** The ticked retired rows still on offer: one corrected since is unticked. */
		restoring() {
			return this.groups.find((g) => g.id === 'skipped').rows
				.filter((row) => this.restoreTicked.includes(this.tickKey(row)))
				.map(({ id, codigo }) => ({ id, codigo }))
		},

		/** By row id, what each changing or retired row was compared with: «Aplicar» sends it back. */
		marks() {
			return Object.fromEntries((this.review?.rows ?? []).filter((row) => row.mark).map((row) => [row.id, row.mark]))
		},

		appliable() {
			return this.landing.length > 0 || this.restoring.length > 0 || this.retiring.length > 0
		},

		/** What applying does, in the counts of the groups. */
		summary() {
			const counts = this.landing.map((g) => `${g.label}: ${g.rows.length}`)
			if (this.restoring.length > 0) {
				counts.push(`Se restauran: ${this.restoring.length}`)
			}
			if (this.retiring.length > 0) {
				counts.push(`Se retiran: ${this.retiring.length}`)
			}
			return counts.join(' · ') || 'Ningún cambio'
		},

		/** The rows with a problem: applying leaves them out. */
		leftOut() {
			return this.groups[0].rows.length
		},

		words() {
			return { categories: this.categories, abastece: this.abastece, breastfeedingLevels: this.breastfeedingLevels }
		},
	},

	watch: {
		// The per-review reset, keyed on the lote under review and not on the document (#107): a
		// refreshed document of the same Lote keeps the group.
		'review.batch.id': {
			immediate: true,
			handler() {
				this.group = this.groups.find((g) => g.rows.length > 0)?.id ?? 'problems'
				this.file = null
				this.ticked = []
				this.restoreTicked = []
			},
		},
	},

	methods: {
		changeValue,
		medicationName,
		revertCounters,

		tickKey({ id, codigo }) {
			return `${id}:${codigo}`
		},

		pick(event) {
			this.file = event.target.files?.[0] ?? null
		},
	},
}
</script>

<style scoped>
.import-page {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	padding: calc(var(--default-grid-baseline) * 4);
	overflow-wrap: anywhere;
}

.import-page__head,
.import-page__steps,
.import-page__groups,
.import-page__bar {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
}

.import-page__head {
	justify-content: space-between;
}

.import-page__steps {
	list-style: none;
	margin: 0;
	padding: 0;
	color: var(--color-text-maxcontrast);
}

.import-page__steps [aria-current] {
	color: var(--color-main-text);
	font-weight: bold;
}

.import-page__bar {
	position: sticky;
	bottom: 0;
	background: var(--color-main-background);
	border-top: 1px solid var(--color-border);
	padding: calc(var(--default-grid-baseline) * 2) 0;
}

.import-page__bar p {
	flex: 1 1 200px;
	margin: 0;
}

.import-page__bar span {
	display: block;
}

.import-page__hint {
	color: var(--color-text-maxcontrast);
	margin: 0;
}

.import-page__file {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
}

.import-page__review {
	align-self: start;
}

.import-page__batches {
	border-top: 1px solid var(--color-border);
	padding-top: calc(var(--default-grid-baseline) * 2);
}

.import-page__batches h4 {
	margin: 0 0 var(--default-grid-baseline);
	font-weight: bold;
}

.import-page__batches ul {
	list-style: none;
	padding: 0;
	margin: 0;
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
}

.import-page__batch {
	display: flex;
	gap: var(--default-grid-baseline);
	align-items: center;
	flex-wrap: wrap;
	justify-content: space-between;
}

.import-page__batch-what {
	display: flex;
	flex-direction: column;
}

.import-page__rows {
	list-style: none;
	padding: 0;
	margin: 0;
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
}

.import-page__row {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: calc(var(--default-grid-baseline) * 2);
}

.import-page__row--owing {
	border-color: var(--color-warning);
}

.import-page__row-head {
	display: flex;
	flex-wrap: wrap;
	gap: var(--default-grid-baseline);
	align-items: baseline;
	margin: 0;
}

.import-page__changes {
	margin: var(--default-grid-baseline) 0 0;
}

/* Nextcloud's own list styles set these beside each other, which breaks on a phone. */
.import-page__changes dt,
.import-page__changes dd {
	display: block;
	width: auto;
	margin: 0;
	padding: 0;
	text-align: start;
}

.import-page__changes dt {
	font-weight: bold;
}

.import-page__notes {
	margin: var(--default-grid-baseline) 0 0;
	color: var(--color-text-maxcontrast);
}
</style>
