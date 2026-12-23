# Farmacia — glossary

Cross-repo ADR citations are `repo#ADR-NNNN` (`territorio#ADR-0016`); in-repo citations stay bare. The org-wide decisions live as ADRs in the suite repository (`APS-Conecta/gestion-aio`, `docs/adr/`); cross-app contracts are each app's OpenAPI surface, indexed on the documentation site.

The domain's words, fixed so the code says what the team says. The terms are Spanish because the
screens and the people who read them say them in Spanish; the code around them is English, and
its ADRs cite the terms as written here. _Avoid_ marks a term that must not appear.

**Lista de medicamentos** («Medicamentos», «la lista»): the complete catalogue of medications the CESFAM uses.
_Avoid_: arsenal, stock, inventario, bodega.

**Medicamento**: one row of the Lista de medicamentos: commercial product + active ingredient + presentation
+ coverage and clinical-safety data.

**Concentración**: the strength of a Medicamento: a value as typed («500», «875/125», «1:1.000»),
stored as `mg`, and its **Unidad** (mg, mcg, UI…). The two go together; a Planilla and the records
stored before the Unidad may carry the value alone, which reads «falta la unidad». Nothing converts
between units and none is assumed.

**Categoría terapéutica**: a per-instance vocabulary, seeded with 16 values at install.
_Avoid_: familia, clase ATC (it is not the ATC classification).

**Canal de abastece**: a per-instance vocabulary of where each medication comes from
(URGENCIAS, CECOSF…). It starts empty: each CESFAM defines its own. _Avoid_: proveedor, bodega.

**GES**: an AUGE/GES problem number the medication covers (0..n).

**Restricción**: a condition of use written in free text (0..n).

**Trazador**: a flag marking a medication of monitoring/epidemiological use.

**Sin disponibilidad**: an editor's mark on a Medicamento the pharmacy cannot give, with the date it
began. It counts nothing (ADR-0004): no quantity, note, alternative or end date.

**Nivel de lactancia**: a per-instance vocabulary of breastfeeding advice, most risk first, each with
one of four colours; it starts with «Evitar», «Precaución» and «Compatible». A Medicamento has one or
none. Empty = no data (not the same as compatible).

**Categoría FDA**: A, B, C, D or X in pregnancy. Empty = no data (not the same as safe).

**Nota de embarazo**: optional free text beside the Categoría FDA. A note without a letter is still
«sin dato».

**Nivel de lactancia**: one of the pharmacy's levels of breastfeeding risk, ordered from most to least,
each with a name and a colour (rojo, naranja, verde or gris). An instance is installed with «Evitar»,
«Precaución» and «Compatible». A Medicamento has one or none, and an optional **Nota de lactancia**.
No level is «sin dato», not the same as compatible. The app ships no breastfeeding data.

**Retirar / restaurar**: logical removal and recovery. Nothing is deleted. _Avoid_: eliminar.

**Ficha**: the read-only view of one Medicamento in the right-hand panel, safety first. An editor's
«Editar» turns it into the form.

**Planilla**: the spreadsheet that goes into the app (Excel or CSV) and out of it (CSV). The database
is the source of truth; the Planilla is a projection.

**Lote**: a reviewable and revertible import run, with its author and time.

**Editor**: an account that changes and exports the Lista de medicamentos: a member of `role-jefe-farmacia` or
`role-quimico-farmaceutico`, or a Nextcloud administrator. Everyone else reads (ADR-0006).
