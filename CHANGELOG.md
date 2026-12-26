# Changelog

All notable changes to `APS-Conecta/farmacia` are recorded here.

Format: [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/).
Versioning: [Semantic Versioning 2.0.0](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.17.3] - 2026-12-26

### Changed

- «Farmacia» starts on Nextcloud's spinner; if it has not started after 20 seconds, a grey line under it says that it
  could not load and what to do (#341).
- «Guardar» and «Guardar fila» keep their label while they save, are disabled and show a small spinner (#341).
- CI runs the org's shared loading check: a loading text or a spinner of the app's own fails the pull request (#342).

### Fixed

- Retiring or restoring a Medicamento, and marking or unmarking it «Sin disponibilidad», answer the stored record when
  they waited for an import to finish (#351).
- The fields of the form that adds and edits a Medicamento end inside the panel, also with a long Categoría terapéutica
  chosen (#355).

## [0.17.2] - 2026-12-26

### Fixed

- In the ficha, each value stands on its own label's line at every width: «Ajuste renal» no longer sits beside the
  value of «Lactancia» (#339).
- Printed sheets are headed with the centre's name, read from the app config key `establishment`; while it is empty
  they carry the Nextcloud's name (#338).
- An edit through the API that waited for «Aplicar» or «Deshacer» stores every field it sent, and its answer is the
  stored Medicamento: a field sent with the value read before the import kept the import's value, while the answer
  showed the sent one (#337).

## [0.17.1] - 2026-12-25

Before you update:

- **The upgrade (`occ upgrade`) adds one empty column** (`last_batch_id`) to the Medicamento table. It changes no
  stored value.
- **«Deshacer» of a Lote applied before this version** still tells an edit made before the update by its time, to the
  second. For a Lote applied from this version on, and for any later edit, it does not depend on the time.
- **For scripts:** `?search=` on the medications API answers 400 to a text that is not valid UTF-8, and takes `%`, `_`
  and `?` literally. Before, both answered with the whole Lista de medicamentos.

### Fixed

- «Guardar» from a form opened before its Medicamento changed is refused instead of writing the old values back: the
  form says so and keeps what was typed (#324).
- «Guardar» is refused when the Medicamento changed in the same second the form was opened, instead of overwriting
  that change (#330).
- An edit of a Medicamento saved while «Aplicar» or «Deshacer» writes a Lote waits for it and is kept. When the
  Lote, or its undo, retires that Medicamento, the edit is refused (#316).
- «Deshacer» leaves alone a Medicamento edited in the same second its Lote was applied, such as an edit that waited
  for «Aplicar», instead of overwriting the edit (#325).
- «Actualizado el … por …» names the person who saved an edit that waited for another person's «Aplicar», instead of
  keeping the other person's name (#331).
- A long name on the categories, breastfeeding levels and supply channels pages wraps over lines and is
  read whole, instead of being cut with an ellipsis (#300).
- `?search=` on the medications API narrows symbols literally, like the app's search: `%` keeps the rows
  that contain `%` and `??` returns none. A search that is not valid UTF-8 is refused with a 400.
  Before, both answered with the whole Lista de medicamentos (#75).
- Internal tidying with no change in what the app does: the integration suite runs in CI on the smoke job's
  instance, and the shared code is in step with aps-common (#327, #333).

## [0.17.0] - 2026-12-24

Before you update:

- **The upgrade (`occ upgrade`) does not change the database.**
- **The audit line changes its tag,** from `HIPAA_AUDIT` to `FARMACIA_AUDIT`: a log search or alert has to look for
  both.
- **Reload an import review left open in a browser across the update:** there, «Aplicar» applies nothing when the Lote
  changes or restores a Medicamento, and says to reload the page. After the reload, open the Lote again from «Lotes
  recientes» and tick again.
- **For scripts:** `POST /import/{id}/apply` applies nothing when the Lote changes or restores a Medicamento and
  `marks` does not send back the `mark` the review served with that row. `occ farmacia:import --apply` needs none.

### Added

- A row under «Están retirados» shows what «Restaurar» would change, before → after, or says that nothing changes. «Aplicar» does not overwrite a ticked retired Medicamento whose values changed after your review: it applies nothing and tells you which one it was. (#280)

### Changed

- The audit line in `nextcloud.log` is tagged `FARMACIA_AUDIT` instead of `HIPAA_AUDIT` (APS-Conecta/farmacia#102):
  a log search or alert has to look for both tags across an upgrade from 0.16.0 or earlier.
- Internal tidying with no change in what the app does: the app-root tests drive it through what a person uses and
  sees, with a lint rule that keeps them so, the Vue tests share their refusal fixture and button finders, and a unit
  test fails when a migration adds a quantity, expiry, lot or order column to the Medicamento table (#111, #112, #306,
  #311).

### Fixed

- A Medicamento form that is open when an «Aplicar» or a «Deshacer» lands takes the new stored values in every field you did not change, so «Guardar» no longer undoes the import. (#277)
- If you cancel the reload after the Medicamentos could not be read again, the app tells you to reload the page. (#277)
- «Aplicar» no longer overwrites a Medicamento under «Cambian» that someone edited after your review: it applies nothing, tells you which one it was and shows you the before → after again. (#310)

## [0.16.0] - 2026-12-23

Before you update:

- **The upgrade (`occ upgrade`) changes the database:** it adds the table of breastfeeding levels, seeded once with
  «Evitar», «Precaución» and «Compatible», three empty columns to the Medicamento table (the pregnancy note, the
  breastfeeding level and its note) and one to the Lote table. Every existing Medicamento shows «Lactancia» as
  «Sin dato» until pharmacy completes it.
- **Applying a Lote no longer waits for every problem to be solved:** the rows with a problem are left out and the
  others land, on the page and with `occ farmacia:import --apply`.
- **For scripts:** `POST /import/rows/{id}/decision` is gone; `PUT /import/rows/{id}` corrects a row.

Known limits of an Excel Planilla: only the first sheet is read, and a cell holding an error (`#VALUE!`, `#REF!`…)
counts as empty.

### Added

- A Medicamento takes a breastfeeding level, «Evitar», «Precaución» or «Compatible», and an optional «Nota de
  lactancia»: the table, the cards and the ficha show «Lactancia», the column sorts most risk first, and
  «Seguridad» gains its filter (#210).
- «Configuración» gains «Niveles de lactancia»: editors add, rename, reorder, recolour and remove levels. Renaming
  one changes it in every Medicamento, and one in use cannot be removed (#212, #298).
- A Medicamento takes an optional «Nota de embarazo», shown under the letter in the table, the cards and the ficha
  (#209).
- The Planilla carries «Embarazo nota», «Lactancia» and «Lactancia nota». A level is matched by name ignoring accents
  and case, a level that does not exist makes the row one with a problem, an empty cell clears the data, and a
  Planilla without the column leaves it as it is (#209, #211).
- The API serves and accepts `pregnancyNote`, `breastfeedingLevelId` and `breastfeedingNote`, and serves the level's
  name as `breastfeedingLevel` (#209, #210).
- The import reads an Excel workbook (.xlsx) as well as a CSV, in the page and in `occ`, with the same columns and
  rules. A «Mg» value such as «3.125», which may be 3,125 or 3125, is a problem of its row until the person writes
  which; the value already stored stays as written (#220, #293).
- «Exportar planilla» offers Excel (.xlsx) as well as CSV; both import back unchanged (#221).
- The import page offers «Descargar plantilla vacía»: an Excel file with every column of the Planilla and no rows,
  with Código and «Mg» formatted as text (#222).
- The review of a Planilla gains «No vienen en la planilla»: the active Medicamentos it does not bring, all
  unticked. «Aplicar» retires the ticked ones and «Deshacer» restores them; `occ` never retires (#216).
- «Están retirados» lets you tick «Restaurar», all unticked: «Aplicar» restores the ticked ones with the Planilla's
  values and «Deshacer» returns the earlier values and retires them again; `occ` never restores (#217).
- A new row of the review warns when an active Medicamento with another código has the same active ingredient,
  concentración with its unit and presentación. The row applies like any other (#218).
- «Imprimir», for every account, previews the real sheets, says how many come out and prints what is filtered on
  Carta or Oficio: «Tabla completa», by category, «Tarjetas» (the essentials in two columns) or «Fichas completas»
  (every filled-in field) (#223, #224).

### Changed

- «Importar planilla» opens a page instead of a pop-up. The review groups the rows, each group with its count, and a
  row that changes shows every field, before → after. A Lote under review keeps the group on screen. After «Aplicar»
  or «Deshacer» the page reads the Medicamentos again without reloading, and an answer that arrives after the page
  was left and opened again leaves the new opening alone (#213, #273, #274).
- A row of a Lote under review is corrected with the form that adds and edits a Medicamento, each problem beside its
  field, and its missing category can be created there. The row is judged again as an upload judges it and moves to
  its group. This replaces the vocabulary decision and its route, `POST /import/rows/{id}/decision` (#214).
- Applying a Lote leaves out every row with a problem, an unknown category or channel included, and lands the others,
  on the page and with `occ farmacia:import --apply`. Both say how many rows did not enter, and a Lote with nothing to
  create or change cannot be applied (#215).
- With the «Lactancia» column, the table reshares its widths: «Indicación y dosis» is at least 10em wide whenever it
  shows, and on a narrower list GES and Abastece, then «Comentarios» and «Indicación y dosis», hide sooner. A list
  too narrow for the table, as beside the open panel on a small window, shows the cards, without the «Tabla» and
  «Tarjetas» choice, and two filters a row on a computer (#284, #288, #297).
- Internal tidying with no change in what the app does: `ApiController` refuses through aps-common's `RefusesOcs`,
  the aps-common copies in `vendor/aps/common/src/` gain the Excel reader and writer, and stale comments go (#101,
  #189, #220).

### Fixed

- The left menu does not cover the «se retiró.» notice, so a mouse reaches «Deshacer» and «Cerrar» (#266).

## [0.15.0] - 2026-12-23

Before you update:

- **Only the two pharmacy cargos and Nextcloud administrators edit from now on.** The cargos are the groups
  `role-jefe-farmacia` and `role-quimico-farmaceutico`: add the people who keep the list to one of them. Every other
  account, TENS de Farmacia included, reads.
- **Existing Medicamentos show «falta la unidad»** until pharmacy completes them («Falta la unidad», under «Por
  completar»). No value or unit is assumed or converted.
- The upgrade (`occ upgrade`) adds three empty columns to the Medicamento table: the unit, the «Sin disponibilidad»
  date and the account that last changed it.

### Added

- The «Tabla»/«Tarjetas» choice and the sort of the Medicamentos list survive the app's own reload, as the search and
  the filters do (#244).
- The Planilla carries «Unidad» beside «Mg», and the import splits a known unit out of «Mg» («500 mg»). A value that
  changes with no unit drops the stored one. The import also reads the heading «Comentarios» as «Observaciones»
  (#203).
- The form warns when another active Medicamento has the same active ingredient, concentración with its unit and
  presentación, accents and case aside, names it with its código and still saves (#206).
- Presentación suggests the ISP pharmaceutical forms by route and the ones already in use, takes any other text, and
  points «tableta», «gragea» and «pastilla» to «comprimido» (#205).
- «Falta la unidad», under «Por completar» in the left menu while an active Medicamento has a value without its unit:
  editors pick the unit row by row or one for several ticked rows, and the page says which could not be saved (#204).
- A concentración carries its unit: the form offers the units by kind and takes another one, «µg» is stored as «mcg»
  and «cc» as «mL», a lone «U» is refused, and a value and its unit go together on the form and the API, which adds
  `unit`. A stored or imported value without a unit reads «falta la unidad» (#202).
- «Configuración» gains a Trazadores page: editors add any other active Medicamento and take one off with «Quitar»,
  and under the Trazadores filter «Administrar trazadores» leads there (#201).
- «Sin disponibilidad»: editors mark a Medicamento and unmark it with one button in the ficha. The table, the cards
  and the ficha show the mark, the ficha with the date it began, and Seguimiento filters by it. It counts nothing, and
  the Planilla and the Lotes leave it alone. The API adds `unavailableSince` (#200).
- The ficha ends with the day of the last change and the display name of the account that made it. A record with no
  stored account, one changed through occ, and one whose account no longer exists show only the date. The API adds
  `updatedBy` (#199).

### Changed

- Only the members of `role-jefe-farmacia` and `role-quimico-farmaceutico`, and Nextcloud administrators, change or
  export the data; everyone else reads. A refusal is 403 with a Spanish sentence, and a reader's page carries no
  retired record (ADR-0006, #193).
- The active Medicamentos read in one bordered table, or as cards with «Tarjetas» and always on a phone: name,
  presentación, código, «Riesgo colinérgico», «Trazador», indication and dose, pregnancy, renal adjustment, GES,
  Abastece and «Comentarios» (the stored Observaciones). Medicamento, Embarazo and GES sort from their titles (#194).
- A Medicamento opens as a read-only ficha, safety first. Editors press «Editar» for the same form that «Agregar
  medicamento» opens: GES numbers separated by commas, restricciones one per line, each FDA letter with its meaning,
  Observaciones labelled «Comentarios», and a question before unsaved changes are lost. «Retirar» takes two presses
  and offers «Deshacer» (#197).
- The search, in the app and through `?search=`, also finds by código, indication and Programa (#195).
- A top banner replaces the lentes: one dropdown each for Categoría, Seguimiento, Abastece, Programa, Embarazo, Ajuste
  renal (ERC) and Adulto mayor, each option with its count, a line that says in words what is shown, and a notice that
  counts the records without pregnancy or renal data. «Ver retirados» goes: an editor's search lists the retired
  Medicamentos under the results (ADR-0007, #196).
- The left menu is the editors' workplace: «Medicamentos», «Agregar medicamento», «Importar planilla», «Exportar
  planilla» and, under «Configuración», the «Categorías» and «Canales de abastece» pages, which replace the vocabulary
  pop-ups and say how many Medicamentos use each word. A narrow screen opens it with «Menú»; a reader has no left menu
  (#198).
- Screens, refusals, the OpenAPI descriptions, the app's summary and the README call the catalogue «Medicamentos» or
  «la lista»; `CONTEXT.md` names it «Lista de medicamentos» (#207).
- Internal tidying with no change in what the app does: one `AuditLog` service builds the audit line, one reader and
  one base mapper load a Medicamento's child lists, the GES number rule, the Categoría FDA list and the import row's
  states are each written once, and the form locks once per section (#226, #227, #228, #229, #230, #232, #236, #240).

### Fixed

- A value that already carries its unit («500 mg») never gets a second one: giving it that unit stores «500» + «mg»,
  and giving it another one is refused, or is a problem row in the import, with a sentence that names both (#258).
- A Restricción is stored on one line, and a stored one with a line break stays one in the form (#243).

## [0.14.2] - 2026-12-19

### Changed

- The aps-common copies in `vendor/aps/common/src/` follow aps-common: `RefusesOcs`, the shared 422 refusal for OCS
  controllers, comes in and nothing uses it yet, and the docblocks of `Refusal` and `Refuses` follow it (#188).

## [0.14.1] - 2026-12-19

### Changed

- **`AGENTS.md` carries the org's shared agent rules, and CI checks them** (#133): the block rendered from
  APS-Conecta/.github opens the file above this repo's own rules, `docs/agents/` is rendered with it, and
  `.github/workflows/aps-agent-rules.yml` runs the org's agent rules check on every pull request and push to `main`.
- The mount-failure card, the page template, the fallback messages, the list's empty states, the import dialog's hint,
  the server's refusals and import notes, `occ farmacia:import` and the README's steps speak in «tú»; CI runs the
  org's voice check (#136).
- Documentation, comments and shared code (#86, #100, #138, #140, #141, #142, #144, #145, #181): `docs/adr/` cites code
  by symbol and file, never by line number, and a JS test fails on a line number; the shared agent rules are
  re-rendered at APS-Conecta/.github@f55540f and the voice check is pinned to APS-Conecta/.github@5e646ea; aps-common's
  copies in `src/aps/` and `vendor/aps/common/src/` are synced twice, first its docblock fixes only, then the new
  `src/aps/dates.js` (`monthName`) and `compareText` in `src/aps/filters.js`, unused here yet; a comment in
  `VocabularyService` no longer names another repository's service; the 0.13.0 section lists its ten 2026-10-27
  changes.

### Fixed

- **The bundle carries no inline CSS source map** (#116): css-loader followed the production build's `source-map`
  devtool, embedding a source map in every CSS module that inlined its whole source file — a component's
  `<style>` block carried the whole `.vue` file — in the bundle it shipped. css-loader's `sourceMap` is now `false`
  and the main bundle falls from 986,150 to 727,608 bytes. A development build keeps its source maps and never
  carried the CSS ones.
- **A Medicamento write in flight locks the form's every editable control** (#98): while a Guardar (on a stored record or a new draft), a Retirar or a Restaurar flies, the form's fields, selects, checkboxes and the GES and Restricción adders are disabled, so text typed after the click is never silently replaced by the saved record — the controls return editable once the answer lands, refused or not.
- **Guardar reads «Guardar» while a Retirar is in flight** (#97): the sidebar's disabled Guardar
  button read «Guardando…» during a Retirar, promising a save that was not happening — the Retirar
  sends none of the typed edits, and the form rebuilds from the stored record when the answer
  lands. The form takes two props: `writing` (any Medicamento write in flight) disables Guardar
  and the armed Retirar, and `saving` (a Guardar in flight) alone reads «Guardando…».
- **A late list read after a lote undo no longer brings back «Deshacer» or erases the undo
  counts** (#96): the import dialog's list took whichever read answered last, so the open-time
  read of a reopened dialog could answer after the undo's own refresh and put back the list from
  before the undo — the undone lote offering «Deshacer» again and the undo row with its counts
  gone. An answer to a list read that a later read superseded is dropped — list and refusal
  sentence both (the log line stays) — so the undo row keeps its counts («37 deshechos», «3 sin
  deshacer») and the undone lote no longer offers «Deshacer» again; only the newest read's
  answer lands.
- **The focus-reload waits for every request still owed an answer** (#95): a blur and focus while a vocabulary or
  import write was still unanswered after «Cerrar» reloaded the page under it, so the answer's own effect — the
  vocabulary list it was to replace, the reload a «Deshacer» owes — was lost. The reload's guard also counts the
  requests in flight: two writes together hold it until the last one lands, and with nothing in flight the reload
  behaves as before.
- **Every reload the app makes keeps the lente, search and Ver retirados** (#94): the reloads
  after a successful «Aplicar», after a «Deshacer» closed with «Cerrar», and for a «Deshacer»
  answer that lands after «Cerrar» reloaded with nothing kept, so the page came back on Arsenal
  Farmacológico with an empty search and Ver retirados off, whatever the person was looking at —
  only the focus-reload (#42) kept the view. All of them go through one app-root reload that
  saves the tab's view first (keepView): the kept view stays per tab, used once, and a storage
  failure still means the default view and never blocks the reload.
- **A Planilla cell the sí/no rule cannot read stages the sentence, not a stored No** (#89): the
  Trazador and Riesgo colinérgico AM cells were read with the vocabulary slug rule, which strips
  every character from «?» and «-», so a cell a pharmacist meant as unsure or as no data read as a
  blank one, the row staged as valid, and applying the lote stored No — clearing a stored Sí —
  while the same value over OCS was a 422, and `1`, `true`, `0` and `false` were accepted over
  OCS but refused on the Planilla («escribe Sí o No»). The three rules are now one,
  `MedicationService::flag()`, returning the flag or null for what no door should guess at — the
  spellings the OCS writes already read: `1`, `true` and `sí` as yes, `0`, `false`, `no` and empty
  as no, case, accents and surrounding spaces aside — and each door refuses a null in its own
  words: the Planilla stages its existing note, the OCS writes keep their 422, and
  `renal_ajuste` keeps its 400 while reading the same spellings it narrows by
  (`?renal_ajuste=true` narrows like `=1`; the OpenAPI description and the docblock say so).
- **`occ farmacia:import` refuses an `--actor` that is not valid UTF-8 instead of a raw
  database error, and repairs a non-UTF-8 file name** (#80): the actor reached the lote
  insert with no encoding check (a Latin-1 `í` from a non-UTF-8 terminal), and on
  PHP 8.2 — the app's minimum — `mb_substr()` kept the file name's invalid byte, so
  PostgreSQL rejected the whole lote insert with `invalid byte sequence for encoding
  "UTF8"` (SQLSTATE 22021) and `Import::execute()`, which catches only
  `InvalidImportException`, let the driver error reach the operator with nothing staged.
  `ImportService::stage()` refuses a non-null actor that is not valid UTF-8 with «El actor
  debe ser texto UTF-8 válido.», beside the blank and 64-character limits and before the
  planilla is read: the actor is the lote's provenance, refused never repaired — the same
  ruling as the width cap (#38). The file name, a label cut to 255 characters rather than
  refused, is scrubbed with `mb_scrub()` before the trim and the cut, so PHP 8.2 stages
  the same `planilla_a?o.csv` label PHP 8.3 and later already produced. The browser
  upload reaches the same `stage()`, so both doors get the same protection.
- **Renaming a Categoría terapéutica or a Canal de abastece no longer races a concurrent add or
  rename of the same name** (#88): the name-taken check was a plain read of the vocabulary followed
  by the write, in a transaction that took no lock, so at READ COMMITTED two overlapping writes each
  scanned before the other committed and both passed — a rename of «Dental» to «Odontología» racing
  an add of «Odontología» left two words carrying the name, the pickers listed it twice, and the next
  planilla import resolved that label to one of the two slugs, silently moving every Medicamento
  filed under the other. Every add and rename now locks the whole vocabulary's rows as its
  transaction's first statement (`VocabularyService::lockVocabulary()`), so an overlapping write
  commits before the name check runs and the loser gets the same «Ya existe una categoría con ese
  nombre.» / «Ya existe un canal con ese nombre.» refusal a sequential write gets; the unique slug
  index still backs the check up for two concurrent adds of the same slug, and installs that already
  hold colliding labels need no cleanup — nothing changed in the schema.
- **The reload after a lote undo holds for what the person is doing** (#90): the undo's answer
  landing after «Cerrar», and the «Cerrar» after a successful undo, both reloaded with no guard —
  discarding an open Medicamento draft's unsaved edits and cutting off a Guardar still in flight, so
  its outcome never showed. Both reloads read the focus-reload's own guard (an open draft, a write in
  flight, the import, export and vocabulary dialogs): a successful undo owes a reload that runs once,
  the moment nothing is held; with nothing held, the reload behaves as before.
- **`api-update`'s description in `openapi.json` states the edit's payload rules** (#99): the
  operation carried a one-line summary only, so a consumer that read it learned that an unsent
  field is kept but not that a bare `ges=`, `restricciones=` or `abastece=` clears the stored
  list. The description states the absent-key rule, the bare-list-key clear, the repeated
  `key[]=…` encoding, the 422 refusals and the `trazador` / `riesgoColinergicoAm` yes/no
  spellings; `api-create` keeps the rules a new record needs and drops the update-only clearing
  clause. The spec is regenerated through `scripts/openapi.sh`, and `ApiContractTest` reads the
  rules off the generated document.
- **A vocabulary write's refusal lands only in the dialog that sent it** (#87): a refusal that
  answered after «Cerrar» showed in the vocabulary dialog reopened next, over an empty adder —
  reading as a refusal of text the person had not sent. A refusal from an ended opening is dropped
  (the log line stays) and a reopened dialog starts with no error; a late answer still replaces
  the list of the vocabulary it was sent for.
- **A repeated id in a bulk child read returns that medication's children once** (#93):
  `forIds()` on the GES, restricción and canal de abastece mappers split the medication ids in
  chunks of 1000 without removing duplicates, so a Medicamento whose id landed in two chunks read
  its GES numbers, restricciones or canales de abastece twice. The ids are deduplicated before
  the chunking, so the map matches the single-`IN` query it replaced: each child once, in row-id
  order.
- **The `openapi.json` description of `GET /api/v1/medicamentos` reads `no medications`, not
  `no * medications`** (#84): the `ApiController::index()` docblock split the quoted phrase
  across two lines, and the OpenAPI generator joins a split with the continuation line's
  leading ` * `. The docblock is reflowed with its wording unchanged, the spec regenerated
  through `scripts/openapi.sh`, and `ApiContractTest` walks every string value of the spec
  and fails on any docblock continuation marker.
- **The smoke removes the medication it created when it exits** (#85): its EXIT trap revoked the
  throwaway token but kept the row, so on one instance the integration suite failed three
  `RoundTripTest` cases right after the smoke (the empty-arsenal canary among them). The trap now
  deletes that row and its `ges`/`restriction`/`abastece` children, keyed by the run's código, on
  every exit path; the checks that read the row run before the trap.
- **The import dialog's picked-file hint never rounds a non-empty planilla down to `0 KB`** (#83):
  the size rounded to the nearest kilobyte, so a planilla under 512 bytes — a CSV holding a single
  medicamento — showed `planilla.csv · 0 KB`, the same hint an empty file gets. The hint rounds up
  (`Math.ceil`): a non-empty file shows at least `1 KB`, and only an empty file shows `0 KB`.
- **`occ farmacia:import` refuses a blank `--actor` instead of staging a lote with no author** (#81):
  `--actor=` and `--actor "   "` staged a batch whose author was the empty string (or the spaces
  themselves), and the command still answered «Lote #N en revisión — …» and exited 0.
  `ImportService::stage()` refuses a non-null actor that is empty after trim with «El actor no
  puede quedar en blanco.», beside the 64-character limit and before the batch or any row is
  inserted; a null actor (the browser upload) and every non-blank actor stage exactly as before.
- **A planilla with two headings for one field is refused instead of letting the later column win** (#79): the
  reader folds several heading spellings onto one payload key («Fármaco»/«Fármaco (DCI)», «Riesgo
  colinérgico»/«Riesgo colinérgico AM», «Ajuste renal»/«Ajuste renal ERC», «Categoría»/«Categoría
  terapéutica», and a heading repeated verbatim), and `row()` assigned the cells in column order, so a
  later column overwrote the earlier one even when its cell was empty — an empty «Fármaco (DCI)»
  beside a filled «Fármaco» staged a clear of the stored fármaco. `CsvReader::columns()` refuses the
  file at heading time, before any row is read or staged, with «Las columnas «Fármaco» y «Fármaco
  (DCI)» son el mismo campo; deja solo una.», naming both headings as the file spells them; a planilla
  with one heading per field reads exactly as before.
- **An empty Categoría cell stages the row as owing its category decision, not as a category that does not exist** (#78):
  the staging judge recorded a cell blank after trim in the pending map as the empty label, so both a stored and a new
  código got the review note «la categoría «» no existe: declárala en la revisión» — a false sentence: the row carries no
  Categoría, it does not name one the vocabulary lacks. A blank cell is recorded like a missing Categoría column (one
  representation for «no category»: the pending `categoria` is `null`), and the note for both says «la fila no trae
  Categoría: declárala en la revisión»; a non-empty label that folds to no known category keeps its own «no existe»
  sentence.
- **A multi-value cell over the write's list cap stages invalid instead of failing the whole lote at
  Aplicar** (#77): the staging judge checked each GES number's range and the single-value cells'
  widths but never counted a cell's values, so a GES or Restricciones cell holding 201 distinct
  values, or an Abastece cell whose kept channels pass 200, staged create or pending — and Aplicar
  refused the whole lote inside its one transaction («Una lista no puede pasar de 200 …»), leaving
  Descartar as the only way out. The judge counts the same deduplicated lists the write keeps
  (derived GES, derived restricciones, and Abastece's matched ids plus pending labels, each counted
  once) against `MedicationService::LIST_CAP`, now public and read by both sides, and its review
  note names the column and the cap in cap()'s own words.
- **The app's search and `?search=` fold the same marks** (#82): the shared JS fold dropped every Unicode diacritic
  while the server folded with `Text::fold`'s combining marks, so a producto whose apostrophe is a spacing acute —
  «Agua D´Alibour» — answered in the app to `dalibour` and not over the API. The synced fold drops the combining
  marks `Text::fold` drops (APS-Conecta/aps-common#33), so both searches keep spacing marks such as `´` and `·`:
  a query finds a medicamento in one place exactly when it finds it in the other.
- **A new draft over an open one no longer keeps the abandoned one's typed adder text** (#76): the sidebar keyed its
  mount by `draft.id`, and every id-less draft keys at `null`, so a second «Agregar medicamento» patched
  `MedicationDetail` in place with its `newGes`/`newRestriction` still typed — one click on «Agregar» could attach a
  GES number or a Restricción the person never typed for that medicamento. The draft itself now carries the sidebar's
  mount key: `draftFrom()` keys a stored record by its id (retire and restore still patch in place, #46), and each
  `blankDraft()` keys itself apart.
- **Renaming a vocabulary word to a label with no letter or number is refused, like adding** (#74): the
  import resolves a word by the fold of its label, so a label that folds to nothing would name no word on
  the way back — `VocabularyService::cleanLabel()` throws «El nombre necesita alguna letra o algún
  número.», which `addWord()` and `renameWord()` both meet.
- **«Ver retirados» leaves no Lente highlighted** (#73): the Lente item stayed highlighted over the retired list,
  which ignores the Lente. It is highlighted only over the live arsenal; the Lente picked earlier is kept, «Ver
  activos» restores its highlight and narrowing, and picking a Lente while «Ver retirados» is on returns to the active
  list with that Lente highlighted.
- **Removing a Categoría terapéutica or a Canal de abastece no longer races a concurrent Medicamento
  save** (#70): the save checked its `categoryId` and `abastece` ids with plain reads before its write
  transaction opened, and the remove's count-and-delete transaction took no lock, so the two could
  interleave and leave the Medicamento pointing at a word that no longer exists — the dangling
  reference the in-use guard exists to prevent, uncatchable in the FK-free schema. Both sides now
  lock the word's row inside their own write transaction (`VocabularyService::lockWord()`): the
  remove that loses the lock refuses with the in-use sentence, the save that loses it with «La
  categoría %d no existe.» / «El canal de abastece %d no existe.».
- **A late Revisar answer stays out of an import dialog that closed** (#72): the answer to an upload or to the reopen
  of a lote that landed after «Cerrar», or after a close and reopen, put its review and its lote into the reopened
  picker, and a stale flight's busy state reached the new opening. Each request now knows the opening it was sent
  from: an answer from an ended opening writes nothing (its refusal sentence is dropped, the log line stays), keeps
  the reopened picker from reading busy and releases no newer flight's busy.
- **A non-scalar sent for `codigo`, `producto`, an optional text or `fdaEmbarazo` is refused with 422** (#69):
  the write path cast each text field with a bare `(string)`, so `codigo[]=X` (or a JSON array) was stored as the
  literal «Array» with 201/200, an object died in a fatal cast, and `fdaEmbarazo` was refused only after a PHP
  warning. One shared gate, `MedicationService::text()`, refuses a non-scalar with the field's own Spanish
  sentence before any cast — nothing is stored, no warning is logged, and null, strings and scalars read as
  before.
- **The vocabulary dialog holds to one write at a time** (#71): a second Agregar, Guardar or Quitar while one was in
  flight sent a duplicate request that could come back as a refusal for a write that had succeeded, and an answer
  that landed out of order could bring back a list built before the newer change. A second write while one flies is
  refused before any request: the dialog disarms Agregar, Guardar and the confirm Quitar and sends nothing on Enter,
  a refusal releases the hold, and the adder keeps its typed text.
- **A row a decision re-derives as skipped reads staged, as at stage time** (#68): a partial decision on a row
  whose medication was retired after the upload left the lote behind an `unresolved-vocabulary` row nothing could
  clear — only «Descartar» freed it; `judge()` and `decide()` now share one status rule, `statusFor()`.
- **`scripts/openapi.sh` runs only the pinned Composer and extractor** (#117): it downloaded whatever
  `composer-stable.phar` was that day and ran it unchecked, inside CI's smoke too. It now fetches Composer 2.11.4,
  checks `tools/composer.phar` against its published sha256 on every run and stops on a mismatch, and requires
  `nextcloud/openapi-extractor` v1.9.1. `openapi.json` regenerates unchanged.
- **`make test` and `make deps` refuse an `APS` path without aps-common's sources** (#118): in a checkout where
  `../aps-common` does not exist, Docker created the path empty and composer wiped the committed
  `vendor/aps/common/src`. Both now stop before Docker runs and name the path, the check `make aps-sync` makes.

## [0.14.0] - 2026-12-08

### Changed

- **One code style per language, checked in the static gates** (#121): `make style`, the first step of `make test`,
  runs Nextcloud's ESLint config, Nextcloud's coding standard through php-cs-fixer and shellcheck; `make format`
  writes what they fix. The org's shared style check is the only theme check.
- CI runs the org's shared style check, pinned by commit SHA; the vocabulary dialog's rename
  button is an `NcButton`, and the app icon is the Material Design Icons `pill` glyph (#120).
- `.git-blame-ignore-revs` lists the squash commit of #125, the code-style reformat (#126).
- Documentation and comments (#129, #130): the README is the app's Spanish technical landing, in eight
  sections from «Qué hace» to «Licencia», and comments and config files cite no deleted repository.

## [0.13.0] - 2026-11-01

### Added

- `docs/adr/0005`: medication changes, the OCS create, update and single-medication read, and
  import apply/revert each leave one `HIPAA_AUDIT` line in `nextcloud.log` at warning level,
  through the app logger.

### Changed

- OCS `trazador` / `riesgoColinergicoAm` accept `1`/`true`/`si` and `0`/`false`/`no`/empty, and
  any other spelling is answered with 422; the string `false` no longer stores true.
- An OCS list field sent as a single value (`ges=5`) is refused with a sentence instead of a 500,
  and a blank one (`ges=`) is the empty list, which clears the set on update.
- A planilla line shorter than its heading no longer clears the cells it never reaches
  (Riesgo colinérgico AM, FDA embarazo, Ajuste renal); a spreadsheet that drops empty trailing
  delimiters no longer clears them either. The pending-Categoría note reads
  «la fila es nueva y no trae Categoría: declárela en la revisión».

### Fixed

- Undoing a lote keeps the import dialog open, and its row says how many records it put back and
  how many it left as they were.
- A GES number above 2147483647 is refused with a sentence (Guardar, OCS, planilla staging)
  instead of a 500.
- A review decision on a row whose stored código changed no longer creates a duplicate medication;
  the apply refuses the row.
- `occ farmacia:import` refuses an `--actor` over 64 characters with a sentence instead of a database error.
- The GES, restricción and canal de abastece reads send at most 1000 medication ids per query: an
  arsenal past 1000 medications no longer logs a core error on every upload, page load and export,
  and no longer fails on Oracle.
- After Restaurar, a medicamento's actions bar starts again at «Retirar del arsenal», not at an armed confirmation.
- Returning to the window keeps the lente, the search text and Ver retirados instead of
  resetting to Arsenal Farmacológico.
- OCS `?search=` on `GET /api/v1/medicamentos` now matches words past character 64 of producto,
  fármaco and the category label. Punctuation now compares literally, so `?search=hta dm` no
  longer matches «Cardiovasculares (HTA · DM · DLP)».
- A vocabulary write's answer now replaces the vocabulary it was sent for, and its refusal shows only
  in that vocabulary's dialog (#41).
- In a planilla without a Producto column, a new código stages as invalid and is skipped at Aplicar,
  instead of rolling back the whole lote on every attempt.
- A Código cell over 128 characters stages with the note «la celda Código pasa de 128 caracteres»,
  instead of the upload or `occ farmacia:import` failing with a 500 and no lote staged.
- Once the last row awaiting a decision is decided, the «Solo filas que esperan una decisión» switch
  no longer hides every row; it also turns off when the review is replaced or cleared.
- While a Guardar, Retirar or Restaurar is in flight, Restaurar and the confirm Retirar are disabled,
  and list selection, «Agregar medicamento» and closing the sidebar do nothing.
- Revisar uploads the file the picker currently holds, and after a refusal or Descartar it no longer
  sends the earlier planilla again.
- Adding or renaming a Categoría or Canal de abastece whose label folds to another word's name is
  refused with «Ya existe una categoría con ese nombre.» / «Ya existe un canal con ese nombre.»,
  instead of a re-import silently moving that word's Medicamentos to the other word.
- A landed vocabulary write keeps the text in the dialog's other fields and any open rename; only the
  field the write came from is reconciled.

## [0.12.0] - 2026-10-24

### Added

- `docs/adr/0001`–`0004`: the planilla-is-a-projection, lens-is-an-initial-filter,
  retirar/restaurar-is-logical and vademécum-not-stock decisions, recorded.
- `THIRD-PARTY-NOTICES.md`: the licences of everything the committed bundle ships.
- `docs/threat-model.md`: what an attacker wants from the vademécum, the entry points and their
  guards; records the open-edit decision and names the direct OCS write path.
- CI clones the private `aps-common` with a read-only deploy key.

### Changed

- **First signed release (0.12.0).** Releases are built and signed by the org's shared
  workflow (instalador #31), called from `.github/workflows/release.yml` pinned by commit
  SHA: a pull request builds the frontend and packs the tarball; a `v*` tag — which must
  equal `v` + the `appinfo/info.xml` version — signs `SHA256SUMS` with the app key inside
  the repo's `release` environment and publishes exactly four assets (`farmacia.tar.gz`,
  `info.xml`, `SHA256SUMS`, `SHA256SUMS.minisig`), proven against the suite's `apps.pub`.
  The tarball's contents come from `.nextcloudignore`, added with this change: the
  development tree (`src/`, `tests/`, `docs/`, `scripts/`, the agent files, the configs)
  stays out; `appinfo/`, `lib/`, `templates/`, `img/`, the built `js/`, the vendored
  `vendor/aps/common/src`, the licences and the notices travel.

  **`js/` is build output now, not a committed artifact.** The two tracked bundle files
  (including the terser `.LICENSE.txt` notice) leave git and `js/` is ignored: the
  release builds the bundle before packing, and `pack-app` refuses a committed one. CI's
  rebuild-no-drift arm goes with them — CI now fails a PR whose build produces no bundle,
  the same refusal the packer makes — and installing from a clone needs
  `npm ci && npm run build` first (README says so).

  **The vendored docs checker and canon are gone** (instalador #32, S2a): the checker, its
  profiles, the `docs-es` marker and the documentation workflow under `.github/`, the
  issue forms, the pull-request template and the code-owners file — the org defaults in
  `APS-Conecta/.github` serve the community files now. No `guard.yml`: the repo is
  public, so secret scanning and push protection are GitHub's, not a workflow's.
- The README is in Spanish on the five-section contract (`Qué es`, `Documentación`, `Estado`,
  `Inicio rápido de desarrollo`, `Licencia`), and the repository opts into the Spanish-docs
  regime (`.github/docs-es`, ADR 0006 of repo-docs); the vendored checker and profiles are
  refreshed.
- The `<documentation>` links in `appinfo/info.xml` point at the documentation site.
- **Documentation rewrite**: English README on the suite's section contract, English
  `CONTEXT.md` (Spanish headwords kept), and `<documentation>` links in `appinfo/info.xml`.
- `aps-common` is the CSV core's one home; the vocabulary slugs go through its `Text`.
- The OCS payload is typed as the 21 keys the route serves.
- The hardening pass: one refusal trait, typed doors, caps single-sourced, safe console, keyed
  sidebar.
- Canonized onto the org template CI; PHPUnit normalized to the suite's shape.
- `instance-up` restarts the web workers after `app:enable` — their APCu route and app-state
  cache outlives `occ`.
- The citation convention (`repo#ADR-NNNN`) lands in `CONTEXT.md`.

### Fixed

- Import decisions validate channel id types server-side.
- Enter adds a GES number or a restriction from the adder field; vocabulary buttons carry
  aria-labels.
- `Blob` joins the declared browser surface.
- The smoke envelope check requires status `ok`, not the word `ocs`; a failing check names what
  it actually got.
- The lock file catches up with `package.json` (stale since the 0.11.1 release).
- The vocabulary dialog clears its adder field once the new entry lands.
- The export dialog's hint says «la planilla», not «el planilla».
