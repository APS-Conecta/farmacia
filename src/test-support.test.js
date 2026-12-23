// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
// @vitest-environment jsdom
import { mount } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import { findButton, findButtonIn, refusal } from './test-support.js'

const Padded = { template: '<div><button> Retirar </button><button>Editar</button></div>' }

afterEach(() => {
	document.body.innerHTML = ''
})

describe('refusal', () => {
	it('is the 422 exception the client reads a sentence from', () => {
		expect(refusal('x')).toEqual({ response: { status: 422, data: { message: 'x' } } })
	})
})

describe('findButton', () => {
	it('finds a button in the wrapper by its trimmed text', () => {
		const found = findButton(mount(Padded), 'Retirar')
		expect(found.element.textContent).toBe(' Retirar ')
	})

	it('returns undefined for a label the wrapper does not hold', () => {
		expect(findButton(mount(Padded), 'Quitar')).toBeUndefined()
	})
})

describe('findButtonIn', () => {
	it('finds a button teleported out of the mounted wrapper', () => {
		const wrapper = mount(Padded)
		const teleported = document.createElement('button')
		teleported.textContent = '  Deshacer\n'
		document.body.append(teleported)
		expect(findButtonIn('Deshacer')).toBe(teleported)
		expect(findButtonIn('Deshacer', wrapper.element)).toBeUndefined()
	})

	it('returns undefined for a label the root does not hold', () => {
		expect(findButtonIn('Quitar', mount(Padded).element)).toBeUndefined()
	})
})
