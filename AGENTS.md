# AGENTS.md — Centrix ERP backend API

Guidance for AI agents and automated contributors working in this repository
(Laravel 12, `lovable/pos-erp-api`). Read this before making changes.

## HARD RULE: no breaking changes

**Every change must be backward compatible. This is a non-negotiable, hard
constraint — not a preference.** It applies to all agents, all tasks, and all
tools, including performance work, refactors, cleanups, and "obvious" fixes.

A change is a breaking change — and is therefore **forbidden unless the user
explicitly approves it in writing for that specific change** — if it does any of:

- Alters an existing HTTP API response shape: removing a field, renaming a
  field, changing a field's type, or changing its meaning. Adding a new optional
  field is allowed; a field moving from present to absent is not.
- Changes the semantics of an existing endpoint (status codes, auth/permission
  requirements, pagination, filtering, sorting, error contracts).
- Changes a public method signature in a way that is not source-compatible for
  existing callers. New parameters must be optional and trailing, with a default
  that preserves current behavior. Widening a parameter type (e.g. `User` →
  `?User`) is allowed; narrowing it is not.
- Changes database schema destructively: dropping or renaming a column/table/
  index, narrowing a type, or adding a non-nullable column without a safe
  default and backfill. New migrations must be additive and reversible.
- Changes observable behavior of a shared service, event, job, queue name,
  cache key shape, or config default that other code or deployments rely on.
- Removes or renames a config key, env var, console command, or route.

When a genuine improvement would require a breaking change:

1. Do **not** make it silently.
2. Implement the non-breaking version if one exists (optional param, additive
   column, new method alongside the old one, dual-write/dual-read).
3. If no non-breaking path exists, stop and surface the trade-off to the user
   with the specific break and a migration plan. Only proceed on explicit
   approval.

Guard rails for this rule:

- Prefer additive over mutating. New optional parameters, new methods, new
  columns, new indexes.
- Keep existing tests passing without modifying them to accommodate a changed
  contract. If a test must change because the contract changed, that is a signal
  you are making a breaking change — reconsider.
- Database index additions and query rewrites that return identical results are
  the preferred shape of performance work here.

## HARD RULE: oracle validation before commit or push

**No code fix is committed or pushed until the oracle has validated it. This is a
non-negotiable, hard constraint — not a preference.** It applies to every change
that alters behavior: bug fixes, performance fixes, refactors, and migrations.

The required order is:

1. Implement the fix.
2. Self-check: `php -l` on changed files, run the relevant tests where possible,
   and confirm the change is non-breaking per the rule above.
3. **Hand the full diff to the oracle for a read-only validation pass.** The
   oracle must assess correctness, breaking-change risk, and any missed context,
   and return a per-fix verdict (APPROVE / APPROVE WITH NITS / BLOCK) with
   file:line evidence.
4. Resolve every BLOCK and every actionable nit, then re-validate if the change
   was material.
5. Only after oracle sign-off: `git add` the intended files and `git commit`.
   Only `git push` when the user has asked for it.

Scope and exceptions:

- A **BLOCK** verdict stops the commit. Do not commit around it; fix the cause.
- If the oracle is unavailable, stop and tell the user rather than committing
  unvalidated code.
- Docs-only changes (Markdown, comments, this file) and read-only review
  artifacts do not require oracle validation, but any code or migration does.
- The user may explicitly waive validation for a specific change in writing;
  absent that, validation is mandatory.

## HARD RULE: keep the work log and read it first

**Multi-step investigations and performance/infra work must be recorded in a dated
work log under `docs/operations/`, and the next session must read the most recent one
before starting related work.** This is how context carries across sessions — do not
re-derive what a prior session already established.

- The current work log is `docs/operations/WORKLOG_2026-11-28_PERF.md`. Read it (and
  any newer `WORKLOG_*`) at the start of any performance, database, or infra task to
  learn what was shipped, what was deliberately left unchanged and why, which commits
  are deployed, and where to pick up.
- **Append** to the active work log as you go — new findings, commits (with hashes),
  deploy status changes, and resolved/open threads. Do not rewrite or delete prior
  entries; they are the audit trail.
- Start a **new** dated `WORKLOG_<date>_<topic>.md` only for an unrelated effort, and
  cross-reference the previous one if it continues a thread.
- Record enough that a cold session can reproduce the evidence: data sources (which
  telemetry tables, which logs, how to reach the DB host), the decision and its
  rationale, and the next step. A conclusion of "investigated, no change, because X"
  is as important to record as a fix.

## Production safety

- **Never run destructive database commands** against anything that is not a
  dedicated `*_test` database: `migrate:fresh`, `migrate:refresh`,
  `migrate:reset`, `migrate:rollback`, `db:wipe`. These are blocked in
  production unless `DB_ALLOW_DESTRUCTIVE_COMMANDS=true` (emergency only). Use
  `php artisan migrate --pretend` then `migrate --force` on production.
- Migration PHP files must be committed and pushed **before** deploy, or
  `migrate --force` has nothing to run and new code hits "Unknown column".
- Treat production data and the production/infra hosts as **read-only** unless
  the user explicitly asks for a write. Performance reviews are read-only:
  `EXPLAIN`, `SHOW VARIABLES/STATUS`, `performance_schema`, slow logs.
- Do not commit secrets. Credentials and inventory live outside this repo.

## Multi-tenancy

- Almost every table is scoped by `organization_id` (and often `branch_id`).
  Any new query, index, or report must preserve tenant and branch scoping.
  Never introduce a cross-tenant read or a query that can leak another org's or
  branch's rows. New composite indexes should lead with `organization_id` where
  the access pattern is tenant-scoped.

## Testing and verification

- Gates (CI and local): `php artisan test --testsuite=Smoke --fail-on-skipped`
  and `--testsuite=Critical --fail-on-skipped`. Full `Unit` / `Feature` run
  locally / nightly. See `README.md` for DB setup (`pos_erp_test`).
- Before claiming a change works, verify it: run the relevant tests, or exercise
  the real surface (query tool, endpoint). `php -l` is a floor, not proof.
- For performance changes, confirm the rewritten query returns identical rows
  and compare rows-examined / timing against the original.

## Workflow

- CI: `ci.yml` runs `composer audit` + Smoke + Critical on every push/PR.
  `docker-publish.yml` builds/pushes the image (no tests). `promote-to-main.yml`
  governs promotion. Confirm which branch deploys before pushing.
- Code commits require oracle sign-off first (see the oracle-validation hard
  rule); push and open PRs only when the user explicitly asks. Stage only
  intended files; never commit generated artifacts, `.omo/`, or local scratch.
- Use Conventional Commit prefixes (`fix:`, `feat:`, `perf:`, `refactor:`,
  `docs:`), matching existing history.

## Docs

- Architecture: `docs/ARCHITECTURE.md`. Module config: `config/erp.php`.
  Schema: `database/sql/schema.sql`. Operations runbooks and performance
  reviews: `docs/operations/`.
- Cross-session work logs: `docs/operations/WORKLOG_*.md` — read the most recent
  before related work (see the work-log hard rule above).
