# Threat model

*What an attacker would want from this repository, and where they would try. Read before any security
work.*

## Data this repository holds

- **The CESFAM's medication formulary** and its clinical-safety information: FDA pregnancy category and note,
  breastfeeding level and note,
  renal adjustment, anticholinergic risk in older adults, GES numbers, restrictions, supply channels
  (`abastece`), plus staged Planilla imports. Tables: `farmacia_medication`, `farmacia_category`,
  `farmacia_breastfeeding`, `farmacia_abastece`, `farmacia_medication_abastece`, `farmacia_medication_ges`,
  `farmacia_medication_restriction`, `farmacia_import`, `farmacia_import_row` (`lib/Migration/`).
- **Who last changed each Medicamento.** `farmacia_medication.updated_by` holds the account's uid.
  The uid is not served; its display name is served to every logged-in reader, in the app and over
  OCS.
- **No patient data, no quantities and no expiry dates.** The README says so (`README.md`, Qué hace).

## What an attacker wants

1. **Patient harm through tampered clinical-safety data** — a changed pregnancy category, renal
   adjustment or restriction that a clinician then trusts. Integrity is this repository's crown jewel.
2. **Patient data elsewhere in the same Nextcloud.** The path is acting in a staff session: XSS
   through stored medication names or notes, or through an imported Planilla, or a forged request.
3. **Silent mass changes** through the import pipeline: upload, correct, apply or revert without review.
4. **Denial of service** through oversized or malformed Planilla uploads, a zip bomb included.

## Entry points

| Entry point | Who can call it | Guard |
|---|---|---|
| `GET /` (`PageController`) | logged-in users | `#[NoAdminRequired]`, `#[NoCSRFRequired]` (GET); the retired list only for editors |
| Medications: `GET /medications`, `POST /medications`, `PUT/DELETE /medications/{id}`, `POST /medications/{id}/restore`, `POST/DELETE /medications/{id}/unavailable`, `GET /medications/retired` (`MedicationController`) | editors | `EditorsOnly`; CSRF on writes |
| Categories: `POST`, `PUT/DELETE /categories/{slug}`; supply channels: `POST`, `PUT/DELETE /abastece/{slug}`; breastfeeding levels: `POST`, `PUT/DELETE /levels/{id}` (`LevelController`) | editors | `EditorsOnly`; CSRF on writes |
| Import: `POST /import` (upload), `GET /import/batches`, `GET /import/{id}`, `PUT /import/rows/{id}`, `POST /import/{id}/apply`, `/discard`, `/revert` (`ImportController`) | editors | `EditorsOnly`; an 8 MiB upload cap (`ImportController.php:38`); `lib/Service/CsvReader.php`, which reads an `.xlsx` with aps-common's `XlsxReader` (refused past 20 MB inflated or a million cells); a corrected row judged by the upload's rules (`ImportService::correct`) |
| Export: `GET /export` (`ExportController::plain`), `GET /export/template` (`ExportController::template`, headings only, no data) | editors | `EditorsOnly`; `#[NoAdminRequired]`, `#[NoCSRFRequired]` — a GET download needs it (`ExportController.php:27`); `?format=xlsx` writes a workbook with aps-common's `XlsxWriter`, every cell an inline string, so none runs as a formula; in the CSV, formula cells are defused with aps-common's `Csv::text` (`CsvWriter::write`) and restored on import by `CsvGrammar::unquote`. Test the edges: the round trip, a cell that already starts with `'=`, every exported field |
| OCS `GET /api/v1/medicamentos`, `/medicamentos/{id}`; **`POST /medicamentos`, `PUT /medicamentos/{id}`** (`ApiController`) | reads: logged-in users; writes: editors | `#[NoAdminRequired]`; `EditorsOnly` on writes; writes limited to 20 a minute per user (`lib/Controller/ApiController.php:62-64`); the `OCS-APIRequest` header is the CSRF protection (`:29-35`). **Writes change medications directly, with no review step** (`:190`, `:255`): the most direct path to goal 1. |
| CLI `occ farmacia:import` (`lib/Command/Import.php`) | server operators | shell access |

## Trust boundaries

- **Uploaded Planillas (.xlsx or CSV) are untrusted:** size, inflated size, XML parts, encoding, row count and field content. Formula
  prefixes (`=`, `+`, `-`, `@`, tab, CR) are defused on CSV export and restored on import (see the Export row).
- **Stored text is untrusted on output.** `src/` has no `v-html`, and Vue text binding escapes it.
- **Editors and everyone else.** `EditorsOnly` (`lib/Access/EditorsOnly.php`) lets the members of
  `role-jefe-farmacia` and `role-quimico-farmaceutico`, and Nextcloud administrators, change and export; everyone
  else reads (ADR-0006). Imports pass a staged review (correct, then
  apply); removals are soft (retire and restore). Direct edits, through the medication form
  (`PUT /medications/{id}`) or the OCS API, have no review step.
- **The platform (Nextcloud)** owns authentication, sessions and CSRF tokens.

## Accepted risks

- **An editor changes clinical-safety data with no second review.** A direct edit, in the form or over OCS, takes
  effect at once and leaves its audit line (ADR-0005).
- **Whoever manages the two cargo groups decides who edits.** The groups are the suite's; there is no setting here
  (ADR-0006).
