import { readdirSync, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// A file:line pointer drifts on every edit above the cited code, so the ADRs
// cite symbols (filterMedications() in farmacia/src/filters.js) — this keeps line numbers
// out of docs/adr/.
const POINTER = /\.(php|js|vue):\d+|:\d+-\d+|`:\d+`/g
const adr = fileURLToPath(new URL('../../docs/adr/', import.meta.url))

describe('ADR code citations', () => {
	it('cite the symbol, never a line number', () => {
		const files = readdirSync(adr)
		// The walk fails loudly if docs/adr/ stops holding the ADRs.
		expect(files.length).toBeGreaterThan(0)
		const offenders = files.flatMap((name) => {
			const pointers = readFileSync(adr + name, 'utf8').match(POINTER) ?? []
			return pointers.map((pointer) => name + ': ' + pointer)
		})
		expect(offenders).toEqual([])
	})
})
