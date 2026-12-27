# Behavioral characterization harness

For the other native test runners and their separate dependencies, see the
[main test suite guide](../../tests/README.md).

To check the Pest migration without starting the characterization stack, run
`mise exec -- make test-migration-checks` after installing both Composer trees
and the [Python XML parser](../../CONTRIBUTING.md#pest-profiling-and-isolated-parallel-feedback).
[Migration evidence](pest-migration.md) records the original case mapping
and the limits of that comparison.

Per-function return values, side effects and errors are captured separately;
see [function behavior](function-behavior.md).

This harness records what Cacti 1.2.31 actually does, so a later Kadupul
rewrite can be checked against it. It is a specification captured by
observation, not a correctness suite. Where Cacti behaves oddly, the harness
records the oddity and marks it. It does not change it.

The working order is observe, capture, assert, preserve.

## Requirements

- Docker with Compose v2
- `mise`, providing Python 3.12
- GNU Make

The application, database, SNMP agent and RRDtool run in containers built from
this checkout, so application tests need no local PHP, MariaDB or net-snmp
installation and never touch a developer database.

The separate `make test-harness-selftest` command also checks native process
supervision on Linux. That check requires a host PHP CLI with POSIX support;
run it with `mise exec php@8.4.25 -- make test-harness-selftest`. CI installs
PHP explicitly for this check. Non-Linux hosts run the other self-tests and
report that native Linux process supervision was not exercised.

## Running it

```sh
make test-characterization    # verify observed behavior against committed goldens
make test-update-golden       # re-record goldens, then review the diff by hand
make test-keep                # leave the containers up to inspect a failure
make clean                    # drop results and stop stray compose projects
```

Scope the report to one group while still running the full pass:

```sh
make test-api
make test-plugins
make test-auth
make test-devices
make test-poller
```

Every scenario always executes, because later ones consume fixtures the earlier
ones create. The scoping flag decides what is verified, not what runs.

Main defaults to `TARGET=kadupul` and PHP 8.4. The historical Cacti 1.2.31
PHP 8.2 observations stay unchanged; their label does not select an application
checkout. Use `--application-root` with the historical checkout when recording
that baseline. Main cannot run on PHP 8.2.

Pick a PHP version with `PHP_VERSION`. Goldens are stored per version, so a
capture on one version never overwrites another.

```sh
PHP_VERSION=8.4 make test-bootstrap-golden TARGET=kadupul
```

## What a run does

1. Starts MariaDB, an Apache/PHP container built from this checkout, and an
   snmpd fixture that answers with fixed values.
2. Imports `cacti.sql` and records the fresh schema.
3. Runs `cli/install_cacti.php` and records its output and exit status.
4. Replaces the admin password and the tool paths, then records scenarios
   across auth, UI, CLI, devices, data sources, graphs, SNMP, plugins and PHP
   diagnostics.
5. Writes `tests/behavior/results/<target>/observations.json`, then compares
   each scenario against `tests/Golden/<target>/php-<version>/<name>.json`.

Containers are torn down afterwards unless `--keep` is passed.

## Golden files

Goldens are the compatibility contract. They never update as a side effect of
a normal run: missing scenarios fail the inventory check with
`Runtime goldens are missing observations`. Only explicit `make test-update-golden`
or `make test-bootstrap-golden` writes them; both refuse to
run scoped, so a partial capture cannot leave the rest stale.

Normalization is deliberately narrow. Filesystem roots become `<APP>` and
`<HARNESS>`, and the base URL becomes `<BASE>`. Known diagnostic clocks,
installer/poller timestamps, the elapsed-time prefix of the poller output-table
warning (retaining its issue count and IDs), PHP diagnostic source-line locations and the byte
count in a recognized failed-write diagnostic are normalized. Dates and arbitrary
numbers in database values, UI output and plugin messages remain unchanged.
Diagnostic records are sorted because processes can interleave log writes;
duplicate records remain present so lost or added diagnostics still change the
comparison. Other observation ordering, identifiers, row counts, scalar types,
and diagnostic message content remain part of the contract.

When a golden changes, read the diff. A legitimate change is approved
explicitly through the differential runner, never by re-recording silently.

## Differential runs

The point of the harness is comparing a baseline against a candidate.

```sh
make test-bootstrap-golden TARGET=cacti-1.2.31
make test-bootstrap-golden TARGET=kadupul
make compare BASELINE=cacti-1.2.31 CANDIDATE=kadupul
```

For captures produced with a separate application checkout, use the controller's results directory:

```sh
make compare BASELINE=cacti-1.2.31 CANDIDATE=kadupul RESULTS_ROOT=/path/to/controller/tests/behavior/results
```

The underlying `tests/bin/compare` accepts `--results-root` too. The default report is written into that directory; `--output` can select a different report prefix. A repeat manifest remains an explicit path passed with `--repeat`.

`make compare` writes `comparison.json` and `comparison.md` under the selected
results directory (by default `tests/behavior/results/`), classifying each scenario as `IDENTICAL`,
`INTENTIONAL_CHANGE`, `REGRESSION`, `NONDETERMINISTIC` or `NEEDS_REVIEW`.

A difference counts as intentional only when an approvals file names the
scenario, carries the digest of that exact baseline-candidate pair, and gives a
reason. Changing either side invalidates the approval.

```json
{
  "auth/login-invalid": {
    "digest": "<digest printed in comparison.json>",
    "reason": "Login error text reworded; see ADR-014."
  }
}
```

```sh
make compare BASELINE=cacti-1.2.31 CANDIDATE=kadupul APPROVALS=tests/Contracts/approvals.json
```

Pass `--repeat` a second candidate run to have scenarios that differ between
two runs of the same code classified `NONDETERMINISTIC` rather than blamed on
the candidate.

## Layout

| Path | Contents |
|---|---|
| `tests/Support/Behavior/harness.py` | Scenario driver. Standard library only, imports nothing from the application. |
| `tests/Support/Behavior/probe.php` | In-process adapter for behavior not reachable over HTTP or the CLI. A rewrite supplies its own. |
| `tests/Support/Behavior/errors.php` | PHP diagnostic capture. Chains to the handler it replaces. |
| `tests/Support/Behavior/function_capture.php`, `function_codec.php`, `function_cases/` | Function-level capture of `lib/functions.php`. See [function behavior](function-behavior.md). |
| `tests/Golden/functions/<target>/php-<version>/` | Function-level goldens, kept apart from the scenario goldens. |
| `tests/Support/Behavior/inventory.py` | Regenerates the lexical surface inventory. |
| `tests/behavior/compose.yml` | Database, web, SNMP and poller services. |
| `tests/Fixtures/plugins/compatibility_test/` | Synthetic plugin exercising the public plugin API. |
| `tests/Fixtures/snmp/` | Deterministic snmpd configuration. |
| `tests/Golden/<target>/php-<version>/` | Recorded contracts. |
| `tests/behavior/results/` | Per-run observations and diffs. Not committed. |

## The probe boundary

Most scenarios go through HTTP or the CLI, which any implementation must
support. Some behavior, such as type coercion in helper functions and plugin
hook dispatch, has no external surface. Those go through `probe.php`.

`probe.php` is the one place coupled to Cacti's internal function names. A
Kadupul implementation supplies its own probe exposing the same observations.
The goldens stay unchanged. Nothing else in the harness names an internal
function, so replacing every class and function in the application leaves the
suite meaningful.

## Recording new behavior

1. Add a scenario in `Harness.scenarios()`, capturing both the application's
   response and the resulting database state. Add its exact name to
   `EXPECTED_SCENARIOS` in `harness.py` as part of the same change.
2. To add scenarios to an existing inventory, run
   `make test-bootstrap-golden TARGET=kadupul PHP_VERSION=8.4`
   and read the new files. Use your intended target label in place of `kadupul`.
   Repeat capture for every existing PHP runtime using its corresponding
   container configuration. Bootstrap permits missing entries during capture
   and writes only the current runtime; it still rejects orphaned scenarios.
   A bootstrap manifest remains incomplete and cannot be compared until every
   runtime inventory is complete. Partial bootstrap writes the current runtime's
   goldens, lists the missing observations, and exits 2; capture the remaining
   runtimes before expecting success. Normal verification also rejects an absent
   current-runtime directory.
   Use `make test-update-golden` for updates to an already complete inventory.
   If a new file contains a value
   that varies between runs, normalize it in `normalize()` or stop recording
   it. Do not normalize a value that carries meaning.
3. Run `make test-characterization` twice and confirm both pass, which is what
   distinguishes a stable contract from a flaky one.
4. Commit the scenario and its golden together.

If a scenario reveals behavior that looks wrong, keep it and mark it. The tags
used in this tree are `@legacy-behavior` for behavior that is odd but relied
upon, `@suspected-bug` for behavior that looks defective, `@security-behavior`
for anything security-sensitive, `@de-facto-api` for undocumented behavior real
plugins depend on, and `@compatibility-contract` for behavior a rewrite must
reproduce exactly.

## Known captured oddities

`sanitize_search_string(null)` reaches `preg_replace()` with a null subject and
emits a deprecation on PHP 8.1 and later, inside that function in `lib/functions.php`. The
harness records the deprecation rather than suppressing it.

Main's committed PHP 8.4 goldens (`tests/Golden/kadupul/`) differ from the
1.2.31 PHP 8.2 goldens (`tests/Golden/cacti-1.2.31/`) in twelve scenarios:
`auth/login-invalid`, `auth/missing-csrf`, `cli/device-help`,
`database/fresh-schema`, `diagnostics/application-log`,
`faults/database-unreachable`, `faults/missing-rrd-file`, `graphs/definition`,
`poller/device-unreachable`, `poller/rrd-failure`, `poller/run-reachable` and
`upgrade/install`. The 1.2.31 goldens stay the historical contract, so
`make compare` against them reports these differences until they are approved as
intended changes.

`get_request_var()` memoizes each name into the `$_CACTI_REQUEST` global. Once
a name is read, later changes to `$_REQUEST` are ignored for the rest of the
request. Callers rely on this, so it is recorded as a contract.
