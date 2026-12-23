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
				Un CSV con encabezado. Cada fila se revisa por separado y nada se
				escribe hasta que el lote se aplique: una fila con problemas no cuesta
				las demás.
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
					accept=".csv,text/csv"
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

			<!--
				Not an audit log — a batch staged before lunch reopens here
				after the page closed (ImportBatchMapper::findRecent's own
				words), with every decision already made still in it.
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
				Lote #{{ review.batch.id }} en revisión
			</p>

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

			<p v-if="shown.hint !== ''" class="import-page__hint">
				{{ shown.hint }}
			</p>
			<p v-if="shown.rows.length === 0" class="import-page__hint">
				Nada en este grupo.
			</p>

			<ul class="import-page__rows">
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

					<template v-if="row.status === 'unresolved-vocabulary'">
						<NcButton
							v-if="deciding !== row.id"
							variant="tertiary"
							:disabled="busy"
							@click="startDecision(row)">
							Resolver
						</NcButton>

						<div v-else class="import-page__decision">
							<!-- Exactly the shape MedicationDetail edits, so the
								two ways of saying a category or a channel are
								one shape.
							-->
							<NcSelect
								v-if="owed.categoria"
								v-model="categoryChoice"
								class="import-page__field"
								inputLabel="Categoría terapéutica"
								:options="categories"
								:clearable="false"
								label="label" />

							<NcSelect
								v-if="owed.abastece"
								v-model="abasteceChoice"
								class="import-page__field"
								inputLabel="Abastece"
								:options="abastece"
								multiple
								label="label" />
							<p v-if="owed.abastece" class="import-page__hint">
								Sin marcar ningún canal se deja el medicamento sin canal.
							</p>

							<p class="import-page__hint">
								Si falta la palabra, declárala en «Configuración»
								(«Categorías» o «Canales de abastece») y vuelve a abrir
								este lote desde «Lotes recientes».
							</p>

							<div class="import-page__decision-actions">
								<NcButton
									variant="primary"
									:disabled="busy || !decisionReady"
									@click="commitDecision(row)">
									Resolver
								</NcButton>
								<NcButton variant="tertiary" :disabled="busy" @click="deciding = null">
									Cancelar
								</NcButton>
							</div>
						</div>
					</template>
				</li>
			</ul>

			<div v-if="review.batch.state === 'staged'" class="import-page__bar">
				<p>
					<strong>{{ summary }}</strong>
					<span v-if="pending.length > 0">
						{{ pending.length }} fila(s) esperan una decisión de vocabulario.
					</span>
					<span v-if="leftOut > 0">{{ leftOut }} con problemas: no entran.</span>
				</p>
				<NcButton variant="tertiary" :disabled="busy" @click="$emit('discard', review.batch.id)">
					Descartar
				</NcButton>
				<NcButton variant="primary" :disabled="busy || pending.length > 0" @click="$emit('apply', review.batch.id)">
					Aplicar
				</NcButton>
			</div>
		</template>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { medicationName } from '../filters.js'
import { BATCH_STATE_LABELS, changeValue, decisionFor, FIELD_LABELS, groupOf, GROUPS, pendingRows, decisionReady as ready, revertCounters } from '../import.js'

export default {
	name: 'ImportPage',

	components: { NcButton, NcNoteCard, NcSelect },

	props: {
		/** The recent runs, as `import#batches` served them. */
		batches: { type: Array, required: true },
		/** The open review document — `{ batch, rows }` — or null while picking. */
		review: { type: Object, default: null },
		categories: { type: Array, required: true },
		abastece: { type: Array, required: true },
		breastfeedingLevels: { type: Array, required: true },
		/** One request in flight — every input and button stands down. */
		busy: { type: Boolean, default: false },
		/** Why the last request was refused, shown at the top of the body. */
		error: { type: String, default: '' },
	},

	emits: ['close', 'upload', 'openBatch', 'decide', 'apply', 'discard', 'revert'],

	data() {
		return {
			// Options-API: imported bindings are not template bindings (S5's
			// FDA_OPTIONS doctrine) — the label maps ride data.
			FIELD_LABELS,
			BATCH_STATE_LABELS,
			file: null,
			/** The GROUPS id on screen. */
			group: 'problems',
			/**
			 * Which row has its editor open, as the row's id, or null — one
			 * key, never a flag per kind (CapasPanel's `editing` doctrine).
			 */
			deciding: null,
			/**
			 * The picks of every editor opened this session, keyed by row id
			 * and seeded from what the staging already resolved: a refused
			 * decision must not cost the person their picks.
			 */
			decisions: {},
		}
	},

	computed: {
		/** The rows the review owes, in planilla order. */
		pending() {
			return this.review === null ? [] : pendingRows(this.review.rows)
		},

		/** Every group with its rows, in planilla order. */
		groups() {
			const rows = this.review?.rows ?? []
			return GROUPS.map((g) => ({ ...g, rows: rows.filter((row) => groupOf(row) === g.id) }))
		},

		shown() {
			return this.groups.find((g) => g.id === this.group)
		},

		/** What applying does, in the counts of the groups. */
		summary() {
			const parts = this.groups
				.filter((g) => ['create', 'update'].includes(g.id) && g.rows.length > 0)
				.map((g) => `${g.label}: ${g.rows.length}`)
			return parts.length > 0 ? parts.join(' · ') : 'Ningún cambio'
		},

		/** The problem rows that owe nothing: applying leaves them out. */
		leftOut() {
			return this.groups[0].rows.length - this.pending.length
		},

		words() {
			return { categories: this.categories, abastece: this.abastece, breastfeedingLevels: this.breastfeedingLevels }
		},

		/** The row under the editor, or null. */
		decisionRow() {
			if (this.review === null || this.deciding === null) {
				return null
			}
			return this.review.rows.find((row) => row.id === this.deciding) ?? null
		},

		/**
		 * Which vocabulary decisions the row under the editor is owed — the
		 * payload's own `pending` map decides what the editor shows, so the
		 * editor can never offer a decision the server would refuse.
		 */
		owed() {
			const pending = this.decisionRow?.payload?.pending ?? {}
			return {
				categoria: 'categoria' in pending,
				abastece: 'abastece' in pending,
			}
		},

		/**
		 * Object options keyed by `label`; the decision keeps the id, the
		 * select keeps the object — MedicationDetail's computed shape.
		 */
		categoryChoice: {
			get() {
				return this.categories.find((c) => c.id === this.decisions[this.deciding]?.categoryId) ?? null
			},

			set(object) {
				this.decisions[this.deciding].categoryId = object?.id ?? null
			},
		},

		/** The channel objects the multiple select binds; ids in and out. */
		abasteceChoice: {
			get() {
				return (this.decisions[this.deciding]?.abasteceIds ?? [])
					.map((id) => this.abastece.find((c) => c.id === id))
					.filter(Boolean)
			},

			set(objects) {
				this.decisions[this.deciding].abasteceIds = objects.map((c) => c.id)
			},
		},

		/**
		 * The rule lives in import.js now (L2-18) — same semantics, tested.
		 */
		decisionReady() {
			return ready(this.decisionRow, this.decisions[this.deciding], Boolean(this.owed?.categoria))
		},
	},

	watch: {
		// The per-review reset, keyed on the lote under review and not on the document (#107): a
		// refreshed document of the same lote keeps the group, the open editor and the picks.
		'review.batch.id': {
			immediate: true,
			handler() {
				this.group = this.groups.find((g) => g.rows.length > 0)?.id ?? 'problems'
				this.deciding = null
				this.decisions = {}
				this.file = null
			},
		},
	},

	methods: {
		changeValue,
		medicationName,
		revertCounters,

		pick(event) {
			this.file = event.target.files?.[0] ?? null
		},

		startDecision(row) {
			// Seeded from what the staging already resolved, once per row:
			// the picks made before a refusal survive the re-open (a refused
			// decision must not cost the person their picks), and the unknown
			// labels stay in the note's words — they are not options, they did
			// not match.
			if (this.decisions[row.id] === undefined) {
				this.decisions[row.id] = {
					categoryId: row.payload.categoryId ?? null,
					abasteceIds: [...(row.payload.abasteceIds ?? [])],
				}
			}
			this.deciding = row.id
		},

		commitDecision(row) {
			// The disabled Resolver is guarded again here: the same check in
			// two places is cheaper than the sentence it prevents.
			if (!this.decisionReady) {
				return
			}
			this.deciding = null
			this.$emit('decide', { rowId: row.id, ...decisionFor(row, this.decisions[row.id]) })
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

.import-page__decision {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-top: calc(var(--default-grid-baseline) * 2);
}

.import-page__field {
	max-width: 340px;
}

.import-page__decision-actions {
	display: flex;
	gap: var(--default-grid-baseline);
}
</style>
