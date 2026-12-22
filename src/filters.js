/**
 * The arsenal filter: which medications the list shows.
 *
 * One filter object and three lenses over one dataset. A lens is an initial
 * filter — click "Fármacos en embarazo" and the list narrows to the FDA set
 * with the search cleared. The filter records the current lens and query;
 * the retired toggle is separate because it switches between two datasets
 * entirely (live arsenal vs. recovery screen), not a third narrowing.
 *
 * Every function is pure, so a component can hand its filter around without
 * worrying who else might change it. None of it ever leaves the browser.
 */

import { fold, listFor as sharedListFor, textMatches } from './aps/filters.js'

export { fold }

/** Nothing narrowed: the full arsenal, no search typed. */
export function emptyFilter() {
	return { lens: 'arsenal', query: '' }
}

/**
 * Whether a medication answers to what someone typed.
 *
 * Matches producto, fármaco (DCI), código, the category label, indication
 * and Programa. categoryLabel comes from the Map built by indexCategories(); resolved before calling so
 * this function stays pure.
 *
 * ponytail: substring over folded text, no ranking. One CESFAM's vademécum is
 * hundreds of rows in memory; index when search actually feels slow.
 *
 * @param medication
 * @param query
 * @param categoryLabel
 */
export function matches(medication, query, categoryLabel) {
	const { producto, farmaco, codigo, indicacion, programa } = medication
	return textMatches(query, [producto, farmaco, codigo, categoryLabel, indicacion, programa])
}

/**
 * The lens predicate: which medications the current lens keeps.
 *
 * - arsenal: everything
 * - embarazo: FDA set — rows where fdaEmbarazo is set (null/empty = sin dato)
 * - renal: renal-adjusted — rows where ajusteRenal is set
 *
 * @param lens
 */
export function lensPredicate(lens) {
	switch (lens) {
		case 'embarazo':
			return (m) => m.fdaEmbarazo !== null && m.fdaEmbarazo !== ''
		case 'renal':
			return (m) => m.ajusteRenal !== null && m.ajusteRenal !== ''
		case 'arsenal':
		default:
			return () => true
	}
}

/**
 * The one filtered set: lens predicate + search, applied in one place.
 *
 * Both narrowings live here so the list and any future counts cannot drift
 * apart — territorio's filterFeatures() doctrine, restated for a single-level
 * vocabulary.
 *
 * @param medications
 * @param filter
 * @param categoriesById
 */
export function filterMedications(medications, filter, categoriesById) {
	const predicate = lensPredicate(filter.lens)

	return medications.filter((m) => predicate(m)
		&& matches(m, filter.query, categoriesById.get(m.categoryId)?.label))
}

/**
 * What the list shows: the live arsenal, or the retired recovery screen.
 *
 * The retired list deliberately ignores the lens — it is the recovery screen,
 * and a lens is a browsing choice someone forgot they left on. The search
 * DOES reach the retired list: a query is someone saying out loud what they
 * are looking for, and ignoring it would overrule an explicit instruction.
 *
 * @param root0
 * @param root0.medications
 * @param root0.retiredMedications
 * @param root0.showRetired
 * @param root0.filter
 * @param root0.categoriesById
 */
export function listFor({ medications, retiredMedications, showRetired, filter, categoriesById }) {
	return sharedListFor({
		live: medications,
		retired: retiredMedications,
		showRetired,
		filterLive: (live) => filterMedications(live, filter, categoriesById),
		matchesOf: (m) => matches(m, filter.query, categoriesById.get(m.categoryId)?.label),
	})
}

/**
 * The name a row reads: active ingredient and concentración, or the product when there is no active ingredient.
 *
 * @param medication
 * @param medication.farmaco
 * @param medication.mg
 * @param medication.producto
 */
export function medicationName({ farmaco, mg, producto }) {
	return farmaco ? [farmaco, mg].filter(Boolean).join(' ') : producto
}

// Worst first; its place in this string is what the Embarazo column sorts by.
const FDA_WORST_FIRST = 'XDCBA'

/** What each sortable column compares. An empty string means no data. */
const SORT_VALUES = {
	name: medicationName,
	fda: (m) => m.fdaEmbarazo ? String(FDA_WORST_FIRST.indexOf(m.fdaEmbarazo)) : '',
	ges: (m) => m.ges?.length ? String(Math.min(...m.ges)) : '',
}

/**
 * A sorted copy of the list. Rows without data go last in both directions, and ties read by name.
 *
 * @param medications
 * @param sort
 * @param sort.key a key of SORT_VALUES
 * @param sort.direction 1 ascending, -1 descending
 */
export function sortMedications(medications, { key, direction }) {
	const compare = (a, b) => a.localeCompare(b, 'es', { numeric: true })

	return [...medications].sort((a, b) => {
		const x = SORT_VALUES[key](a)
		const y = SORT_VALUES[key](b)
		if (!x !== !y) {
			return x ? -1 : 1
		}
		return compare(x, y) * direction || compare(medicationName(a), medicationName(b))
	})
}

/**
 * A Map of category id → category object, for O(1) label lookup.
 *
 * @param categories
 */
export function indexCategories(categories) {
	return new Map(categories.map((c) => [c.id, c]))
}
