# Test suites on main

[Build the application and browser assets](../README.md#build-from-source)
and install the test dependencies below. Run a focused test from the
repository root with a file path or a filter.

```sh
mise exec -- php tests/vendor/bin/pest --test-directory=. -c phpunit-symfony.xml --filter AboutPresentation --fail-on-empty-test-suite
```

To verify discovery and case mappings, install the
[Python XML parser](../CONTRIBUTING.md#pest-profiling-and-isolated-parallel-feedback),
then run `mise exec -- make test-migration-checks`. The check compares test identities. Run the affected suites to
verify behavior. See the [Pest migration checkpoint](../docs/testing/pest-migration.md) for the
case map, live comparison contracts, unresolved goldens, scorecard and replays.

Use `mise` with the versions in `mise.toml`. Install the locked application
dependencies with `mise exec -- php "$(command -v composer)" install` and the independent test
dependencies with `mise exec -- php "$(command -v composer)" install --working-dir=tests`.
Both trees use PHPUnit 13 and Symfony Process 8.2. The separate test tree
keeps Pest tooling out of the application dependencies. `autoload-application.php`
loads the application's packages first and takes only the runner's own classes
from `tests/vendor`, so tests exercise the versions that ship. Do not run a generic `phpunit` command: the
default configurations have different bootstrap and database requirements.
Use `memory_limit=2G` in the local PHP coverage configuration for the whole-tree
report; completing selected tests alone does not establish that the report was written.

Opted-in native coverage producers use `NativeCoverageStack::capture()` to bind
their child to the parent's installed application or tests library, including
its version and class digest. Define `RRD_TEST_PARENT_COVERAGE_STACK` before
loading the shared collector and pass the descriptor to native evidence
snapshot/import checks. An autoload path is never part of the handoff. Producers
without an explicit descriptor retain their existing stack selection.

`make test` retains its existing behavioral characterization meaning. There
is no aggregate command that establishes that all CI checks passed.

| Command | Discovery and prerequisites |
| --- | --- |
| `make test-characterization` | Ordered container scenarios and committed goldens; see the [characterization guide](../docs/testing/README.md). Requires Docker Compose. |
| `make test-symfony` | Pest 5 with PHPUnit 13, `phpunit-symfony.xml`, `tests/Symfony`. Also available through `composer test`. |
| `make test-legacy` | Pest 5, `tests/phpunit-spikekill.xml`: its explicit legacy regression suites, beyond spike removal. CI exercises privileged and unprivileged variants. |
| `make test-database` | Pest 5, `tests/phpunit-database.xml`: the explicit database contract files. Prepare a disposable database and set the `BOOST_DB_*` connection variables as in the CI database matrix; these tests perform writes. |
| `make test-unit-coverage` | Pest 5, `tests/phpunit-coverage.xml`: the configured Unit, HandOff, handoff and mutation contribution, with existing exclusions preserved. Requires PCOV or Xdebug; writes its configured Clover report. |
| `make test-javascript` | Node's native test runner, all `tests/Unit/*.test.mjs`. Install root dependencies with `mise exec -- npm ci` and build shipped assets with `mise exec -- npm run build` first. Some contracts also execute PHP; run with the locked PHP runtime and required extensions. This includes more contracts than the root `npm test` selection. |
| `make test-themes` | The existing `test:themes` script in `tests/e2e/package.json`, explicitly using `playwright.config.js` and its local PHP server. Install locked browser dependencies with `mise exec -- npm ci --prefix tests/e2e` and the required Playwright browser/system dependencies. |
| `make test-runner-contracts` | Python subprocess tests for suite dispatch, argument preservation, unavailable dependencies, empty JavaScript discovery and runner failure propagation. |

The `Spike-removal contracts` CI job records JUnit from both ordinary and
privileged legacy runs.
`tests/tools/verify_pest_inventory.php` compares each registered file's case
count with native Pest discovery using explicit canonical selectors. Missing
files or reports, mismatched counts, failures and files with no executed case
across the supplied modes fail verification. Skipped cases are reported
separately. The reports are retained in the `spike-removal-evidence` artifact.

After installing both locked PHP dependency trees, run the verifier's parser and
native omission regression with:

```sh
mise exec -- php tests/vendor/bin/pest --test-directory=. --no-configuration --bootstrap include/vendor/autoload.php --fail-on-empty-test-suite tests/tools/PestInventoryTest.php
```

Pass native runner arguments directly when narrowing or inspecting discovery:

```sh
./tests/bin/run symfony --list-tests
./tests/bin/run legacy --list-tests
./tests/bin/run database --list-tests
./tests/bin/run unit-coverage --list-tests
./tests/bin/run javascript --test-name-pattern='specific behavior'
./tests/bin/run themes --list
```

PHP entrypoints fail on empty test suites. Missing vendor entrypoints and
empty JavaScript discovery fail before launching the runtime. Filters can
narrow the run; a successful filtered run proves only the selected cases.

Installed HTTP/CSP browser tests intentionally use the separate
`tests/e2e/playwright.config.ts` configuration and `E2E_BASE_URL`; they are
not part of the local theme command. Follow their existing
[browser instructions](e2e/README.md) and CI provisioning.

CI also runs installed application smoke tests, database engine matrices,
security scripts, poller/HTTP coverage producers, coverage receipt validation
and negative self-tests, catalogs, dependency/build checks and other native
jobs. The unit coverage command alone does not establish complete Sonar
coverage or its quality gate. Preserve the native jobs and their provenance
registrations when changing test paths; inspect `.github/workflows` for the
current authoritative job selections.

Name new files and cases after the behavior or invariant they exercise.
Use `*SourceContractTest.php` for structural/source checks, `*Test.php` for
native PHP behaviors, and `*.test.mjs` for Node contracts. Keep upstream
issue/advisory identifiers in comments as provenance. A source assertion
that a function signature exists does not prove that the file parses or that
the function executes.

The placeholder regression file is `Unit/InputStringPlaceholderRegressionTest.php`; its existing coverage exclusion remains while #805 tracks its fixture dependency. `integration/DataInputImportValidationContractTest.php` checks source ordering and native shared-validator contracts. The registered Symfony HTTP/worker scenarios provide installed data-input save/persistence evidence. Issue references and inherited attribution remain in both files.
