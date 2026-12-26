// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

// The exception axios rejects with when the server refuses a write with a Spanish sentence (422).
/**
 *
 * @param message
 */
export function refusal(message) {
	return { response: { status: 422, data: { message } } }
}

// The button inside a mounted wrapper whose trimmed text is `label`, or undefined.
/**
 *
 * @param wrapper
 * @param label
 */
export function findButton(wrapper, label) {
	return wrapper.findAll('button').find((candidate) => candidate.text() === label)
}

// The button under `root` whose trimmed text is `label`, or undefined; NcDialog teleports its buttons into the document.
/**
 *
 * @param label
 * @param root
 */
export function findButtonIn(label, root = document) {
	return [...root.querySelectorAll('button')]
		.find((candidate) => candidate.textContent.trim() === label)
}
