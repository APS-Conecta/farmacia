<!-- aps-agent-rules: start 683480799c1ec8bc422e3ac1b5788e418bba62ff; generated, edit in APS-Conecta/.github -->
<!-- SPDX-FileCopyrightText: 2026 APS Conecta -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# AGENTS.md: APS-Conecta/farmacia

These shared rules are written once in APS-Conecta/.github. The rules of this repo alone sit under "This repo", below the block.

- Language: code, identifiers, comments, tests, commits, PRs and issues are English. Text a person reads is Spanish (es-CL) in «tú». Domain terms keep the spelling `CONTEXT.md` gives them.
- Names: a shipped table, column, route, operation id or API field is never renamed; anything else is renamed only in code the change already touches.
- Change: the smallest change that fixes the root cause. DRY, KISS, YAGNI, SOLID.
- Gate: before a PR, run what CI runs (the "This repo" section lists the commands). A step not run is named in the PR, never reported as passed. Never weaken a gate; fix the input.
- Never hand-edit lockfiles, generated files, or dependency lists outside a ticket that names the dependency.
- One ticket per PR, holding every change its description claims; under 50 lines of hand-written source (generated output and upstream syncs excluded).
- Commits and PR titles: English Conventional Commits; trailer `Assisted-by: <agent>:<model>`; author = the identity of `main`'s commits; no `Signed-off-by`; never force-push `main`.
- New files carry SPDX headers (`2026 APS Conecta`, `AGPL-3.0-or-later`).
- Secrets never appear on a command line or in a log.
- Security work starts with the repo's threat model when it has one.
- Cross-repo citations: `APS-Conecta/<repo>#N` and `<repo>#ADR-NNNN`.
- Agent skills: issues on GitHub (`APS-Conecta/farmacia`) through `gh`, see `docs/agents/issue-tracker.md`; canonical triage labels, see `docs/agents/triage-labels.md`; `CONTEXT.md` plus `docs/adr/`, see `docs/agents/domain.md`.
- `docs/agents/` and `.github/workflows/aps-agent-rules.yml` are rendered with this block from APS-Conecta/.github: edit them there.
<!-- aps-agent-rules: end -->

## This repo

# AGENTS.md — Farmacia

The CESFAM's medication vademécum, a Nextcloud app: the formulary with its clinical-safety information (FDA pregnancy category, renal adjustment, anticholinergic risk in older adults) — no patient data, no stock.

## Working rules

- **Names:** code is English, but a domain term keeps the spelling `CONTEXT.md` gives it
  (`AbasteceController`, not `SupplyController`). Rename an existing name only inside code a change already
  touches, and never a table, column, route, controller action (an OpenAPI operation id) or API field.
  `Medication*` (classes and tables) is this repo's established code spelling of *Medicamento*: keep it.
- **Threat model:** read `docs/threat-model.md` before any security work.
- **Code style:** one per language, each language's standard tool as shipped (rule 13 of «Estándares de código»):
  `make style`, the first step of `make test`, checks it, and `make format` writes what the tools fix. aps-common's
  copies stay out. The theme check is the org's shared style check, the `style` job of `.github/workflows/ci.yml`.
- **Gate before opening a PR** — what `ci.yml` and `release.yml` run. This repo uses **npm**, not pnpm:
  `git clone --depth 1 https://github.com/APS-Conecta/aps-common.git ../aps-common` if it is missing — aps-common is
  private, so if the clone fails, skip the steps that need it and list them as not run; never edit a workflow to work around it;
  `make aps-drift`; `npm ci`; the org's shared style check at the commit the `style` job of
  `.github/workflows/ci.yml` pins; `npm test`; `npm run build`, then assert `js/farmacia-main.js` and its
  `.LICENSE.txt` exist (never committed — the release packs them); then
  `make test` — after `npm test`, since it copies a node:test file into `vendor/` that `npm test` would then fail on;
  `make instance-up && make smoke`, then `make instance-clean`.
  A step you could not run is named in the PR, never reported as passed.
- **`src/` changed → `npm run build`**: `js/` is build output, ignored — nothing to commit. The release
  workflow builds the bundle before packing, and CI fails a PR whose build produces no bundle.
  Never commit `*.js.map` or `node_modules/`.
- **Never edit** `package-lock.json`, `composer.lock`, the dependency lists
  in `package.json`/`composer.json`, `openapi.json` (generated from `ApiController` by `scripts/openapi.sh`;
  `make smoke` fails on drift), or the aps-common copies `src/aps/`, `vendor/aps/common/src/`, `tests/stubs/OC/Hooks/Emitter.php`.
- **Strings:** what a person reads — templates, exception messages shown to the user — is Spanish, written as literals the
  way the surrounding code does; this app uses no `t()` / `$l->t()`, so do not introduce them. Code, comments, commits and PR text English.
- **One concern per PR**, under 50 lines of hand-written source (rebuilt bundle excluded), and it contains every change
  its description claims.

## Agent skills

### Issue tracker

GitHub Issues on `APS-Conecta/farmacia`, via the `gh` CLI. See `docs/agents/issue-tracker.md`.

### Triage labels

Canonical vocabulary, unmodified: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`,
`wontfix`. All five exist on the repo. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: [`CONTEXT.md`](CONTEXT.md) for the vocabulary, [`docs/adr/`](docs/adr/) for the
decisions. See `docs/agents/domain.md`.
