# ADR-0005 — An audited action leaves one line in nextcloud.log

- **Status:** accepted (2026-10-27)
- **Affects:** `farmacia/lib/Controller/MedicationController.php`, `farmacia/lib/Controller/ApiController.php`, `farmacia/lib/Controller/ImportController.php`,
  `farmacia/lib/Service/AuditLog.php`, `farmacia/tests/integration/AuditWiringTest.php`

## Context

ADR-0001 keeps the batch record and a medication's own fields from being an audit log: `updated_at`
and `updated_by` hold only the last change and the account that made it (empty after an occ import),
and the retired flag says neither who nor when. The clinical-safety fields (FDA pregnancy category,
renal adjustment, anticholinergic risk in older adults) are edited directly, in the sidebar and over
OCS, with no review step in between. So who changed what, and when, needs an answer outside the
record.

## Decision

**Each audited action writes one `FARMACIA_AUDIT` line to `nextcloud.log`.**

- Sidebar create, update, retire, restore and the «Sin disponibilidad» mark (`MedicationController`), OCS create, update and
  single-medication read (`ApiController`), and import apply and revert (`ImportController`) each
  write one line through `AuditLog`, which writes it through the app's `Psr\Log\LoggerInterface`
  at `warning`: the lowest level an instance at the default `loglevel` 2 keeps.
- The line carries the action, the actor's uid, the `medication_id` and código (or the
  `batch_id`), the remote IP and the UTC time.
- `AuditLog` owns the line: the actor, the remote IP, the UTC time, the level and the context.
  A controller only says which action happened to which Medicamento or Lote.
- `AuditLog` is a required constructor dependency of each audited controller: the container
  supplies it, or the controller is not built. The logger is `AuditLog`'s dependency.

## Not taken

- Nextcloud's admin_audit app (`CriticalActionPerformedEvent`): the suite installer does not
  enable admin_audit.
- A table: the batch record stays what ADR-0001 says it is.
- No trail: a direct edit of a clinical-safety field would leave no record of who made it.

## Consequences

- Retention is `nextcloud.log`'s: it rotates at `log_rotate_size` (100 MB by default) into a
  single `.1` file, which each rotation replaces. A sustained OCS read load can rotate older lines
  out within days; keeping them longer means log shipping, an ops decision.
- Nextcloud already stamps `user` and `remoteAddr` on every entry; the line makes them explicit
  on routine events, and the log is admin-only.
- Routine events show as warnings in the admin log view and in any alerting keyed on warnings.
