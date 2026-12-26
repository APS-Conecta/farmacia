<!-- aps-agent-rules: start f55540fc5da9596de29fe4dbb6eaa3faaa0cceb9; generated, edit in APS-Conecta/.github -->
<!-- SPDX-FileCopyrightText: 2026 APS Conecta -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# AGENTS.md: APS-Conecta/farmacia

These shared rules are written once in APS-Conecta/.github. The rules of this repo alone sit under "This repo", below the block.

- Language: code, identifiers, comments, tests, commits, PRs and issues are English. Text a person reads is Spanish (es-CL) in «tú». Domain terms keep the spelling `CONTEXT.md` gives them.
- Names: a shipped table, column, route, operation id or API field is never renamed; anything else is renamed only in code the change already touches.
- Change: the smallest change that fixes the root cause. DRY, KISS, YAGNI, SOLID.
- Gate: before a PR, run what CI runs (the "This repo" section lists the commands). A step not run is named in the PR, never reported as passed. Never weaken a gate; fix the input.
- Never hand-edit lockfiles, generated files, or dependency lists outside a ticket that names the dependency.
- One ticket per PR, holding every change its description claims; under 50 added lines of hand-written source (deleted lines don't count; generated output, upstream syncs and text-only rewrites excluded). A text-only rewrite changes only text a person reads (strings, prose and the tests that assert that text), never logic, names or structure.
- Commits and PR titles: English Conventional Commits; trailer `Assisted-by: <agent>:<model>`; author = the identity of `main`'s commits; no `Signed-off-by`; never force-push `main`.
- New files carry SPDX headers (`2026 APS Conecta`, `AGPL-3.0-or-later`).
- Secrets never appear on a command line or in a log.
- Security work starts with the repo's threat model when it has one.
- Cross-repo citations: `APS-Conecta/<repo>#N` and `<repo>#ADR-NNNN`.
- Agent skills: issues on GitHub (`APS-Conecta/farmacia`) through `gh`, see `docs/agents/issue-tracker.md`; canonical triage labels, see `docs/agents/triage-labels.md`; `CONTEXT.md` plus `docs/adr/`, see `docs/agents/domain.md`.
- `docs/agents/` and `.github/workflows/aps-agent-rules.yml` are rendered with this block from APS-Conecta/.github: edit them there.
<!-- aps-agent-rules: end -->

## This repo

- Gate: what `ci.yml`, `release.yml`, `aps-agent-rules.yml`, `aps-voice-check.yml` and `aps-loading-check.yml` run. This repo uses npm, not pnpm:
  `git clone --depth 1 https://github.com/APS-Conecta/aps-common.git ../aps-common` if it is missing;
  `make aps-drift`; `npm ci`; the org's shared style check at the commit the `style` job of
  `.github/workflows/ci.yml` pins; the org's voice check at the commit and over the paths `aps-voice-check.yml` names; the org's agent rules check at the commit
  `.github/workflows/aps-agent-rules.yml` pins; the org's loading check at the commit `aps-loading-check.yml` pins, over the whole checkout;
  `npm test`; `npm run build`, then assert `js/farmacia-main.js`
  and its `.LICENSE.txt` exist; then `make test`; `make instance-up && make smoke`, then
  `make deps && make integration` on the same instance, then `make instance-clean`.
- Code style: one per language, each language's standard tool as shipped (rule 13 of «Estándares de código»):
  `make style`, the first step of `make test`, checks it, and `make format` writes what the tools fix;
  `ci.yml` fails while they have something to write.
- `src/` changed → `npm run build`: `js/` is build output, untracked. Never commit `*.js.map` or `node_modules/`.
- Generated files: `openapi.json` comes from `ApiController` through `scripts/openapi.sh` (`make smoke` fails on
  drift); aps-common's copies `src/aps/`, `vendor/aps/common/src/` and `tests/stubs/OC/Hooks/Emitter.php` change
  only through `make aps-sync`.
- A change's note goes in `changelog.d/<issue number>.md`: English bullets, each ending in its (#issue), under the Keep a
  Changelog heading they belong to (`### Added`, `### Changed`, `### Fixed` or `### Removed`). The release folds the
  notes into `CHANGELOG.md`.
- Text a person reads is a string literal; this app uses no `t()` / `$l->t()`, so do not introduce them.
- `Medication*` (classes and tables) is this repo's code spelling of *Medicamento*: keep it.
