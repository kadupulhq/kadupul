# Kadupul Agent Instructions

This file is the canonical repository guidance for AI assistants. Read it before
making changes. Keep shared repository policies here; `CLAUDE.md` is an entry
point and must not duplicate them.

## GitHub metadata

- Always add appropriate metadata when creating or updating pull requests and bug
  issues. Use existing labels for the target branch, affected technology, and
  change type; bug issues must include `bug`.
- Add applicable existing milestones and projects, and link related issues or
  pull requests. Do not invent milestones, project membership, or ownership.
- Main migration work uses `branch:main`; leave LTS unchanged unless explicitly
  requested.

## GitHub review feedback

Always address pull-request feedback using GitHub's native review workflow,
including feedback from people, Copilot, Sonar, and other automated checks.

- Read the current review threads, review summaries, and check results before
  making changes. Investigate findings rather than accepting or dismissing them
  automatically.
- For valid findings, add focused regression coverage where practical, implement
  the fix, run relevant checks, and push the fix to the PR branch.
- Reply in the original review thread with the fixing commit and verification
  evidence. For feedback without a thread, comment on the PR and link the finding
  or failed check. A chat summary is not a substitute for a GitHub response.
- Resolve a review thread only after its fix is pushed and verified, or after
  providing concrete evidence that the finding is stale or inapplicable. Leave
  uncertain findings open and ask a focused question in the thread. Never
  blanket-resolve threads or dismiss scanner alerts merely to obtain green checks.
- Let new scans confirm scanner fixes. If a false-positive dismissal is warranted,
  record the specific rationale in the scanner's native review mechanism when
  available; do not treat resolving a PR conversation as resolving a scan alert.
- Request re-review through GitHub's reviewer controls/API after addressing the
  feedback. Recheck new reviews and CI on the latest commit and iterate as needed.
- Merge only when authorized, required approvals are satisfied, and applicable CI
  and quality gates pass on the latest head. Do not bypass protections or
  self-approve. Report pending reviews, failed checks, and remaining findings
  honestly.

## Current main architecture and verification

Main combines Symfony 7.4 services in `src/`, routes/configuration in `config/`,
and browser entry points in `public/` with legacy PHP web, poller and CLI
contracts. Preserve adapter/compatibility boundaries during migration; a modern
service's presence does not authorize deleting its legacy counterpart.
`mise.toml` pins PHP, Node and Python. Never merge Cacti upstream wholesale into
main; inspect/cherry-pick only relevant compatible changes. LTS is a separate
maintenance boundary and is unchanged unless the task names it.

Run `mise exec -- composer install` for locked PHP dependencies,
`mise exec -- composer test` for the root Symfony test suite, and
`mise exec -- npm ci`, `mise exec -- npm test`, `mise exec -- npm run build`
for managed frontend assets. Install/test operations can rebuild generated
assets; do not stage dependency trees or incidental output. Read `Makefile`
before behavioral tests: `mise exec -- make test-harness-selftest` tests the
harness; `make test-characterization` needs disposable Docker/database fixtures.
Review golden changes explicitly rather than regenerating them to hide drift.

Preserve session/resource authorization, remote-poller scope, database/RRD
integrity, backups and TLS. Never run installers, migrations, pollers or restores
against production during routine checks. Local source scans and generated
framework/configuration assets do not prove runtime acceptance. Keep existing
review-thread, DCO, formatting-migration and required-check rules intact.

## Project identity

Use Kadupul in project-facing content. Keep licensing information and one brief
fork statement in the README. Do not add optional individual-credit lists or
project-origin narratives. Preserve required copyright, license, and warranty
notices, including display constants. Preserve compatibility identifiers.

## Do not commit

The following paths are local developer tooling state and must not be committed:

- `.claude/`: Claude Code session state, sub-agent worktrees, hook cache
- `.omc/`: oh-my-claudecode orchestration state
- `.worktrees/`: local `git worktree` trees used for parallel experiments
- `notepad.md`: ad-hoc scratch file

If these paths appear in a proposed commit or PR diff, inspect how they entered
Git's index. Unstage only accidental additions from the current task; preserve
local files and unrelated user changes.

## PHP runtime

- `1.2.x` / `feat/*-1.2.x` install on PHP 8.1 or newer (`composer.json` asks
  for `>=8.1`) and are tested from 8.1 up, so 8.1 syntax such as enums,
  `readonly` properties and `never` is available; anything newer is not.
- `1.2.x` is a point-release branch.  Prefer the construct already used around
  the code you are editing over a newer equivalent, and keep a syntax change
  out of a bug fix.  That is a review-noise argument, not a compatibility one.
- `main` targets PHP 8.4.1+; use the development runtimes pinned in `mise.toml`.
- Symfony code uses framework services; the wrappers below apply to legacy code.

## Application idioms

Use the house wrappers instead of raw equivalents:

| Prefer | Avoid |
|---|---|
| `cacti_sizeof($x)` | `count($x)` / `sizeof($x)` |
| `cacti_count($x)` | same |
| `html_escape($s)` / `htmle($s)` | `htmlspecialchars($s)` |
| `html_escape_request_var('k')` / `htmlerv('k')` | manual escape of `$_REQUEST['k']` |
| `get_filter_request_var('id')` / `gfrv('id')` | `(int) $_REQUEST['id']` |
| `get_request_var('k')` / `grv('k')` | `$_REQUEST['k']` |
| `get_nfilter_request_var('k')` / `gnrv('k')` | unfiltered `$_REQUEST['k']` |
| `is_request_var_set('k')` / `isrv('k')` | `isset($_REQUEST['k'])` |
| `CACTI_SERVER_OS` | `DIRECTORY_SEPARATOR` / platform sniffing |
| `CACTI_PATH_BASE` / `$config['base_path']` as supported by the target branch | hardcoded repo paths |
| `db_fetch_cell_prepared(...)` | string-interpolated SQL |
| `db_qstr_rlike($s)` | manual `'RLIKE ' . db_qstr(...)` |
| `cacti_escapeshellarg($s)` | `escapeshellarg($s)` |
| `cacti_escapeshellcmd($s)` | `escapeshellcmd($s)` |

## Style

- On `main`, PHP files move to PHP-FIG PER-CS 2.0, as configured in
  `.php-cs-fixer.php`, one file at a time.  Files already on PER-CS and new
  files the Finder includes (not `include/vendor` or `tests/Fixtures`) must
  stay formatted.  A small change to a file that is not converted
  yet may keep its current formatting; the style check skips it.  No drive-by
  reformat.
- Convert a file in its own commit, separate from any behaviour change.  That commit changes whitespace only; `array()` to `[]`, trailing
  commas and other token changes go in separate commits.
- Run `tests/tools/check_php_style.sh` before pushing.  It checks the PHP files
  changed since `origin/main` that were already formatted at the merge base,
  new files, and whitespace-only conversions, and CI runs the same script.  A few files
  need `php-cs-fixer fix` twice before the check passes.
- `lts/1.2` keeps upstream Cacti formatting (tabs, same-line function braces)
  so upstream fixes cherry-pick cleanly.  Do not reformat files there.
- Do not rewrite unrelated files, including `api_aggregate.php`,
  `lib/api_aggregate.php`, and `lib/aggregate.php`.
- One blank line after a function closing brace.
- Long lines in `locales/po/*.po` are intentional.  Do not rewrap at 80 cols.

## Security

- Never `include`/`require` a path that came from request data without routing
  it through `validate_path_within` or `validate_relative_path_within`.
- Never compose a shell command by string concatenation.  Use `cacti_exec()`,
  `cacti_exec_string()`, or per-arg `cacti_escapeshellarg()`.
- Never compose an LDAP filter by string concatenation.  Use
  `cacti_ldap_filter($template, $vars)`.
- Every `ORDER BY` clause that references a request value must pass through
  `cacti_validate_sort_column($col, $allowed, $default)` with an explicit
  per-page allowlist.
- Every `RLIKE` clause must use `db_qstr_rlike($s)`; do not build RLIKE
  strings manually.
- Every HTTP fetch of an outbound URL must go through `cacti_http()` (which
  forces TLS peer verification, disables redirects, and optionally enforces
  a host allowlist).

## Static analysis

New code in `src/` must pass PHPStan at level max without adding to
`phpstan-baseline.neon`, and `deptrac.yaml` without violations. Run
`make analyse` before pushing. Do not baseline a Deptrac violation; fix the
dependency or raise it for review.

## Commit messages

- Conventional Commits format: `fix(area): short description`,
  `feat(area): ...`, `security(area): ...`.
- One commit = one intent. Keep behavior changes and their regression tests
  together; commit formatting-only conversions separately.
- Keep commit bodies brief and specific, usually 1-3 lines.
- Pace commits or squash related intermediate work before the first push;
  do not publish bursts of incidental commits.
- Do not attribute commits to AI assistants.
- Match the existing style of `git log --oneline -30` before writing your
  message.

## PR hygiene

- One clear purpose per PR.  If you are tempted to say "while I was in there I
  also fixed …", that is a separate PR.
- Do not include `include/vendor/**` in a PR diff unless the PR is an
  intentional dependency bump. If vendor changes appear, inspect their origin
  and remove only incidental changes introduced by the current task. Preserve existing user changes; do
  not restore the directory wholesale from a different branch.
- Rebase cleanly before pushing.  Force-pushes are fine with
  `--force-with-lease`; never use bare `--force`.
- Keep review replies concise while including the fixing commit and
  verification evidence required by the review-feedback section.
- Prefer a short paragraph for small PR descriptions; use the repository
  template when required.

## What lives where

- `lib/functions.php`: core helpers (escaping, redaction, session, path)
- `lib/auth.php`: session and lockout logic; `cacti_authorize_resource`,
  `cacti_authorize_has_realm` live here
- `lib/database.php`: `db_qstr`, `db_qstr_like`, `db_qstr_rlike`
- `lib/ldap.php`: LDAP helpers; `cacti_ldap_filter` at the bottom
- `lib/import.php`: package import; the path-traversal hardening lives here
- `lib/html_utility.php`: `validate_redirect_url`, `get_order_string`
- `lib/html_form.php`: form rendering (careful: tooltips render HTML by
  design on some fields, see maintainer feedback on #7054)

## Contact and review

- Project contacts and review: https://github.com/kadupulhq/kadupul
- Follow this repository's CODEOWNERS and contribution guidance for reviews.
- When in doubt, open a draft PR and ask before you rebase across 60 files.
