<template>
	<form
		v-if="editing"
		class="medication-detail"
		novalidate
		@submit.prevent="submit">
		<!--
			Saving, first in the form and stuck there (territorio's issue #35
			lesson): a form this tall pushes its last control below the fold on a
			real screen. Inside the form on purpose: Guardar stays a real
			`type="submit"`. `type`, not `native-type` — in @nextcloud/vue 9 `type`
			IS the native button type.
		-->
		<div class="medication-detail__actions">
			<template v-if="asking">
				<p class="medication-detail__confirm">
					Tienes cambios sin guardar.
				</p>
				<NcButton variant="error" @click="$emit('discard')">
					Descartar cambios
				</NcButton>
				<NcButton variant="tertiary" @click="$emit('keep')">
					Seguir editando
				</NcButton>
			</template>
			<template v-else>
				<NcButton variant="primary" :disabled="writing" type="submit">
					<template v-if="saving" #icon>
						<Spinner inButton />
					</template>
					{{ draft.row ? 'Guardar fila' : 'Guardar' }}
				</NcButton>
				<NcButton variant="tertiary" :disabled="writing" @click="$emit('cancel')">
					Cancelar
				</NcButton>
			</template>
		</div>

		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>

		<NcNoteCard v-if="twinWarning" type="warning">
			{{ twinWarning }}
		</NcNoteCard>

		<!--
			The lock (#98) sits on each section. NcSelect and NcCheckboxRadioSwitch
			keep their own: a disabled fieldset stops neither a select's mousedown
			nor a click on a checkbox's text.
		-->
		<fieldset class="medication-detail__section" :disabled="writing">
			<legend>Identificación</legend>

			<NcTextField v-model="draft.farmaco" class="medication-detail__field" label="Fármaco (DCI)" />
			<p v-if="problems.farmaco" class="medication-detail__problem">
				{{ problems.farmaco }}
			</p>
			<NcTextField
				v-model="draft.mg"
				class="medication-detail__field"
				label="Concentración"
				:data-invalid="problems.mg ? '' : undefined"
				:error="Boolean(problems.mg)"
				:helperText="problems.mg" />
			<div :data-invalid="problems.unit ? '' : undefined">
				<UnitSelect
					v-model="unit"
					class="medication-detail__field"
					inputLabel="Unidad"
					:recordedUnits="recordedUnits"
					:disabled="writing" />
				<p v-if="problems.unit" class="medication-detail__problem">
					{{ problems.unit }}
				</p>
			</div>
			<NcTextField
				v-model="draft.presentacion"
				class="medication-detail__field"
				label="Presentación"
				list="medication-detail-forms" />
			<p v-if="problems.presentacion" class="medication-detail__problem">
				{{ problems.presentacion }}
			</p>
			<datalist id="medication-detail-forms">
				<option
					v-for="form in forms"
					:key="form.value"
					:value="form.value"
					:label="form.label" />
			</datalist>
			<p v-if="saysTablet(draft.presentacion)" class="medication-detail__hint">
				El ISP usa «comprimido». Escríbelo así para no repetir presentaciones.
			</p>
			<NcTextField
				v-model="draft.producto"
				class="medication-detail__field"
				label="Producto (obligatorio)"
				:data-invalid="problems.producto ? '' : undefined"
				:error="Boolean(problems.producto)"
				:helperText="problems.producto" />
			<NcTextField
				v-model="draft.codigo"
				class="medication-detail__field"
				label="Código (obligatorio)"
				:data-invalid="problems.codigo ? '' : undefined"
				:error="Boolean(problems.codigo)"
				:helperText="problems.codigo" />

			<!-- Object options ({id, label}) keyed by `label`; the draft keeps the
			     id, and the select keeps the object — mapped through a computed. -->
			<div :data-invalid="problems.categoryId ? '' : undefined">
				<NcSelect
					v-model="category"
					class="medication-detail__field"
					inputLabel="Categoría terapéutica (obligatoria)"
					:options="categories"
					:clearable="false"
					:disabled="writing"
					label="label" />
				<p v-if="problems.categoryId" class="medication-detail__problem">
					{{ problems.categoryId }}
				</p>
				<NcButton
					v-if="offeredCategory"
					class="medication-detail__field"
					variant="secondary"
					:disabled="writing"
					@click="$emit('createCategory', offeredCategory)">
					Crear la categoría «{{ offeredCategory }}»
				</NcButton>
			</div>
		</fieldset>

		<fieldset class="medication-detail__section" :disabled="writing">
			<legend>Seguridad</legend>

			<!-- Clearing yields null — mapped to '' (sin dato), never to a
			     safe-sounding category the record does not have. -->
			<NcSelect
				v-model="fda"
				class="medication-detail__field"
				inputLabel="Categoría FDA en embarazo"
				:disabled="writing"
				:options="fdaOptions"
				label="label" />
			<p v-if="problems.fdaEmbarazo" class="medication-detail__problem">
				{{ problems.fdaEmbarazo }}
			</p>
			<p class="medication-detail__hint">
				Vacío = sin dato (no lo mismo que segura).
			</p>
			<NcTextField v-model="draft.pregnancyNote" class="medication-detail__field" label="Nota de embarazo" />

			<NcSelect
				v-model="breastfeedingLevel"
				class="medication-detail__field"
				inputLabel="Lactancia"
				:disabled="writing"
				:options="breastfeedingLevels"
				label="name" />
			<p v-if="problems.breastfeedingLevelId" class="medication-detail__problem">
				{{ problems.breastfeedingLevelId }}
			</p>
			<p class="medication-detail__hint">
				Vacío = sin dato (no lo mismo que compatible).
			</p>
			<NcTextField v-model="draft.breastfeedingNote" class="medication-detail__field" label="Nota de lactancia" />

			<NcTextArea v-model="draft.ajusteRenal" class="medication-detail__field" label="Ajuste renal (ERC)" />

			<!-- No `name` attr: NcCheckboxRadioSwitch throws on mount when a
			     NAMED checkbox's model is not an array (group contract). -->
			<NcCheckboxRadioSwitch
				:modelValue="draft.riesgoColinergicoAm"
				:disabled="writing"
				@update:modelValue="check('riesgoColinergicoAm', $event)">
				Riesgo colinérgico en adulto mayor
			</NcCheckboxRadioSwitch>
			<p v-if="problems.riesgoColinergicoAm" class="medication-detail__problem">
				{{ problems.riesgoColinergicoAm }}
			</p>
		</fieldset>

		<fieldset class="medication-detail__section" :disabled="writing">
			<legend>Uso clínico</legend>

			<NcTextArea v-model="draft.indicacion" class="medication-detail__field" label="Indicación" />
			<NcTextArea v-model="draft.dosificacion" class="medication-detail__field" label="Dosificación" />
			<NcTextArea v-model="draft.precauciones" class="medication-detail__field" label="Precauciones" />
			<NcTextArea v-model="draft.restricciones" class="medication-detail__field" label="Restricciones, una por línea" />
			<p v-if="problems.restricciones" class="medication-detail__problem">
				{{ problems.restricciones }}
			</p>
		</fieldset>

		<fieldset class="medication-detail__section" :disabled="writing">
			<legend>Comentarios de farmacia</legend>

			<NcTextArea v-model="draft.observaciones" class="medication-detail__field" label="Comentarios" />
		</fieldset>

		<fieldset class="medication-detail__section" :disabled="writing">
			<legend>Cobertura</legend>

			<NcTextField
				v-model="draft.ges"
				class="medication-detail__field"
				label="Números GES, separados por coma"
				:data-invalid="problems.ges ? '' : undefined"
				:error="Boolean(problems.ges)"
				:helperText="problems.ges" />
			<NcTextField v-model="draft.programa" class="medication-detail__field" label="Programa" />
			<p v-if="problems.programa" class="medication-detail__problem">
				{{ problems.programa }}
			</p>
			<NcSelect
				v-model="abasteceSelection"
				class="medication-detail__field"
				inputLabel="Abastece"
				:options="abastece"
				multiple
				:disabled="writing"
				label="label" />
			<p v-if="problems.abastece" class="medication-detail__problem">
				{{ problems.abastece }}
			</p>
			<NcCheckboxRadioSwitch
				:modelValue="draft.trazador"
				:disabled="writing"
				@update:modelValue="check('trazador', $event)">
				Trazador (uso monitorio / epidemiológico)
			</NcCheckboxRadioSwitch>
			<p v-if="problems.trazador" class="medication-detail__problem">
				{{ problems.trazador }}
			</p>
		</fieldset>
	</form>

	<div v-else class="medication-ficha">
		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>

		<NcNoteCard v-if="draft.unavailableSince" type="warning">
			Sin disponibilidad desde el {{ localDay(draft.unavailableSince) }}
		</NcNoteCard>

		<NcNoteCard v-if="draft.retired" type="warning">
			Está retirado: no aparece en la lista.
		</NcNoteCard>

		<div v-if="canEdit" class="medication-detail__actions">
			<NcButton
				v-if="draft.retired"
				variant="primary"
				:disabled="writing"
				@click="$emit('restore')">
				Restaurar
			</NcButton>

			<!-- Two-step, inline. Never a browser confirm(): it blocks the page. -->
			<template v-else-if="confirmingRetire">
				<p class="medication-detail__confirm">
					Sale de la lista, pero conserva sus datos y se puede restaurar.
				</p>
				<NcButton variant="error" :disabled="writing" @click="$emit('retire')">
					Retirar
				</NcButton>
				<NcButton variant="tertiary" @click="confirmingRetire = false">
					Cancelar
				</NcButton>
			</template>

			<template v-else>
				<NcButton variant="primary" :disabled="writing" @click="$emit('edit')">
					Editar
				</NcButton>
				<NcButton variant="secondary" :disabled="writing" @click="$emit('availability', !draft.unavailableSince)">
					{{ draft.unavailableSince ? 'Marcar disponible' : 'Marcar sin disponibilidad' }}
				</NcButton>
				<NcButton variant="tertiary" :disabled="writing" @click="confirmingRetire = true">
					Retirar
				</NcButton>
			</template>
		</div>

		<section v-for="section in sections" :key="section.title" class="medication-detail__section">
			<h3>{{ section.title }}</h3>
			<dl>
				<div v-for="[term, value] in section.rows" :key="term" class="medication-ficha__pair">
					<dt>{{ term }}</dt>
					<dd>{{ value }}</dd>
				</div>
			</dl>
		</section>

		<p v-if="draft.updatedAt" class="medication-detail__hint">
			{{ lastChange }}
		</p>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import UnitSelect from './UnitSelect.vue'
import { fold } from '../aps/filters.js'
import { Spinner } from '../aps/spinner.js'
import { concentration, pregnancyLabel, twinWarning } from '../filters.js'
import { changed, FDA_OPTIONS, problemsOf } from '../payload.js'
import { presentationOptions, saysTablet } from '../presentaciones.js'

export default {
	name: 'MedicationDetail',

	components: {
		NcButton,
		NcCheckboxRadioSwitch,
		NcNoteCard,
		NcSelect,
		NcTextArea,
		NcTextField,
		Spinner,
		UnitSelect,
	},

	props: {
		// Owned by App.vue and mutated in place: the sidebar edits one record
		// at a time, and copying it back and forth would only add a second
		// place for the two to disagree (FeatureDetail's rationale).
		draft: { type: Object, required: true },
		categories: { type: Array, required: true },
		abastece: { type: Array, required: true },
		// Most risk first.
		breastfeedingLevels: { type: Array, required: true },
		// The form; otherwise the read-only ficha.
		editing: { type: Boolean, default: false },
		// The account edits: the ficha offers Editar, Retirar and Restaurar.
		canEdit: { type: Boolean, default: false },
		// The active Medicamentos: the form warns when one reads the same.
		medications: { type: Array, default: () => [] },
		// The códigos of every other Medicamento, retired included.
		takenCodes: { type: Array, default: () => [] },
		// The unit of every stored Medicamento: the ones an editor typed are suggested again.
		recordedUnits: { type: Array, default: () => [] },
		// The presentación of every stored Medicamento: the ones not on the ISP list are suggested too.
		recordedPresentations: { type: Array, default: () => [] },
		// Unsaved changes wait for «Descartar cambios» or «Seguir editando».
		asking: { type: Boolean, default: false },
		// Any Medicamento write in flight, whichever it is: every button that
		// writes waits for it, and every control of the form is disabled for it —
		// the answer rebuilds the draft from what the server stored, so anything
		// typed after the click would be silently replaced (#98).
		writing: { type: Boolean, default: false },
		// A Guardar is the write in flight: only its button shows the spinner (#97).
		saving: { type: Boolean, default: false },
		error: { type: String, default: '' },
	},

	emits: ['save', 'edit', 'cancel', 'retire', 'restore', 'availability', 'discard', 'keep', 'createCategory'],

	data() {
		return {
			fdaOptions: FDA_OPTIONS.map((letter) => ({ id: letter, label: pregnancyLabel(letter) })),
			// The sentence beside each field the last Guardar could not send, or that
			// the review found in the row being corrected.
			problems: { ...this.draft.rowProblems },
			// The draft as the form opened: a row's sentence stays while its field does.
			opened: JSON.parse(JSON.stringify(this.draft)),
			confirmingRetire: false,
		}
	},

	computed: {
		forms() {
			return presentationOptions(this.recordedPresentations)
		},

		/** The category a row names and the vocabulary lacks, while none is chosen; else ''. */
		offeredCategory() {
			const label = this.draft.row?.category.trim() ?? ''
			const known = this.categories.some((c) => fold(c.label) === fold(label))

			return known || this.draft.categoryId !== null ? '' : label
		},

		twinWarning() {
			return twinWarning(this.draft, this.medications)
		},

		/** NcSelect clears to null, the draft keeps ''. */
		unit: {
			get() {
				return this.draft.unit || null
			},

			set(unit) {
				this.operate('unit')
				this.draft.unit = unit ?? ''
			},
		},

		/** {id, label} object for the selected category; null when none. */
		category: {
			get() {
				return this.categories.find((c) => c.id === this.draft.categoryId) ?? null
			},

			set(object) {
				this.draft.categoryId = object?.id ?? null
			},
		},

		/** The channel objects NcSelect multiple binds; ids in and out of the draft. */
		abasteceSelection: {
			get() {
				return this.draft.abastece
					.map((id) => this.abastece.find((c) => c.id === id))
					.filter(Boolean)
			},

			set(objects) {
				this.operate('abastece')
				this.draft.abastece = objects.map((c) => c.id)
			},
		},

		/** The FDA option or null — NcSelect clears to null, the draft keeps ''. */
		fda: {
			get() {
				return this.fdaOptions.find((option) => option.id === this.draft.fdaEmbarazo) ?? null
			},

			set(option) {
				this.draft.fdaEmbarazo = option?.id ?? ''
			},
		},

		/** The level object or null; the draft keeps the id. */
		breastfeedingLevel: {
			get() {
				return this.breastfeedingLevels.find((level) => level.id === this.draft.breastfeedingLevelId) ?? null
			},

			set(level) {
				this.operate('breastfeedingLevelId')
				this.draft.breastfeedingLevelId = level?.id ?? null
			},
		},

		/** The day of the last change, and who made it when known. */
		lastChange() {
			const day = this.localDay(this.draft.updatedAt)

			return `Actualizado el ${day}${this.draft.updatedBy ? ` por ${this.draft.updatedBy}` : ''}`
		},

		/** The ficha, safety first: empty fields are left out, except pregnancy, breastfeeding and renal adjustment. */
		sections() {
			const d = this.draft
			return [
				['Seguridad', [
					['Embarazo', [d.fdaEmbarazo ? `Categoría ${d.fdaEmbarazo}` : 'Sin dato', d.pregnancyNote].filter(Boolean).join('\n')],
					['Lactancia', [this.breastfeedingLevel?.name ?? 'Sin dato', d.breastfeedingNote].filter(Boolean).join('\n')],
					['Ajuste renal', d.ajusteRenal || 'Sin dato'],
					['Adulto mayor', d.riesgoColinergicoAm ? 'Riesgo colinérgico' : ''],
				]],
				['Uso clínico', [
					['Indicación', d.indicacion],
					['Dosificación', d.dosificacion],
					['Precauciones', d.precauciones],
					['Restricciones', d.restricciones],
				]],
				['Comentarios de farmacia', [['Comentarios', d.observaciones]]],
				['Cobertura', [
					['GES', d.ges],
					['Programa', d.programa],
					['Abastece', this.abasteceSelection.map((c) => c.label).join(', ')],
					['Trazador', d.trazador ? 'Sí' : ''],
				]],
				['Identificación', [
					['Código', d.codigo],
					// With an active ingredient the panel's title already reads it.
					['Concentración', d.farmaco ? '' : concentration(d)],
					['Presentación', d.presentacion],
					['Categoría', this.category?.label],
				]],
			]
				.map(([title, rows]) => ({ title, rows: rows.filter(([, value]) => value) }))
				.filter((section) => section.rows.length > 0)
		},
	},

	watch: {
		// The keyed sidebar patches this instance across these (L2-16): a change
		// of state disarms Retirar and drops the last Guardar's sentences.
		editing() {
			this.confirmingRetire = false
			this.problems = {}
		},

		'draft.retired': function() {
			this.confirmingRetire = false
		},
	},

	methods: {
		saysTablet,

		/**
		 * On a row's form, records that the person operated this control.
		 *
		 * @param key the draft field
		 */
		operate(key) {
			this.draft.row?.operated.push(key)
		},

		check(key, value) {
			this.operate(key)
			this.draft[key] = value
		},

		/**
		 * The day of a server stamp (UTC) where the person reads it.
		 *
		 * @param stamp
		 */
		localDay(stamp) {
			return new Date(`${stamp.replace(' ', 'T')}Z`)
				.toLocaleDateString('es-CL', { day: '2-digit', month: '2-digit', year: 'numeric' })
		},

		async submit() {
			if (this.writing || this.asking) {
				return
			}
			const refused = problemsOf(this.draft, this.takenCodes)
			// The review's sentences on a row's untouched fields stay; only the browser's block.
			const kept = Object.entries(this.draft.rowProblems ?? {}).filter(([key]) => !changed(this.draft, this.opened, key))
			this.problems = { ...Object.fromEntries(kept), ...refused }
			if (Object.keys(refused).length === 0) {
				this.$emit('save')
				return
			}
			await this.$nextTick()
			this.$el.querySelector('[data-invalid] input, input[data-invalid]')?.focus()
		},
	},
}
</script>

<style scoped>
/* Sticky, bounded by this form (issue #35's measurement): saving stays reachable
   on a form whose height is the section list's. */
.medication-detail__actions {
	position: sticky;
	top: 0;
	z-index: 1;
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
	padding: calc(var(--default-grid-baseline) * 2) 0;
	background: var(--color-main-background);
	border-bottom: 1px solid var(--color-border);
}

.medication-detail__section {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 2);
	/* A fieldset grows with its content by default, and takes every field past the panel's edge. */
	min-width: 0;
	padding: calc(var(--default-grid-baseline) * 3) 0;
	border: none;
	border-bottom: 1px solid var(--color-border);
	margin: 0;
}

/* A select grows with its value, a button with its label. */
.medication-detail__field {
	max-width: 100%;
}

.medication-detail__section legend {
	font-weight: bold;
	color: var(--color-text-maxcontrast);
	padding: 0;
	margin-bottom: calc(var(--default-grid-baseline) * 2);
}

.medication-detail__hint {
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small);
	margin: 0;
}

.medication-detail__confirm {
	flex-basis: 100%;
	margin: 0;
}

.medication-detail__problem {
	color: var(--color-element-error);
	margin: 0;
}

.medication-ficha h3 {
	font-weight: bold;
	margin: 0;
}

.medication-ficha__pair {
	display: grid;
	grid-template-columns: 8em minmax(0, 1fr);
	gap: calc(var(--default-grid-baseline) * 2);
	padding: 0 calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 2) 0;
}

/* Nextcloud's own list styles pad both, fix the label's width and align it to the end. */
.medication-ficha dt,
.medication-ficha dd {
	width: auto;
	margin: 0;
	padding: 0;
	text-align: start;
	white-space: pre-line;
	overflow-wrap: break-word;
}

.medication-ficha dt {
	color: var(--color-text-maxcontrast);
}
</style>
