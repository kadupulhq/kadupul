# Pest 5 migration plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development or superpowers:executing-plans. Steps use checkboxes.

**Goal:** every PHP test is an idiomatic Pest 5 test that passes in random order and with `--parallel`.

**Architecture:** Pest stays in its own dependency tree, `tests/vendor`, because it needs `symfony/process` 8.2 and the application ships 7.4. The test autoloader registers the application's packages first and takes only runner classes from `tests/vendor`, so tests exercise the versions that ship. Files are converted by a syntax-tree converter, then reviewed by hand, in pull requests grouped by module.

**Tech stack:** PHP 8.4.1+, Pest 5.5, PHPUnit 13.4 (through Pest), pest-plugin-arch, pest-plugin-phpstan, paratest.

**Spec:** the request of 2026-12-21, summarized under Global constraints.

## Size on 2026-12-21

| Item | Count |
| --- | --- |
| Files with a PHPUnit class | 837 (765 Symfony, 51 Unit, 20 integration, 1 tools) |
| Test methods / assertion calls | 5,776 / 24,300 |
| Files with a data provider | 341 |
| Files with `foreach` | 553 |
| Files that use PHPUnit process isolation | 51 |
| Files with `setUpBeforeClass` or `tearDownAfterClass` | 28 |
| Files that touch `$GLOBALS` or `global` | 81 |

## Global constraints

- PHP floor `>=8.4.1`; `pestphp/pest` `^5.5`. Do not change production dependency versions.
- Converted files contain no PHPUnit class, `self::assert*` or `$this->assert*`, `#[DataProvider]` or loop over input cases.
- Each converted file keeps its SPDX header and `declare(strict_types=1)`, and has its own namespace (`Kadupul\Tests\<Module>\<File without Test>`), because Pest loads every file into one process and helper functions would clash.
- A conversion never lowers the number of executed cases or assertions for a file, and never adds a skip. Record both numbers before and after.
- No `sleep()` to wait for a condition: wait on the condition with a deadline, or inject the clock.
- Shared names (database schemas, temporary directories, ports, cache directories) include the worker token.
- Do not convert a file that an open pull request changes.

## Review focus

1. A converted assertion with its expected and actual values swapped: it must fail when the behavior breaks, with a readable message.
2. `assertEquals` turned into a strict comparison, or the reverse: the comparison stays as strict as it was.
3. A dataset that yields nothing: the run must fail, not pass with no cases.
4. Two workers using the same schema or directory: each must have its own.
5. A test that passes only after another test set a global: random order must expose it.

## Tasks

### Task 1: PHP 8.4.1 and Pest 5 (own pull request, from `main`)

**Files:** `composer.json`, `composer.lock`, `tests/composer.json`, `tests/composer.lock`, `include/runtime.php`, `InstallerRuntimeComparison.php`, `NativeInstallerBackend.php`, their tests, CI, docs.
**Produces:** `tests/autoload-application.php`, loaded by Composer's `files` autoload in every process.

- [ ] Test that 8.4.0 is refused and 8.4.1 admitted by the preflight, the installer comparison and the installer check.
- [ ] Raise the floor and install Pest 5.5 and PHPUnit 13.
- [ ] Test that `Symfony\Component\Console\Application` and `Symfony\Component\Process\Process` load from `include/vendor` and `PHPUnit\Framework\TestCase` from `tests/vendor`.
- [ ] Fix what PHPUnit 13 refuses: extra data-set arguments, `with()` without `expects()`, the coverage driver double.
- [ ] Run the Symfony, unit, database and legacy suites; compare case counts with `main`.

### Task 2: Shared foundations (after #1720, #1721 and #1723)

**Files:** `tests/Pest.php`, `tests/Expectations.php`, `tests/Support/Worker.php`, `tests/Arch/*Test.php`, `phpstan-tests.neon`, `phpunit-symfony.xml`.
**Produces:** `Worker::token(): string`, `Worker::directory(string $purpose): string`, `Worker::schema(string $prefix): string`, `Worker::port(): int`; expectations named after repeated checks.

- [ ] Test that two worker tokens give different schemas, directories and ports, and that a directory is removed after its test.
- [ ] Bind base classes and traits with `pest()->extend(...)->use(...)->in(...)`.
- [ ] Add architecture tests: strict types in `Kadupul` and `Kadupul\Tests`; no `dd`, `dump`, `var_dump`, `die` or `ray`; Domain does not use Symfony HTTP, Doctrine or Infrastructure; Application does not use HTTP requests or sessions. Deptrac stays the authority for module boundaries.
- [ ] Add an architecture test listing the files not converted yet. It fails when a new PHPUnit class appears or a converted file stays on the list.
- [ ] Run the unchanged Symfony classes through Pest in CI with the same case count.

### Task 3: The converter

Lives on the local branch `chore/pest-converter`; it is not published.

- [ ] Fixtures for each rule: assertions with and without messages, assertion chains, providers with and without keys, helpers that use `$this`, properties, constants, traits, exceptions, literal loops.
- [ ] It refuses a file it cannot convert completely and says why. It never writes a partial conversion.
- [ ] A comparison script runs a file before and after and fails when cases drop, assertions drop or skips rise.

### Task 4: Convert by module (one pull request per group, 40 to 80 files)

Order: Graphing, Platform, IdentityAccess, Monitoring, Alerting, Telemetry, Extensions, ModelRegistry, Translation, PHPStan, then `tests/Symfony/*.php` by page, then `Unit` and `integration`.

For each group:

- [ ] Convert, then read every changed file. Turn loops over input cases into datasets and repeated checks into expectations.
- [ ] Run the comparison, three random orders and three parallel runs.
- [ ] Break the code under test in at least five places and see the converted tests fail.
- [ ] Independent review, then merge.

### Task 5: Process-isolated tests (51 files)

**Produces:** `runIsolated(Closure|string $fixture, array $input): IsolatedResult`, which starts a child PHP process with a deadline and returns its exit code, output and result.

- [ ] Replace each `RunInSeparateProcess` with `runIsolated()`, keeping the child coverage registration.

### Task 6: Parallel and random order in CI

- [ ] Run every suite with `--parallel` and with `--order-by=random`, three times each; fix each collision at its cause.
- [ ] Replace the reviewed list in `tests/phpunit-parallel.xml` with the whole suite.
- [ ] Combine the coverage of parallel workers; total coverage must not drop.

### Task 7: Remove the old runner

- [ ] Move mutation testing to Pest's own plugin, then remove PHPUnit and Infection from the application's dependencies.
- [ ] Update `Makefile`, `tests/README.md`, `CONTRIBUTING.md`, `docs/ci.md` and the CI selectors.

## Done

1. No PHPUnit class is left under `tests/`, and the list of unconverted files is gone.
2. `pest --order-by=random` passes with no failure.
3. `pest --parallel` passes in three runs in a row.
4. Architecture tests and PHPStan report no error.
