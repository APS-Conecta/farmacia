/**
 * The draft contract between the sidebar and the server — territorio's
 * blankDraft/draftFrom/payload trio, restated for a record whose editable
 * content includes three child lists. GES and Restricciones are typed as one
 * text each; payload() splits them.
 *
 * The draft is owned by App.vue and mutated in place by the sidebar: one
 * record is edited at a time, and copying it back and forth would only add a
 * second place for the two to disagree.
 *
 * A row of an import under review is edited in the same draft: `draftFromRow()`
 * fills it and `rowCells()` sends it back in the Planilla's words.
 *
 * `retired`, `updatedAt`, `updatedBy` and `unavailableSince` ride the draft for
 * display only — retirement and the «Sin disponibilidad» mark are each their own
 * guarded action (never part of a save) and the server stamps updated_at itself;
 * `key` rides it only to key the sidebar's mount (L2-16), and each blank draft
 * carries its own so one never shares a mount with the draft it replaces (#76).
 * payload() strips these fields; a save that cannot change them must not pretend
 * to.
 */

// The units the form offers, by kind, the common ones first; the import reads the same file.
import UNIT_KINDS from '../lib/units.json'
import { fold } from './aps/filters.js'

/**
 * The FDA pregnancy categories — MedicationService::FDA_CATEGORIES' twin,
 * stated here because TWO spellings of a five-letter domain are one too
 * many (L2-18). payload.test.js pins the pair the twins way: the test
 * reads the PHP constant and asserts the letters match.
 */
export const FDA_OPTIONS = ['A', 'B', 'C', 'D', 'X']

/** What each FDA letter means, as the form's options say it. */
export const FDA_MEANINGS = {
	A: 'Sin riesgo en estudios',
	B: 'Sin riesgo en animales',
	C: 'Riesgo no descartado',
	D: 'Riesgo demostrado',
	X: 'Contraindicado',
}

/**
 * The kind a unit is listed under; one an editor typed is «Otras».
 *
 * @param unit
 */
export function unitKind(unit) {
	return Object.keys(UNIT_KINDS).find((kind) => UNIT_KINDS[kind].includes(unit)) ?? 'Otras'
}

/**
 * The fixed units, then the ones only the records use.
 *
 * @param recorded the unit of each stored Medicamento
 */
export function unitOptions(recorded) {
	const fixed = Object.values(UNIT_KINDS).flat()
	return [...new Set([...fixed, ...recorded.filter(Boolean).sort((a, b) => a.localeCompare(b, 'es'))])]
}

/**
 * One saved payload, into the set it belongs in and out of the other
 * (L2-17 — App.vue's mergeMedication body, moved verbatim): a record that
 * changed `retired` by definition crossed sets; a new one unshifts
 * (the list sorts what it shows itself).
 *
 * @param {{medications: Array, retired: Array}} sets the two lists, as
 *        App.vue holds them
 * @param {object} data the server's saved row
 * @return {{medications: Array, retired: Array}} NEW arrays — App.vue
 *         assigns them straight over its own, so reactivity holds
 */
export function mergeMedication(sets, data) {
	const into = data.retired ? 'retired' : 'medications'
	const outOf = data.retired ? 'medications' : 'retired'

	const index = sets[into].findIndex((m) => m.id === data.id)
	const kept = index === -1
		? [data, ...sets[into]]
		: sets[into].map((m, i) => (i === index ? data : m))

	return {
		[into]: kept,
		[outOf]: sets[outOf].filter((m) => m.id !== data.id),
	}
}

/**
 * One mount key per new draft (#76): the sidebar keys its mount on the draft
 * (App.vue, L2-16), and two consecutive id-less drafts must not share one —
 * a shared key patches MedicationDetail in place, and what its controls hold
 * crosses into the draft that replaced it.
 */
let newDraftCount = 0

/** A new record: nothing typed, nothing chosen, empty child lists. */
export function blankDraft() {
	return {
		id: null,
		// The sidebar's mount key (L2-16), never sent: payload() strips it.
		key: `new-${++newDraftCount}`,
		codigo: '',
		producto: '',
		farmaco: '',
		mg: '',
		unit: '',
		presentacion: '',
		categoryId: null,
		programa: '',
		trazador: false,
		ges: '',
		restricciones: '',
		abastece: [],
		indicacion: '',
		dosificacion: '',
		precauciones: '',
		observaciones: '',
		riesgoColinergicoAm: false,
		fdaEmbarazo: '',
		pregnancyNote: '',
		breastfeedingLevelId: null,
		breastfeedingNote: '',
		ajusteRenal: '',
		// Display-only: stamped by the server on every write.
		updatedAt: null,
		updatedBy: null,
		// Display-only: changed only through «Marcar sin disponibilidad» / «Marcar disponible».
		unavailableSince: null,
		// Display-only: changed only through Retirar / Restaurar, never a save.
		retired: false,
	}
}

/**
 * A stored row, as the form edits it: nulls become empty strings (an input
 * wants '' to type into, never null), flags are coerced to booleans, GES reads
 * comma-separated and Restricciones one per line, and the channel ids are
 * COPIED so the form never writes into the list's row.
 *
 * @param medication
 */
export function draftFrom(medication) {
	return {
		id: medication.id,
		// The sidebar's mount key (L2-16): a stored record keys by its id, so
		// retire and restore — which rebuild the draft with the id kept —
		// patch the mounted form in place instead of remounting it (#46).
		key: medication.id,
		codigo: medication.codigo ?? '',
		producto: medication.producto ?? '',
		farmaco: medication.farmaco ?? '',
		mg: medication.mg ?? '',
		unit: medication.unit ?? '',
		presentacion: medication.presentacion ?? '',
		categoryId: medication.categoryId ?? null,
		programa: medication.programa ?? '',
		trazador: Boolean(medication.trazador),
		ges: (medication.ges ?? []).join(', '),
		// A row stored with a line break stays one Restricción: MedicationService::oneLine's twin.
		restricciones: (medication.restricciones ?? []).map((entry) => entry.replace(/\s*[\r\n]\s*/g, ' ')).join('\n'),
		abastece: [...(medication.abastece ?? [])],
		indicacion: medication.indicacion ?? '',
		dosificacion: medication.dosificacion ?? '',
		precauciones: medication.precauciones ?? '',
		observaciones: medication.observaciones ?? '',
		riesgoColinergicoAm: Boolean(medication.riesgoColinergicoAm),
		fdaEmbarazo: medication.fdaEmbarazo ?? '',
		pregnancyNote: medication.pregnancyNote ?? '',
		breastfeedingLevelId: medication.breastfeedingLevelId ?? null,
		breastfeedingNote: medication.breastfeedingNote ?? '',
		ajusteRenal: medication.ajusteRenal ?? '',
		updatedAt: medication.updatedAt ?? null,
		updatedBy: medication.updatedBy ?? null,
		unavailableSince: medication.unavailableSince ?? null,
		retired: Boolean(medication.retired),
	}
}

/** The Planilla's cells a draft field holds as typed. */
const TEXT_CELLS = ['codigo', 'producto', 'farmaco', 'mg', 'unit', 'presentacion', 'programa', 'indicacion', 'dosificacion', 'precauciones', 'observaciones', 'pregnancyNote', 'breastfeedingNote', 'ajusteRenal']

/** The cells every correction sends: the row's identity and what a new record can't lack. */
const ALWAYS_SENT = ['codigo', 'producto', 'categoria']

/** MedicationService::flag's «sí» answers. */
const YES = ['si', '1', 'true']

/**
 * The id of the word that reads the same, accents and case aside; null when none does.
 *
 * @param words
 * @param key
 * @param text
 */
function wordId(words, key, text) {
	return words.find((word) => fold(word[key]) === fold(text))?.id ?? null
}

/**
 * A staged row, as the form edits it: what the stored Medicamento with its código holds,
 * overlaid with the row's own cells. `row` keeps which columns the Planilla brought.
 *
 * @param row ImportRow::toClient()
 * @param words { medications, categories, abastece, breastfeedingLevels }
 */
export function draftFromRow(row, words) {
	const cells = row.payload
	const stored = words.medications.find((m) => m.codigo === cells.codigo?.trim())
	const draft = {
		...(stored ? draftFrom(stored) : blankDraft()),
		id: null,
		key: `row-${row.id}-${++newDraftCount}`,
		row: { id: row.id, lineNumber: row.lineNumber, columns: Object.keys(cells), category: cells.categoria ?? '' },
		rowProblems: cells.problems ?? {},
	}

	for (const key of TEXT_CELLS.filter((key) => key in cells)) {
		draft[key] = cells[key]
	}
	for (const key of ['trazador', 'riesgoColinergicoAm'].filter((key) => key in cells)) {
		draft[key] = YES.includes(fold(cells[key]))
	}
	if ('fdaEmbarazo' in cells) {
		draft.fdaEmbarazo = cells.fdaEmbarazo.trim().toUpperCase()
	}
	if ('ges' in cells) {
		draft.ges = cells.ges.join(', ')
	}
	if ('restricciones' in cells) {
		draft.restricciones = cells.restricciones.join('\n')
	}
	if ('categoria' in cells) {
		draft.categoryId = cells.categoryId ?? wordId(words.categories, 'label', cells.categoria)
	}
	if ('abastece' in cells) {
		draft.abastece = cells.abasteceIds ?? cells.abastece.map((label) => wordId(words.abastece, 'label', label)).filter(Boolean)
	}
	if ('breastfeedingLevel' in cells) {
		draft.breastfeedingLevelId = cells.breastfeedingLevelId ?? wordId(words.breastfeedingLevels, 'name', cells.breastfeedingLevel)
	}

	return draft
}

/**
 * A draft in the Planilla's words: names for ids, «Sí» or «No» for flags.
 *
 * @param draft
 * @param words
 */
function cellsOf(draft, words) {
	return {
		...Object.fromEntries(TEXT_CELLS.map((key) => [key, draft[key]])),
		categoria: words.categories.find((c) => c.id === draft.categoryId)?.label ?? '',
		ges: entries(draft.ges, ','),
		restricciones: entries(draft.restricciones, '\n'),
		abastece: words.abastece.filter((c) => draft.abastece.includes(c.id)).map((c) => c.label),
		trazador: draft.trazador ? 'Sí' : 'No',
		riesgoColinergicoAm: draft.riesgoColinergicoAm ? 'Sí' : 'No',
		fdaEmbarazo: draft.fdaEmbarazo,
		breastfeedingLevel: words.breastfeedingLevels.find((l) => l.id === draft.breastfeedingLevelId)?.name ?? '',
	}
}

/**
 * What «Guardar fila» sends: the columns the Planilla brought and the ones the person changed,
 * so a column the file lacks still leaves the stored data untouched.
 *
 * @param draft
 * @param opened the draft as the form opened
 * @param words
 */
export function rowCells(draft, opened, words) {
	const before = cellsOf(opened, words)
	const sent = Object.entries(cellsOf(draft, words)).filter(([key, value]) => ALWAYS_SENT.includes(key)
		|| draft.row.columns.includes(key)
		|| JSON.stringify(value) !== JSON.stringify(before[key]))

	return Object.fromEntries(sent)
}

/**
 * What Guardar posts. The whole editable record, always: the create contract
 * is "a create states the WHOLE record" and the update's no-op check compares
 * what was sent against what is stored, so a partial draft would read as
 * "leave the rest alone" rather than "clear the rest".
 *
 * The server is the single judge of every value: it trims, it validates, it
 * dedupes, and its Spanish refusals come back with a 422 the sidebar shows
 * verbatim. problemsOf() only says beside its field what the server would
 * refuse anyway.
 *
 * @param draft
 */
export function payload(draft) {
	// id rides the URL; updatedAt and updatedBy are stamped by the server; retirement and
	// the mark behind unavailableSince are their own guarded actions; key only mounts the
	// sidebar. Everything else is the record's editable content.
	// eslint-disable-next-line no-unused-vars -- the rest pattern leaves these fields out of the payload.
	const { id, key, row, rowProblems, updatedAt, updatedBy, unavailableSince, retired, ...fields } = draft

	return {
		...fields,
		ges: entries(fields.ges, ','),
		restricciones: entries(fields.restricciones, '\n'),
	}
}

/**
 * The non-empty entries of a typed list.
 *
 * @param text
 * @param separator
 */
function entries(text, separator) {
	return text.split(separator).map((entry) => entry.trim()).filter(Boolean)
}

/**
 * The sentence for each field Guardar can't send, in the form's order.
 *
 * @param draft
 * @param takenCodes the códigos of every other Medicamento, retired included
 */
export function problemsOf(draft, takenCodes) {
	const problems = {}
	const codigo = draft.codigo.trim()

	if (draft.producto.trim() === '') {
		problems.producto = 'Escribe el producto.'
	}
	if (codigo === '') {
		problems.codigo = 'Escribe el código.'
	} else if (takenCodes.includes(codigo)) {
		problems.codigo = `El código «${codigo}» ya existe.`
	}
	const concentration = draft.mg.trim()
	const unit = draft.unit.trim()
	if (concentration === '' && unit !== '') {
		problems.mg = 'Escribe la concentración o borra la unidad.'
	}
	if (unit.toUpperCase() === 'U') {
		problems.unit = 'Escribe «UI»: una «U» sola se puede leer como un cero.'
	} else if (concentration !== '' && unit === '') {
		problems.unit = 'Elige la unidad.'
	}
	if (draft.categoryId === null) {
		problems.categoryId = 'Elige una categoría.'
	}
	const wrong = entries(draft.ges, ',').find((entry) => !/^0*[1-9]\d*$/.test(entry))
	if (wrong !== undefined) {
		problems.ges = `«${wrong}» no es un número GES.`
	}

	return problems
}

/**
 * The other Medicamento with the same active ingredient, concentración with its unit and
 * presentación, accents and case aside; null without an active ingredient. It only warns:
 * it may be another product.
 *
 * @param draft
 * @param medications the active Medicamentos
 */
export function twinOf(draft, medications) {
	if (draft.farmaco.trim() === '') {
		return null
	}
	const wanted = likeness(draft)

	return medications.find((m) => m.id !== draft.id && likeness(m) === wanted) ?? null
}

/**
 * The four compared fields as one text. The unit reads as MedicationService::unit stores it.
 *
 * @param medication
 */
function likeness(medication) {
	const { farmaco, mg, unit, presentacion } = medication
	const written = (unit ?? '').replace(/[µμ]g/g, 'mcg').replace(/\bcc\b/gi, 'mL')

	return fold(JSON.stringify([farmaco, mg, written, presentacion].map((value) => (value ?? '').trim())))
}
