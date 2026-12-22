<template>
	<NcContent appName="farmacia">
		<!-- The mount-failure card (L2-22): data() that cannot read its
		     initial state renders THIS, not an eternal «Cargando…». -->
		<NcNoteCard v-if="stateFailed" type="error" class="farmacia__state-failed">
			No se pudieron cargar los datos de la aplicación. Recarga la página;
			si persiste, avisa al administrador.
		</NcNoteCard>

		<template v-if="!stateFailed">
			<NcAppNavigation aria-label="Farmacia">
				<!-- A Lente is highlighted only over the live arsenal: the retired
				     screen ignores it (ADR-0002), so none is highlighted there. -->
				<NcAppNavigationList>
					<NcAppNavigationItem
						v-for="lens in lenses"
						:key="lens.id"
						:name="lens.name"
						:active="!showRetired && filter.lens === lens.id"
						@click="openLens(lens.id)" />
				</NcAppNavigationList>

				<!-- The affordances, in the navigation footer because the list column
			     (MedicationList) is another slice's file and already locked. The
			     planilla import leads: it is the bulk path (S4's own words); a
			     medication the planilla lacks is typed by hand; the two
			     vocabularies are the words every other screen reads. -->
				<template v-if="canEdit" #footer>
					<NcButton class="farmacia-nav__action" variant="secondary" @click="openImport">
						Importar planilla
					</NcButton>
					<NcButton class="farmacia-nav__action" variant="secondary" @click="openExport">
						Exportar planilla
					</NcButton>
					<NcButton class="farmacia-nav__action" variant="secondary" @click="newDraft">
						Agregar medicamento
					</NcButton>
					<NcButton
						class="farmacia-nav__action"
						variant="tertiary"
						aria-label="Gestionar categorías terapéuticas"
						@click="openVocabulary('categories')">
						Categorías
					</NcButton>
					<NcButton
						class="farmacia-nav__action"
						variant="tertiary"
						aria-label="Gestionar canales de abastece"
						@click="openVocabulary('abastece')">
						Abastece
					</NcButton>
				</template>
			</NcAppNavigation>

			<NcAppContent>
				<MedicationList
					:medications="medications"
					:retiredMedications="retired"
					:categories="categories"
					:filter="filter"
					:showRetired="showRetired"
					:canEdit="canEdit"
					@update:query="filter.query = $event"
					@update:showRetired="showRetired = $event"
					@select="openDraft" />
			</NcAppContent>

			<!-- The sectioned sidebar card (the checkpoint's mockup #2): one record,
		     five sections, Guardar a real submit. Keyed by draft.key (L2-16):
		     the sidebar REMOUNTS per record, so a confirm armed on one record
		     can never cross into the next; each blank draft keys itself apart,
		     so an abandoned one's typed adder text never crosses either (#76).
		     Retirar and Restaurar keep the id, so they patch the mounted form in
		     place — the retired watcher's disarm (#46). -->
			<NcAppSidebar
				v-if="draft !== null"
				:key="draft.key"
				:name="draft.id === null ? 'Nuevo medicamento' : draft.producto || 'Sin nombre'"
				@close="closeDraft">
				<!-- The recovery surface: a retired record opens read-only (the form
			     hides its actions), and Restaurar is the one thing to do with it.
			     Territory's NcNoteCard shape. -->
				<NcNoteCard v-if="selectedIsRetired" type="warning">
					Este registro está retirado: no aparece en el arsenal.
					<NcButton variant="primary" :disabled="writeInFlight" @click="restore">
						Restaurar
					</NcButton>
				</NcNoteCard>

				<MedicationDetail
					:draft="draft"
					:categories="categories"
					:abastece="abastece"
					:writing="writeInFlight"
					:saving="saveInFlight"
					:error="error"
					:retired="selectedIsRetired"
					:readonly="!canEdit"
					@save="save"
					@retire="retire" />
			</NcAppSidebar>

			<!-- The import review and the vocabulary editors (S6's dialog, mounted
		     at last). App.vue owns every request (the S5 doctrine): both are
		     props-in, events-out. -->
			<ImportDialog
				v-if="importing"
				:batches="importBatches"
				:review="importDocument"
				:categories="categories"
				:abastece="abastece"
				:busy="importBusy"
				:error="importError"
				@close="closeImport"
				@upload="uploadPlanilla"
				@openBatch="reopenBatch"
				@decide="decideRow"
				@apply="applyBatch"
				@discard="discardBatch"
				@revert="revertBatch" />

			<!-- The export's said-before screen (S10): what the file carries,
		     said before the browser opens a save box — the import dialog's
		     own doctrine, mirrored. App.vue owns the download too (the S5
		     doctrine: every request is App.vue's; the navigation included). -->
			<ExportDialog
				v-if="exporting"
				@close="closeExport"
				@download="downloadExport" />

			<VocabularyDialog
				v-if="vocabulary !== null"
				:which="vocabulary"
				:entries="vocabulary === 'categories' ? categories : abastece"
				:error="vocabularyError"
				:busy="vocabularyBusy"
				@close="closeVocabulary"
				@create="createWord"
				@rename="renameWord"
				@remove="removeWord" />
		</template>
	</NcContent>
</template>

<script>
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationList from '@nextcloud/vue/components/NcAppNavigationList'
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import ExportDialog from './components/ExportDialog.vue'
import ImportDialog from './components/ImportDialog.vue'
import MedicationDetail from './components/MedicationDetail.vue'
import MedicationList from './components/MedicationList.vue'
import VocabularyDialog from './components/VocabularyDialog.vue'
import { messageFrom, safeError } from './api.js'
import { emptyFilter } from './filters.js'
import { blankDraft, draftFrom, mergeMedication, payload } from './payload.js'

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

const LENSES = [
	{ id: 'arsenal', name: 'Arsenal Farmacológico' },
	{ id: 'embarazo', name: 'Fármacos en embarazo' },
	{ id: 'renal', name: 'Ajuste farmacológico ERC' },
]

/**
 * The kept view of every app reload (#42, #94): keepView writes this tab's
 * lente, search and Ver retirados just before each reload the app root
 * makes; takeView reads and removes it on the next mount, so it is used
 * once. The lens is checked against LENSES, since lensPredicate() reads an
 * unknown id as arsenal. A storage failure means the default view, never
 * an error.
 */
const VIEW_KEY = 'farmacia.view'

/**
 *
 * @param filter
 * @param showRetired
 */
function keepView(filter, showRetired) {
	try {
		window.sessionStorage.setItem(VIEW_KEY, JSON.stringify({ ...filter, showRetired }))
	} catch {
		// No storage: the reload still runs, on the default view.
	}
}

/**
 *
 */
function takeView() {
	try {
		const raw = window.sessionStorage.getItem(VIEW_KEY)
		window.sessionStorage.removeItem(VIEW_KEY)
		const { lens, query, showRetired } = JSON.parse(raw) ?? {}
		if (LENSES.some((l) => l.id === lens) && typeof query === 'string' && typeof showRetired === 'boolean') {
			return { filter: { lens, query }, showRetired }
		}
	} catch {
		// Blocked or throwing storage, or a malformed value: the defaults.
	}
	return { filter: emptyFilter(), showRetired: false }
}

export default {
	name: 'App',

	components: {
		ExportDialog,
		ImportDialog,
		MedicationDetail,
		MedicationList,
		VocabularyDialog,
		NcAppContent,
		NcAppNavigation,
		NcAppNavigationItem,
		NcAppNavigationList,
		NcAppSidebar,
		NcButton,
		NcContent,
		NcNoteCard,
	},

	data() {
		const view = takeView()
		return {
			lenses: LENSES,
			// Whether this account edits; the server refuses the rest anyway.
			canEdit: readState('edits'),
			medications: readState('medications'),
			retired: readState('retired'),
			categories: readState('categories'),
			abastece: readState('abastece'),
			filter: view.filter,
			// A view kept from a session that could edit never opens the retired list.
			showRetired: view.showRetired && readState('edits') === true,
			// The draft IS the selection: one sidebar, one record, no
			// selectedId to keep in step with it.
			draft: null,
			// One write at a time; the sidebar stays on its record while it
			// flies. The write in flight ('save', 'retire' or 'restore'), null
			// when none is (#97).
			writing: null,
			error: '',
			// The import review: one flag for the dialog, one document for
			// the review half of it (null while picking), one list for the
			// recent runs the picker reopens.
			importing: false,
			importDocument: null,
			importBatches: [],
			importBusy: false,
			importError: '',
			// The live opening of the dialog: openImport and closeImport each
			// end the previous one, and a Revisar request captures the opening
			// it flies for, so an answer that lands after that opening ended
			// (closed, or closed and reopened) is dropped.
			importOpening: 0,
			// The live read of the recent runs: every loadBatches() ends the one
			// before it, and the read captures itself, so an answer that lands
			// after a later read started (the undo's refresh over the open-time
			// read) is dropped, list and sentence both.
			importBatchesRead: 0,
			// An undo landed: the arsenal changed under the app, so a reload
			// is owed — it runs once the person holds nothing (reloadIfOwed).
			importReverted: false,
			// The export's said-before screen: one flag, nothing to hold.
			exporting: false,
			// The vocabulary editor: 'categories' | 'abastece' | null.
			vocabulary: null,
			vocabularyError: '',
			// The live opening of the dialog: openVocabulary ends the previous
			// one (a reopen is a new dialog, even of the same vocabulary), and a
			// write captures the opening it flies for, so a refusal that lands
			// after that opening ended shows nowhere — only the log line stays.
			vocabularyOpening: 0,
			// One vocabulary write at a time, `writing`'s doctrine: the `busy` prop.
			vocabularyBusy: false,
			// The requests runRequest still owes an answer to, however many
			// left and whatever dialog they left from: Cerrar ends a dialog's
			// opening, never its flight. The focus-reload and the undo reload
			// wait for the last one to land (holdingSomething).
			flights: 0,
			// Whether the window has left since mount — the focus-reload's
			// latch (see onWindowFocus).
			blurred: false,
		}
	},

	computed: {
		selectedIsRetired() {
			return this.draft?.retired ?? false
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
			return this.canEdit === null || this.medications === null || this.retired === null
				|| this.categories === null || this.abastece === null
		},

		/**
		 * Everything a reload would eat: an open Medicamento draft, a
		 * Medicamento write in flight, the import review, the export dialog,
		 * the vocabulary editor, and every request still owed an answer —
		 * Cerrar ends a dialog's opening, never its flight (flights). The
		 * focus-reload and the undo reload read this one guard.
		 */
		holdingSomething() {
			return this.draft !== null || this.writing || this.importing
				|| this.exporting || this.vocabulary !== null || this.flights > 0
		},
	},

	watch: {
		// The reload an undo owes stays owed while the person is holding
		// something; it runs the moment the last hold ends.
		holdingSomething(holding) {
			if (!holding) {
				this.reloadIfOwed()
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
	},

	beforeUnmount() {
		window.removeEventListener('blur', this.onWindowBlur)
		window.removeEventListener('focus', this.onWindowFocus)
	},

	methods: {
		/**
		 * The eleven catch blocks' one shape (L2-15): run the request, read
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

		openLens(id) {
			// A lens is a browsing choice about the LIVE arsenal (L2-19): the
			// retired screen deliberately ignores it (filters.js's own pinned
			// rule), so a highlighted lens there advertised a narrowing that
			// never happened. Choosing one leaves the retired view.
			this.showRetired = false
			this.filter = { lens: id, query: '' }
		},

		newDraft() {
			if (this.writing) {
				return
			}
			this.draft = blankDraft()
			this.error = ''
		},

		/**
		 * A row is in exactly one of the two sets; the draft opens from either.
		 *
		 * @param id
		 */
		openDraft(id) {
			if (this.writing) {
				return
			}
			const row = this.medications.find((m) => m.id === id)
				?? this.retired.find((m) => m.id === id)

			if (row === undefined) {
				return
			}
			this.draft = draftFrom(row)
			this.error = ''
		},

		closeDraft() {
			if (this.writing) {
				return
			}
			this.draft = null
			this.error = ''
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
		},

		/**
		 * Guardar, Retirar and Restaurar: one write at a time. While it flies,
		 * openDraft, newDraft and closeDraft refuse, so the answer lands on the
		 * record it was sent for. Unlike the import dialog's never-disabled
		 * Cerrar (decideRow), the sidebar is held: a refused Guardar must stay
		 * on the form that holds its typed edits.
		 *
		 * @param root0
		 * @param root0.request
		 * @param root0.label
		 * @param root0.fallback
		 * @param root0.kind
		 */
		async writeMedication({ request, label, fallback, kind }) {
			if (this.writing) {
				return
			}
			this.writing = kind
			this.error = ''

			try {
				const data = await this.runRequest({ request, label, onError: 'error', fallback })

				if (data !== null) {
					this.applyMerge(data)
					// The draft rebuilds from the server's answer, so what the form
					// shows after Guardar is what was stored — deduped GES list,
					// trimmed texts, stamped updated_at — not what was typed.
					// After Retirar the sidebar stays open on the retired record:
					// the person sees what retiring did, and Restaurar is right there.
					this.draft = draftFrom(data)
				}
			} finally {
				this.writing = null
			}
		},

		save() {
			const isNew = this.draft.id === null
			this.writeMedication({
				request: () => isNew
					? axios.post(generateUrl('/apps/farmacia/medications'), payload(this.draft))
					: axios.put(
							generateUrl(`/apps/farmacia/medications/${this.draft.id}`),
							payload(this.draft),
						),
				label: 'could not save the medication',
				fallback: 'No se pudo guardar. Revisa la conexión e inténtalo de nuevo.',
				kind: 'save',
			})
		},

		retire() {
			this.writeMedication({
				request: () => axios.delete(generateUrl(`/apps/farmacia/medications/${this.draft.id}`)),
				label: 'could not retire the medication',
				fallback: 'No se pudo retirar. Revisa la conexión e inténtalo de nuevo.',
				kind: 'retire',
			})
		},

		restore() {
			this.writeMedication({
				request: () => axios.post(generateUrl(`/apps/farmacia/medications/${this.draft.id}/restore`)),
				label: 'could not restore the medication',
				fallback: 'No se pudo restaurar. Revisa la conexión e inténtalo de nuevo.',
				kind: 'restore',
			})
		},

		openImport() {
			this.importOpening += 1
			this.importing = true
			this.importError = ''
			this.importDocument = null
			// A stale flight's busy never reaches the new opening.
			this.importBusy = false
			this.loadBatches()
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
		 * batch with its counters and every judged row — so the dialog
		 * switches to its review half on the same request.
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
		 * One review decision, one row. The answer is the row as the review
		 * now shows it — its disposition re-derived and its note shrunk to
		 * what is still owed — and it replaces the row in the open document.
		 *
		 * @param root0
		 * @param root0.rowId
		 */
		async decideRow({ rowId, ...decision }) {
			this.importBusy = true
			this.importError = ''

			try {
				const data = await this.runRequest({
					request: () => axios.post(
						generateUrl(`/apps/farmacia/import/rows/${rowId}/decision`),
						decision,
					),
					label: 'could not record the review decision',
					onError: 'importError',
					fallback: 'No se pudo guardar la decisión. Revisa la conexión e inténtalo de nuevo.',
				})

				// The dialog may have closed while the request flew (Cerrar is
				// never disabled): the decision landed, there is simply no review
				// open to show it in.
				if (data === null || this.importDocument === null) {
					return
				}

				const rows = this.importDocument.rows
				const index = rows.findIndex((row) => row.id === data.id)
				if (index !== -1) {
					rows.splice(index, 1, data)
				}
			} finally {
				this.importBusy = false
			}
		},

		/**
		 * Land the reviewed batch. The answer is ignored on purpose: the
		 * arsenal changed under the app, and the doctrine's own tool for
		 * that is the reload — nothing merged, nothing diffed, the fresh
		 * initial state IS the report of what the apply did.
		 *
		 * @param id
		 */
		async applyBatch(id) {
			this.importBusy = true
			this.importError = ''

			try {
				const data = await this.runRequest({
					request: () => axios.post(generateUrl(`/apps/farmacia/import/${id}/apply`)),
					label: 'could not apply the import batch',
					onError: 'importError',
					fallback: 'No se pudo aplicar. Revisa la conexión e inténtalo de nuevo.',
				})

				if (data !== null) {
					this.reloadKeepingView()
				}
			} finally {
				this.importBusy = false
			}
		},

		/**
		 * A closed review: nothing landed, so nothing reloads — the list of
		 * runs is the only thing that changed.
		 *
		 * @param id
		 */
		async discardBatch(id) {
			this.importBusy = true
			this.importError = ''

			try {
				const data = await this.runRequest({
					request: () => axios.post(generateUrl(`/apps/farmacia/import/${id}/discard`)),
					label: 'could not discard the import batch',
					onError: 'importError',
					fallback: 'No se pudo descartar. Revisa la conexión e inténtalo de nuevo.',
				})

				if (data !== null) {
					this.importDocument = null
					await this.loadBatches()
				}
			} finally {
				this.importBusy = false
			}
		},

		/**
		 * The undo's answer is a report (what it put back, what it left as it
		 * was), so the dialog stays open on the refreshed list, where the
		 * revert's row says it. The arsenal changed, so a reload is owed —
		 * but only once the person holds nothing: an answer that lands after
		 * Cerrar with a Medicamento draft open (or a write in flight) stays
		 * owed until that hold ends (reloadIfOwed).
		 *
		 * @param id
		 */
		async revertBatch(id) {
			this.importBusy = true
			this.importError = ''

			try {
				const data = await this.runRequest({
					request: () => axios.post(generateUrl(`/apps/farmacia/import/${id}/revert`)),
					label: 'could not revert the import batch',
					onError: 'importError',
					fallback: 'No se pudo deshacer. Revisa la conexión e inténtalo de nuevo.',
				})

				if (data !== null) {
					this.importReverted = true
					if (this.importing) {
						await this.loadBatches()
					} else {
						this.reloadIfOwed()
					}
				}
			} finally {
				this.importBusy = false
			}
		},

		/**
		 * The one reload the app root makes: the tab's view is kept for the
		 * next mount first (keepView); a failed save never blocks it.
		 */
		reloadKeepingView() {
			keepView(this.filter, this.showRetired)
			window.location.reload()
		},

		/**
		 * The reload an undo owes: it never runs over what the person is
		 * holding, and stays owed until the last hold ends — the watcher on
		 * holdingSomething runs it then, once (the importReverted latch).
		 */
		reloadIfOwed() {
			if (this.importReverted && !this.holdingSomething) {
				this.importReverted = false
				this.reloadKeepingView()
			}
		},

		openExport() {
			this.exporting = true
		},

		closeExport() {
			this.exporting = false
		},

		/**
		 * The download is a navigation, not an axios request: the browser
		 * saves what DataDownloadResponse serves and the page never leaves —
		 * which is also why there is no response to wait for: the dialog
		 * closes here, at the click.
		 */
		downloadExport() {
			this.exporting = false
			window.location = generateUrl('/apps/farmacia/export')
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
		 * Both vocabularies answer every write with the whole served list
		 * (VocabularyService's own shape), so the client replaces its copy
		 * — one description of the list, never two that can disagree. The
		 * fresh list coming back down the `entries` prop is what shows the
		 * write landed (the S6 dialog's own words).
		 *
		 * @param label
		 */
		createWord(label) {
			this.writeWord(() => axios.post(generateUrl(this.wordUrl()), { label }))
		},

		renameWord({ slug, label }) {
			this.writeWord(() => axios.put(generateUrl(`${this.wordUrl()}/${slug}`), { label }))
		},

		removeWord(slug) {
			this.writeWord(() => axios.delete(generateUrl(`${this.wordUrl()}/${slug}`)))
		},

		wordUrl() {
			return this.vocabulary === 'categories'
				? '/apps/farmacia/categories'
				: '/apps/farmacia/abastece'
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
			// endpoint, and the dialog opening this write flies for.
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
					if (which === 'categories') {
						this.categories = data
					} else {
						this.abastece = data
					}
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
		 * the undo reload's own guard): an open draft (the research's guard —
		 * a half-typed record must not be replaced from under anyone), a
		 * Medicamento write in flight, the import review (its decisions are
		 * made one row at a time, and the OS file picker itself blurs the
		 * window — an unguarded reload would eat the picked planilla
		 * mid-flow), the export dialog (a Descargar click in flight), and the
		 * vocabulary editor (unsent text) — plus every request still owed an
		 * answer, closed dialog or not: its answer must land on a live page, or
		 * the vocabulary it was sent for (#41) and the reload an Aplicar or a
		 * Deshacer owes never run.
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
	width: calc(100% - var(--default-grid-baseline) * 8);
	margin: calc(var(--default-grid-baseline) * 1);
}
</style>
