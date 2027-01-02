# PHP testing migration checkpoint

The starting revision was `bafbd55327e73abd4e79d5b2cabf951f460a4618` on
`kadupulhq/kadupul` main. Validation used separate detached checkouts of that
revision. This checkpoint is **incomplete**. The [scorecard](migration-scorecard.json)
records observed counts and hashes. A null measurement means evidence is missing.
Do not treat this snapshot as a release gate.

## What changed

* [Original discovery](pest-discovery.json) covers eight selectors. Their
  20,915 distinct IDs include 3,525 found twice and 62 found three times.
  Of the 46 other files, 31 listed another 198 original Pest cases
  in individual processes. All retained their IDs. Three more files now list
  nine cases after fixing duplicate path functions. Eleven still fail discovery
  due to missing dependencies or an installed database bootstrap. The standalone
  ping script expects /var/www/html/cacti. See separateDiscovery for exact
  IDs, loader failures and literal references from runners. Listing an ID alone
  does not show its test ran.
  Preserve the exclusions, dedicated scripts and case-sensitive HandOff and
  handoff paths. No file was moved to make it discoverable.
* [PHPUnit inputs](../../tests/tools/phpunit-cases.json) list the 6,341 methods
  in 892 executable classes including 814 Symfony classes, 54 Unit, 23 integration
  and one tools class. All 14,977 expanded cases map to discovered Pest cases.
  There are no retained executable PHPUnit classes in those selectors.
  Abstract fixture classes supply test setup. The PHPStan child still needs
  RuleTestCase to run the actual analyzer. The original classes did not use
  KernelTestCase or WebTestCase as executable bases.
* [Existing Pest inputs](../../tests/tools/pest-cases.json) preserve the other
  5,938 IDs in their original selectors. The discovery check emits every old
  and new ID for 21,113 original cases in `var/migration/discovery.json`. Named variants match by label.
  Numeric variants match by provider order. A digest of the complete mapping
  guards the current association, but cannot prove the inputs themselves.
  Six new isolation controls raise the unit coverage selector from 7,375 to 7,381.
  One additional notification boundary test brings Symfony to 12,933. The
  last complete Symfony run preceded that addition. Its file passed separately.
* Shared catalog route setup, rendering, expectation helpers and isolated calls
  live outside Pest registration. Each isolated test checks a single child
  outcome and imports coverage using the parent's library and driver settings.
  An incomplete child or an infrastructure error must fail separately from an
  assertion. The parent reads the isolated skip prerequisite from PHPUnit's
  text event log because JUnit drops it. The device route fixture boots Pest in the recording process.
  Its 143 nested tests gained eight assertions in exception checks, six in
  DeviceCreateTest and two in DeviceMaintenanceTest.
* The application and test locks did not change. Both declare a PHP 8.4.1
  floor. This run used mise PHP 8.4.25, Python 3.12.12 and Node 22.22.2.
  The application loader supplies Symfony 7.4.27 and Process 7.4.27.
  Pest 5.5.0 supplies its own PHPUnit 13.4.7 and Process 8.2.2 under tests/vendor.
  The application has PHPUnit 13.5.4 under include/vendor. Both installations
  use php-code-coverage 14.6.4. Run both locked installs. The local PHP build
  needed LDAP and separate PCOV 1.0.12 and Xdebug 3.5.0 configurations.

## Results

| Check | Starting point | Current | Required | Status |
|---|---|---|---|---|
| Conversion | 14,977 eligible | 14,977 mapped | 100% | Passed for frozen selectors |
| New domain lines | No additions | No additions | ≥95% per service | Not applicable |
| New domain branches | No additions | No additions | ≥90% per service | Not applicable |
| Critical mutation | No complete run | No complete run | ≥90% each | Blocked |
| Overall mutation | No complete run | No complete run | ≥80% | Blocked |
| Duplicate lines | 14,978 / 259,551 | 12,263 / 246,444 | <5% | Passed |
| PHPStan | 0 | 0 project and selected new support | 0 new | Passed in measured scope |
| Deptrac | 0 | 0 violations and 0 uncovered | 0 new | Passed |
| Flakes | Legacy restore timing failure | Repetitions incomplete | 0 | Blocked |
| Unexplained skips | No complete ledger | Prerequisite audit incomplete | 0 | Blocked |
| Warnings | 2,247 observed | At least 2,228, including suppressed events | 0 | Failed |
| Production coverage regressions | 32,213 unit lines hit | Zero lost unit lines, integrated evidence pending | 0 unexplained | Blocked |
| Required parity | Installer stopped | 1,244 / 1,569 minimum known pairs | 100% per subsystem and overall | Failed |

The line detector uses PHP tokens, ignores comments and whitespace and finds
ten matching consecutive code lines. It counts the union of matching positions
once, including the first occurrence, across tracked and untracked nonignored
PHP files under tests, including helpers, stubs and executable fixtures.
The detector checks both integer cross products. Do not round the share.

The service gate considers every new PHP file below src in a Domain directory
since the recorded start. It checks the source digest, HEAD, completion, Xdebug
driver and independent line and branch totals. A file for which the report
counts no executable line and no branch, such as an enum without methods, has
nothing to measure and is not applicable. A file absent from the report or
without both totals fails. That includes an enum loaded before coverage starts,
for example one named in a Pest data set: use a plain value there and build the
case inside the test. The generated configuration turns coverage-ignore
annotations off, so excluded code is still counted. Controlled boundary tests cover exact and failing
ratios. When a service is added the gate runs Pest
with Xdebug branch coverage in a new directory. It reads XML line and branch
totals separately and checks the source hash. A control against the existing
RrdUpdateFormatter found 75/76 lines and 96/111 branches. Its branch share
correctly failed the threshold. No production service was added.

### Mutation evidence

Infection 0.35.16 uses the locked default operators, a 120 second timeout and
src as the repository's mutation scope. The full check uses kills divided by
kills plus escaped and uncovered mutants. Uncovered mutants stay in the
denominator. No equivalent mutants are approved. Missing modules, errors,
timeouts, skipped, ignored, syntax failures or unreconciled totals invalidate
the measurement. The scorecard lists all eleven critical modules separately.

The full preflight encountered a 512 MiB memory-limit warning in CliFoundationTest
under instrumentation. That case now runs in isolation and the focused rerun
passed. Infection needs the generated Pest class names and real source paths in
JUnit. The wrapper restores these and refuses unmapped Pest coverage. Native
child-only lines cannot be rerun by name and remain uncovered.
A diagnostic CdefFunctions run using the earlier coverage produced 10 kills and
three errors out of 13 mutants. Two PublicVisibility changes broke callable
access and MatchArmRemoval raised UnhandledMatchError. No escaped mutant was
reported in that file. Infection also logged a macOS proc_nice warning.
This is invalid as a score even though the tool printed 100%.

The next full preflight passed 11,478 tests with 1,454 skipped. Infection
planned 92,245 mutants. I interrupted the run after the first generated
interceptor reproduced a macOS proc_nice warning that bypassed PHPUnit.
The partial report listed 1,802 outcomes, including 935 kills, 311 escapes,
158 uncovered, 395 errors and three timeouts. Its JSON reporter exhausted
2 GiB during shutdown. The adapter now rejects startup diagnostics and
keeps incidental success text out of the Infection parser. A direct replay
of the warning returned 101. Full mutation requires a compatible runner
and enough memory for reporting. The partial counts provide no MSI.

The scorecard records all 311 escaped IDs, the uncovered IDs and timeouts
available from the text reporter. Among escapes, 133 affected
DbalIncidentHistory. Database-dependent tests skipped in the preflight.
Prioritize a fixture-backed rerun before classifying these. Two non-equivalent
DeliverNotifications mutants changed the minimum batch from one to two and
permitted another batch at the precise deadline. The original 15 cases passed
both mutants. The new clock-controlled case checks that one delivery is
accepted, the other remains unclaimed and a subsequent call can deliver it.
Using Infection's include interceptor on the two saved mutant files, both
replays now fail that single assertion case, with exit 1. The unmodified
source passes 16 cases with 119 assertions. No full score is inferred.

### Runner evidence

| Runner | Baseline | Rerun | Rerun time |
|---|---|---|---|
| Symfony | 12,932 discovered, 5 errors without driver, 1,465 skips | 11,478 passed, 1,454 skipped, 4,095,433 assertions | 733.51 s |
| Legacy | 3,405 passed, 2 warnings, 15 skipped | 3,407 passed, 15 skipped, 77,357 assertions | 531.36 s |
| MariaDB 10.11 | 608 passed, 9,805 assertions | 608 passed, 9,822 assertions | 481.26 s |
| MySQL 8.4 | 608 passed, 9,805 assertions | 608 passed, 9,822 assertions | 301.09 s |
| Unit coverage | PCOV, 7,302 passed, 2 warnings, 71 skipped, 165,085 assertions | PCOV, 7,310 passed, 71 skipped, 165,105 assertions | 1,886.48 s |

Symfony took 605.12 s with peak RSS 943,259,648 bytes on the first run and
972,931,072 bytes on replay. Legacy took 559.40 s with 148,815,872 bytes and
207,716,352 bytes on replay. Driver availability, fixture access, concurrent
loads and cold caches differed. These timings cannot establish a speedup.
Kernel, process, schema and fixture timings still need separate profiling.

The first Xdebug baseline with missing prerequisites had 59 failures and
two warnings. The matched PCOV baseline on MariaDB 10.11.20 ran in
1,909.06 seconds. Two PollerAcknowledgement warnings made that strict
run exit 1. The first converted run lost 382 covered lines of lib/html.php
and 25 in IconRegistry.php. A method_exists check on Pest's proxy disabled
the native renderer recorder. Calling the coverage helper directly restored
all 407 in the focused renderer test. The final PCOV repeat used
614,187,008 bytes maximum RSS. Across 2,806 files and 138,608 statements
the baseline hit 32,213 lines and the final run hit 32,213. It lost zero
and gained 0. The file report is var/migration/line-comparison.json.
A separate 116-case serialized report recorded 31 device controller, 25
icon registry and 841 HTML renderer lines under native child IDs. Missing
child hits failed the control. These results cover the unit contribution.
The complete integrated coverage comparison is still outstanding.

The initial migration runs exposed an implicit SNMP path helper dependency,
a native PHPUnit invocation in the device fixture and a process-start timing
failure. The helper is explicit, the device child uses Pest and the PID
reaping case allows startup time. An independent timeout case remains.
The original PollerAcknowledgement warning came from a missing rejected
sample argument in the test double. The legacy baseline repeat also failed a
bounded RRD maintenance restore. Keep both timing failures open for stress tests.

Serial and two-worker parallel runs of phpunit-parallel.xml each returned
147 passes, three skips and 1,541 assertions at seeds 12345, 67890 and 314159.
The JUnit comparison found no changed outcomes among these 150 cases.
The isolation and inventory selection returned 38 passes and 301 assertions
per seed. This does not cover all suites. Keep characterization ordered.
The RRD window selection passed 35 cases and the aggregate database selection
passed ten. JavaScript contracts passed. Playwright reported 244 theme passes
and four skips, plus 133 compiled asset passes. Separate checks on an
uncompiled copy passed the layout case with two assertions. The 13 installer
probes passed 54 assertions without coverage, including timing checks.

### Execution diagnostics

[Prerequisites grouped by case ID](pest-skips.json) cover the 1,454 Symfony
skips in the repeat, the 71 unit skips and 15 legacy skips. The last two
were collected from selected reruns whose skipped JUnit names match the
complete suites. The first targeted unit run lacked permission to bind the
proxy socket and failed. With the loopback fixture it passed 31 cases and
skipped 71. Supplying RRDTOOL_TEST_BINARY added 48 unit passes and three
legacy passes. The remaining profiles include Linux, privilege separation,
SNMP, proxy checkout and database prerequisites. The model-driven RRD
adapter gap is a missing implementation. The ledger documents observed
prerequisites only. Other execution profiles still require review. CI checks
the full Symfony skip identities, including dataset names, against this ledger.

Matched PCOV Symfony runs recorded 2,079 and 2,060 warning events, respectively.
All were marked suppressed by PHP or framework code in the PHPUnit event logs.
Another 168 CSRF warnings appeared in each framework log. The unrounded
warning totals above count both streams. Comparing mapped test ID, issue kind
and first message line found 199 new exact strings involving temporary files,
ports and cache failures. No new test ID and issue kind combination appeared.
None was waived. The 454 suppressed deprecation events repeated on both
sides. The native baseline also recorded one PHP and 61 PHPUnit deprecation
events. The Pest repeat recorded neither category. PHPUnit notice events
changed from 11,533 to 11,274. Isolated subprocess logs are incomplete, so
these counts cannot clear the global diagnostic target.

CactiSortValidationTest originally failed during loading due to duplicate
path functions. A scratch copy of the starting tests with only that premature
helper load removed matched the seven current results. Two passed, two
warned about missing web configuration, and three failed. Review array
normalization, multi-column session state and the allowlist outcome. The
original assertions and the existing selector exclusion are unchanged.
Replay this separate file from tests/ with the command below.

```sh
mise exec -- php vendor/bin/pest --test-directory=. --no-configuration --bootstrap bootstrap-unit.php Unit/CactiSortValidationTest.php
```

## Contract inventory

[Paired datasets](../../tests/Support/Parity/contracts.json) name both entry
points, expected values, backends and invariants. [Frozen IDs](../../tests/Support/Parity/required.txt)
use a contract, scenario and backend. Fresh PHP processes run each side in a
private directory with UTC and seed 12345. An independent expected result and
unchanged state are required on both sides. No discrepancy is approved.

| Behavior | Executed scope | Result |
|---|---|---|
| RRD update | Historical lib/rrd.php at 1e8eaca26b84b128c39ce8cc8ece42d7ff76aac1 against RrdUpdateFormatter | 7/7 |
| RRD graph points | Replay the two sets of updates in RRDtool 1.11.0 with a fixed CDEF | 4/4 |
| CDEF token | get_cdef_item_name and CdefFunctions::rpn | 12/12 |
| VDEF token | get_vdef_item_name and VdefFunctions::rrdValue | 10/10 |
| Tree permission | is_tree_allowed and DbalTreeAccess::allowsTree, seven scenarios on each of six engines | 42/42 |
| Ordered characterization | Cacti 1.2.31 PHP 8.2 and Kadupul PHP 8.4 references, MariaDB 10.11 | 16/34 |
| Function cases | 78 functions in the existing harness | 1,153 / 1,460 paired, all 1,460 modern goldens verified in the standard run |

The RRD contract compares ordered template rows after flattening command
batching. Decimal strings, zeros, unknowns, timestamps and missing intervals
remain exact. The graph checks create separate 300-second GAUGE archives with
a heartbeat of one step and run each side's emitted commands in order. The
oracle doubles the six hand-checked samples, preserving nulls for unknowns
and for intervals longer than the heartbeat, including the first point after
a gap. Each command stream must match the expected readings even where
the graph hides an update. It covers the start and end of the export, out-of-order input and
recovery. RRDtool evaluates the CDEF on both sides. The check does not
exercise either application's complete graph builder. Token probes use
a recorded storage row and the legacy vocabulary. The permissions contract
uses distinct fresh schemas and read-only transactions on MariaDB 10.6,
10.11 and 11.8 and MySQL 8.0, 8.4 and 9.7. It compares table snapshots
and access decisions, including disabled groups. Dispatch effects outside this
read-only adapter still need their own contracts.

[Ordered IDs and reference hashes](../../tests/Support/Parity/goldens.json)
cover installation, authentication, CLI, devices, graph creation, plugin hooks,
polling, SNMP, API, diagnostics and failure paths. Initial installation failed
at CacheDirectoryLock.php during cache refresh. Providing an application-owned
0750 cache parent in the fixture allowed both the original and current runs to
finish. The two captures agree on all 34 observations. Fifteen already differ
from committed Kadupul goldens and three more differ only from Cacti.
The scorecard labels those as regression against the saved target or unresolved
respectively. None is approved or attributed to a production change here.
No golden was replaced.

The minimum recorded scope is 1,569 pairs. Of these, 1,244 currently
agree with both implementations and the expected results. This is a lower
bound on scope. The inventory of migrated behavior is incomplete. The live RRD, token and permission checks
account for 75 passes and the ordered checks for 16. The historical function
runner extracts the release/1.2.31 archive with bundled vendor files and uses
its installer and schema in a separate MariaDB project. The modern project
starts independently. Both probes have the same error recorder, UTC, process
timeouts, rollback logic and case definitions. Each probe uses the application's
own log in its disposable project. The JSON envelope follows the existing
function codec, which retains PHP array order through typed key-value pairs.
Of 1,460 named function cases, 1,153 agreed, 249 differed between
implementations, 57 were blocked and one failed the modern golden check.
The isolated CactiShutdownHandler.ignored_message_user_warning prelude
differed from the usual grouped invocation. Treat this as an unresolved
isolation discrepancy. The 57 blocked cases include 41 missing counterparts,
seven historical padleft timeouts and nine diagnostic cases. These remain
outstanding even when a warning was deliberately triggered. The scorecard
lists every function ID and reason for the failed probes. The
comparison includes signatures, first calls, warm calls, reference parameters
and side effects recorded by the existing behavior harness. The reference
runner keeps error and padding cases separate so a diagnostic or an infinite
historical loop cannot mask subsequent cases.

The historical implementation of padleft updates a temporary variable in
its loop while the length check uses the unchanged original string. The
pad_needed_letter input is an example. A timeout is reported separately.
The current function must still match its committed expected result. No
exception was granted for the defect. The 1.2.31 release has no corresponding
log_client_addr_proxy_diagnostic or user_setting_value_allowed function.
Both sets of IDs remain blocked.
The older cf70ba4 differential summary covered only 628 cases in
27 functions with 99 differences. It cannot replace a fresh paired run.

Inventory work remains for configuration writes and recovery, poller scheduling,
SNMP import and reindex, data queries, full graph and time-series calculations,
template inheritance, discovery, plugin and API side effects and retired entry
points lacking verified fixtures. These areas need individual IDs, counterpart
and backend tracing before the denominator can be called complete. Keep
unmigrated features separate when their migration state is established.

## Replay and review

Use a clean disposable checkout. Install locked packages, build assets and
install RRDtool and supply the test PHP extensions listed in CI. For coverage, use a 2 GiB memory
limit and PCOV rooted at the absolute checkout path, excluding both vendor
trees. Database commands require disposable services and the BOOST_DB_* and
KADUPUL_TEST_MYSQL_* variables from the database-contracts job. Never point
them at an installed application. Use a distinct project name for each worker.

```sh
mise exec -- composer install
mise exec -- composer install --working-dir=tests
mise exec -- npm ci --ignore-scripts
mise exec -- npm run build
mise exec -- php bin/console asset-map:compile
mise exec -- make test-harness-selftest test-runner-contracts
mise exec -- make test-parity test-migration-checks test-migration-analysis
mise exec -- make test-symfony test-legacy
mise exec -- make test-database
mise exec -- make test-unit-coverage
mise exec -- python tests/Support/Parity/check.py --backend mysql:8.4 --case permissions.tree.denied@mysql:8.4
mise exec -- python tests/Support/Parity/check.py --case rrd.update.unordered-gap@php
mise exec -- make test-characterization 'BEHAVIOR=PHP_VERSION=8.4 ./tests/bin/behavior --project kadu-bafbd55327-b'
mise exec -- make test-functions 'FUNCTIONS=PHP_VERSION=8.4 mise exec -- python tests/Support/Behavior/harness.py functions --project kadu-fn-bafbd55327'
mise exec -- make test-parity-golden
mise exec -- make test-parity-functions
mise exec -- make analyse
mise exec -- tests/tools/check_php_style.sh HEAD
mise exec -- python tests/tools/test_mutation_changed_lines.py
mise exec -- make test-mutation-full
git diff --check
```

For the six-engine checks, provision the matching pinned service from
.github/workflows/ci.yml for each engine and pass its matrix name to
`python tests/Support/Parity/check.py --backend ENGINE`. Omit --case to
execute every scenario on that engine. Each report includes the precise
single-pair replay. Function comparisons write a status per ID and changed
field names with digests to var/migration/functions.json. The entire ordered
function corpus is the replay for those IDs.

For the alerting boundary control, rerun the following selection. The partial
Infection IDs are 69b76f6e843bc38ba7086bbce534181b and
b1b584d756ba9c58e656e79f72de3855. Check the skip ledger against an actual
complete event log and JUnit from the same invocation.

```sh
mise exec -- tests/bin/run symfony tests/Symfony/Alerting/Application/DeliverNotificationsTest.php
tmp=$(mktemp -d)
start=$(date +%s)
mise exec -- composer test -- --log-events-text "$tmp/events" --log-junit "$tmp/junit.xml"
mise exec -- python tests/Support/Parity/skips.py --suite symfony --events "$tmp/events" --junit "$tmp/junit.xml" --since "$start"
mise exec -- php tests/Support/Parity/children.php tests/coverage.php
```

Use a fresh temporary directory for tmp. The final command requires the
merged unit coverage PHP artifact from the SonarCloud job. That check
requires actual native child test IDs on the device controller, icon registry
and HTML renderer.

For the bounded parallel selector, run the following from tests/ in mise.
Repeat with --parallel --processes=2, write each report to a fresh path and
compare all six with tools/flaky_report.py.

```sh
for seed in 12345 67890 314159; do
  php vendor/bin/pest --test-directory=. -c phpunit-parallel.xml --order-by=random \
    --random-order-seed="$seed" --fail-on-empty-test-suite --fail-on-warning \
    --fail-on-risky --log-junit "serial-$seed.xml"
done
```

For file-level comparison, record the Unix start time of each PCOV run,
pass --coverage-clover with a distinct output path through tests/bin/run
unit-coverage and use the same driver, source configuration and DB engine
in both checkouts. The local checker freezes this migration's unit source
inventory and rejects missing device child hits. A line gained elsewhere
does not offset a lost line. The audit-client instrumentation file is not
a production source.

```sh
mise exec -- make test-migration-coverage BASELINE_ROOT="$original" \
  BASELINE_CLOVER="$before" BASELINE_SINCE="$before_start" \
  CURRENT_CLOVER="$after" CURRENT_SINCE="$after_start"
```

The fast gates reject empty discovery, scope loss, altered outputs, unexpected
writes, missing results and insufficient ratios. The scorecard check validates the scope and arithmetic of the local
checkpoint. It cannot substitute for running any suite. Fresh integrated coverage, mutation, skip and warning evidence,
all supported CI variants and final subsystem review remain necessary.

### Historical comparison

Run `make test-parity-golden` and `make test-parity-functions` separately
before assessing parity with Cacti. Twelve of the 34 checked-in pairs already
differ between the two projects. Enabling exact equality only on pushes to
main would let a pull request pass and then fail on the same code after merge.
The application smoke job keeps checking Kadupul's own behavior. The historical
comparisons remain strict and need separate investigation before rollout.
