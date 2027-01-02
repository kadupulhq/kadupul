# CI architecture and modernization policy

## Running the PHP suites

On `main` the application and test packages require PHP 8.4.1 or later.
[Install both lockfiles](../tests/README.md) before running the tests.
`composer test` starts Pest 5 from `tests/vendor` with `phpunit-symfony.xml`.
The application loads Symfony 8.2 from `include/vendor`. `make test` runs
the ordered behavioral scenarios in containers.

The migration job runs the full Symfony suite once. With new domain files,
Xdebug collects branch coverage and the same run produces the JUnit report
and skip events. Seven coverage fixture files also run under PCOV first.
A PCOV-specific skip needs a matching pass for that exact test and data set
in both fresh PCOV reports. The skip ledger still applies to both runs.
Without new domain files, the full suite runs under PCOV alone. The PHP
job runs the compatibility checks in parallel. CI requires both jobs.

The [Sonar workflow](../.github/workflows/sonarcloud.yml) splits legacy unit
coverage into six concurrent jobs. The merge job requires all six coverage
files. The local `parallel` mode of `tests/tools/run_pest.py` runs a smaller
set of isolated tests with two workers by default. See the
[profiling guide](../CONTRIBUTING.md#pest-profiling-and-isolated-parallel-feedback).

## Workflow audit

The audit started at `ee000fd3ce5c10a872adb1d7bc7f20b30e7d20f4`. See the
[workflow files](../.github/workflows) for the current triggers and job definitions.

All existing third-party Actions have full SHA pins. Checkout credentials are
disabled for repository-owned source checkouts. The pinned organization release
workflow has an external checkout that retains credentials; changing that shared
workflow requires a separate review. Workflow defaults grant only `contents: read`.
Matrix jobs remain independent; database and CodeQL matrices retain their
existing `fail-fast: false` so compatibility failures are fully observed.

| Workflow | Events and purpose | Security, caches, artifacts, and dependencies |
| --- | --- | --- |
| `ci.yml` | Main pushes, all PRs and merge groups; PHP boundary/syntax/tests, spike-removal contracts (own job), formatting, Node build/tests, gettext, Windows storage, six database versions, CDEF, installed application smoke (including the function-behavior goldens), changelog entry gate (`tools/changelog.py require`, which accepts a `changelog.d/` fragment or a `CHANGELOG.md` edit); `CI result` aggregate | Read-only; disposable database credentials only. Node download cache in the JavaScript job. Smoke/CDEF retain observations. Independent jobs run in parallel. |
| `security.yml` | Main/PR/merge group/weekly/manual; Semgrep new-finding gate for PRs and merge groups, dependency review; `Security result` aggregate | SARIF upload alone needs `security-events: write`; dependency-review comments need `pull-requests: write`. Pinned Semgrep image; failed report retained. No provider secret. Existing differential/full-scan behavior preserved. |
| `codeql.yml` | Main/PR/merge group/weekly/manual; public-repository JavaScript and Actions analysis; `CodeQL result` aggregate | Job-scoped code-scanning permissions; PHP remains covered by Semgrep. |
| `snyk.yml` | Main/PR/merge group/weekly/manual; complete Composer/npm/Python dependency discovery; `Snyk result` aggregate | `SNYK_TOKEN` configuration job precedes secret-dependent scanning. Five-project completion guard and safe receipt retained. No policy relaxation. |
| `security-proof.yml` | Main/stack PR/merge group/manual; sink, architecture, entry-point, global statement and branding inventories; `Security proof result` aggregate | Read-only baselines; private advisory proof is manual, uses the job token, and retains artifacts. No baseline expansion. |
| `lint.yml` | Workflow/action changes and manual; actionlint and zizmor | Digest-pinned actionlint image and version-pinned zizmor; job token supports native metadata queries. |
| `theme-e2e.yml` | Main/stack PR/merge group; actual theme/browser and compiled-asset compatibility; `Theme E2E result` aggregate | npm E2E cache; browser-library checksum checks and failure artifacts retained. |
| `csp-e2e.yml` | All PRs and merge groups; a `Relevant changes` job applies the CSP path filter, then independent unit, HTTP, and Docker/browser CSP checks; `CSP result` aggregate | npm E2E cache; cleanup and browser reports retained. No provider secrets. |
| `rrd-proxy-e2e.yml` | Relevant main paths, all PRs and merge groups (path filter in a `Relevant changes` job); real proxy settings, RRD I/O and template journeys; `RRDtool proxy E2E result` aggregate | Pinned actions; browser failure artifacts. |
| `offline-bundle.yml` | Main/stack PR/merge group and reusable call; dependency-complete archive, installed authentication, network-isolated verification; `Offline bundle result` aggregate | Archive and SHA-256 artifact; no publishing permission. Reused by release with `hosted-runners-only: true`. |
| `release-rehearsal.yml` | Main/PR/merge group; installed LTS upgrade, RRD preservation and rollback; `Release rehearsal result` aggregate | Pinned upstream source; failure/complete observations retained. No publishing permission. |
| `release.yml` | Version tags; reusable offline build then organization release, then archive attachment | Pinned organization workflow. Publishing, package, OIDC and attestation permissions remain scoped to publishing jobs. Attachment depends on both release and bundle. Every job runs on GitHub-hosted runners whatever `DO_RUNNERS_ENABLED` says. |
| `claude-review.yml` | PR updates, authorized comments and manual review | `ANTHROPIC_API_KEY`; trusted-default-branch configuration; scoped review/comment write permissions. Existing review job concurrency retained. |
| `digitalocean-runner-smoke.yml` | Manual; single-job ephemeral runner contract | Read-only; ten-minute timeout. Does not provision or delete droplets. |
| `sonarcloud.yml` | Main/all PR/merge group/manual scheduling; selected complete multi-language coverage/analysis. The legacy unit suite runs in six `Legacy unit coverage (n/6)` shards; `Legacy coverage merge` joins them, adds poller coverage and seals `tests/coverage.xml`. Merge groups run the full Pest unit suite here, and so do pull requests from this repository, other than Dependabot's, when `SONAR_ALL_PRS` is `true` or the branch starts with `sonar/` or `release/`. `php-next.yml` also runs it on pull requests that change that workflow. The shards and merge also run on every merge group, where `Sonar Quality Gate` requires them. | Only scanner and credential preflight receive `SONAR_TOKEN`; npm and Composer download caches, full history, no cached vendor tree. Analysis has read-only contents/PR permissions. |
| `cli-docker-integration.yml` | Main/`lts/1.2` pushes on CLI, library, schema and harness paths, all PRs to those branches, merge groups, manual; a `Relevant changes` job applies the PR path filter, then `09-cli-maintenance-integration.sh` runs in the Docker E2E harness; `CLI Docker integration result` aggregate | Read-only contents; `packages: read` with the job token for GHCR pulls. No other secrets. |
| `container-mirrors.yml` | Container and workflow PR paths, main pushes to mirror tooling, manual; inventories `tools/containers/mirrors.json`, copies the images to GHCR on non-PR runs, then pulls them read-only and builds a two-platform fixture image through the mirrored BuildKit with SBOM and provenance attestations | Only the publish job, which never runs on a PR, gets `packages: write`; receipts and build artifacts retained. |
| `fuzz.yml` | Main/PR/weekly/manual; fast-check property runs against the shipped asset synchronizer | Read-only; npm download cache; results log retained for 14 days. |
| `mutation.yml` | PRs to main touching `src/`, the Symfony tests or their configuration, and manual; advisory Infection run on the `src/` lines a change adds or modifies, with escaped mutants in the job summary. Not a required check; fails only when the tool breaks | Read-only; full history for the merge base; Composer and npm download caches; reports retained for 14 days. |
| `flaky-tests.yml` | Weekly and manual; runs the legacy Pest suite four times on one commit, twice in file order and twice in seeded random order, then compares the runs. Not a pull-request gate; no result job | Read-only; per-run JUnit reports retained. See `CONTRIBUTING.md`. |
| `php-next.yml` | Nightly, manual, and PRs that change it; runs the complete unit and Symfony suites on PHP 8.5 in four shards each, with MariaDB. Not a pull-request gate; no result job. `ci.yml` runs the runtime boundary and the short `PHP 8.5` job on every change | Read-only; `packages: read` with the job token. |
| `pest-profile.yml` | Manual only; full or filtered Pest run with optional serial coverage, for timing | Read-only; 240-minute timeout; profile log and JUnit retained. |
| `release-artifacts.yml` | Main pushes, all PRs, merge groups, manual; builds the release image, verifies offline dependencies and unprivileged FPM health with no network; `Release artifact acceptance result` aggregate | Read-only contents; `packages: read` with the job token. No publishing permission. |
| `scorecard.yml` | Main pushes, branch protection changes, weekly, manual; OpenSSF Scorecard | Job-scoped `security-events`, `id-token` and `actions: read` permissions; publishes results and uploads SARIF; assessment artifact retained. |
| `route-profile.yml` | Manual, and PRs labelled `performance`; compares the response time and query count of the legacy and Symfony URL pairs in `tests/tools/route-pairs.json`. Not a required check | Read-only; `packages: read` with the job token; time and count reports uploaded. |
| `vendor-drift.yml` | Weekly and manual; reports pinned browser packages that are behind the latest npm release. Informational; the comparison step cannot fail the job | Read-only; report written to the job summary. |

`DO_RUNNERS_ENABLED` selects the existing eligible DigitalOcean runner paths;
its current repository value is false. Fork jobs, Dependabot jobs (by actor and
by pull request author), merge groups and every release job retain
GitHub-hosted execution. `offline-bundle.yml` takes a `hosted-runners-only`
input, which `release.yml` sets, so the attested archive is never built on a
self-hosted machine.
Runner provisioning and cleanup are outside this repository's workflow changes.

Missing job timeouts are now bounded: cheap configuration checks use 5–20
minutes; normal tests/guards use 20–60; complete Sonar coverage uses 180. Recent
full-coverage Unit stages alone took 45–86 minutes, so a short generic timeout
would reject legitimate work. Existing bounded integration jobs retain their
limits. Called release workflows own their internal limits; caller jobs cannot
set `timeout-minutes` on a reusable-workflow call.

Lint/theme PR updates cancel obsolete runs. SonarQube Cloud cancels only
superseded pull request runs: a main push or manual run always finishes, and
GitHub keeps at most one pending run behind it. Offline bundles cancel only obsolete
PR runs; tag/reusable release builds are not interrupted. Release concurrency is
per tag and never cancels a running publication. Existing Claude review
concurrency stays scoped to the reviewed PR; independent comment replies are
bounded but are not cancelled merely because another reply arrives.

## Global statement ratchet

`tests/security/global_statement_inventory.php` counts `global` statements, and
the variables they name, in first-party PHP. The `global statement ratchet`
job in `security-proof.yml` compares the count with
`tests/security/baselines/global_statements.baseline.tsv`, a sorted
`file`, `statements`, `variables` table. The check fails when any file or the
total gains a statement or a variable. It also fails when a count falls and
the baseline still holds the old number, and prints the command that lowers
it, so the baseline only tightens:

```sh
mise exec -- php tests/security/global_statement_inventory.php > tests/security/baselines/global_statements.baseline.tsv
mise exec -- php tests/security/global_statement_inventory.php --check
```

On a pull request the job also reads the baseline at the base tip and fails
when the new baseline allows more statements or variables in total or under
`src/`, or adds a `src/` file. A new file under `src/` therefore cannot use
`global` at all, and raising the baseline does not get a new global past the
check. Other files are compared only through the totals, so a rename keeps
passing.

Counting uses `token_get_all()` with `TOKEN_PARSE`, the parser that runs the
file. A `T_GLOBAL` token is one statement; the variables are the names up to
its `;` or `?>`, as written, so a name repeated in one statement counts twice.
Statements at file scope, in nested functions, closures and methods all
count. `global` in a comment, a string or a heredoc is not a token, `$GLOBALS`
is an ordinary variable, and `TOKEN_PARSE` reports a method, property or named
argument called `global` as a name rather than the keyword. `$GLOBALS` reads
and writes are not counted. A file that does not parse fails the check
instead of counting as zero. Files come from `git ls-files` with untracked,
unignored files added, so ignored output such as `var/` never counts.
`include/vendor/`, `vendor/` and `tests/` are excluded; no tracked first-party
PHP is generated. `GlobalStatementInventoryTest` in `composer test` holds the
counter to fixtures under `tests/Fixtures/global-statements/` and runs the
check against scratch repositories.

## Aggregate result checks

Each workflow that should gate a merge ends with one result job. It runs with
`if: !cancelled()`, so it reports even when path filters or event conditions
skip the jobs it needs, and `tests/tools/require_job_results.sh` fails it
unless every needed job succeeded or was skipped by design for that event.
GitHub reads a skipped required check as passing, so the ruleset should require
these names rather than individual or matrix jobs:

| Check | Workflow | Skips allowed by design |
| --- | --- | --- |
| `CI result` | `ci.yml` | `Changelog` outside pull requests or with the `no-changelog` label |
| `Security result` | `security.yml` | `Dependency review` outside pull requests or while the repository is private |
| `Security proof result` | `security-proof.yml` | None; the manual advisory proof matrix is not a merge gate |
| `Release rehearsal result` | `release-rehearsal.yml` | None |
| `Release artifact acceptance result` | `release-artifacts.yml` | None |
| `Offline bundle result` | `offline-bundle.yml` | None |
| `CLI Docker integration result` | `cli-docker-integration.yml` | The suite, when `Relevant changes` finds no matching path |
| `CSP result` | `csp-e2e.yml` | The three suites, when `Relevant changes` finds no matching path |
| `RRDtool proxy E2E result` | `rrd-proxy-e2e.yml` | The journey, when `Relevant changes` finds no matching path |
| `Theme E2E result` | `theme-e2e.yml` | None |
| `CodeQL result` | `codeql.yml` | Analysis while the repository is private |
| `Snyk result` | `snyk.yml` | The scan when `SNYK_TOKEN` is unavailable (forks, Dependabot) |
| `Sonar Quality Gate` | `sonarcloud.yml` | See [Sonar execution and configuration](#sonar-execution-and-configuration) |

All of these workflows also run on `merge_group`, so they can gate a merge
queue. Steps that read `github.event.pull_request.*` fall back to
`github.event.merge_group.base_sha` or to the push path there. `lint.yml`,
`fuzz.yml` and `container-mirrors.yml` have no result job: lint is a
workflow-file check rather than a product gate, the fuzzer is randomized, and
the mirror workflow publishes images.

## Required correctness and remaining opportunities

Recommended required checks are the existing applicable PHP/runtime, database,
CDEF, installed application smoke, JavaScript, formatting, gettext, workflow,
security inventory, Semgrep, dependency review, Snyk completion, and offline/
upgrade validation checks. Their actual names come from the workflow jobs and
matrix expansions, for example `PHP 8.4`, `JavaScript`, `Workflow files`,
`Composer and npm dependencies`, `bundle`, and `Upgrade, RRD preservation and rollback`.
Path-filtered optional E2E jobs should not be added as unconditional required
checks without an always-reporting wrapper. Documentation recommendations are
not enforcement; the rulesets that apply are listed under
[Branch rulesets](#branch-rulesets).

Coverage executes some tests already present in correctness CI. This repetition
establishes physical coverage and subprocess provenance; cached historical
coverage cannot replace it. Both application and Pest Composer installs are
necessary because their PHPUnit versions differ. Separate browser, database,
CSP and installed/offline harnesses verify different environments; collapsing
these would lose evidence. Selective Sonar removes unnecessary whole-pipeline
repetition on normal development PRs without deleting these checks.

Composer download caching elsewhere and reusable setup steps are future
opportunities, not reasons to cache installed vendor trees or mix the two
framework dependency graphs. Python coverage requirements are version-pinned
but not hash-locked; container service tags and some setup runtimes remain
mutable. These pre-existing supply-chain gaps need their own supported-platform
review and lock updates. No security scan, dependency pin or test assertion was
weakened to simplify this change.

## Branch rulesets

Read back from the GitHub API on 2026-12-21. These are repository rulesets. The Terraform in
`kadupulhq/terraform` does not define them.

| Ruleset | Branches | Rules | Bypass |
| --- | --- | --- | --- |
| Main pull request protections | Default branch | No deletion or force push. Pull request with 0 required approvals; stale reviews dismissed on push; review threads must be resolved. Copilot code review. Merge queue with squash merges. | None |
| OpenSSF main validation | Default branch | Required checks `PHP 8.4`, `JavaScript`, `Gettext source and compiled catalogs`, `Semgrep`, `Dependency review`, `Code style` and every check in the aggregate result table above, including `Sonar Quality Gate`. The branch need not be up to date before it enters the queue. | None |
| Default Protections | `lts/*` | No deletion or force push. Pull request with 0 required approvals; stale reviews dismissed on push; review threads resolved. Copilot code review. | Repository admin role, in pull request mode |

No ruleset requires status checks on `lts/*`, so a passing CI run there is a maintainer convention and
not enforced by GitHub. Check the current head before merging an LTS pull request.

The merge queue runs the required checks on each merge group, so a pull request that is behind the
default branch does not need a manual rebase first.

## Sonar execution and configuration

The existing provider is **SonarQube Cloud**, project `kadupulhq_kadupul`,
organization `kadupulhq`. Keep `sonar-project.properties`; no new identifiers or
host URL are needed. The required secret is the existing `SONAR_TOKEN`, scoped
to this project. Do not copy it into files, comments, artifacts, or logs.

Set repository variable **`ENABLE_SONAR=true`** to enable selection. Absent or
false intentionally skips analysis. It was absent at audit time and was set to `true`
on 2026-10-07; repository code does not silently create variables. `Sonar analysis scope` runs cheaply and
reports the decision; ordinary CI also runs its regression tests even when
Sonar is disabled. No path filter suppresses the Sonar PR workflow.

| Context | With `ENABLE_SONAR=true` |
| --- | --- |
| Push to default branch (`main` today) | Full analysis |
| Same-repository PR source `sonar/*` | Full analysis |
| Same-repository PR source `release/*` | Full analysis |
| `feature/*`, `fix/*`, `refactor/*`, `chore/*`, `docs/*`, `experiment/*`, consolidation stacks | Intentional skip |
| Manual dispatch, `run_sonar=true` | Full analysis of the selected repository branch |
| Manual dispatch, `run_sonar=false` | Intentional skip |
| Merge group, `SONAR_ALL_PRS` absent/false | Legacy unit shards and `Legacy coverage merge` only; no application coverage or analysis |
| Merge group, `SONAR_ALL_PRS=true` | Full analysis |
| Fork PR or Dependabot actor (any event) | Secret-dependent analysis skipped; ordinary CI continues |
| Any context with `ENABLE_SONAR` absent/false | Analysis skipped |

The Dependabot actor restriction also applies to default-branch pushes and manual
dispatch; the full-analysis entries above require an eligible actor.

Push triggers retain the discovered default branch `main`; update that trigger
if the default branch is renamed. Prefix selection follows GitHub's case-insensitive [`startsWith` semantics](https://docs.github.com/en/actions/reference/workflows-and-actions/expressions#startswith).
Selection verifies the event's default branch
and PR **source** ref, not the PR base or synthetic `refs/pull/.../merge` ref.
Manual dispatch must be available on the default branch before GitHub offers
it; select the desired repository branch in Actions → SonarQube Cloud → Run
workflow. There is no arbitrary checkout-ref input and no `pull_request_target`.
Same-repository branches are the existing trusted contributor boundary. Fork
code never gets a provider token through this integration.

Selected runs check for missing `SONAR_TOKEN` before installing dependencies.
A missing token fails with an understandable configuration error. Scanner,
authentication, coverage, and actual quality-gate failures remain visible:
`sonar.qualitygate.wait=true` waits up to ten minutes for the backend result.
There is no `continue-on-error`. The analysis jobs are selective; only the
aggregate `Sonar Quality Gate` check is required on the default branch. A failure
is reported and investigated, rather than relabeled as success.

Clover reports cover PHP; LCOV combines native Node and actual browser execution;
Python coverage covers the offline builder. Every existing strict subprocess
registration, completion marker, report-completeness check, scenario and source
hash remains intact. Missing coverage stops the job before the scanner. Coverage
reports are generated by existing workflow commands; do not substitute a partial
local test result for the complete hosted pipeline. Generated/vendor exclusions,
profile rules and quality thresholds are unchanged.

The generated protobuf classes under `graphd/gen/php` stay in the analysis, so
rules run on them, but they are left out of the coverage and duplication
measures (`sonar.coverage.exclusions`, `sonar.cpd.exclusions`). The Graph
workflow's drift check fails when they differ from what the generator writes.
Fixture data under `graphd/crates/*/tests/data` is excluded like `tests/**`.
The Rust crates are analysed; no Rust coverage report is imported yet, so the
coverage measure covers PHP, JavaScript and Python only.

For failures, inspect `Sonar analysis scope` first, then credential preflight,
the first failing coverage stage, scanner authentication/configuration, and the
matching backend analysis revision. A skipped run is not a passing gate. An old
PR or main gate is not evidence for the current head. Already-running analyses
continue under the workflow revision that started them.

## Promote Sonar later

When replacement code and coverage stabilize, set `ENABLE_SONAR=true` and
**`SONAR_ALL_PRS=true`**. The latter admits every trusted PR source branch and
makes the aggregate check named exactly **`Sonar Quality Gate`** strict: it then
requires both successful scheduling and successful completed analysis on every
run; disabled, skipped, cancelled, credential-failed, test-failed,
scanner-failed or backend-failed analysis cannot satisfy it. The check is already
in the default branch's required status checks, so verify a fresh successful run
before setting `SONAR_ALL_PRS`. Only an authorized maintainer changes those rules.

Forks remain secret-ineligible. In strict mode their aggregate gate fails closed;
requiring this check therefore holds fork PRs until maintainers establish an
approved safe analysis path. Do not enable required enforcement for fork merges
by switching to `pull_request_target`, copying secrets into fork jobs, or treating
a manual run on another revision as a same-head gate. Manual dispatch with
`run_sonar=false` also cannot pass strict enforcement.

With `SONAR_ALL_PRS` false or absent the gate still runs on every event and
never reports skipped. It fails when `Sonar analysis scope` did not complete,
or when the scope selected full analysis (main pushes, `sonar/*` and
`release/*` branches, manual runs) and that analysis did not pass. When the
scope leaves the run out, it passes and logs the reason. Merge groups follow
`SONAR_ALL_PRS` for analysis: analysed when it is true, out of scope otherwise.

Whatever `SONAR_ALL_PRS` says, a merge group runs the six `Legacy unit
coverage (n/6)` shards and `Legacy coverage merge`, and `Sonar Quality Gate`
fails unless the merge succeeds. Ordinary pull requests skip the shards, so the
queue is the last point that stops a change breaking them on `main`; #1365,
#1424 and #1439 each did, and #1454 repaired them. Scope reports this as
`merge-queue-legacy-coverage`. Application coverage, the scan and the
changed-line coverage gate stay out of the queue. Application coverage alone
takes 85–90 minutes. On 2026-12-27 the main queue changed from five concurrent
builds to two and from 180 to 360 minutes to receive checks. This limits the
number of speculative builds a failed entry invalidates and leaves room for
runner waits. Each job keeps its own timeout. The queue still requires every
entry to pass before merging.

An earlier green chain (run 42710796482) took about 60 minutes, set by
shard 2 at about 47 minutes; the other shards took 11–22 minutes. That split
was by class count. `tests/tools/pest_shard_filter.php` now assigns classes
longest-first using the measured weights in
`tests/tools/pest_shard_weights.json` (units of about ten seconds; unlisted
classes weigh 1), which puts every shard at roughly 22–27 minutes of tests,
so the chain is bounded by about 40 minutes of setup, tests and merge.
Refresh the weights from a shard log when a class becomes slow. Merge-group
jobs use the self-hosted `kadupul-do` runners like same-repo pull requests;
the queue never builds fork refs, and fork pull requests stay on hosted runners.

Queue cost: queue entries used to finish in about a minute and now take about
half an hour or more. A failing or flaky shard ejects that entry and rebuilds
every entry behind it, and a failed group cannot re-run just one shard. The
workflow has no retry or `continue-on-error` for tests by design, since a
retry would mask a real failure in a gate. On a flake, re-enqueue the pull
request and fix or quarantine the flaky test rather than retrying around it.
A missing `SONAR_TOKEN` no longer blocks the queue: the shards check it only
when analysis is requested.
