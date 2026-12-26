<template>
	<NcContent appName="farmacia">
		<!-- The mount-failure card (L2-22): data() that cannot read its
		     initial state renders THIS, not an eternal «Cargando…». -->
		<NcNoteCard v-if="stateFailed" type="error" class="farmacia__state-failed">
			No se pudieron cargar los datos de la aplicación. Recarga la página;
			si persiste, avisa al administrador.
		</NcNoteCard>

		<template v-if="!stateFailed">
			<!-- The editors' workplace: it navigates and acts, and never filters.
		     Everyone else has no left menu, and the list takes the whole width. -->
			<NcAppNavigation v-if="canEdit" aria-label="Farmacia">
				<template #list>
					<NcAppNavigationItem name="Medicamentos" :active="vocabulary === null && !importing" @click="openPage(null)">
						<template #counter>
							{{ medications.length }}
						</template>
					</NcAppNavigationItem>
					<li class="farmacia-nav__action">
						<NcButton variant="primary" wide @click="choose(newDraft)">
							<template #icon>
								<PlusIcon />
							</template>
							Agregar medicamento
						</NcButton>
					</li>
					<li class="farmacia-nav__action">
						<NcButton variant="secondary" wide @click="choose(openImport)">
							<template #icon>
								<UploadIcon />
							</template>
							Importar planilla
						</NcButton>
					</li>
					<li class="farmacia-nav__action">
						<NcButton variant="secondary" wide @click="choose(openExport)">
							<template #icon>
								<DownloadIcon />
							</template>
							Exportar planilla
						</NcButton>
					</li>
					<template v-if="missingUnit.length > 0">
						<NcAppNavigationCaption name="Por completar" />
						<NcAppNavigationItem name="Falta la unidad" :active="vocabulary === 'unidad'" @click="openPage('unidad')">
							<template #counter>
								{{ missingUnit.length }}
							</template>
						</NcAppNavigationItem>
					</template>
					<NcAppNavigationCaption name="Configuración" />
					<NcAppNavigationItem name="Trazadores" :active="vocabulary === 'trazadores'" @click="openPage('trazadores')">
						<template #counter>
							{{ trazadorCount }}
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem name="Categorías" :active="vocabulary === 'categories'" @click="openPage('categories')">
						<template #counter>
							{{ categories.length }}
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem name="Niveles de lactancia" :active="vocabulary === 'levels'" @click="openPage('levels')">
						<template #counter>
							{{ breastfeedingLevels.length }}
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem name="Canales de abastece" :active="vocabulary === 'abastece'" @click="openPage('abastece')">
						<template #counter>
							{{ abastece.length }}
						</template>
					</NcAppNavigationItem>
				</template>
			</NcAppNavigation>

			<NcAppContent class="farmacia__content">
				<NcButton
					v-if="canEdit && narrow"
					class="farmacia__menu"
					variant="secondary"
					@click="toggleMenu(true)">
					Menú
				</NcButton>

				<!-- The import. App.vue owns every request (the S5 doctrine): props-in,
				     events-out. Keyed by opening: choosing it again starts over. -->
				<ImportPage
					v-if="importing"
					:key="importOpening"
					:batches="importBatches"
					:review="importDocument"
					:categories="categories"
					:medications="medications"
					:abastece="abastece"
					:breastfeedingLevels="breastfeedingLevels"
					:busy="importBusy || listsStale"
					:error="listsUnread ? listsUnreadSentence : importError"
					@close="openPage(null)"
					@upload="uploadPlanilla"
					@openBatch="reopenBatch"
					@correct="openRow"
					@apply="(id, retire, shown, restore, marks) => closingPanel(() => applyBatch(id, retire, shown, restore, marks))"
					@discard="closingPanel(() => discardBatch($event))"
					@revert="revertBatch" />

				<TrazadoresPage
					v-else-if="vocabulary === 'trazadores'"
					:medications="medications"
					:error="error"
					:busy="writeInFlight"
					@close="openPage(null)"
					@mark="setTrazador" />

				<UnidadPage
					v-else-if="vocabulary === 'unidad'"
					:rows="missingUnit"
					:recordedUnits="recordedUnits"
					:error="error"
					:busy="writeInFlight"
					@close="openPage(null)"
					@assign="setUnit" />

				<VocabularyPage
					v-else-if="vocabulary !== null"
					:key="vocabulary"
					:which="vocabulary"
					:entries="vocabularyEntries"
					:uses="vocabularyUses"
					:error="vocabularyError"
					:busy="vocabularyBusy"
					@close="closeVocabulary"
					@create="createWord"
					@update="updateWord"
					@remove="removeWord" />

				<!-- Hidden, not removed: a visit to a page keeps the sort and the view. -->
				<MedicationList
					v-show="vocabulary === null && !importing"
					ref="list"
					:medications="medications"
					:retiredMedications="retired"
					:categories="categories"
					:abastece="abastece"
					:breastfeedingLevels="breastfeedingLevels"
					:filter="filter"
					:canEdit="canEdit"
					:kept="kept"
					@update:filter="filter = $event"
					@select="openDraft"
					@print="printing = $event"
					@manageTrazadores="openPage('trazadores')" />

				<NcNoteCard v-if="retiredNotice" class="farmacia__notice" type="success">
					{{ retiredNotice.name }} se retiró.
					<NcButton variant="secondary" :disabled="writeInFlight" @click="undoRetire">
						Deshacer
					</NcButton>
					<NcButton variant="tertiary" :disabled="writeInFlight" @click="closeNotice">
						Cerrar
					</NcButton>
					<p v-if="draft === null && error">
						{{ error }}
					</p>
				</NcNoteCard>
			</NcAppContent>

			<!-- One record: the read-only ficha, or the form that adds and edits.
		     Keyed by draft.key (L2-16): the sidebar REMOUNTS per record, so a
		     confirm armed on one record can never cross into the next; each
		     blank draft keys itself apart (#76). Editar and Restaurar keep the
		     id, so they patch the mounted panel in place (#46). -->
			<NcAppSidebar
				v-if="draft !== null"
				:key="draft.key"
				:name="panelName"
				:subname="draft.id !== null && draft.farmaco ? draft.producto : ''"
				@close="closeDraft">
				<MedicationDetail
					:draft="draft"
					:categories="categories"
					:abastece="abastece"
					:breastfeedingLevels="breastfeedingLevels"
					:writing="writeInFlight || (listsStale && draftCanGoStale)"
					:saving="saveInFlight"
					:error="listsUnread && draftCanGoStale ? listsUnreadSentence : error"
					:editing="editing"
					:canEdit="canEdit"
					:medications="twinCandidates"
					:takenCodes="takenCodes"
					:recordedUnits="recordedUnits"
					:recordedPresentations="recordedPresentations"
					:asking="pending !== null"
					@save="save"
					@edit="editDraft"
					@cancel="cancelEdit"
					@retire="retire"
					@restore="restore"
					@availability="setUnavailable"
					@discard="discardChanges"
					@createCategory="createRowCategory"
					@keep="pending = null" />
			</NcAppSidebar>

			<!-- The export's said-before screen (S10): what the file carries,
		     said before the browser opens a save box — the import page's
		     own doctrine, mirrored. App.vue owns the download too (the S5
		     doctrine: every request is App.vue's; the navigation included). -->
			<ExportDialog
				v-if="exporting"
				:count="medications.length"
				@close="closeExport"
				@download="downloadExport" />

			<PrintDialog
				v-if="printing"
				v-bind="printing"
				:establishment="establishment"
				:categories="categories"
				:abastece="abastece"
				:breastfeedingLevels="breastfeedingLevels"
				@close="printing = null" />
		</template>
	</NcContent>
</template>

<script>
import axios from '@nextcloud/axios'
import { emit } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import DownloadIcon from 'vue-material-design-icons/Download.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'
import UploadIcon from 'vue-material-design-icons/Upload.vue'
import ExportDialog from './components/ExportDialog.vue'
import ImportPage from './components/ImportPage.vue'
import MedicationDetail from './components/MedicationDetail.vue'
import MedicationList from './components/MedicationList.vue'
import PrintDialog from './components/PrintDialog.vue'
import TrazadoresPage from './components/TrazadoresPage.vue'
import UnidadPage from './components/UnidadPage.vue'
import VocabularyPage from './components/VocabularyPage.vue'
import { messageFrom, safeError } from './api.js'
import { fold } from './aps/filters.js'
import { emptyFilter, medicationName, sortMedications, unitlessName } from './filters.js'
import { groupOf } from './import.js'
import { blankDraft, draftFrom, draftFromRow, mergeMedication, payload, refill, rowCells } from './payload.js'

/**
 * An initial-state read that cannot throw mid-data() (L2-22): a missing
 * or corrupt key left the mount stub unresolved and the page read
 * «Cargando…» forever — indistinguishable from slow. Failure is an
 * answer the template can render, not an exception in a lifecycle hook.
 *
 * @param key
 */
function readState(key) {
	try {
		return loadState('farmacia', key)
	} catch {
		return null
	}
}

/**
 * The kept view of every app reload (#42, #94, #244): keepView writes this
 * tab's search, dropdown choices, list sort and «Tarjetas» choice just before
 * each reload the app root makes; takeView reads and removes them on the next
 * mount, so they are used once. A storage failure means the default view, never an error.
 */
const VIEW_KEY = 'farmacia.view'

/**
 *
 * @param filter
 * @param list the MedicationList, absent when the app never showed it
 */
function keepView(filter, list) {
	try {
		window.sessionStorage.setItem(VIEW_KEY, JSON.stringify({ ...filter, sort: list?.sort, cards: list?.cardsChosen }))
	} catch {
		// No storage: the reload still runs, on the default view.
	}
}

/**
 *
 */
function takeView() {
	const filter = emptyFilter()
	let kept = {}
	try {
		const raw = window.sessionStorage.getItem(VIEW_KEY)
		window.sessionStorage.removeItem(VIEW_KEY)
		kept = JSON.parse(raw) ?? {}
		if (Object.keys(filter).every((key) => typeof kept[key] === 'string')) {
			return { filter: Object.fromEntries(Object.keys(filter).map((key) => [key, kept[key]])), kept }
		}
	} catch {
		// Blocked or throwing storage, or a malformed value: the defaults.
	}
	return { filter, kept }
}

export default {
	name: 'App',

	components: {
		ExportDialog,
		ImportPage,
		MedicationDetail,
		MedicationList,
		PrintDialog,
		TrazadoresPage,
		UnidadPage,
		VocabularyPage,
		DownloadIcon,
		PlusIcon,
		UploadIcon,
		NcAppContent,
		NcAppNavigation,
		NcAppNavigationCaption,
		NcAppNavigationItem,
		NcAppSidebar,
		NcButton,
		NcContent,
		NcNoteCard,
	},

	setup() {
		// Nextcloud's own rule for when the left menu folds away.
		return { narrow: useIsMobile() }
	},

	data() {
		const { filter, kept } = takeView()
		return {
			// Whether this account edits; the server refuses the rest anyway.
			canEdit: readState('edits'),
			establishment: readState('establishment'),
			medications: readState('medications'),
			retired: readState('retired'),
			categories: readState('categories'),
			abastece: readState('abastece'),
			breastfeedingLevels: readState('breastfeedingLevels'),
			filter,
			// The list's sort and «Tarjetas» choice before the reload; the list checks them.
			kept,
			// The draft IS the selection: one sidebar, one record, no
			// selectedId to keep in step with it.
			draft: null,
			// The form is open on the draft; otherwise the draft reads as the ficha.
			editing: false,
			// The draft as the form opened, to tell whether anything changed.
			opened: '',
			// What runs after «Descartar cambios»; not null while the question shows.
			pending: null,
			// The Medicamento just retired, while its «Deshacer» is offered.
			retiredNotice: null,
			// One write at a time; the sidebar stays on its record while it
			// flies. The write in flight ('save', 'retire', 'restore',
			// 'availability', 'trazador' or 'unit'), null when none is (#97).
			writing: null,
			error: '',
			// The import: one flag for the page, one document for
			// the review step (null while picking), one list for the
			// recent runs the picker reopens.
			importing: false,
			importDocument: null,
			importBatches: [],
			importBusy: false,
			importError: '',
			// The live opening of the page: openImport and closeImport each
			// end the previous one, and a Revisar request captures the opening
			// it flies for, so an answer that lands after that opening ended
			// (closed, or closed and reopened) is dropped.
			importOpening: 0,
			// The live read of the recent runs: every loadBatches() ends the one
			// before it, and the read captures itself, so an answer that lands
			// after a later read started (the undo's refresh over the open-time
			// read) is dropped, list and sentence both.
			importBatchesRead: 0,
			// An apply or an undo landed and both lists are being read again
			// (refreshAfterLote): the import page and an open form of a row or a stored
			// Medicamento are locked until the latest read lands.
			listsStale: false,
			// That read failed: if the person cancels the reload, both stay locked and say so
			// until a later read lands.
			listsUnread: false,
			listsUnreadSentence: 'No se pudo volver a leer los medicamentos. Recarga la página.',
			listsRead: 0,
			// The export's said-before screen: one flag, nothing to hold.
			exporting: false,
			// What the open print preview prints, as the list showed it; null while closed.
			printing: null,
			// The page shown instead of the list: 'unidad' | 'trazadores' | 'categories' | 'abastece' | null.
			vocabulary: null,
			vocabularyError: '',
			// The live opening of the page: openVocabulary ends the previous
			// one (a reopen is a new page, even of the same vocabulary), and a
			// write captures the opening it flies for, so a refusal that lands
			// after that opening ended shows nowhere — only the log line stays.
			vocabularyOpening: 0,
			// One vocabulary write at a time, `writing`'s doctrine: the `busy` prop.
			vocabularyBusy: false,
			// The requests runRequest still owes an answer to, however many
			// left and whatever dialog they left from: Cerrar ends a dialog's
			// opening, never its flight. The focus-reload waits for the last
			// one to land (holdingSomething).
			flights: 0,
			// Whether the window has left since mount — the focus-reload's
			// latch (see onWindowFocus).
			blurred: false,
		}
	},

	computed: {
		/** The form holds changes Guardar has not sent. */
		dirty() {
			return this.editing && this.draft !== null && JSON.stringify(this.draft) !== this.opened
		},

		/** The open page's words; a level answers to its id and name where a word has a slug and label. */
		vocabularyEntries() {
			if (this.vocabulary === 'levels') {
				return this.breastfeedingLevels.map(({ id, name, colour }) => ({ id, slug: id, label: name, colour }))
			}
			return this.vocabulary === 'categories' ? this.categories : this.abastece
		},

		/** How many Medicamentos, retired ones included, use each word of the open page: the server's own count. */
		vocabularyUses() {
			const uses = {}
			for (const m of [...this.medications, ...this.retired]) {
				const ids = { categories: [m.categoryId], abastece: m.abastece ?? [], levels: [m.breastfeedingLevelId] }
				for (const id of ids[this.vocabulary] ?? []) {
					if (id) {
						uses[id] = (uses[id] ?? 0) + 1
					}
				}
			}
			return uses
		},

		/** The active Medicamentos with a value and no unit, by name. */
		missingUnit() {
			return sortMedications((this.medications ?? []).filter((m) => m.mg && !m.unit), { key: 'name', direction: 1 })
		},

		trazadorCount() {
			return this.medications.filter((m) => m.trazador).length
		},

		panelName() {
			if (this.draft.row) {
				return `Corregir fila ${this.draft.row.lineNumber}`
			}
			if (this.draft.id === null) {
				return 'Agregar medicamento'
			}
			const name = medicationName(this.draft) || 'Sin nombre'
			return this.editing ? `Editar ${name}` : name
		},

		/** A row's form or a stored Medicamento's: what an apply or undo can leave stale. */
		draftCanGoStale() {
			return Boolean(this.draft?.row || this.draft?.id)
		},

		takenCodes() {
			// A row may name a stored código: that is an update, and the server judges the rest.
			if (this.draft?.row) {
				return []
			}
			return [...this.medications ?? [], ...this.retired ?? []]
				.filter((m) => m.id !== this.draft?.id)
				.map((m) => m.codigo)
		},

		/** The Medicamentos the form may repeat: a row updates the one with its own código. */
		twinCandidates() {
			return this.draft?.row
				? this.medications.filter((m) => m.codigo !== this.draft.codigo.trim())
				: this.medications
		},

		/** What a row's ids and names are read from. */
		rowWords() {
			const { medications, categories, abastece, breastfeedingLevels } = this
			return { medications, retired: this.retired, categories, abastece, breastfeedingLevels }
		},

		recordedUnits() {
			return [...this.medications ?? [], ...this.retired ?? []].map((m) => m.unit)
		},

		recordedPresentations() {
			return [...this.medications ?? [], ...this.retired ?? []].map((m) => m.presentacion)
		},

		/** A Medicamento write in flight, whichever of Guardar, Retirar and Restaurar it is. */
		writeInFlight() {
			return this.writing !== null
		},

		/** The write in flight is a Guardar: only a Guardar reads «Guardando…» (#97). */
		saveInFlight() {
			return this.writing === 'save'
		},

		/** Any initial-state key that failed its read (L2-22). */
		stateFailed() {
			return this.canEdit === null || this.establishment === null || this.medications === null || this.retired === null
				|| this.categories === null || this.abastece === null || this.breastfeedingLevels === null
		},

		/**
		 * Everything a reload would eat: an open Medicamento draft, a
		 * Medicamento write in flight, the import page, the export dialog, the print preview,
		 * the vocabulary editor, and every request still owed an answer —
		 * Cerrar ends a dialog's opening, and «Volver» the import's, never a flight (flights). The
		 * focus-reload reads this guard.
		 */
		holdingSomething() {
			return this.draft !== null || this.writing || this.importing
				|| this.exporting || this.printing !== null || this.vocabulary !== null || this.flights > 0
		},
	},

	watch: {
		// A row's form follows the Medicamento of the código typed in it.
		'draft.codigo': function() {
			if (this.draft?.row && this.draft.row.codigo !== this.draft.codigo.trim()) {
				refill(this.draft, this.rowWords)
			}
		},
	},

	mounted() {
		// The no-poll decision: a tab that comes back reloads rather than
		// polls — zero new routes, the initial state re-runs. The blur/focus
		// pair rather than a bare focus listener, because browsers fire
		// focus once at load: a bare listener would read that as a return
		// and reload the app on every open, forever. Only a window that has
		// blurred is one that left.
		window.addEventListener('blur', this.onWindowBlur)
		window.addEventListener('focus', this.onWindowFocus)
		window.addEventListener('beforeunload', this.onBeforeUnload)
		window.addEventListener('keydown', this.onKeydown)
	},

	beforeUnmount() {
		window.removeEventListener('beforeunload', this.onBeforeUnload)
		window.removeEventListener('keydown', this.onKeydown)
		window.removeEventListener('blur', this.onWindowBlur)
		window.removeEventListener('focus', this.onWindowFocus)
	},

	methods: {
		/**
		 * The shared catch shape (L2-15): run the request, read
		 * the server's sentence or the fallback into a named error, never log
		 * the object. writeWord proved the shape; this is the shape, shared.
		 * A function-valued fallback (reopenBatch's 404) REPLACES the
		 * messageFrom read — it is a decision about which sentence wins, not
		 * about the shape.
		 *
		 * @param {Function} request the axios call, uninvoked
		 * @param {string} label the stable half of the log line, e.g. 'could not save the medication'
		 * @param {string} onError the data field the sentence lands in
		 * @param {string|Function} fallback the no-response sentence, or (exception) => sentence
		 * @param {Function} [isCurrent] read once the sentence is known; false drops it (the screen it was for has gone) and keeps the log line
		 */
		async runRequest({ request, label, onError, fallback, isCurrent = () => true }) {
			// Counted from send to answer: the focus-reload waits for the last
			// flight to land, whichever dialog it left from (#95).
			this.flights += 1
			try {
				const { data } = await request()
				return data
			} catch (exception) {
				const sentence = typeof fallback === 'function'
					? await fallback(exception)
					: await messageFrom(exception, fallback)
				if (isCurrent()) {
					this[onError] = sentence
				}
				safeError(label, exception)
				return null
			} finally {
				this.flights -= 1
			}
		},

		/**
		 * Every way off the open form: held while a write flies, and asked about
		 * first while the form holds unsaved changes.
		 *
		 * @param move
		 */
		leave(move) {
			if (this.writing) {
				return
			}
			if (this.dirty) {
				this.pending = move
				return
			}
			move()
		},

		discardChanges() {
			const move = this.pending
			this.pending = null
			move()
		},

		/**
		 * Puts a record, or none, in the panel.
		 *
		 * @param draft
		 */
		show(draft) {
			this.draft = draft
			this.editing = draft !== null && draft.id === null
			this.opened = JSON.stringify(draft)
			this.pending = null
			this.error = ''
		},

		toggleMenu(open) {
			emit('toggle-navigation', { open })
		},

		/**
		 * NcAppNavigation hears Escape only from inside the menu, and «Menú» leaves the focus outside it.
		 *
		 * @param event
		 */
		onKeydown(event) {
			if (this.narrow && event.key === 'Escape') {
				this.toggleMenu(false)
			}
		},

		/**
		 * A choice made in the left menu: a narrow screen's menu closes on it.
		 *
		 * @param {Function} action
		 */
		choose(action) {
			if (this.narrow) {
				this.toggleMenu(false)
			}
			action()
		},

		/**
		 * The list (null) or a page of the left menu; an open record closes, asking first.
		 *
		 * @param {string|null} which
		 */
		openPage(which) {
			this.choose(() => this.leave(() => {
				this.retiredNotice = null
				this.show(null)
				this.closeImport()
				if (which === null) {
					this.closeVocabulary()
				} else if (which !== this.vocabulary) {
					this.openVocabulary(which)
				}
			}))
		},

		newDraft() {
			this.leave(() => {
				this.closeImport()
				this.closeVocabulary()
				this.retiredNotice = null
				this.show(blankDraft())
			})
		},

		/**
		 * A row is in exactly one of the two sets; the ficha opens from either.
		 *
		 * @param id
		 */
		openDraft(id) {
			const row = this.medications.find((m) => m.id === id)
				?? this.retired.find((m) => m.id === id)

			if (row === undefined) {
				return
			}
			this.leave(() => {
				this.retiredNotice = null
				this.show(draftFrom(row))
			})
		},

		editDraft() {
			this.opened = JSON.stringify(this.draft)
			this.editing = true
			this.error = ''
		},

		/** Cancelar: back to the ficha as stored; a new one has none, so it closes. */
		cancelEdit() {
			this.leave(() => this.show(this.draft.id === null
				? null
				: JSON.parse(this.opened)))
		},

		closeDraft() {
			this.leave(() => this.show(null))
		},

		onBeforeUnload(event) {
			if (this.dirty) {
				event.preventDefault()
				event.returnValue = ''
			}
		},

		/**
		 * One saved payload applied to the two sets (payload.js's pure rule).
		 *
		 * @param data
		 */
		applyMerge(data) {
			const sets = mergeMedication({ medications: this.medications, retired: this.retired }, data)
			this.medications = sets.medications
			this.retired = sets.retired
			// The lists being read may have been answered before this write: read them again.
			if (this.listsStale) {
				this.refreshAfterLote()
			}
		},

		/**
		 * One write at a time: the next is refused while this one flies.
		 *
		 * @param {object} write
		 * @param {Function} write.request the axios call, uninvoked
		 * @param {string} write.label
		 * @param {string} write.fallback
		 * @param {string} write.kind
		 * @param {Function} write.apply what to do with the answer, while still writing
		 * @return {Promise<*>} the answer; null when nothing was written
		 */
		async write({ request, label, fallback, kind, apply }) {
			if (this.writing) {
				return null
			}
			this.writing = kind
			this.pending = null
			this.error = ''

			try {
				const data = await this.runRequest({ request, label, onError: 'error', fallback })

				if (data !== null) {
					apply(data)
				}
				return data
			} finally {
				this.writing = null
			}
		},

		/**
		 * Guardar, Retirar, Restaurar, Deshacer and the «Sin disponibilidad» mark.
		 * While one flies, leave() refuses, so the answer lands on the record it
		 * was sent for. Unlike the import page's never-disabled «Volver», the
		 * sidebar is held: a refused Guardar must stay on the form that holds its
		 * typed edits.
		 *
		 * @param {object} write write()'s own, without apply
		 * @return {Promise<object|null>} the stored record, already in its list; null when nothing was written
		 */
		writeMedication(write) {
			return this.write({ ...write, apply: this.applyMerge })
		},

		/**
		 * A row of the Lote under review, in the same panel.
		 *
		 * @param row
		 */
		openRow(row) {
			this.leave(() => this.show(draftFromRow(row, this.rowWords)))
		},

		/**
		 * An action of the import page that ends the review closes a row's form first.
		 *
		 * @param {Function} action
		 */
		closingPanel(action) {
			this.leave(() => {
				this.show(null)
				action()
			})
		},

		/** «Guardar fila»: the Lote answers judged again; a row that still has a problem keeps its form. */
		async correctRow() {
			const { row } = this.draft
			const cells = rowCells(this.draft, this.rowWords)

			await this.write({
				request: () => axios.put(generateUrl(`/apps/farmacia/import/rows/${row.id}`), { cells }),
				label: 'could not correct the row',
				fallback: 'No se pudo guardar la fila. Revisa la conexión e inténtalo de nuevo.',
				kind: 'save',
				apply: (data) => {
					this.importDocument = data
					const judged = data.rows.find((r) => r.id === row.id)
					this.show(groupOf(judged) === 'problems' ? draftFromRow(judged, this.rowWords) : null)
				},
			})
		},

		/**
		 * «Crear la categoría» on a row's form: it stays created whatever happens to the Lote.
		 *
		 * @param label
		 */
		async createRowCategory(label) {
			const draft = this.draft

			await this.write({
				request: () => axios.post(generateUrl('/apps/farmacia/categories'), { label }),
				label: 'could not create the category',
				fallback: 'No se pudo crear la categoría. Revisa la conexión e inténtalo de nuevo.',
				kind: 'category',
				apply: (data) => {
					this.categories = data
					draft.categoryId = data.find((c) => fold(c.label) === fold(label))?.id ?? null
				},
			})
		},

		async save() {
			if (this.draft.row) {
				return this.correctRow()
			}
			const isNew = this.draft.id === null
			const data = await this.writeMedication({
				request: () => isNew
					? axios.post(generateUrl('/apps/farmacia/medications'), payload(this.draft))
					: axios.put(
							generateUrl(`/apps/farmacia/medications/${this.draft.id}`),
							{ ...payload(this.draft), openedAt: this.draft.updatedAt },
						),
				label: 'could not save the medication',
				fallback: 'No se pudo guardar. Revisa la conexión e inténtalo de nuevo.',
				kind: 'save',
			})

			// The ficha reads the server's answer — deduped GES list, trimmed
			// texts, stamped updated_at — not what was typed.
			if (data !== null) {
				this.show(draftFrom(data))
			}
		},

		async retire() {
			const data = await this.writeMedication({
				request: () => axios.delete(generateUrl(`/apps/farmacia/medications/${this.draft.id}`)),
				label: 'could not retire the medication',
				fallback: 'No se pudo retirar. Revisa la conexión e inténtalo de nuevo.',
				kind: 'retire',
			})

			if (data !== null) {
				this.show(null)
				this.retiredNotice = { id: data.id, name: medicationName(data) }
			}
		},

		/**
		 * The restore request Restaurar and Deshacer share.
		 *
		 * @param id
		 */
		restoreMedication(id) {
			return this.writeMedication({
				request: () => axios.post(generateUrl(`/apps/farmacia/medications/${id}/restore`)),
				label: 'could not restore the medication',
				fallback: 'No se pudo restaurar. Revisa la conexión e inténtalo de nuevo.',
				kind: 'restore',
			})
		},

		async restore() {
			const data = await this.restoreMedication(this.draft.id)
			if (data !== null) {
				this.show(draftFrom(data))
			}
		},

		/**
		 * «Marcar sin disponibilidad» and «Marcar disponible».
		 *
		 * @param unavailable
		 */
		async setUnavailable(unavailable) {
			const url = generateUrl(`/apps/farmacia/medications/${this.draft.id}/unavailable`)
			const data = await this.writeMedication({
				request: () => unavailable ? axios.post(url) : axios.delete(url),
				label: 'could not set the availability',
				fallback: 'No se pudo cambiar la disponibilidad. Revisa la conexión e inténtalo de nuevo.',
				kind: 'availability',
			})
			if (data !== null) {
				this.show(draftFrom(data))
			}
		},

		/**
		 * «Agregar» and «Quitar» on the Trazadores page: the mark alone is sent, so nothing else changes.
		 *
		 * @param root0
		 * @param root0.id
		 * @param root0.trazador
		 */
		setTrazador({ id, trazador }) {
			return this.writeMedication({
				request: () => axios.put(generateUrl(`/apps/farmacia/medications/${id}`), { trazador }),
				label: 'could not set the Trazador mark',
				fallback: 'No se pudo cambiar el trazador. Revisa la conexión e inténtalo de nuevo.',
				kind: 'trazador',
			})
		},

		/**
		 * «Falta la unidad», one row or every ticked one: the unit alone is sent, so nothing else changes. One
		 * request per Medicamento, so a refused one leaves the others saved; the page then says which.
		 *
		 * @param root0
		 * @param root0.ids
		 * @param root0.unit
		 */
		async setUnit({ ids, unit }) {
			if (this.writing) {
				return
			}
			const failed = []
			for (const id of ids) {
				const medication = this.medications.find((m) => m.id === id)
				const data = await this.writeMedication({
					request: () => axios.put(generateUrl(`/apps/farmacia/medications/${id}`), { unit }),
					label: 'could not set the unit',
					fallback: 'No se pudo guardar la unidad. Revisa la conexión e inténtalo de nuevo.',
					kind: 'unit',
				})
				if (data === null) {
					failed.push(`«${unitlessName(medication)}» (${medication.codigo}): ${this.error}`)
				}
			}
			this.error = failed.length > 0 ? `No se guardó: ${failed.join(' ')}` : ''
		},

		async undoRetire() {
			if (await this.restoreMedication(this.retiredNotice.id) !== null) {
				this.retiredNotice = null
			}
		},

		closeNotice() {
			this.retiredNotice = null
			this.error = ''
		},

		openImport() {
			this.leave(() => {
				this.retiredNotice = null
				this.show(null)
				this.closeVocabulary()
				this.importOpening += 1
				this.importing = true
				this.importError = ''
				this.importDocument = null
				// A stale flight's busy never reaches the new opening.
				this.importBusy = false
				this.loadBatches()
			})
		},

		closeImport() {
			this.importing = false
			this.importDocument = null
			this.importError = ''
			// busy ends with the opening: a late answer's finally will not clear it.
			this.importBusy = false
			this.importOpening += 1
		},

		/** The recent runs — a batch staged before the page closed reopens. */
		async loadBatches() {
			// Fixed at send time, writeWord's doctrine: the list read this
			// answer flies for. A later loadBatches() supersedes it, so its
			// answer lands nowhere — not the list, not the refusal sentence.
			const read = ++this.importBatchesRead
			const data = await this.runRequest({
				request: () => axios.get(generateUrl('/apps/farmacia/import/batches')),
				label: 'could not read the import batches',
				onError: 'importError',
				fallback: 'No se pudo leer la lista de lotes. Revisa la conexión e inténtalo de nuevo.',
				isCurrent: () => this.importBatchesRead === read,
			})

			// runRequest's isCurrent drops only the refusal sentence: the list
			// write checks the read itself.
			if (data !== null && this.importBatchesRead === read) {
				this.importBatches = data
			}
		},

		/**
		 * Stage the picked planilla. The answer IS the review document — the
		 * batch with its counters and every judged row — so the page
		 * switches to its review step on the same request.
		 *
		 * @param file
		 */
		async uploadPlanilla(file) {
			this.importBusy = true
			this.importError = ''
			// Fixed at send time, writeWord's doctrine: the opening this
			// request flies for.
			const opening = this.importOpening

			try {
				const upload = new FormData()
				upload.append('file', file)

				const data = await this.runRequest({
					request: () => axios.post(generateUrl('/apps/farmacia/import'), upload),
					label: 'could not stage the planilla',
					onError: 'importError',
					fallback: 'No se pudo leer el archivo. Revisa la conexión e inténtalo de nuevo.',
					isCurrent: () => this.importOpening === opening,
				})

				// runRequest's isCurrent drops only the refusal sentence: the
				// writes happen here, so they check the opening themselves.
				if (data !== null && this.importOpening === opening) {
					this.importDocument = data
					this.importBatches.unshift(data.batch)
				}
			} finally {
				// The busy write checks the opening too: a late answer
				// releases no newer flight's busy.
				if (this.importOpening === opening) {
					this.importBusy = false
				}
			}
		},

		/**
		 * Reopen a staged batch — the upload's own answer shape, re-served.
		 *
		 * @param id
		 */
		async reopenBatch(id) {
			this.importBusy = true
			this.importError = ''
			// Fixed at send time, writeWord's doctrine: the opening this
			// request flies for.
			const opening = this.importOpening

			try {
				const data = await this.runRequest({
					request: () => axios.get(generateUrl(`/apps/farmacia/import/${id}`)),
					label: 'could not reopen the import batch',
					onError: 'importError',
					// The 404 special case stays INSIDE the fallback argument (L2-15):
					// a decision about which sentence wins, not about the shape — the
					// server's bare 'no existe' never beats the sentence that names it.
					fallback: async (exception) => exception?.response?.status === 404
						? 'El lote ya no existe.'
						: await messageFrom(exception, 'No se pudo abrir el lote. Revisa la conexión e inténtalo de nuevo.'),
					isCurrent: () => this.importOpening === opening,
				})

				// runRequest's isCurrent drops only the refusal sentence: the
				// write happens here, so it checks the opening itself.
				if (data !== null && this.importOpening === opening) {
					this.importDocument = data
				}
			} finally {
				// The busy write checks the opening too: a late answer
				// releases no newer flight's busy.
				if (this.importOpening === opening) {
					this.importBusy = false
				}
			}
		},

		/**
		 * Land the reviewed batch. The page stays on the answered review, which
		 * says what did not enter; the list changed, so it is read again, as
		 * after an undo. A refused apply reads the review again: what it compares and
		 * offers to retire may have moved.
		 *
		 * @param id
		 * @param retire the ticked Medicamentos, as `[{ id, codigo }]`
		 * @param shown the ids of all the review listed as missing
		 * @param restore
		 * @param marks row id → what the review compared that row with
		 */
		async applyBatch(id, retire, shown, restore, marks) {
			const opening = this.importOpening
			this.importBusy = true
			this.importError = ''

			try {
				const data = await this.runRequest({
					request: () => axios.post(generateUrl(`/apps/farmacia/import/${id}/apply`), { retire, shown, restore, marks }),
					label: 'could not apply the import batch',
					onError: 'importError',
					fallback: 'No se pudo aplicar. Revisa la conexión e inténtalo de nuevo.',
					isCurrent: () => this.importOpening === opening,
				})

				if (data !== null) {
					if (this.importOpening === opening) {
						this.importDocument = data
					}
					await this.refreshAfterLote()
				} else if (this.importOpening === opening) {
					const review = await this.runRequest({
						request: () => axios.get(generateUrl(`/apps/farmacia/import/${id}`)),
						label: 'could not reopen the import batch',
						// The apply's own sentence stays: a failed read says nothing over it.
						isCurrent: () => false,
					})
					if (review !== null && this.importOpening === opening) {
						this.importDocument = review
					}
				}
			} finally {
				if (this.importOpening === opening) {
					this.importBusy = false
				}
			}
		},

		/**
		 * A closed review: nothing landed — the list of runs is the only thing
		 * that changed.
		 *
		 * @param id
		 */
		async discardBatch(id) {
			const opening = this.importOpening
			this.importBusy = true
			this.importError = ''

			try {
				const data = await this.runRequest({
					request: () => axios.post(generateUrl(`/apps/farmacia/import/${id}/discard`)),
					label: 'could not discard the import batch',
					onError: 'importError',
					fallback: 'No se pudo descartar. Revisa la conexión e inténtalo de nuevo.',
					isCurrent: () => this.importOpening === opening,
				})

				if (data !== null) {
					if (this.importOpening === opening) {
						this.importDocument = null
					}
					await this.loadBatches()
				}
			} finally {
				if (this.importOpening === opening) {
					this.importBusy = false
				}
			}
		},

		/**
		 * The undo's answer is a report (what it put back, what it left as it
		 * was), so the page stays open on the refreshed list, where the
		 * revert's row says it.
		 *
		 * @param id
		 */
		async revertBatch(id) {
			const opening = this.importOpening
			this.importBusy = true
			this.importError = ''

			try {
				const data = await this.runRequest({
					request: () => axios.post(generateUrl(`/apps/farmacia/import/${id}/revert`)),
					label: 'could not revert the import batch',
					onError: 'importError',
					fallback: 'No se pudo deshacer. Revisa la conexión e inténtalo de nuevo.',
					isCurrent: () => this.importOpening === opening,
				})

				if (data !== null) {
					await this.refreshAfterLote()
				}
			} finally {
				if (this.importOpening === opening) {
					this.importBusy = false
				}
			}
		},

		/**
		 * An apply or an undo changed the Medicamentos under the app: read the list of
		 * runs and both lists again and replace them in place, an open row or
		 * Medicamento form included. When a list can't be read the page reloads at
		 * once: the Lote is stored and reopens from «Lotes recientes».
		 */
		async refreshAfterLote() {
			const batches = this.importing ? this.loadBatches() : null
			const read = ++this.listsRead
			this.listsStale = true
			const data = await this.runRequest({
				request: async () => {
					const [live, retired] = await Promise.all(['/apps/farmacia/medications', '/apps/farmacia/medications/retired']
						.map((path) => axios.get(generateUrl(path))))
					return { data: { medications: live.data, retired: retired.data } }
				},
				label: 'could not read the medications again',
				onError: 'error',
				fallback: '',
				// No sentence to show: the page reloads.
				isCurrent: () => false,
			})

			// A later apply or undo started its own read: this answer is old.
			if (read === this.listsRead) {
				if (data === null) {
					this.reloadKeepingView()
					// Still here if the person cancels the browser's leave question.
					this.listsUnread = true
				} else {
					const was = this.rowWords
					this.medications = data.medications
					this.retired = data.retired
					this.listsStale = false
					this.listsUnread = false
					if (this.draftCanGoStale) {
						// What the lists refilled is not an edit of the person's.
						const { dirty } = this
						const stored = refill(this.draft, this.rowWords, was)
						if (stored) {
							this.opened = JSON.stringify(stored)
						} else if (!dirty) {
							this.opened = JSON.stringify(this.draft)
						}
					}
				}
			}
			await batches
		},

		/**
		 * The one reload the app root makes: the tab's view is kept for the
		 * next mount first (keepView); a failed save never blocks it.
		 */
		reloadKeepingView() {
			keepView(this.filter, this.$refs.list)
			window.location.reload()
		},

		openExport() {
			this.exporting = true
		},

		closeExport() {
			this.exporting = false
		},

		/**
		 * The download is a click on a temporary `<a download>`, not an axios
		 * request nor a navigation: the browser saves what DataDownloadResponse
		 * serves and the page never leaves, so unsaved changes raise no
		 * beforeunload question. There is no response to wait for: the dialog
		 * closes here, at the click.
		 *
		 * @param {string} format 'xlsx' or 'csv', as the export route takes it
		 */
		downloadExport(format) {
			this.exporting = false
			const link = document.createElement('a')
			link.href = generateUrl(`/apps/farmacia/export?format=${format}`)
			link.download = ''
			link.click()
		},

		openVocabulary(which) {
			this.vocabularyOpening += 1
			this.vocabulary = which
			this.vocabularyError = ''
		},

		closeVocabulary() {
			this.vocabulary = null
			this.vocabularyError = ''
		},

		/**
		 * Every vocabulary answers every write with the whole served list
		 * (VocabularyService's own shape), so the client replaces its copy
		 * — one description of the list, never two that can disagree. The
		 * fresh list coming back down the `entries` prop is what shows the
		 * write landed (the vocabulary page's own words).
		 *
		 * @param label
		 */
		createWord(label) {
			this.writeWord(() => axios.post(generateUrl(this.wordUrl()), { label }))
		},

		/**
		 * A rename, or a level's colour or move.
		 *
		 * @param root0
		 * @param root0.slug
		 */
		updateWord({ slug, ...changes }) {
			this.writeWord(() => axios.put(generateUrl(`${this.wordUrl()}/${slug}`), changes))
		},

		removeWord(slug) {
			this.writeWord(() => axios.delete(generateUrl(`${this.wordUrl()}/${slug}`)))
		},

		wordUrl() {
			return `/apps/farmacia/${this.vocabulary}`
		},

		/**
		 * One vocabulary write at a time, `writeMedication`'s doctrine:
		 * while one flies the next is refused here — its duplicate would
		 * be answered with the first's refusal, and a late answer brings
		 * back an older list.
		 *
		 * @param {Function} request the axios call, uninvoked
		 */
		async writeWord(request) {
			if (this.vocabularyBusy) {
				return
			}
			this.vocabularyBusy = true
			// Fixed at send time: the same tick in which wordUrl() builds the
			// endpoint, and the page opening this write flies for.
			const which = this.vocabulary
			const opening = this.vocabularyOpening
			this.vocabularyError = ''

			try {
				const data = await this.runRequest({
					request,
					label: 'could not write the vocabulary',
					onError: 'vocabularyError',
					fallback: 'No se pudo guardar. Revisa la conexión e inténtalo de nuevo.',
					isCurrent: () => this.vocabulary === which && this.vocabularyOpening === opening,
				})

				if (data !== null) {
					this[which === 'levels' ? 'breastfeedingLevels' : which] = data
				}
			} finally {
				this.vocabularyBusy = false
			}
		},

		onWindowBlur() {
			this.blurred = true
		},

		/**
		 * The whole cross-tab sync: reload on return, the research's own
		 * decision — «hard reload + draft guard, zero new routes». Nothing
		 * is merged, nothing is diffed; the colleague's save is simply there
		 * when the page re-runs its initial state.
		 *
		 * Guarded by everything the person may be holding (holdingSomething,
		 * see there): an open draft (the research's guard —
		 * a half-typed record must not be replaced from under anyone), a
		 * Medicamento write in flight, the import review (its rows are
		 * corrected one at a time, and the OS file picker itself blurs the
		 * window — an unguarded reload would eat the picked planilla
		 * mid-flow), the export dialog (a download click in flight), and the
		 * vocabulary editor (unsent text) — plus every request still owed an
		 * answer, closed dialog or not: its answer must land on a live page, or
		 * the vocabulary it was sent for (#41) and the lists an Aplicar or a
		 * Deshacer reads again never land.
		 */
		onWindowFocus() {
			if (!this.blurred || this.holdingSomething) {
				return
			}
			this.reloadKeepingView()
		},
	},
}
</script>

<style scoped>
.farmacia-nav__action {
	padding: var(--default-grid-baseline) 0;
}

.farmacia__menu {
	margin: var(--default-grid-baseline);
}

/* «Menú» is the one way to open the menu. */
:deep(.app-navigation-toggle-wrapper) {
	display: none;
}

/* The notice's box: NcAppContent is unpositioned, so the notice would reach under the left menu. */
.farmacia__content.app-content {
	position: relative;
}

/* The retire notice sits over the list, so the rows keep their height. */
.farmacia__notice {
	position: absolute;
	bottom: calc(var(--default-grid-baseline) * 2);
	inset-inline: calc(var(--default-grid-baseline) * 4);
	z-index: 2;
}
</style>
