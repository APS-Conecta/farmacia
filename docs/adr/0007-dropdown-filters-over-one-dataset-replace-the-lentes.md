# ADR-0007 — Dropdown filters over one dataset replace the lentes

- **Status:** accepted (2026-12-22), supersedes ADR-0002
- **Affects:** `farmacia/src/filters.js`, `farmacia/src/components/FilterBanner.vue`, `farmacia/src/components/MedicationList.vue`

## Context

Three lentes answered three questions, one at a time. Someone counselling a pregnancy needs the
category itself and combines it with a therapeutic category, a channel or a Programa.

## Decision

**One dataset, one choice per dropdown, and dropdowns combine.** The banner holds the search,
Categoría, Seguimiento, Abastece and Programa, and under «Seguridad» Embarazo, Lactancia, Ajuste renal
(ERC) and Adulto mayor. The rules kept from ADR-0002:

- One dataset: a filter changes what is listed, never the data.
- The filters are pure functions in the browser (`filterMedications()` in `farmacia/src/filters.js`);
  the filter never leaves it, and the OCS narrowing (`?gestacion=`, `?renal_ajuste=`) stays its own.
- Empty means «sin dato», not safe: `NO_DATA` lists those records, and `missingData()` counts them
  while a level of Embarazo, Lactancia or Ajuste renal is chosen.

Retired Medicamentos have no screen of their own: `retiredMatches()` lists them under the results
when a search names them, for an editor; the dropdowns do not narrow that list.

## Consequences

- A new filter is one accessor in `farmacia/src/filters.js` and one dropdown in the banner.
- The line over the list says in words what is shown (`filterWords()`), so a filter left on is read,
  not guessed.
