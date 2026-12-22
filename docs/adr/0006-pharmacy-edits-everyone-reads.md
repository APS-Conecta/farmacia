# ADR-0006 — Pharmacy edits, everyone reads

- **Status:** accepted (2026-12-22)
- **Affects:** `farmacia/lib/Access/Access.php`, `farmacia/lib/Access/EditorsOnly.php`, `farmacia/lib/Controller/PageController.php`

## Context

Any account could change a dose or a renal adjustment, by accident included. A clinician trusts
those fields, so who may change them is the app's main integrity control (APS-Conecta/farmacia#192).

## Decision

**The members of `role-jefe-farmacia` and `role-quimico-farmaceutico`, and Nextcloud
administrators, edit. Everyone else reads, `role-tens-farmacia` included.**

- The groups are the cargo groups the suite's Provisionador creates. There is no setting for them.
- One check, the `EditorsOnly` middleware, stands in front of every controller: every write, the
  whole import, the export and the retired list are for editors. Only the page and the OCS reads (a
  retired record by id included) are open to every account: a route the middleware does not
  name as open is for editors.
- A refusal is 403 with a Spanish sentence.
- The page tells the browser whether the viewer edits, and gives a reader no retired record.
- The occ command keeps the shell as its guard.

This replaces the open-edit rule, where retirement and the staged import review were the only
safety net. Both stay, as recovery for what an editor does.

## Consequences

- An establishment with nobody in either group is edited only by its administrators.
- An API consumer that writes needs an editor's account.
