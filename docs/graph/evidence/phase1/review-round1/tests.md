# Tests review, phase 1
Verdict: CHANGES REQUESTED
Candidate: af02a4f775be
Reviewer: claude-sonnet-5-6, Anthropic (as stated by the session environment)

Gating findings: TESTS-1 and TESTS-2. The others do not block on their own.
All existing suites pass. Paths below are under `/private/tmp/claude-501/s/447677073354/scratchpad/review/p1/tests/`.

## Coverage

**Suites rerun**

| Suite | Discovered / executed | Result |
| --- | --- | --- |
| Rust workspace | 159 / 158, 1 ignored (crash-test helper, started by its parent test) | pass |
| PHP graph, grant, golden, architecture, OpenAPI selection, with MariaDB | 165 / 165, 0 skipped | pass |
| Acceptance self-test | 24 positives, 28 negative controls | 0 wrong outcomes |
| sim-interop (gnmic) | 9 / 9 | pass |
| Acceptance phase1 | 132 assertions, 0 steps not run | 0 failed |

**Acceptance scenarios**

| Scenario | Asserted by | Gap |
| --- | --- | --- |
| A1 | `P1-ID/READ/PATH/PROP/FACET/LIFE` | `type` and `name` properties are not in the expected file |
| A2 | `P1-DUR`, store `crash.rs` | none found |
| A3 | `P1-ACCESS`, `P1-AUTHN`, `P1-HIDE-*`, `GraphApiTest` | none found |
| A4 | `P1-PATH`, `P1-HIDE-B/D` | none found |
| A5 | `P1-NODELETE`, `P1-LIFE`, connector and conformance tests | TESTS-2 |
| A6 | segmented: projection, store, rpc, golden, `ValueMappingTest`, `GraphApiTest` | TESTS-5 |
| A7 | `P1-SEC-*`, `security.rs`, `rpc.rs` | console and admin-RPC output is not in the secret scan |

**Phase 1 requirements with no assertion, or only a document or config**
- No assertion: O-10, second half (TESTS-1); C-16 offline/no egress (phase 1 part); S3 "no TCP listener".
- Partial: C-07 (TESTS-3); T-11 (the store's `MAX_WAITING_BATCHES` limit is not referenced by any test I searched; connector backpressure is tested with a fake).
- Shown by document or config only, not judged by me: M-01 to M-04, M-06, C-29, T-01, T-02, T-04, T-06, V-14, V-15, P-*.

**Not examined:** CI on GitHub, Linux, the benchmarks and budgets, a full clean install, the full Symfony suite.

**Mocks and oracle**
- `GraphApiTest` uses `FakeGraphReader`, so it bypasses `MessageMapper`, `Requests` and the adapters. Only `GrpcWebClientTest`, against a canned responder, and acceptance cover them.
- `tests/graph/expected/phase1.json` agrees with the scenario and the contract, and holds no generated ids. I found nothing suggesting it was produced from system output, but I cannot prove how it was written.

**Determinism and isolation:** random container names, temp directories and sockets. `free_port` has a small time-of-check race. Result files go to a fixed `tests/graph/out/`, so two runs in one checkout overwrite each other. `GrpcWebClientTest` has a wall-clock bound (< 2 s). No order dependence seen, though I did not shuffle test order.

## Checks executed

### 1. Independent end-to-end u64 and deny check
- Requirement IDs: O-15, A6, S4, C-24, A2.
- Environment and tool versions: macOS 27.3.1, Rust 1.98.0, PHP 8.4.25, Python 3.14.11, MariaDB 10.11 (disposable).
- Command: `CARGO_TARGET_DIR=<scratch>/e2e-target python3 scratch/e2e_u64_deny.py scratch/e2e-tree` (`e2e-tree` was a local clone of the candidate, removed afterwards).
- Fixture and seed: the phase 1 scenario plus `last-change` 2^64-1 and 2^63, then a change to 2^53+1. No random seed.
- Oracle: boundary values computed from O-15, required as quoted decimal strings in the raw JSON before and after `kill -9`. S4: a deny on site-a beats an inherited allow on root; a hidden resource matches an absent one byte for byte; an old page token is refused; an account with grants but no graph realm gets 403.
- Actual result: 28 assertions, 0 failed, exit 0.
- Negative controls: (a) `--wrong-oracle` (2^64-2 and 2^53): 6 failures, exit 1. (b) Connector parses u64 through f64: 2^53+1 served as `9007199254740992`, 4 failures, exit 1. Restored.
- Output: `scratch/e2e.log`, `scratch/e2e-wrong-oracle.log`, `scratch/e2e-broken-prod.log`.

### 2. Web tier without the admin socket
- Requirement IDs: S5.
- Command: check 1, with `KADUPUL_GRAPH_ADMIN_SOCKET` removed from the web server's environment in `kgstack.py`.
- Expected: web reads work; console commands still have the socket.
- Actual: 28/28, exit 0. S5 is achievable as a deployment.
- Negative control: none for this variant.
- Output: `scratch/e2e-noadmin.log`.

### 3. Suite reruns
- Requirement IDs: V-13, V-14.
- Commands:
  - `cargo test --workspace --locked`
  - `pest --configuration phpunit-symfony.xml --fail-on-empty-test-suite --filter 'ResourceGraph|GraphGrant|GraphSchemaUpgrade|GraphContract|GoldenFixtures|ArchitectureTest|ValueMapping|GraphConsole|GrpcWeb|GraphApi|OpenApiContract|ApiPlatformWiring'`
  - `tests/graph/bin/acceptance phase1 --self-test`, `acceptance phase1`, `sim-interop`
- Fixture: repository fixtures. Expected: all pass with nonzero counts. Actual: table above, all exit 0.
- Negative control: the mutations below.
- Output: `scratch/rust-baseline.log`, `php-baseline.log`, `php-junit.xml`, `selftest.log`, `acceptance.log`, `acceptance-result.json`, `interop.log`.

### 4. Mutation testing (each restored)
- Command: `python3 scratch/mutate.py <name>...`. Expected: every mutant fails at least one test.
- Logs: `scratch/mut/`.

| Mutant | Result |
| --- | --- |
| R1 deny ignored, R2 hidden resource returned, R3 explicit delete ignored (store) | caught |
| R4 future-time clamp removed, R5 page token ignores policy version | caught |
| R6 peer uid unchecked, R7 socket mode 0666, R8 sibling names unchecked | caught |
| G1 u64 through f64, G2 deletes ignored, G3 credential containment removed | caught |
| G4 target mismatch accepted, G5 undecodable snapshot declared complete | caught |
| P1 realm check removed, P2 deny dropped, P3 disabled group counts | caught |
| P4 locked account passes `effective()` | **survived** |
| P5 STALE and UNSUPPORTED mapped to PRESENT | **survived** |
| P6 RETIRED and CONTESTED mapped to ACTIVE | **survived** |
| P7 `GetScope` sends no access context or selection | **survived PHP tests**; acceptance fails, incidentally, at `scope:move` |
| P8 list drops the `parent` filter | **survived PHP tests** (acceptance not run) |
| S5 web provider calls `AdministerGraph` | **survived** the web-tier test, `ArchitectureTest` and deptrac |
| Mass delete on interrupted snapshot | caught by connector and conformance tests; **not** by the acceptance no-delete check |

## Findings

### TESTS-1 (major, gating)
- Location: `graphd/crates/kadupul-gnmi/src/connector.rs:166-172`, `graphd/crates/kadupul-graph-store/src/schema.rs:66`, `docs/graph/contracts.md:254`.
- Expected: O-10 and brief section 3 say advertised support is distinguished from verified support. The contract says "Advertised models from `Capabilities` are recorded as advertised."
- Observed: only the model count is logged. The models are then dropped. `source_status` has no place for them, nothing exposes them, and no test or acceptance assertion checks the distinction. O-10 names acceptance phase 1 as its evidence; acceptance asserts only source timestamps.
- Reproduction or reasoning: read the lines above; `grep -rniE "advertis|supported_models" graphd/crates/kadupul-gnmi/src graphd/crates/kadupul-graph-store/src graphd/proto` finds only the client struct and test support.
- How to verify a fix: after ingest, source status (or an equivalent read) lists the advertised models, marked as advertised, and marks a path verified only once data arrived. Assert that a model the simulator advertises but never sends data for is not verified.

### TESTS-2 (major, gating)
- Location: `tests/graph/bin/acceptance`, `changes()`: `withhold_sync`, `reconnect`, `still_there("after a snapshot without sync_response")`, then `reconnect`.
- Expected: A5/O-11. The assertion runs after the partial snapshot has been abandoned.
- Observed: it runs 3 s after the partial stream opens, while that stream is still open (`sync_idle` is 120 s). The stream is dropped only by the next `reconnect`, and no check follows. The assertion cannot see a deletion made when the partial snapshot ends.
- Reproduction: `python3 scratch/massdelete.py` in a copy of the clone (diff: `scratch/massdelete.diff`), then run acceptance. The connector deletes what it had seen (daemon log: `REVIEWER MUTANT mass delete`, `gone: 1`). Both `P1-NODELETE` lines pass, and `deleteLeaf` passes on the now-deleted resource. The only failure is a much later, unrelated list assertion (`expected ["Ethernet1"], actual []`). Logs: `scratch/acc-massdelete.log`, `scratch/massdelete-logs/`.
- Mitigation: the connector test `interrupted_snapshot_deletes_nothing_and_resynchronizes` and the conformance test do catch this mutant.
- How to verify a fix: call `drop_streams` first, wait for the source to degrade, then assert before any resynchronization can revive anything; also assert lifecycle and unchanged revisions. The mutant must fail at `P1-NODELETE`.

### TESTS-3 (major, non-gating)
- Location: `src/ResourceGraph/Infrastructure/Grpc/MessageMapper.php` (lifecycle and property-state `match`).
- Expected: C-07, the states stay distinct end to end, shown by golden fixtures and API tests.
- Observed: P5 and P6 survive. API tests feed domain objects through a fake reader; `GrpcWebClientTest` sends only PRESENT, UNKNOWN and ACTIVE; golden tests do not use `MessageMapper`. By reading, the production mapping is correct.
- How to verify a fix: a wire-to-API test over every `PropertyState` and `Lifecycle` value; P5 and P6 must fail.

### TESTS-4 (minor)
- Location: `tests/Symfony/ResourceGraph/GraphApiTest.php`, "the web tier holds no administrative port"; `tests/graph/lib/kgstack.py` `serve()`.
- Expected: S5, the web process has no administrative socket.
- Observed: the test only searches `Infrastructure/Symfony/Api/*.php` for two strings. A provider injecting `AdministerGraph` passes. Acceptance gives the web server the admin socket.
- How to verify a fix: start the web server without `KADUPUL_GRAPH_ADMIN_SOCKET` (check 2 shows it works), and assert from the compiled container that no web service reaches `GraphAdministration`.

### TESTS-5 (minor)
- Location: `tests/graph/scenarios/phase1.json`, `expected/phase1.json`.
- Expected: A6 values identical across the whole chain; S4 deny precedence.
- Observed: acceptance carries only values up to 2^32-1. The 2^64-1 values are counters, which are deliberately not stored. Acceptance also adds no deny grant and never tries a valid token without the graph realm. Segment tests cover each, and my check 1 shows the chain works.
- How to verify a fix: add `last-change` boundary values, one deny grant and a no-realm account to acceptance.

### TESTS-6 (minor)
- Location: PHP tests and `tests/graph/bin/acceptance`.
- Observed:
  - P4, P7 and P8 survive the PHP tests. For P4, token authentication may already refuse locked accounts, so this could be an untested second layer.
  - `GET /v1/graph/scopes/{id}` is requested in acceptance, but its status and body are never asserted; `resourceTypes` is not requested.
  - The `changes` steps do not assert lifecycle.
- How to verify a fix: tests for a locked account in `effective()`, the exact requests sent by `GetScope` and the parent filter, and one end-to-end scope read.

## Limitations
- One run of each suite on a shared, heavily loaded Mac. No flakiness sampling.
- P8 was not run against acceptance. I expect its hidden-parent check to fail, but that is inference.
- TLS verification itself was not mutated; `security.rs` has wrong-CA and plaintext tests, which I did not break to confirm.
- Linux, CI on GitHub and performance budgets were not checked.
- Cleanup: removed my database container, temporary run directory and build copies; the clone has no tracked changes. A `kgraph-p1-php-db` container is running that I did not start and left alone.

## Recommendations (not binding)
- Add console output to the secret scan.
- Make `refusals()` assert why the two escape upserts were refused, so an unrelated validation error cannot satisfy it.
- Write acceptance result files into the run directory as well as `tests/graph/out/`.
