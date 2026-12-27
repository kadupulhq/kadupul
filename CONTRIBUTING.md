# Contributing

Discuss substantial changes in the issue tracker before implementation. Keep each
pull request focused on one purpose and target the Kadupul repository.

## Changes and validation

Match the surrounding code and repository formatting rules. Preserve public
interfaces unless a change includes a documented migration. Avoid unrelated edits.

On `main`, PHP files move to PHP-FIG PER-CS 2.0 one file at a time. A file that
is already PER-CS formatted and every new PHP file outside `include/vendor` and `tests/Fixtures` must stay formatted. A small
change to a file that is not converted yet may keep its current formatting;
converting a file is its own whitespace-only change, which must convert it
completely. `tests/tools/check_php_style.sh` applies these rules. The `lts/1.2`
branch keeps upstream Cacti formatting.

Reproduce a bug before fixing it, verify the changed behavior, and include the
validation commands and results in the pull request.

### Generated files that follow a PHP change

Several checked-in files are derived from the PHP source. A change that moves lines
or touches the files below fails CI until they are refreshed, and a rebase over a
change to the same files needs them regenerated, not merged by hand. Run these from the
repository root with the PHP and Python versions the repository selects through `mise`.

| Changed | Refresh | Verify |
| --- | --- | --- |
| Lines move in a file listed in `tests/security/baselines/sink_inventory.baseline.tsv` or `architectural_hotspots.baseline.tsv` | Build with `tests/security/build_sink_inventory.sh` or `build_architectural_helper_report.sh --hotspots`, sort with `LC_ALL=C sort`, and replace only the changed file's lines | `tests/security/verify_sink_inventory.sh`, `verify_architectural_hotspots.sh` |
| A page, include or other file whose gate is classified in `tests/security/baselines/entry_points.baseline.tsv` | Read the diff, then regenerate with `tests/security/build_entry_point_inventory.py`. For `lib/auth.php` the reviewed hash is in `tests/security/classify_entry_points.php`. | `tests/security/verify_entry_point_inventory.sh` |
| A translatable string, or adding, removing or renaming a file that has one | `locales/build_gettext.sh` (not `update-pot.sh`, which drops historical identities). Catalogs record file-only references (`#: lib/foo.php`), so moving lines needs no refresh. Catalog order still follows line order within a file, so a move that swaps two messages in one file reorders their blocks on the next rebuild; the verifier compares sets and accepts either order. The build leaves `POT-Creation-Date` out, so a rebuild with no string change leaves the catalogs untouched. | `tests/security/verify_gettext_catalogs.py` |
| A `set_config_option()` call whose key names a run, a last time or a stamp, with an `exit`, a `die` or a call to a function that never returns still able to follow in the same function or script, including on a later iteration of a loop | Move the call after the work it records. The check is a heuristic, not proof: it does not follow method or dynamic calls, exceptions, `goto` or recursion. If the order is intended, add the row with `php tests/security/check_marker_before_exit.php --write-baseline` and explain it in the pull request. Rows are keyed by file, scope and key, so moving lines does not change them. | `php tests/security/check_marker_before_exit.php` |
| A function in `lib/functions.php` | `php tools/functions-inventory.php` | `php tools/functions-inventory.php --check` |
| A new legacy regression or database test | Register it in `tests/phpunit-spikekill.xml`, or `tests/phpunit-database.xml` if it needs a database. Write the path relative to `tests/` with no leading `./`. | CI checks the legacy JUnit reports with `tests/tools/verify_pest_inventory.php`. The database matrix runs `phpunit-database.xml` directly. |

Pest discovers Symfony tests under `tests/Symfony` through `phpunit-symfony.xml`.
Use [the test guide](tests/README.md) to choose the right suite and install
both sets of locked dependencies.

The entry-point classifier can run out of memory under the default `memory_limit`
when run locally; set `memory_limit=-1` for that command. A reviewed hash records that a
person read the file, so update it only after reading the diff, and say so in the pull
request. Report the PHP version a result came from.

### Local Git hooks

Enable the repository-owned hooks once per clone:

```sh
.githooks/install
```

The pre-commit hook validates staged content only: whitespace errors, PHP
syntax under PHP 8.4.25 selected through `mise`, and the same PER-CS migration
policy used by CI. It does not rewrite the index or working tree. During a
merge it syntax-checks eligible staged PHP from every incoming parent too.
Whitespace and formatting checks apply to locally authored or conflict-resolved
content; files copied unchanged from an incoming parent retain their existing
whitespace and format. Syntax checks read the index and do not rewrite files.

The commit-message hook enforces Conventional Commit subjects and a DCO
`Signed-off-by` trailer. Use `git commit -s`; merge commits are exempt because
Git generates their messages and the merged commits retain their attestations.

Install php-cs-fixer 3.95.27 on `PATH`, or set `PHP_CS_FIXER` to that pinned
executable. GitHub CI remains authoritative and must pass before merge. Local
AI-review tools are intentionally not required by these hooks.

### CI PHP version evidence

Jobs that use setup-php select a minor series and register the preserved binary
under its reported stable patch version. `tests/tools/register_ci_php.sh` rejects
an unexpected series and verifies the selected interpreter through mise before
publishing `KADUPUL_CI_PHP_VERSION` to later steps. These jobs pass that version
to their consumers; the hook tests separately install and assert PHP 8.4.25.

## Flaky tests and quick local selection

`python3 tests/tools/select_tests.py origin/main` lists the registered legacy tests that
name a file your change touches since the merge base, committed or not, including
untracked files, with a Pest command to run just those. It is a
shortcut for local feedback; CI still runs every registered test.

The weekly **Flaky tests** workflow (also runnable from the Actions tab) runs the legacy
suite four times on one commit: twice in file order and twice in seeded random order.
`tests/tools/flaky_report.py` compares the runs. A test that fails in one run and passes
or is skipped in another is flaky; a test that fails in every run is broken. Either makes the workflow
red without blocking pull requests. The random seeds are printed in the run log, so
`vendor/bin/pest ... --order-by=random --random-order-seed=<seed>` reproduces an
order-dependent failure.

## Pest profiling and isolated parallel feedback

Install the locked application and test dependencies before running these tools.
Install the Python XML parser with
`mise exec -- python -m pip install --require-hashes -r tests/tools/requirements.txt`.
`mise exec -- python tests/tools/run_pest.py profile --junit /tmp/pest-profile.xml`
runs the full serial suite and prints the slowest cases. `parallel` runs the
reviewed inventory in `tests/phpunit-parallel.xml` with two workers by default.
Use a fresh JUnit path: the runner refuses to overwrite earlier evidence.

Run `mise exec -- python tests/tools/test_run_pest.py` after changing the runner
or inventory. It checks serial/parallel discovery parity, empty selections,
failure outcomes and report preservation. The parallel feedback lane does not
replace full serial coverage, database, browser or deployment checks.
The manually dispatched `Pest profiling` workflow retains its report and log.

## Mutation testing on changed lines

The advisory `Mutation testing (advisory)` workflow runs
[Infection](https://infection.github.io/) on the lines a pull request adds or
modifies under `src/`, and lists in the job summary each mutant no test
detected, with its diff. A surviving mutant is a change to the code that the
tests do not notice: add an assertion that fails for it, or explain in the
review why the behavior does not matter. Survivors never fail the job; it fails
only when the tool breaks, for example when the initial test run fails or runs
no tests, or Infection writes no report. The check is not required.
Infection mutates only added and modified files, so a file moved and edited
under `src/` is not mutated; the summary lists such files under "Renamed files
not mutated" so that a refactor's clean result is not read as coverage.

Coverage comes from the Symfony Pest suite in `phpunit-symfony.xml`. Legacy files
are not mutated: the Pest suite evaluates extracted source through
`tests/Helpers/PhpSource.php`, so its coverage cannot be attributed to them.

To run it locally, install both Composer projects and the built assets as for
`composer test`, the Python XML parser from `tests/tools/requirements.txt` (see
above), and load the pcov or Xdebug coverage driver. Then compare with the
branch the change targets:

```sh
mise exec -- python tests/tools/mutation_changed_lines.py --base origin/main
```

The summary and Infection's JSON, text and HTML reports are written to
`var/infection/`. Options after `--` go to Infection unchanged. The wrapper
runs Infection with one thread by default because the tests share `var/cache`;
`--threads` overrides it. Run
`mise exec -- python tests/tools/test_mutation_changed_lines.py` after changing
the wrapper.

## Changelog

A pull request that changes behaviour describes it in a changelog fragment, a
new file `changelog.d/<slug>.<category>.md`, rather than in `CHANGELOG.md`.
Every pull request used to append to the same `[Unreleased]` list, so each merge
made the others conflict; separate files do not. The slug is lower-case letters,
digits and hyphens, such as the issue number or a short name for the change. The
category is `added`, `changed`, `deprecated`, `removed`, `fixed`, `security` or
`tests`. The file holds one or more Markdown list items written as they should read
in the release notes, with continuation lines indented by two spaces and no
headings. [changelog.d/README.md](changelog.d/README.md) has an example.

The `Changelog` check fails a pull request that changes anything other than
documentation, CI or contributor hooks without adding or editing a fragment.
Editing `CHANGELOG.md` directly still passes, so an existing entry need not be
converted, but it will conflict again whenever another pull request edits the
same lines. Apply the `no-changelog` label to a change with nothing to report. The
check reads labels from the event, so after adding the label push again or close and
reopen the pull request; rerunning the job replays the unlabelled event. Run
`python3 tools/changelog.py check` to validate fragments locally and
`python3 tools/changelog.py preview` to see the pending entries.

Describe an undisclosed vulnerability only as [SECURITY.md](SECURITY.md) allows;
a fragment is public as soon as the pull request is.

## Commits

Use Conventional Commits and sign off every commit with `git commit -s` under the
[Developer Certificate of Origin](https://developercertificate.org/).

## GitHub workflow

Use GitHub's documented workflow and this repository's conventions for issues,
pull requests, reviews, discussions, releases, and project boards. Check the
contribution guide, templates, labels, branch protections, code-owner rules,
and release guidance before changing GitHub records. Use GitHub's normal UI,
CLI, or API paths so changes retain their review and audit trail.

Make issues and pull requests actionable and fully described. Use a specific
title and the applicable template; include the affected branch or release,
reproduction steps and expected versus actual behavior for bugs, verification
evidence for code changes, and links to related issues and pull requests. Apply
existing labels that accurately describe type, subsystem, security relevance,
and target branch. Preserve valid metadata; do not guess assignees, milestones,
projects, or release commitments.

Review the current diff, head commit, checks, and review threads before acting
on a pull request. Address actionable feedback with evidence and request
re-review after changes. Merge only when current-head checks pass, actionable
threads are resolved, and required independent approvals and repository rules
are satisfied. Do not bypass protections or self-approve. Use least-privilege
permissions and never put secrets in GitHub records, logs, or commits.

Before handing off or merging a GitHub change, verify its title, description,
labels, issue links, head commit, checks, review state, and thread-resolution
state using GitHub's records.

### Classifying bugs

The bug report form asks for the defect type, qualifier, trigger and origin from
IBM's Orthogonal Defect Classification (Chillarege et al., IEEE TSE 1992). Reporters
may leave them empty. When a fix is known, replace the `_No response_` under each
field in the issue body, and add the same `### Defect type` / `### Defect qualifier` /
`### Trigger` / `### Origin` sections to issues filed without the form. Use one of the
form's options, in full or as the short name before the parentheses; anything else
counts as `other`. Only the first section of each name outside a fenced code block
counts, so a section added below the form's own is ignored. Count them with:

    gh issue list --label bug --state all --limit 1000 --json number,title,state,body > bugs.json
    python3 tools/odc_summary.py bugs.json

## Documentation and security

Verify documentation against the implementation and use material whose license
permits its inclusion. Follow [SECURITY.md](SECURITY.md) for vulnerabilities.

## Choosing commits for a retrospective review

`python3 tools/review_risk.py origin/main~100..origin/main` ranks a range of
commits by signals that predicted defects in published studies:
- relative churn and spread (Nagappan & Ball, ICSE 2005);
- earlier fixes to the same files (Kim et al., ICSE 2007);
- the author's ownership of those files over their whole history, and their minor contributors (Bird et al., FSE 2011);
- production changes with no test change, and changes to trust-boundary code.

Review the top of the list first, then a sample of the rest: a small change to
an ordering or validation rule can score low and still be wrong. `--json` prints
every signal.
