/**
 * The list's filter: which Medicamentos it shows.
 *
 * One filter object over one dataset: the search and one choice per dropdown (ADR-0007). An empty
 * string narrows nothing; NO_DATA lists the records without data. Every function is pure, so a
 * component can hand its filter around without worrying who else might change it. None of it ever
 * leaves the browser.
 */

import { fold, textMatches } from './aps/filters.js'
import { FDA_MEANINGS, twinOf } from './payload.js'

export { fold }

/** The option that lists the records without data: empty means «sin dato», not safe. */
export const NO_DATA = '-'

/** The Seguimiento dropdown's options. */
export const SEGMENTS = { ges: 'GES', trazador: 'Trazadores', unavailable: 'Sin disponibilidad' }

/** What each dropdown reads in a record: the options it falls under. */
const VALUES = {
	category: (m) => [String(m.categoryId)],
	segment: (m) => [
		...(m.ges?.length ? ['ges'] : []),
		...(m.trazador ? ['trazador'] : []),
		...(m.unavailableSince ? ['unavailable'] : []),
	],
	channel: (m) => (m.abastece ?? []).map(String),
	programa: (m) => m.programa ? [m.programa] : [],
	pregnancy: (m) => [m.fdaEmbarazo || NO_DATA],
	breastfeeding: (m) => [m.breastfeedingLevelId ? String(m.breastfeedingLevelId) : NO_DATA],
	renal: (m) => [m.ajusteRenal ? 'yes' : NO_DATA],
	elderly: (m) => m.riesgoColinergicoAm ? ['yes'] : [],
}

/** The safety dropdowns whose missing data is worth a notice, and how it names them. */
const MISSING_TOPICS = { pregnancy: 'embarazo', breastfeeding: 'lactancia', renal: 'ajuste renal' }

/** Nothing narrowed: the whole list, no search typed. */
export function emptyFilter() {
	return { query: '', ...Object.fromEntries(Object.keys(VALUES).map((key) => [key, ''])) }
}

/**
 * How many dropdowns hold a choice.
 *
 * @param filter
 */
export function activeCount(filter) {
	return Object.keys(VALUES).filter((key) => filter[key]).length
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
 * The one filtered set: every chosen dropdown and the search, applied in one place.
 *
 * @param medications
 * @param filter
 * @param categoriesById
 */
export function filterMedications(medications, filter, categoriesById) {
	const chosen = Object.entries(VALUES).filter(([key]) => filter[key])

	return medications.filter((m) => chosen.every(([key, values]) => values(m).includes(filter[key]))
		&& matches(m, filter.query, categoriesById.get(m.categoryId)?.label))
}

/**
 * How many records each option of one dropdown lists.
 *
 * @param medications
 * @param key a key of the filter other than query
 */
export function optionCounts(medications, key) {
	const counts = new Map()
	for (const value of medications.flatMap(VALUES[key])) {
		counts.set(value, (counts.get(value) ?? 0) + 1)
	}
	return counts
}

/**
 * While a level of a safety dropdown is chosen: how many Medicamentos of the other active filters
 * have no data on it. The count is the length of the list that choosing NO_DATA opens.
 *
 * @param medications
 * @param filter
 * @param categoriesById
 */
export function missingData(medications, filter, categoriesById) {
	return Object.entries(MISSING_TOPICS)
		.filter(([key]) => filter[key] && filter[key] !== NO_DATA)
		.map(([key, topic]) => ({
			key,
			topic,
			count: filterMedications(medications, { ...filter, [key]: NO_DATA }, categoriesById).length,
		}))
		.filter(({ count }) => count > 0)
}

/**
 * The retired Medicamentos a search names, listed under the results. No search, none; the
 * dropdowns do not narrow them.
 *
 * @param retired
 * @param query
 * @param categoriesById
 */
export function retiredMatches(retired, query, categoriesById) {
	return query.trim() === ''
		? []
		: retired.filter((m) => matches(m, query, categoriesById.get(m.categoryId)?.label))
}

/**
 * What is being shown, in words: «Cardiovasculares + Embarazo: categoría X». Empty when nothing narrows.
 *
 * @param filter
 * @param categoriesById
 * @param channels
 * @param levels the breastfeeding levels
 */
export function filterWords(filter, categoriesById, channels, levels) {
	const { category, segment, channel, programa, pregnancy, breastfeeding, renal, elderly, query } = filter

	return [
		category && (categoriesById.get(Number(category))?.label ?? 'Categoría: ya no existe'),
		pregnancy && `Embarazo: ${pregnancy === NO_DATA ? 'sin dato' : `categoría ${pregnancy}`}`,
		breastfeeding && `Lactancia: ${breastfeeding === NO_DATA ? 'sin dato' : levels.find((l) => String(l.id) === breastfeeding)?.name ?? 'el nivel ya no existe'}`,
		renal && `Ajuste renal: ${renal === NO_DATA ? 'sin dato' : 'requiere ajuste'}`,
		elderly && 'Adulto mayor: riesgo colinérgico',
		SEGMENTS[segment],
		channel && (channels.find((c) => String(c.id) === channel)?.label ?? 'Abastece: ya no existe'),
		programa,
		query.trim() && `«${query.trim()}»`,
	].filter(Boolean).join(' + ')
}

/**
 * What each pregnancy option reads: the letter and its meaning.
 *
 * @param letter
 */
export function pregnancyLabel(letter) {
	return `${letter} · ${FDA_MEANINGS[letter]}`
}

/**
 * A concentración as it reads: the value and its unit, or that the unit is missing. Empty without a value.
 *
 * @param medication
 * @param medication.mg
 * @param medication.unit
 */
export function concentration({ mg, unit }) {
	return mg ? `${mg} ${unit || '(falta la unidad)'}` : ''
}

/**
 * The name a row reads: active ingredient and concentración, or the product when there is no active ingredient.
 *
 * @param medication
 */
export function medicationName(medication) {
	const { farmaco, producto } = medication
	return farmaco ? [farmaco, concentration(medication)].filter(Boolean).join(' ') : producto
}

/**
 * The sentence that names the Medicamento `record` repeats; '' when none does.
 *
 * @param record a form's draft, or the cells of a row under review
 * @param medications the active Medicamentos it may repeat
 */
export function twinWarning(record, medications) {
	const twin = twinOf(record, medications)
	if (twin === null) {
		return ''
	}
	const same = [medicationName(twin), twin.presentacion?.toLowerCase(), `código ${twin.codigo}`]

	return `Ya existe uno igual: ${same.filter(Boolean).join(', ')}. Puedes guardarlo si es otro producto.`
}

/**
 * A row of «Falta la unidad»: the name and the value, without saying again that the unit is missing.
 *
 * @param medication
 * @param medication.farmaco
 * @param medication.producto
 * @param medication.mg
 */
export function unitlessName({ farmaco, producto, mg }) {
	return `${farmaco || producto} ${mg}`
}

// Worst first; its place in this string is what the Embarazo column sorts by, and the options' order.
export const FDA_WORST_FIRST = 'XDCBA'

/** What each sortable column compares. An empty string means no data. */
const SORT_VALUES = {
	name: medicationName,
	fda: (m) => m.fdaEmbarazo ? String(FDA_WORST_FIRST.indexOf(m.fdaEmbarazo)) : '',
	ges: (m) => m.ges?.length ? String(Math.min(...m.ges)) : '',
	breastfeeding: (m, levels) => {
		const position = levels.findIndex((l) => l.id === m.breastfeedingLevelId)
		return position < 0 ? '' : String(position)
	},
}

/**
 * A sorted copy of the list. Rows without data go last in both directions, and ties read by name.
 *
 * @param medications
 * @param sort
 * @param sort.key a key of SORT_VALUES
 * @param sort.direction 1 ascending, -1 descending
 * @param levels the breastfeeding levels, most risk first
 */
export function sortMedications(medications, { key, direction }, levels = []) {
	const compare = (a, b) => a.localeCompare(b, 'es', { numeric: true })

	return [...medications].sort((a, b) => {
		const x = SORT_VALUES[key](a, levels)
		const y = SORT_VALUES[key](b, levels)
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
