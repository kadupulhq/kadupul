# Kadupul Graph progress and review ledger

One section per delivery phase: the plan recorded before coding, who did what,
the frozen candidate, acceptance results, six independent reviews, fixes,
rechecks and the gate outcome. Evidence files are under
[`evidence/`](evidence). A statement here is either marked **run** (the lead
ran it and the output is referenced) or attributed to the agent that reported
it. Requirement IDs refer to [requirements.md](requirements.md).

## Status

| Phase | Scope | State | Candidate | Verdicts |
| --- | --- | --- | --- | --- |
| 1 | Baseline, contracts, addressing, scopes, one gNMI interface end to end | In review, round 2 | see round 2 below | round 1: 0 of 6 passed |
| 2 | Schema generation, network profile, SNMP, reconciliation, history, SDK, cloud adapters | Not started | | |
| 3 | Monitoring, series, charts, alerts, services, dependency reasoning, policy, simulation | Not started | | |
| 4 | API, MCP, Explorer, feeds, search, queries, client | Not started | | |
| 5 | Resilience, performance, packaging, documentation, clean install | Not started | | |

## Model families available for review

Checked on 2026-12-31 on the development machine.

| Family | Runner | Model ID as reported | How verified |
| --- | --- | --- | --- |
| Anthropic | Claude Code subagents | `claude-opus-5-6`, `claude-sonnet-5-6`, `claude-fable-5-2` (lead) | Model IDs documented by the session environment for the `opus`, `sonnet` and `fable` aliases; the subagent runner does not return a per-run model ID, so these are the environment's mapping, not a per-run reading |
| OpenAI | `codex exec` 0.180.0, ChatGPT login | `gpt-6.3-astra`, provider `openai` | Printed in the run banner of a probe run that was given no repository content |
| xAI | `grok` 1.0.112 | not probed | Installed; not used so far |

A Codex reviewer runs as `codex exec --sandbox workspace-write -c
sandbox_workspace_write.network_access=true` in its own clone. A probe in a
clone of this branch showed that the sandbox can build the Rust workspace,
run the drift check, PHP, Composer and Docker, and bind local sockets. It
cannot write outside its clone and the temporary directory.

Codex is an existing tool on this machine with the shared agent policy linked
into it, and the repository is public, so a read-only review of a disposable
clone is treated as an approved environment and not as a new provider.

## Phase 1

### Plan (recorded before coding)

Baseline revision: `e6e0c8e34` on `main`; the full hash, the baseline checks
and the keep/replace/remove matrix are in [baseline.md](baseline.md).

Contract commits on `feat/kadupul-graph`, made by the lead before dispatch:
`9dd32a94a` (protobuf contract, generated Rust and PHP, pinned gNMI
definitions, contract document) and `94b07b6ec` (connector-to-engine
observation contract).

Acceptance scenarios, derived from the brief:

| # | Scenario | Requirements |
| --- | --- | --- |
| A1 | A local gNMI target over TLS reports two OpenConfig interfaces. An operator granted the source's scope reads each through `GET /v1/graph/resources/{id}` with the expected type, parent, path, lifecycle, facets, states and values. | O-09, O-10, C-02, C-06, C-08, X-01 |
| A2 | The daemon is killed with SIGKILL and restarted. The same ids, paths and values are served and the read position has not gone backwards. A later device change is ingested. | T-08, T-12, V-06, C-08 |
| A3 | An account granted a different scope gets `NOT_FOUND`, identical to a well-formed id that does not exist, and an empty list. No token is refused. | X-09, X-10, C-24, C-28, T-05 |
| A4 | Resolve by scoped path returns the same id; moving the parent scope changes who can read the interface and changes no id. | C-22, C-23, V-08 |
| A5 | A dropped stream deletes nothing; an explicit delete is recorded as deleted. | O-11, C-07 |
| A6 | Unsigned 64-bit values 2^53+1, 2^63 and 2^64-1 are identical in Rust, storage, protobuf, PHP and JSON. | O-15 |
| A7 | A wrong CA never ingests; a credential reference outside the credentials directory is refused; the read socket refuses administrative calls; no secret appears in the store, logs or responses. | O-12, T-03, X-05, X-11 |

High-impact scenario given to the requirements reviewer and to one reviewer
of another family: A1 to A3 together (the phase 1 minimum demonstration).

Negative controls: the acceptance harness's self-test runs its assertions
against deliberately wrong expectations and must see each fail; the tests
reviewer also breaks one outcome in a disposable copy.

Work ownership:

| Workstream | Agent | Model | Worktree and branch | Write scope |
| --- | --- | --- | --- | --- |
| Lead: contracts, ADRs, ledger, integration | lead | `claude-fable-5-2` | `feat/kadupul-graph` | `graphd/proto`, `graphd/gen`, `kadupul-graph-proto`, `kadupul-gnmi-proto`, `xtask`, observation contract, `docs/graph` (except files named below), `docs/adr` |
| Rust and data: store and daemon | task `a38456facc457461a` | `opus` | `.worktrees/p1-store`, `graph/p1-store` | `graphd/Cargo.toml`, `graphd/Cargo.lock`, `kadupul-graph-core` additions, `kadupul-graph-store`, `kadupul-graphd`, `graphd/providers`, manifest schema, `docs/graph/store-evaluation.md`, `docs/graph/graphd.md` |
| Rust and data: gNMI connector | task `aee814fa6a8cd71c6` | `sonnet` | `.worktrees/p1-gnmi`, `graph/p1-gnmi` | `graphd/crates/kadupul-gnmi` |
| PHP and application | task `af0dcfe345028b630` | `sonnet` | `.worktrees/p1-php`, `graph/p1-php` | `src/ResourceGraph`, IdentityAccess graph grants, `config`, `composer.json`, `composer.lock`, schema files for the grant table, its tests, `docs/graph/api.md` |
| Test and integration | task `ad615f63a6583b8a1` | `sonnet` | `.worktrees/p1-test`, `graph/p1-test` | `kadupul-gnmi-sim`, `kadupul-graph-conformance`, `graphd/fixtures`, `tests/graph`, `tests/Symfony/GraphContract`, `docs/graph/testing.md` |
| Architecture research | task `a5f8546223d384a97` | `sonnet` | main checkout, one file | `docs/graph/reference-designs.md` |

Shared files have one writer: the workspace manifest and lockfile (store
agent), Composer files (PHP agent), the contract and generated code (lead).
The Rust work is split in two because the connector depends only on the
observation contract, so it can proceed beside the engine.

Test commands for the gate:

```sh
cd graphd && cargo fmt --check \
  && cargo clippy --workspace --all-targets --locked -- -D warnings \
  && cargo test --workspace --locked \
  && cargo run -p xtask -- gen-php --check
mise exec -- php -d memory_limit=2G tests/vendor/bin/pest --test-directory=. \
  --configuration phpunit-symfony.xml --fail-on-empty-test-suite
mise exec -- make analyse
tests/tools/check_php_style.sh
tests/graph/bin/acceptance phase1 --self-test
tests/graph/bin/acceptance phase1
```

Security control expectations:

| Control | Expected policy |
| --- | --- |
| S1 TLS | The connector accepts only a server certificate that chains to the CA the credential names. With another CA, or a plaintext target, nothing is ingested and the source reports a degraded phase with error class `tls`. There is no setting that disables verification. |
| S2 Credentials | The graph and the source definition hold a reference only. The secret is absent from the store file, daemon logs, RPC responses and API responses. A reference that leaves the credentials directory, also through a symlink, is refused. |
| S3 Local RPC | No TCP listener. Sockets are mode `0660`. A peer whose user id is not listed is refused. The read socket does not serve `GraphAdmin`. |
| S4 Reads | A permitted account reads. An out-of-scope account gets `NOT_FOUND` identical to a nonexistent id and sees empty lists. No token, or no graph realm, is refused. A deny wins over an inherited allow. A page token issued before a grant change is refused after it. |
| S5 Web tier | The web process is not configured with the administrative socket; only console commands are. |

Performance budgets and workloads (recorded before any measurement of the
implementation; not to be relaxed afterwards):

| Measure | Workload | Phase 1 limit |
| --- | --- | --- |
| Durable ingest | Batches of 1,000 observation updates, each acknowledged after commit, CI profile of 1,000 nodes with 10 interfaces each | At least 10,000 updates per second |
| Indexed read at the daemon | `GetResource` by id over the read socket, warm, single client, CI profile | p95 under 5 ms |
| End to end | `GET /v1/graph/resources/{id}` through Symfony, PHP built-in server, single client | p95 under 300 ms; recorded as the baseline |
| Memory | Daemon resident set size after ingesting the CI profile | Under 256 MiB; recorded as the baseline |
| Restart | SIGKILL to `GetStatus.ready` on the CI profile data | Under 5 s |

Regression tolerance for later phases: 20 percent on p95 latency and on
throughput against the recorded baseline, on the same hardware, seed,
concurrency, cache state and durability settings, after a noisy result has
been rerun. Hardware for phase 1: Apple Silicon, 14 cores, 36 GiB, internal
SSD, macOS 27.3; the performance reviewer records the exact model.

### Work log

| When (UTC) | What | Result |
| --- | --- | --- |
| 2026-12-31 | Cloned `main`, created `feat/kadupul-graph`, ran the baseline checks | **run**; see [baseline.md](baseline.md) |
| 2026-12-31 | Contract skeleton built: `cargo build`, `cargo fmt --check`, `cargo clippy --workspace --all-targets --locked -- -D warnings`, `cargo test --workspace --locked`, `cargo run -p xtask -- gen-php --check` | **run**; all exit 0, 62 PHP files generated and matching |
| 2026-12-31 | Dispatched four implementers and the reference-design researcher | running |
| 2027-01-01 | Reference designs recorded | agent report: 37 patterns across five references; sources that failed to load are listed in the file. Lead spot-checked the OpenConfig and Azure tables |

| 2027-01-01 | gNMI connector (`feat/graph-p1-gnmi`) merged | **run**: format, clippy, 32 tests |
| 2027-01-01 | Simulator, golden fixtures, acceptance harness (`feat/graph-p1-test`) merged | **run**: simulator 24 tests, fixtures 6; `tests/graph/bin/sim-interop` 9 of 9 against gnmic pinned by digest; `acceptance phase1 --self-test` |
| 2027-01-01 | Connector run against the independently written simulator (`connector_sim.rs`, 8 tests) | **run**: pass. Found: the origin was sent in the subscription path beside a prefix; gNMI 2.7 puts it in the prefix. Fixed by the lead in `ef136bc2b` with the expectation taken from the specification text |
| 2027-01-01 | Store evaluation, SQLite store, daemon (`feat/graph-p1-store`) merged; connector registered in the daemon (`40de38b80`) | **run**: workspace format, clippy, 144 tests |
| 2027-01-01 | Symfony module (`feat/graph-p1-php`) merged | **run**: first full acceptance run, 93 assertions, 0 failed |
| 2027-01-01 | Rulings at integration: snapshot batch keys carry the generation; unchanged observations write no version; paths show a hidden ancestor scope by identifier and never confirm a guessed name; a child is filed under its parent's scope | Contract updated (`12a3b5f91`, `f58869511`, `e797fb5f1`); store changed by its author; acceptance assertions added by the test agent. **run**: 149 Rust tests, acceptance 132 assertions |
| 2027-01-01 | Benchmarks added: `kadupul-graph-bench` (real store and daemon) and `tests/graph/bin/bench phase1` (through Symfony) | **run** by the lead for the daemon benchmark; see the results below. The end-to-end figure is the test agent's |
| 2027-01-01 | PHPStan, deptrac, PER-CS style on the integrated tree | **run**: no PHPStan errors; deptrac 0 violations; style clean on 148 changed files. The dependency analyser reports `ext-ldap` unused here and at the baseline commit alike, because the local PHP has no LDAP extension |
| 2027-01-01 | CI workflow `graph.yml`: Rust checks, contract drift, end-to-end scenario | Linted with actionlint and zizmor. Not yet run on GitHub: nothing has been pushed |
| 2027-01-01 | Round 1 review of `af02a4f77` | six verdicts, all CHANGES REQUESTED; see the round 1 table below |
| 2027-01-01 | Contract tightened after round 1 (`9a9ee8173`, `685a230f0`); requirement mapping extended to 163 rows (`48d888e6d`) | **run**: workspace builds, 158 tests still pass with placeholders for the new fields |
| 2027-01-01 | Fix round by the four owners, each in its own worktree, then merged: PHP (`efe58784a`), store and daemon (`aa95939ed`), connector (`be189f434`, `5cdc94435`), harness (`e4cacd8fd`) | owners' reports; **run** by the lead on the merged tree: see "Integrated checks before the second freeze" |
| 2027-01-01 | Two mismatches between owners found at integration | the source benchmark copied a CA file readable by others, which the connector now refuses (`2ea51bd57`); the harness read the advertised time under a name the console does not use (`daa5ce49f`). Both fixed by the lead |
| 2027-01-01 | Owner approved publication; branch pushed and draft pull request 1838 opened so that `graph.yml` runs | **run** on GitHub (Linux): Rust workspace and the end-to-end scenario passed on the first run. Three other jobs failed on checks the local gate had not included: compiled gettext catalogs, the Pest discovery check, `composer validate --strict`. Returned to a PHP implementer |
| 2027-01-02 | Full SonarQube Cloud analysis of the branch started by hand at `10997aefa`, because the pull request trigger does not analyse this branch name | **run**: gate failed on coverage, duplication and reliability; 19 findings, no vulnerability, no hotspot. Fixed or dispositioned in `d78bd10e4` and `e5df5c8f5`; see "SonarQube Cloud" below. Rust checks, acceptance and benchmarks rerun at `e5df5c8f5`: all pass |

The lead wrote three small changes directly instead of returning them to an
implementer: the gNMI origin placement (`ef136bc2b`), the registration of the
connector in the daemon (`40de38b80`), the harness's CI tool lookup
(`cc5379f96`), the benchmark's owner-only CA file (`2ea51bd57`) and the
harness's field name for the advertised time (`daa5ce49f`). The lead also
wrote the contract and document changes of `9a9ee8173` and `685a230f0`, and
the SonarQube fixes and scanner configuration of `d78bd10e4` and
`e5df5c8f5`.
Reviewers treat them like any other part of the candidate.

Contract changes proposed by the reference-design research, scheduled for
phase 2 because they concern retirement and cloud relationships:
`SnapshotComplete` needs a partition and relationship types so omission can
end edges safely; per-source, per-type coverage to separate "not collected"
from deleted, with hidden unresolved endpoints; a source ordering token so a
late delivery cannot overwrite newer state; a replace-subtree change for gNMI
`atomic` notifications.

### Integrated checks before the freeze

Run by the lead on 2027-01-01 in a clean clone of `feat/kadupul-graph` at
`40d98c040` (no worktrees, fresh dependency install), macOS 27.3.1, Apple M3
Max, 14 cores, 36 GiB, Rust 1.98.0, PHP 8.4.25, MariaDB 10.11 in a disposable
container. The candidate differs from that commit only in this ledger and the
evidence files under [`evidence/phase1`](evidence/phase1).

| Check | Command | Result |
| --- | --- | --- |
| Rust format | `cargo fmt --check` | exit 0 |
| Rust lint | `cargo clippy --workspace --all-targets --locked -- -D warnings` | exit 0 |
| Rust tests | `cargo test --workspace --locked` | 158 passed, 0 failed, 1 ignored (the helper process of the crash test, started by that test) |
| Contract drift | `cargo run --locked -p xtask -- gen-php --check` | 62 files match |
| Symfony suite with a database | `pest --configuration phpunit-symfony.xml --fail-on-empty-test-suite` with `KADUPUL_TEST_MYSQL_*` set | 13,612 passed, 56 skipped, 5 failed. The 5 are the `NativeCoverageCompositionTest` cases that fail at the baseline for lack of PCOV. [Summary](evidence/phase1/symfony-suite-summary.txt) |
| Static analysis | `composer run-script phpstan`, `composer run-script deptrac` | No errors; 0 violations. Run on the integration checkout at `30dc9775e` and again by the PHP agent on its last commit, not repeated in the clean clone |
| Style | `tests/tools/check_php_style.sh e6e0c8e34` | 0 of 148 files to fix (integration checkout) |
| Simulator interop | `tests/graph/bin/sim-interop` | 9 of 9 with gnmic pinned by digest |
| Acceptance self-test | `tests/graph/bin/acceptance phase1 --self-test` | 24 right answers accepted, 28 wrong outcomes refused |
| Acceptance | `tests/graph/bin/acceptance phase1` | 132 assertions, 0 failed, 0 steps not run. [Result](evidence/phase1/acceptance-result.json) |
| Crash durability | `kadupul-graph-bench crash --rounds 10` | 10 writers killed; every acknowledged batch whole, none partial |

Performance against the budgets recorded above, release builds, durability
read back from the open store as WAL, `synchronous=FULL`, `fullfsync` on. The
Symfony suite was running on the same machine during these runs.

| Measure | Budget | Run 1 | Run 2 | Run 3 | Verdict |
| --- | --- | --- | --- | --- | --- |
| Durable ingest, slowest phase, updates/s | at least 10,000 | 25,033 | 24,709 | 25,978 | pass |
| `GetResource` p95 at the daemon, ms | under 5 | 0.090 | 0.094 | 0.091 | pass |
| Daemon resident memory after reads, MiB | under 256 | 29.8 | 29.7 | 29.6 | pass |
| Restart after `SIGKILL`, slowest, ms | under 5,000 | 8 | 7 | 8 | pass |
| `GET /v1/graph/resources/{id}` p95 through Symfony, ms | under 300 | 120.4 | 120.0 | 119.8 | pass |

An update is one property observation. The daemon's memory is measured after
it starts on the loaded data and serves the read benchmark; the process that
ingested the profile through the same store code peaked at 89 MiB. Raw
output: [daemon runs](evidence/phase1/daemon-bench-1.json),
[2](evidence/phase1/daemon-bench-2.json),
[3](evidence/phase1/daemon-bench-3.json) and
[end to end](evidence/phase1/phase1-bench.json). These figures are the phase 1
baseline for later comparison.

Known limits of the candidate, stated so reviewers need not rediscover them:

- `graph.yml` has not run on GitHub; nothing is pushed.
- Linux was not exercised. Every run above is macOS.
- Crash recovery is shown with `SIGKILL`, not power loss.
- gNMI `atomic` notifications are applied as ordinary updates; an interrupted
  snapshot after some batches were delivered has no test (the scenario is
  smaller than one batch).
- The PHP image was not built with the new `.dockerignore` rules.
- The existing API rate limit of 300 requests a minute per token applies to
  graph reads.

### Integrated checks before the second freeze

Run by the lead on 2027-01-01 and 2027-01-02. Local runs: a clean clone of
`feat/kadupul-graph` (no worktrees), macOS 27.3.1, Apple M3 Max, 14 cores,
36 GiB, Rust 1.98.0, PHP 8.4.25, MariaDB 10.11 in a disposable container.
Rust checks and benchmarks ran at `5cdc94435` and, after the SonarQube fixes
described below changed five files under `graphd`, again at `e5df5c8f5`. PHP
checks ran at `db622cd72`; no PHP file changed after it, and the only later
change those checks read is the refreshed route digest baseline in
`10997aefa`. GitHub runs: draft pull request 1838 at `10997aefa`, Ubuntu
runners, and again on the pushed candidate; the candidate's own runs are
recorded with round 2.

| Check | Command or job | Result |
| --- | --- | --- |
| Rust format, lint | `cargo fmt --check`; `cargo clippy --workspace --all-targets --locked -- -D warnings` | exit 0, at `5cdc94435` and at `e5df5c8f5` |
| Rust tests | `cargo test --workspace --locked --no-fail-fast` | 219 passed, 0 failed, 1 ignored (the helper process of the crash test), at `5cdc94435` and at `e5df5c8f5` |
| Contract drift | `cargo run --locked -p xtask -- gen-php --check` | 63 files match |
| Simulator interop | `tests/graph/bin/sim-interop` | 9 of 9 with gnmic pinned by digest |
| Acceptance self-test | `tests/graph/bin/acceptance phase1 --self-test` | 45 right answers accepted, 52 wrong outcomes refused |
| Acceptance | `tests/graph/bin/acceptance phase1` | 272 assertions, 0 failed, 0 steps not run, at `5cdc94435`, at `db622cd72` and at `e5df5c8f5`. [Result of the `db622cd72` run](evidence/phase1/round2/acceptance-result.json); [summary of the `e5df5c8f5` run](evidence/phase1/round2/after-sonarqube/checks.txt) |
| Crash durability | `kadupul-graph-bench crash --rounds 10` | 10 writers killed; every acknowledged batch whole, none partial |
| Symfony suite with a database | `pest --configuration phpunit-symfony.xml --fail-on-empty-test-suite` with `KADUPUL_TEST_MYSQL_*` set, `var/cache/test` removed first | 13,761 passed, 56 skipped, 5 failed, at `db622cd72`. The 5 are the `NativeCoverageCompositionTest` cases that fail at the baseline for lack of PCOV on this machine. The GitHub jobs that run the Symfony suite passed. [Summary](evidence/phase1/round2/symfony-suite-summary.txt) |
| Static analysis | `composer run-script phpstan`, `composer run-script deptrac` | No errors; 0 violations (integration checkout, `db622cd72`) |
| Style | `tests/tools/check_php_style.sh e6e0c8e34` | 0 files to fix |
| Entry-point inventory | `tests/security/verify_entry_point_inventory.sh` | 793 entries match, none unknown |
| GitHub: `Graph` workflow | jobs "Rust workspace" and "End-to-end scenario" | both passed on Linux; first Linux runs of the daemon, the connector and the scenario |
| GitHub: every other workflow on the pull request | `CI` (with "Migration checks", PHP 8.4 and 8.5, gettext, database contracts), `Security`, `Security Proof Guardrails`, `CodeQL`, `SonarQube Cloud` (scope decision only, see below), `Lint`, `Theme E2E`, release, offline bundle and container jobs | 104 checks passed, 11 skipped by their own path rules, 0 failed |
| GitHub: mutation testing on changed lines | advisory job | no score: both runs reached the job's 60 minute limit during the mutant run and were stopped (exit 143). Of the 500 mutants the second run got through, 269 were killed, 127 ended in a fatal error, 103 escaped and 1 timed out; which lines they were on was not printed. The tests reviewer is asked to examine mutation strength directly |

An earlier full-suite run at `5cdc94435` reported 8 failures. Five were the
`NativeCoverageCompositionTest` cases that need PCOV. Three
(`OpenApiContractTest`, two in `GraphApiTest`) came from the clone itself: the
Symfony test kernel keeps compiled metadata in `var/cache/test`,
`bin/console cache:clear --env=test` clears the `prod` cache in this
application, and the clone still held metadata from the first candidate. With
that directory removed the same tests pass. The run is kept as
[historical evidence](evidence/phase1/round2/symfony-suite-stale-cache.txt),
not as a result.

The first GitHub runs failed on checks the local gate had not included. Each
was a real gap and was fixed rather than waived:

| Job | Cause | Fix |
| --- | --- | --- |
| Gettext source and compiled catalogs | a new string was in the template but not in the 71 merged catalogs | `locales/build_gettext.sh --pinned` (`50e076f20`) |
| Migration checks: Pest discovery | `GoldenFixturesTest` was a PHPUnit class | rewritten as Pest with the same cases and assertions (`45a177bb1`) |
| PHP 8.4, PHP 8.5: `composer validate --strict` | `google/protobuf` was pinned to an exact version | `^5.37.1`; the lock is unchanged apart from its hash (`93c42782f`) |
| Migration checks: domain coverage gate | the branch adds 37 files under `src/*/Domain`; seven are enums with nothing executable, which the gate could not evaluate, and four others were under 95 percent of lines or 90 percent of branches | see below |
| Entry-point gate inventory | the domain fixes changed the code digests of the six graph routes | regenerated by the project's tool after reading the change; no other row differs (`10997aefa`) |

The domain coverage gate (`tests/Support/Parity/metrics.py`) is a shared
check, so its change is recorded here. Ruling by the lead: a file that is in
the coverage report with a matching hash and has no executable line and no
branch has nothing to measure and is not applicable (`2dc18c62e`). Thresholds,
scope and every other failure stay as they were, and a file without branch
data now fails by name instead of crashing the gate. The implementer's
reviewer found that code under a coverage-ignore annotation would have read
as nothing to measure; the gate now disables those annotations, which makes it
stricter than before (`a0fb002e7`). 102 tests that need no database were
added for the domain types. Unreachable branches were removed from four
classes: empty private constructors of static-only classes, and unqualified
`preg_match`, `max` and `substr` calls, which compile to a namespace fallback
that can never run (`be7333336`, `5d539b10b`). A complete gate run cannot
succeed on the local machine, because three unrelated test files fail under
Xdebug without PCOV; the passing run is the GitHub job.

Writing those tests exposed two defects at input boundaries, both fixed with
tests that fail on the earlier code: `UnsignedDecimal::fromWire` accepted
text with an embedded space and wrapped an out-of-range negative number to
zero (`83d90043d`); `GraphTime::parse` refused the last 101 days the wire
format can hold (`37c434309`).

Performance against the budgets recorded above, at `5cdc94435`, release
builds, durability read back from the open store as WAL, `synchronous=FULL`,
`fullfsync` on. Nothing else of this work ran during these runs, but another
session's unrelated builds kept the one-minute load average between 10 and 26,
so the figures are pessimistic and the latency figures are noisy.

| Measure | Budget | Run 1 | Run 2 | Run 3 | Verdict |
| --- | --- | --- | --- | --- | --- |
| Durable ingest, slowest phase, updates/s | at least 10,000 | 23,502 | 22,474 | 22,254 | pass |
| `GetResource` p95 at the daemon, ms | under 5 | 0.327 | 1.005 | 0.238 | pass |
| Daemon resident memory, 1,000 sources through the connectors, peak after restart, MiB | under 256 | 188.0 | 181.2 | | pass |
| Daemon ready after `SIGKILL` with 1,000 sources, slowest, ms | under 5,000 | 25 | 21 | | pass |
| `GET /v1/graph/resources/{id}` p95 through Symfony, ms | under 300 | 206.2 | 137.5 | 292.1 | pass on the median of three (206.2); run 3 at load 20 is within 3 percent of the budget |

Memory is now measured on a daemon that ingested through its own connectors
(`kadupul-graph-bench sources`), which answers PERF-2; the figure of the
first round was a daemon that never ingested. After ingest the daemon held
155 MiB. With 1,000 sources reconnecting after each of ten restarts, the
slowest single `GetResource` took 456 ms, none failed and none passed its
deadline (PERF-1). A change at every source reaches the store with a p50 of
2.9 to 3.4 s and a maximum of 5.9 to 7.1 s; no budget is set for that in
phase 1. The end-to-end figure is PHP's built-in server without OPcache
(PERF-4), recorded in the result file. Raw output:
[`evidence/phase1/round2`](evidence/phase1/round2). These replace the first
round's figures as the phase 1 baseline.

#### SonarQube Cloud

The pull request's `SonarQube Cloud` check passed without analysing
anything: the workflow analyses `main`, `sonar/*` and `release/*` branches
and hand-started runs, and reports only its scope decision for other branch
names. The lead therefore started a full analysis of the branch by hand at
`10997aefa` (run 53255756748). Its quality gate failed on three of six
conditions. No vulnerability and no security hotspot was raised. The full
record is in
[`sonarqube-first-analysis.md`](evidence/phase1/round2/sonarqube-first-analysis.md).

| Gate condition on new code | Value | Cause | Disposition |
| --- | --- | --- | --- |
| Coverage at least 80% | 39.2% | 1,721 of the 1,808 uncovered lines are the 63 generated protobuf classes; everything else is at 93.1% | Generated classes left out of the coverage measure (`e5df5c8f5`) |
| Duplicated lines at most 3% | 5.1% | 1,970 of 2,084 duplicated lines are the same generated classes | Generated classes left out of the duplication measure (`e5df5c8f5`) |
| Reliability rating A | C | Five findings about blocking calls in async code | Two fixed in `d78bd10e4`; three are deliberate test mechanisms and were marked false positive in SonarQube Cloud, each with its reason |

The other 14 findings: two functions over the complexity limit (`validate`
in the store, `parse` in the simulator), both split in `d78bd10e4` with no
change in behaviour; and 12 about repeated literals in the SQL dump that the
store's migration test reads, which is fixture data and is now excluded as
`tests/**` already is.

This changes what a gate measures, so it is stated plainly for the reviewers:
`sonar-project.properties` now leaves `graphd/gen/**` out of the coverage and
duplication measures and excludes `graphd/crates/*/tests/data/**`. Rules
still run on the generated classes. Thresholds, the quality profile and the
gate are unchanged. Three findings were closed by marking, not by a code
change. The lead wrote `d78bd10e4` and `e5df5c8f5`. A second analysis of the
pushed candidate was started by hand; its result is recorded with round 2,
and a failed gate there is a finding against the candidate.

The gate of `main` fails at the baseline commit on the reliability and
security ratings of its own new code. That predates this branch and is not
addressed here.

Because `d78bd10e4` touches batch validation on the ingest path, the Rust
checks, the acceptance scenario and the benchmarks were run again at
`e5df5c8f5` in the clean clone, at a load average of 8 to 28:

| Measure | Budget | Run 1 | Run 2 | Run 3 | Verdict |
| --- | --- | --- | --- | --- | --- |
| Durable ingest, slowest phase, updates/s | at least 10,000 | 26,754 | 27,210 | 27,595 | pass |
| `GetResource` p95 at the daemon, ms | under 5 | 0.104 | 0.112 | 0.110 | pass |
| Daemon resident memory, 1,000 sources through the connectors, highest after restart, MiB | under 256 | 174.9 | | | pass |
| Daemon ready after `SIGKILL` with 1,000 sources, slowest, ms | under 5,000 | 15 | | | pass |
| `GET /v1/graph/resources/{id}` p95 through Symfony, ms | under 300 | 127.1 | 174.8 | 277.2 | pass on the median of three (174.8) |

Ten writers were killed again and every acknowledged batch was whole. With
1,000 sources reconnecting after each of five restarts the slowest single
`GetResource` took 24.9 ms, none failed and none was late. Raw output:
[`evidence/phase1/round2/after-sonarqube`](evidence/phase1/round2/after-sonarqube).
These runs came out faster than the earlier ones, which ran at a higher
load. They are not a new baseline; the earlier table stays the phase 1
baseline.

Known limits of the second candidate:

- Crash recovery is shown with `SIGKILL`, not power loss.
- Linux is exercised only by the GitHub jobs; no benchmark ran there.
- gNMI `atomic` notifications are applied as ordinary updates.
- A leaf removed while a source was disconnected stays `PRESENT` after
  resynchronization (IMPL-4), and a device clock that steps back can hide
  live changes (IMPL-6). Both are phase 2 work.
- The read position and `known_at` are store-wide (ADR 0022, requirement
  X-16a, phase 4).
- The store schema moved to version 2. Repeated values recorded by a version
  1 store cannot be recovered, and there is no way back without a backup. The
  migration was tested from an SQL dump of a first-candidate store.
- File and directory checks look at the mode only, not at ownership or ACLs.
- The web tier and the administrative socket were exercised under one
  operating-system user; the separation by user is configured, not shown.
- No provider registers a relationship type yet, and the registered
  `maximum` of a property is not on the wire registry. The PHP identifier
  type accepts the three kinds its routes serve (`kr_`, `ks_`, `kc_`).
- Administrative changes record their actor; there is no interface to read
  those records yet.
- The PHP side assumes 64-bit PHP: times and revisions are native integers.
  `composer.json` does not require it, and nothing refuses to start on a
  32-bit build.
- API time filters accept RFC 3339 times after the epoch up to the last
  nanosecond the wire holds, with at most nine fraction digits and no leap
  second. The contract is silent on times before 1970: the filter refuses
  them, while a negative wire time would still be printed.
- The PHP container image was not built with the changed `.dockerignore`.
- The existing API rate limit of 300 requests a minute per token applies to
  graph reads.
- The mutation testing job is advisory and its result is given above.
- No gate measures coverage of the Rust crates. SonarQube Cloud analyses
  them with rules but imports no Rust coverage report, and the domain
  coverage gate covers PHP only. Rust coverage measurement is phase 5 work.
- SonarQube Cloud does not count the generated protobuf classes in its
  coverage and duplication measures. Of the hand-written PHP, 87 new lines
  are not covered by the PHP coverage run, most of them the administrative
  calls to the daemon that only the acceptance scenario exercises.

### Candidate, reviews and gate

#### Round 1: candidate `af02a4f77`, frozen 2027-01-01. Result: not passed

Six reviewers, none an author, each in its own disposable clone of the
candidate with a brief that gave the scenarios, the controls and the budgets
and no author summary. The requirements and implementation reviewers were
given scenario A1 to A3 independently and both wrote their expected results
before running it. Every reviewer ran at least one check against its own
oracle with a negative control. The verdicts are kept in
[`evidence/phase1/review-round1`](evidence/phase1/review-round1), verbatim
except that 40-character commit hashes are cut to 12 characters, because the
repository's secret scan flags the long form, and the reviewers' local scratch
directory is written `<scratch>`.

| Role | Model, provider | Verdict | Gating findings |
| --- | --- | --- | --- |
| Architecture | `claude-opus-5-6`, Anthropic | CHANGES REQUESTED | ARCH-1, ARCH-2, ARCH-3 |
| Implementation | `claude-sonnet-5-6`, Anthropic | CHANGES REQUESTED | IMPL-1, IMPL-2, IMPL-3 |
| Tests | `claude-sonnet-5-6`, Anthropic | CHANGES REQUESTED | TESTS-1, TESTS-2 |
| Security | `claude-opus-5-6`, Anthropic | CHANGES REQUESTED | SECURITY-1 |
| Performance | `claude-sonnet-5-6`, Anthropic | CHANGES REQUESTED | PERF-1 |
| Requirements | `gpt-6.3-astra`, OpenAI (Codex) | CHANGES REQUESTED | REQUIREMENTS-1 to REQUIREMENTS-4 |

The Codex report gives its reviewer as "not reported by runtime"; the model
and provider above are from the banner of that `codex exec` run.

All six reproduced the minimum demonstration, and all five budgets passed for
the performance reviewer. Disposition of every finding (owner in brackets;
each fix carries a regression test that fails on `af02a4f77`):

| Finding | Lead's ruling |
| --- | --- |
| SECURITY-1: a path shows hidden ancestors as identifiers, which discloses their existence and number | Valid, and caused by the lead's own integration ruling. Access rule 8 rewritten: a path starts at the caller's apparent root and nothing above it appears. The requirement was not amended. [store, test] |
| ARCH-1, IMPL-2: a refused batch is followed by `LIVE` while its data is missing | Valid. A refusal ends the session; `LIVE` only after a complete accepted snapshot; the reason is logged and kept on the source status. [gnmi, store] |
| ARCH-3, IMPL-2: one value outside the schema costs the whole batch or the whole device | Valid. New property state `UNMODELED`: the value is not stored, the rest is applied, the source status counts it. Number ranges come from the manifest. [store, gnmi, php] |
| ARCH-2: a leaf delete revives or creates an interface | Valid. Leaf and container deletes apply only to interfaces reported in the session. [gnmi] |
| IMPL-1, PERF-1: status writes block the async workers and the pool reads use; reads overran their deadline during reconnect | Valid. The status sink is non-blocking by contract, with one writer and coalescing. [store] |
| IMPL-3: unavailable storage is silent | Valid. Rate-limited warning, `store_writable` and a class in the daemon status, panic in `apply` not retried for ever. [gnmi, store] |
| TESTS-1, REQUIREMENTS-2: advertised models are discarded | Valid. Recorded on the source status, replaced at each connection, survive restart. [gnmi, store, php, test] |
| TESTS-2: the no-delete assertion runs before the partial snapshot ends | Valid. Assertion moved after the stream is dropped; the reviewer's mutant must fail it. [test] |
| REQUIREMENTS-1, SECURITY-3, TESTS-4: the harness gives the web process the administrative socket | Valid. Harness changed and the absence asserted; a container-level test replaces the string search. [test, php] |
| REQUIREMENTS-3: mapping gaps | Valid. Fixed in `48d888e6d`: 13 rows added, clauses extended, no ID reused. [lead] |
| REQUIREMENTS-4: the resource type list has no read position | Valid. Added to the response. [store, php] |
| SECURITY-2, IMPL-7: the read position and `known_at` are store-wide | Accepted disclosure, approved by the owner on 2027-01-01, recorded in ADR 0022 with its limit; closing it is requirement X-16a, phase 4. |
| SECURITY-4: the daemon accepts another principal's page token | Valid. Tokens bind to the principal. [store] |
| SECURITY-5, IMPL-5: secret-like setting names are stored; changing `target` wedges a source | Valid. Setting names are an allowlist per connector; a device-identifying setting cannot change once the source has resources. [store] |
| SECURITY-6: the secret scan never sees debug logs | Valid. [test] |
| SECURITY-7: open directory and credential file modes are not checked | Valid, and tightened to refusal rather than a warning, in view of requirement U-01. [gnmi, store, test] |
| ARCH-4: a late statement between repeated values overrules confirmed evidence | Valid. [store] |
| ARCH-5: a node rename can be recorded as past history | Valid. The node takes the session start time. [gnmi] |
| ARCH-6: four statements disagree with the code | Valid. Corrected in `9a9ee8173`. [lead] |
| TESTS-3, TESTS-6: six PHP mutants survive | Valid. Tests added that kill each named mutant. [php] |
| TESTS-5: acceptance lacks 64-bit boundary values, a deny grant and a no-realm account | Valid. [test] |
| REQUIREMENTS-5: setup commands in the testing guide fail without the LDAP extension | Valid. [test] |
| PERF-2: the recorded memory baseline is a daemon that never ingested | Valid. Through the connectors with 1,000 sources the reviewer measured 217 to 249 MiB against 256. A daemon-path benchmark is added and the baseline replaced; the budget is not changed. [store] |
| PERF-3: backpressure shares the reconnect backoff | Valid. Separate short delay; delta-path latency recorded, no new budget this phase. [gnmi, store] |
| PERF-4: the end-to-end figure is PHP without OPcache | Valid. The OPcache state is recorded with the baseline. [test] |
| IMPL-4: a leaf removed during an outage stays `PRESENT` after resynchronization | Deferred to phase 2 with retirement after a complete scan (T-22); added to the known limits. |
| IMPL-6: a device clock that steps back hides live changes | Deferred to phase 2 with history and replay; added to the known limits. |

The contract changes for this round are commit `9a9ee8173`. On 2027-01-01 the
owner added that security work aims at DoD and NSA class standards; it is
requirement U-01. No baseline has been named yet, so nothing here claims
compliance.
