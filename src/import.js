/**
 * The review's own words and its own arithmetic.
 *
 * Everything here is what the import review screen needs to read a staged
 * document (S7's ImportService answer) without re-deriving any of its
 * judgements: the group a row reads in, the Spanish a batch state or a changed
 * field reads as, which rows still owe a decision, and exactly which keys one
 * row's decision sends.
 *
 * Pure, like filters.js and payload.js: the component hands rows around
 * without worrying who else might change them, and the tests pin the
 * vocabulary the backend owns — a disposition or a state the labels do not
 * cover fails the suite, not the screen.
 */

/** The review's groups, in the order they are read. */
export const GROUPS = [
	{ id: 'problems', label: 'Con problemas', hint: 'No entran al aplicar. Las que esperan una decisión hay que resolverlas antes.' },
	{ id: 'create', label: 'Nuevos', hint: '' },
	{ id: 'update', label: 'Cambian', hint: '' },
	{ id: 'skipped', label: 'Están retirados', hint: 'Están retirados: la importación no los toca.' },
	{ id: 'unchanged', label: 'Sin cambios', hint: '' },
]

/**
 * The group a staged row reads in: a row that owes a decision, will not parse or repeats a código
 * has a problem; every other one is its disposition.
 *
 * @param {object} row ImportRow::toClient()
 * @return {string} a GROUPS id
 */
export function groupOf(row) {
	return row.status === 'unresolved-vocabulary' || ['unsupported', 'duplicate'].includes(row.disposition)
		? 'problems'
		: row.disposition
}

/** A field of a changing row, as the form names it. */
export const FIELD_LABELS = {
	codigo: 'Código',
	producto: 'Producto',
	farmaco: 'Fármaco (DCI)',
	mg: 'Concentración',
	unit: 'Unidad',
	presentacion: 'Presentación',
	programa: 'Programa',
	trazador: 'Trazador',
	indicacion: 'Indicación',
	dosificacion: 'Dosificación',
	precauciones: 'Precauciones',
	observaciones: 'Comentarios',
	riesgoColinergicoAm: 'Riesgo colinérgico AM',
	fdaEmbarazo: 'Categoría de embarazo',
	pregnancyNote: 'Nota de embarazo',
	breastfeedingLevelId: 'Lactancia',
	breastfeedingNote: 'Nota de lactancia',
	ajusteRenal: 'Ajuste renal (ERC)',
	categoryId: 'Categoría',
	ges: 'GES',
	restricciones: 'Restricciones',
	abastece: 'Abastece',
}

/**
 * One side of a before → after, in the words the list shows: ids read by their name.
 *
 * @param {string} field a FIELD_LABELS key
 * @param {*} value what ImportRow's `changes` carries
 * @param {object} words { categories, abastece, breastfeedingLevels }
 * @param words.categories
 * @param words.abastece
 * @param words.breastfeedingLevels
 * @return {string}
 */
export function changeValue(field, value, { categories, abastece, breastfeedingLevels }) {
	const names = {
		categoryId: (id) => categories.find((c) => c.id === id)?.label,
		abastece: (id) => abastece.find((c) => c.id === id)?.label,
		breastfeedingLevelId: (id) => breastfeedingLevels.find((l) => l.id === id)?.name,
	}
	const one = (item) => names[field]?.(item) ?? String(item)

	if (typeof value === 'boolean') {
		return value ? 'Sí' : 'No'
	}
	if (Array.isArray(value)) {
		return value.length === 0 ? 'vacío' : value.map(one).join(field === 'restricciones' ? ' · ' : ', ')
	}
	return value === null || value === '' ? 'vacío' : one(value)
}

/** A batch's lifecycle, for the recent-runs list. */
export const BATCH_STATE_LABELS = {
	staged: 'en revisión',
	applied: 'aplicado',
	discarded: 'descartado',
}

/**
 * What an undo did, as one line: the records it put back, always, and the
 * records it left as they were, when there are any, with the reason in
 * general terms. A revert counts in its own words: the review's «por
 * actualizar» would misread it.
 *
 * @param {object} batch ImportBatch::toClient() of a revert batch
 * @return {string}
 */
export function revertCounters(batch) {
	const undone = `${batch.updated} deshechos`

	return batch.skipped > 0
		? `${undone} · ${batch.skipped} sin deshacer: cambiaron después del lote o su categoría o canal ya no existe`
		: undone
}

/**
 * The rows the review still owes a decision on, in planilla order. The
 * stage's own status decides — never a re-derivation of the payload here.
 *
 * @param {Array} rows ImportRow::toClient() list
 * @return {Array}
 */
export function pendingRows(rows) {
	return rows.filter((row) => row.status === 'unresolved-vocabulary')
}

/**
 * The decision payload for one row: exactly the keys its `pending` map
 * owes, never more. A key the row does not owe would let the decision
 * rewrite a cell the planilla already settled, and a decision with no key
 * is the server's «La decisión no dice qué resolver.» — both stay out by
 * construction, not by a disabled button.
 *
 * @param {object} row ImportRow::toClient()
 * @param {object} choice the editor's picks: { categoryId, abasteceIds }
 * @return {object} the POST body: { categoryId? , abastece? }
 */
export function decisionFor(row, choice) {
	const pending = row.payload?.pending ?? {}
	const decision = {}

	if ('categoria' in pending) {
		decision.categoryId = choice.categoryId
	}
	if ('abastece' in pending) {
		decision.abastece = choice.abasteceIds
	}

	return decision
}

/**
 * Whether a row's decision can be committed (L2-18 — ImportPage's
 * computed, moved so the server semantics it embeds are testable):
 * a category decision is only ready when a category is picked — the
 * server refuses an unpicked one («La categoría tiene que ser un número.»,
 * the type guard this same phase lands at the decision door), and an
 * unpicked one read as id 0 was the sentence this rule exists to keep
 * away from the person. The channel decision is always ready: none picked
 * IS the «dejar sin canal» answer, a legal decision.
 *
 * @param {?object} row the row being decided, or null
 * @param {?{categoryId: ?number, abasteceIds: number[]}} decision the
 *        seeded picks for that row
 * @param {boolean} owedCategoria whether the row owes a category decision
 * @return {boolean}
 */
export function decisionReady(row, decision, owedCategoria) {
	if (row === null) {
		return false
	}
	return !owedCategoria || (decision?.categoryId ?? null) !== null
}
