/**
 * SPDX-FileCopyrightText: 2026 APS Conecta
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The ISP pharmaceutical forms Presentación suggests, by route. Suggestions only: the field takes any
 * text. A name several routes share says its route, so each form is listed once.
 */

import { fold } from './aps/filters.js'

const FORMS = {
	'Sólida oral': ['Comprimido simple', 'Comprimido recubierto', 'Comprimido masticable', 'Comprimido efervescente', 'Comprimido dispersable', 'Comprimido bucodispersable', 'Comprimido sublingual', 'Cápsula dura', 'Cápsula blanda', 'Polvo', 'Granulado', 'Goma de mascar'],
	'Líquida oral': ['Solución oral', 'Jarabe', 'Suspensión oral', 'Gota oral', 'Emulsión oral', 'Elixir'],
	Parenteral: ['Solución inyectable', 'Suspensión inyectable', 'Emulsión inyectable', 'Polvo inyectable', 'Liofilizado inyectable', 'Concentrado para perfusión', 'Implante subcutáneo', 'Formulación liposomal'],
	'Tópica y transdérmica': ['Crema', 'Ungüento', 'Gel', 'Pasta', 'Loción', 'Espuma', 'Champú', 'Solución tópica', 'Spray tópico', 'Polvo tópico', 'Parche'],
	'Inhalatoria y nasal': ['Inhalador de dosis medida (IDM)', 'Inhalador de polvo seco (IPS)', 'Solución para nebulización', 'Spray nasal', 'Gota nasal', 'Polvo nasal', 'Ungüento nasal'],
	'Oftálmica y ótica': ['Colirio', 'Suspensión oftálmica', 'Gel oftálmico', 'Ungüento oftálmico', 'Solución ótica', 'Gota ótica'],
	'Mucosa, rectal y vaginal': ['Supositorio', 'Enema', 'Óvulo', 'Comprimido vaginal', 'Crema vaginal', 'Gel vaginal', 'Anillo vaginal', 'DIU medicado', 'Colutorio', 'Spray bucofaríngeo', 'Película bucal'],
}

/**
 * The fixed forms, then the ones only the records use. The label repeats the name before the route
 * because some browsers show the label in place of the value.
 *
 * @param {string[]} recorded the presentación of each stored Medicamento
 * @return {Array<{value: string, label: string}>}
 */
export function presentationOptions(recorded) {
	const fixed = Object.entries(FORMS).flatMap(([route, forms]) => forms.map((value) => ({ value, route })))
	const listed = new Set(fixed.map(({ value }) => fold(value)))
	const inUse = [...new Set(recorded.filter((value) => value && !listed.has(fold(value))))]
		.sort((a, b) => a.localeCompare(b, 'es'))

	return [...fixed, ...inUse.map((value) => ({ value, route: 'En uso' }))]
		.map(({ value, route }) => ({ value, label: `${value} · ${route}` }))
}

/**
 * Whether the text names a «comprimido» the way the ISP does not.
 *
 * @param {string} value the Presentación as typed
 */
export function saysTablet(value) {
	return /tableta|gragea|pastilla/i.test(value)
}
