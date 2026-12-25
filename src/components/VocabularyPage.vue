<template>
	<!--
		One component, three vocabularies: `which` picks the list it edits and
		the words it says, because they are one shape — a slug, a label and
		an in-use guard — over three tables; the levels add a colour and an
		order. A second component would be this file with strings swapped.
	-->
	<div class="vocabulary-page">
		<div class="vocabulary-page__head">
			<h2>{{ word.title }}</h2>
			<NcButton variant="secondary" @click="$emit('close')">
				← Volver a medicamentos
			</NcButton>
		</div>
		<p>{{ word.intro }}Lo que está en uso no se puede quitar. Al renombrar, cambia en todas las fichas.</p>

		<!--
			A refusal belongs where the person typed, and the error comes
			down as a prop because App.vue owns every request in this app
			(the S5 doctrine): the card says the LAST write's reason, and the
			parent clears it when the next one starts.
		-->
		<NcNoteCard v-if="error !== ''" type="error">
			{{ error }}
		</NcNoteCard>

		<!--
			The add row. maxlength is the server's own limit, so the usual way
			of hitting it — a pasted paragraph — never becomes a round trip
			that ends in a refusal (territorio's CapasPanel rule).
		-->
		<div class="vocabulary-page__add">
			<NcTextField
				v-model="newLabel"
				:label="word.add"
				:maxlength="128"
				@keyup.enter="commitAdd" />
			<NcButton
				variant="primary"
				:disabled="busy || newLabel.trim() === ''"
				@click="commitAdd">
				Agregar
			</NcButton>
		</div>

		<ul class="vocabulary-page__list">
			<li v-for="(entry, index) in entries" :key="entry.slug" class="vocabulary-page__row">
				<!-- Renaming is click-to-edit: the shape renaming a file in
				     Files already has. The server's own rules — the «|»
				     refusal, the slug an empty label makes — are not
				     re-implemented here; one statement of each, in
				     VocabularyService. -->
				<template v-if="editing === entry.slug">
					<NcTextField
						v-model="draftLabel"
						:label="word.rename"
						:maxlength="128"
						@keyup.enter="commitRename(entry)" />
					<NcButton
						:disabled="busy || draftLabel.trim() === ''"
						@click="commitRename(entry)">
						Guardar
					</NcButton>
					<NcButton variant="tertiary" @click="editing = null">
						Cancelar
					</NcButton>
				</template>

				<!-- Two-step, inline, never a browser confirm(): it blocks the
				     page, and a refusal that follows the question has to be
				     readable where the question was — territorio#ADR-0016's rule, the
				     same two-step Retirar already uses in this app. -->
				<template v-else-if="confirming === entry.slug">
					<span class="vocabulary-page__confirm">¿Quitar «{{ entry.label }}»?</span>
					<NcButton variant="error" :disabled="busy" @click="$emit('remove', entry.slug)">
						Quitar
					</NcButton>
					<NcButton variant="tertiary" @click="confirming = null">
						Cancelar
					</NcButton>
				</template>

				<template v-else>
					<NcButton
						class="vocabulary-page__name"
						variant="tertiary"
						alignment="start"
						:title="`Renombrar «${entry.label}»`"
						:aria-label="`Renombrar «${entry.label}»`"
						@click="startRename(entry)">
						{{ entry.label }}
					</NcButton>
					<span class="vocabulary-page__uses">
						{{ usesOf(entry) }} {{ usesOf(entry) === 1 ? 'medicamento' : 'medicamentos' }}
					</span>
					<template v-if="which === 'levels'">
						<NcSelect
							class="vocabulary-page__colour"
							:modelValue="colourOf(entry)"
							:options="colours"
							:ariaLabelCombobox="`Color de «${entry.label}»`"
							:clearable="false"
							:disabled="busy"
							@update:modelValue="recolour(entry, $event)" />
						<NcButton
							variant="tertiary"
							:aria-label="`Subir «${entry.label}»`"
							:title="`Subir «${entry.label}»`"
							:disabled="busy || index === 0"
							@click="$emit('update', { slug: entry.slug, move: -1 })">
							↑
						</NcButton>
						<NcButton
							variant="tertiary"
							:aria-label="`Bajar «${entry.label}»`"
							:title="`Bajar «${entry.label}»`"
							:disabled="busy || index === entries.length - 1"
							@click="$emit('update', { slug: entry.slug, move: 1 })">
							↓
						</NcButton>
					</template>
					<NcButton
						variant="tertiary"
						:aria-label="`Quitar «${entry.label}»`"
						:title="usesOf(entry) > 0 ? 'Está en uso' : undefined"
						:disabled="usesOf(entry) > 0"
						@click="startRemove(entry)">
						Quitar
					</NcButton>
				</template>
			</li>
		</ul>

		<p v-if="entries.length === 0" class="vocabulary-page__empty">
			{{ word.empty }}
		</p>

		<p v-if="word.footnote" class="vocabulary-page__footnote">
			{{ word.footnote }}
		</p>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'

/**
 * The words each vocabulary says, keyed by the `which` prop: whole phrases
 * rather than assembled fragments, because Spanish gender does not compose.
 */
const WORDS = {
	categories: {
		title: 'Categorías terapéuticas',
		add: 'Nueva categoría',
		rename: 'Nuevo nombre de la categoría',
		empty: 'No queda ninguna categoría terapéutica.',
	},
	levels: {
		title: 'Niveles de lactancia',
		intro: 'Son las opciones del filtro y de la ficha, de mayor a menor riesgo. ',
		add: 'Nuevo nivel',
		rename: 'Nuevo nombre del nivel',
		empty: 'No queda ningún nivel de lactancia.',
		footnote: 'El embarazo usa las categorías FDA (A, B, C, D y X). Esa clasificación es fija.',
	},
	abastece: {
		title: 'Canales de abastece',
		add: 'Nuevo canal',
		rename: 'Nuevo nombre del canal',
		empty: 'Todavía no hay canales: cada CESFAM define los suyos.',
	},
}

// A level's colour as the server stores it, and as the page says it.
const COLOURS = [
	{ id: 'red', label: 'Rojo' },
	{ id: 'orange', label: 'Naranja' },
	{ id: 'green', label: 'Verde' },
	{ id: 'grey', label: 'Gris' },
]

export default {
	name: 'VocabularyPage',

	components: { NcButton, NcNoteCard, NcSelect, NcTextField },

	props: {
		/** Which of the vocabularies this instance edits. */
		which: { type: String, required: true, validator: (value) => value in WORDS },
		entries: { type: Array, required: true },
		/** How many Medicamentos use each word, by its id; an unused one has no key. */
		uses: { type: Object, required: true },
		/** Why the last write was refused, shown at the top of the body. */
		error: { type: String, default: '' },
		/** Whether App.vue's write is in flight: the write controls stay disabled. */
		busy: { type: Boolean, default: false },
	},

	emits: ['close', 'create', 'update', 'remove'],

	data() {
		return {
			/**
			 * Which row has its field open, as the row's slug, or null. One
			 * key rather than a flag per kind of field: exactly one is open
			 * at a time, and two pieces of state that have to agree about
			 * that can stop agreeing (CapasPanel's `editing` doctrine).
			 */
			editing: null,
			/**
			 * Which row is asking before it removes, as the row's slug, or
			 * null — the two-step shape Retirar already uses. Kept mutually
			 * exclusive with `editing` by hand, in startRename/startRemove.
			 */
			confirming: null,
			/**
			 * The last write this dialog emitted, as { kind: 'create', label }
			 * or { kind: 'rename', slug }, or null. It exists because a fresh
			 * `entries` list does not say which write it answers. Only the
			 * last write is kept, never a queue: one key, as with `editing`.
			 */
			lastWrite: null,
			colours: COLOURS,
			draftLabel: '',
			newLabel: '',
		}
	},

	computed: {
		word() {
			return WORDS[this.which]
		},
	},

	watch: {
		// Success is observable: a write that landed answers with the whole
		// fresh list down the `entries` prop (VocabularyService's own shape).
		// Each field is reconciled only against the write that came from it,
		// and a confirmation is dropped once its row is gone from the list. A
		// refusal clears the pending write and leaves every field as the
		// person typed it — the error prop shows at the top of the dialog:
		// "a refusal must not cost the person their text" (L2-20).
		error(message) {
			if (message !== '') {
				this.lastWrite = null
			}
		},

		entries() {
			const write = this.lastWrite
			this.lastWrite = null
			if (write?.kind === 'rename' && this.editing === write.slug) {
				this.editing = null
			}
			if (write?.kind === 'create' && this.newLabel.trim() === write.label) {
				this.newLabel = ''
			}
			if (this.confirming !== null && !this.entries.some((entry) => entry.slug === this.confirming)) {
				this.confirming = null
			}
		},
	},

	methods: {
		colourOf(entry) {
			return this.colours.find((colour) => colour.id === entry.colour)
		},

		recolour(entry, colour) {
			if (colour && colour.id !== entry.colour) {
				this.$emit('update', { slug: entry.slug, colour: colour.id })
			}
		},

		usesOf(entry) {
			return this.uses[entry.id] ?? 0
		},

		startRename(entry) {
			this.confirming = null
			this.editing = entry.slug
			this.draftLabel = entry.label
		},

		commitRename(entry) {
			// A write is already flying: Enter sends nothing, and the field does
			// not close either — its text must survive the first write's
			// refusal (L2-20).
			if (this.busy) {
				return
			}
			const label = this.draftLabel.trim()
			// A rename to the same name is a close, not a round trip: the
			// answer would be the list the client already holds.
			if (label === '' || label === entry.label) {
				this.editing = null
				return
			}
			this.lastWrite = { kind: 'rename', slug: entry.slug }
			this.$emit('update', { slug: entry.slug, label })
			// NOT closed here: a refusal must not cost the person their text
			// (L2-20) — the field closes when the write lands, watched below.
		},

		startRemove(entry) {
			this.editing = null
			this.confirming = entry.slug
		},

		commitAdd() {
			// A write is already flying: Enter sends nothing — a second POST
			// would only be refused as a duplicate of the first.
			if (this.busy) {
				return
			}
			const label = this.newLabel.trim()
			if (label === '') {
				return
			}
			this.lastWrite = { kind: 'create', label }
			this.$emit('create', label)
			// The field keeps what was typed: a refusal must not cost the
			// person their text, and the fresh list coming back down the
			// `entries` prop is what shows the add landed.
		},
	},
}
</script>

<style scoped>
.vocabulary-page {
	max-width: 48rem;
	padding: calc(var(--default-grid-baseline) * 4);
}

.vocabulary-page__head {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
	justify-content: space-between;
}

.vocabulary-page__add {
	display: flex;
	gap: var(--default-grid-baseline);
	align-items: end;
	margin-bottom: calc(var(--default-grid-baseline) * 2);
}

/* The field takes the row; «Agregar» keeps its whole word. */
.vocabulary-page__add > button {
	flex-shrink: 0;
}

.vocabulary-page__list {
	list-style: none;
	padding: 0;
	margin: 0;
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
}

.vocabulary-page__row {
	display: flex;
	flex-wrap: wrap;
	gap: var(--default-grid-baseline);
	align-items: center;
}

/* On a phone the count and «Quitar» drop below, so the word keeps its line. */
.vocabulary-page__name {
	flex: 1 1 12rem;
}

/* A long word wraps inside its button, which grows with it: NcButton's text cuts it with an ellipsis. */
.vocabulary-page__name :deep(.button-vue__text) {
	overflow-wrap: anywhere;
	white-space: normal;
	text-align: start;
}

/* NcSelect's own min-width, 260px, pushes «Quitar» to a second line. */
.vocabulary-page__row .vocabulary-page__colour {
	width: 11em;
	min-width: 0;
	margin: 0;
}

.vocabulary-page__footnote {
	color: var(--color-text-maxcontrast);
}

.vocabulary-page__uses {
	margin-inline-end: calc(var(--default-grid-baseline) * 2);
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
}

.vocabulary-page__confirm {
	flex: 1;
	color: var(--color-text-maxcontrast);
	overflow-wrap: anywhere;
}

.vocabulary-page__empty {
	color: var(--color-text-maxcontrast);
}
</style>
