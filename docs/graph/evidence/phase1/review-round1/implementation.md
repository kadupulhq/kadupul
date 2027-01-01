# Implementation review, phase 1
Verdict: CHANGES REQUESTED
Candidate: af02a4f775be
Reviewer: claude-sonnet-5-6, Anthropic (as reported by the session environment)

The phase 1 minimum demonstration (A1 to A3) passes. The changes requested are for failure behaviour in the daemon and connector: IMPL-1, IMPL-2 and IMPL-3 are gating.

## Coverage
Examined: daemon (lib, socket, service, supervisor, token), store (lib, schema, apply, read, scopes, timeline, errors), gNMI connector (client, connector, batch, projection, values, paths, credentials, errors), PHP gRPC-Web client, codec, mappers, status-to-HTTP table, query validation, grant store, policy version, service wiring, golden fixtures. I built from the clone and ran a hand-assembled stack (simulator, daemon, console, PHP built-in server, MariaDB).

Not examined or only lightly: provider manifest loading and registry validation beyond check_property, admin.rs mutation bodies, console command code, the upgrade script (read, not run by hand), OpenAPI output, CI workflow, benchmarks and performance budgets (other reviewer), security controls beyond A3 (other reviewer). Relationship reads are not reachable through the API and were only read as code. Linux not exercised.

## Checks executed
Environment for all: macOS 27.3.1 arm64, Rust 1.98.0, PHP 8.4.25, MariaDB 10.11 container, Docker 29.10.2. Other reviewers loaded the machine (load average up to 86). All paths below are under scratch/ = /private/tmp/claude-501/s/447677073354/scratchpad/review/p1/implementation/scratch/. The hand-run sockets and data were in a `mktemp -d /tmp/kgimpl.XXXX` directory (the scratch path is too long for a Unix socket name); it was trashed afterwards. Runs not redirected to a file are transcribed in scratch/observed-outputs.txt.

### 1. A1, values and identity (hand run)
- Requirement IDs: O-09, O-10, O-15, C-02, X-01.
- Command: `kadupul-gnmi-sim --scenario my-scenario.json ...`; `kadupul-graphd --config graphd.toml`; `bin/console kadupul:graph:scope:create|grant:add|source:upsert`; `python3 -I probe.py` (GET list, GET by id, GET resources:resolve).
- Fixture: my own scratch/my-scenario.json: node edge-r7; interfaces `TenGig0/0/1` and `xe 1:α%`; ifindex 4294967295; last-change 18446744073709551615 and 9007199254740993. No random seed.
- Expected (oracle): every configured leaf served exactly, uint64 as decimal strings, unreported leaves absent, opaque kr_ ids, resolve returns the same id. Written first in scratch/expected-before-run.md.
- Actual: 25 of 25 leaves equal (`oracle.py`, exit 0); names percent-encoded in paths; resolve agrees.
- Negative control: changed one expected u64 by 1 (wrong-scenario.json): `oracle.py` exit 1, naming the leaf.
- Output: snap-before.json, oracle.py.

### 2. A2, SIGKILL and restart
- Requirement IDs: T-08, T-12, V-06, C-08.
- Interaction: `kill -9` daemon; GET; on the simulator set oper-status DOWN and delete config/description; restart; `cmp.py`.
- Expected: 503 while down; same ids, paths, aliases, values; position not lower; the two device changes visible; no duplicates.
- Actual: 503 while down. Same ids, types, parents, paths, aliases. Position 10 to 11. oper-status DOWN appeared. The deleted description did not (IMPL-4).
- Negative control: `oracle.py` on snap-after.json against the original fixture reports the oper-status difference, exit 1.
- Output: a2-after.txt, snap-after.json.

### 3. A3, out-of-scope account
- Requirement IDs: X-09, X-10, C-24, C-28, T-05.
- Interaction: `a3.py` as an account granted a sibling scope, with no token, and without the graph realm; before and after restart.
- Expected: hidden id and absent id both 404 with the same body; empty lists; 401; 403.
- Actual: as expected, and unchanged after restart. The same script as the granted account returns the data (check 1), so the 404s are not a deny-all.
- Output: a3-before.txt, a3-after.txt.

### 4. Kill during initial ingest, paging, malformed input, hung daemon
- 6000 interfaces; SIGKILL at the first committed batch: 500 resources, integrity_check ok, scan marked incomplete. After restart: 6001 resources, 6001 distinct names, 6001 aliases, max revision 1.
- Three pages of 100: 300 unique ids in order. pageSize clamps to 25 and 100. 11 malformed queries gave 400. A page token from another account gave 400.
- SIGSTOP daemon: 503 after 5.39 s (PHP deadline 5 s).

### 5. Golden fixtures, independent decoder
- Requirement IDs: O-15, C-07.
- Command: `python3 -I wire.py graphd/fixtures/golden/values.binpb`, `php golden.php <clone>`, `golden_cmp.py`.
- Expected (oracle): my own protobuf wire decoder (varint, zigzag, oneof numbers from common.proto).
- Actual: 20 of 20 values equal in PHP, including 2^53+1, 2^63, 2^64-1, i64 min, nested list.
- Negative control: altered one expected uint64: reported as a mismatch at index 3.
- Output: golden-python.json, golden-php.json.

### 6. Failure injection (evidence for IMPL-1, 2, 3, 5, 6)
Described under Findings. Output: observed-outputs.txt, direct.py, direct-locked*.txt, daemon-sample-locked.txt, target-change.txt, e2e-logs/.

### 7. Repository checks
| Command | Result | Log |
|---|---|---|
| `cargo fmt --check` | 0 | fmt.log |
| `cargo clippy --workspace --all-targets --locked -- -D warnings` | 0 | clippy.log |
| `cargo test --workspace --locked` | 158 passed, 0 failed, 1 ignored | cargo-test.log |
| `cargo run --locked -p xtask -- gen-php --check` | 62 files match | genphp.log |
| `composer run-script phpstan`, `deptrac` | no errors, 0 violations | phpstan.log, deptrac.log |
| pest, filter `Graph(Api\|Console\|Grant\|SchemaUpgrade)Test\|GrpcWeb\|ValueMapping\|GoldenFixtures`, with database | 122 passed | pest-graph.log |
| `tests/graph/bin/acceptance phase1 --self-test` | 0; 24 accepted, 28 refused | acc-selftest.log |
| `tests/graph/bin/acceptance phase1` | 0; 132 assertions, 0 failed | acc.log, phase1-result.json |

## Findings

### IMPL-1 (major, gating): connector status writes run on async worker threads and can stop all RPCs
- Location: graphd/crates/kadupul-gnmi/src/connector.rs, `Source::report` / `degraded` (called directly from async code); graphd/crates/kadupul-graph-store/src/apply.rs, `SourceStatusSink::report` for `Store` (takes the writer mutex and runs a durable transaction); wired in graphd/crates/kadupul-graphd/src/supervisor.rs (`status: Arc::new(store.clone())`).
- Expected: no blocking lock or fsync on a tokio worker. A slow or unavailable store must not stop reads that do not need the writer, and the daemon deadline (contracts.md, RPC boundary) must still fire.
- Observed: with 30 sources pointing at a closed port and the SQLite write lock held by another process, `ListScopes` sent straight to graphd.sock exceeded my 30 s client timeout (4 to 5 calls per run), and API reads returned 503 after 6 to 13 s. `/usr/bin/sample` shows the tokio workers (14 cores) inside `Source::report -> Store::report`, waiting on the writer mutex, one in SQLite's busy sleep.
- Controls: same sources without the lock, direct calls had max 0.060 s and API reads were all 200. Same lock with only 2 sources, reads stayed 200.
- Reasoning: the external lock stands in for any slow writer (slow or failing disk, long commit). Worker exhaustion needs about as many reconnecting sources as there are cores, fewer on small hosts. I did not measure it without the injected lock.
- Verify a fix: move status reporting to `spawn_blocking` or a dedicated writer task; regression test with a blocking commit hook and more sources than workers, asserting a read and its deadline still complete.

### IMPL-2 (major, gating): one unacceptable value loses data for the whole batch, and the source then reports LIVE
- Location: kadupul-graph-store/src/apply.rs `validate` (one error rejects the batch); kadupul-graph-core/src/registry.rs `check_property` (enum membership); kadupul-gnmi/src/connector.rs `write` (`report_recovery` sets `Live` after any later accepted batch).
- Expected: an unmodelled value affects that property (or at most that resource) and is visibly flagged; a source that has discarded data does not report healthy with an empty last error.
- Observed:
  1. Live update: set `oper-status=MAINTENANCE`. Source DEGRADED "protocol", API still `UP` as PRESENT. Then an unrelated leaf changes: source **LIVE**, `lastError ""`, API still says `UP`. The dropped change is never retried.
  2. While the device still reports that value, every reconnect's snapshot is rejected (up to 500 observations per batch).
  3. New target with six interfaces, one with that value: **nothing** is ingested, not even the node (`resourcesObserved 0`, no full sync).
- Also: the rejection reason is discarded (`Err(SinkError::Rejected { .. })`); the log says only "engine rejected a batch" with a hash, so an operator cannot find the offending path.
- Reproduction: simulator control `{"cmd":"set","path":"/interfaces/interface[name=X]/state/oper-status","value":"MAINTENANCE"}`.
- Verify a fix: test that the other interfaces and leaves are stored, the bad property is `UNKNOWN`/`UNSUPPORTED` (or equivalent), status stays non-LIVE until a clean resync, and the log names the type and property.

### IMPL-3 (major, gating): unavailable storage is silent
- Location: kadupul-gnmi/src/connector.rs `deliver`, arm `Ok(Err(SinkError::Unavailable { .. } | SinkError::Backpressure)) | Err(_)`; apply.rs `sink_error` (no log).
- Expected: brief section 4 / T-11: unavailable storage and disk exhaustion are handled explicitly.
- Observed: write lock held for 45 s while the device changed mtu to 2222: source stayed **LIVE**, `lastError ""`, no WARN or ERROR line, API served 2000 as PRESENT. After release the change was applied, so nothing was lost. With a full disk the loop would retry for ever in the same silence. Status cannot be written while the store is down, so at least a log line and an in-memory health signal are needed. (`Err(_)` also retries a panicking `apply` for ever, by reading; not tested.)
- Verify a fix: commit-hook failure test asserting a rate-limited error log and a degraded or not-ready signal, then recovery.

### IMPL-4 (minor, not gating for phase 1): a leaf removed while disconnected stays PRESENT after resynchronization
- Location: connector snapshot handling; apply.rs `record_progress` (`SnapshotComplete` only records a flag).
- Expected: after a complete resync, a property the device no longer reports is not presented as a current value.
- Observed: `config/description` deleted while the daemon was down; after restart, source LIVE and synced, API still returns "review uplink", PRESENT.
- Reasoning: retirement after a complete scan is scheduled for phase 2 (T-22), so I do not gate on it. The ledger's known limits and contracts.md speak of resources, not stale properties; state this and add it to the phase 2 work.
- Verify a fix: the sequence above ends DELETED, STALE or UNKNOWN.

### IMPL-5 (minor): changing a source's `target` setting wedges the source
- Location: node alias keyed on `target` (kadupul-gnmi/src/project.rs `node_alias`) versus `check_sibling_names` (apply.rs).
- Observed: upsert with a new `target`, same `node_name`: accepted by the command, then every snapshot rejected; DEGRADED "protocol" with no reason. Changing only `node_name` works (control). target-change.txt. Reverting the target restores it (by reasoning; my revert run was confounded by IMPL-2).
- Verify a fix: the upsert is refused with a reason, or the node keeps its identity.

### IMPL-6 (minor): a device clock that steps back hides live changes without a warning
- Location: kadupul-graph-store/src/timeline.rs `plan` (ordering by source time).
- Observed: a live `oper-status=DOWN` with an older source timestamp was accepted into history; the present read stayed `UP`; source LIVE. An ON_CHANGE target will not send it again, and a resync carries the same old timestamp.
- Reasoning: consistent with the bitemporal rule, but network devices do boot with unsynchronized clocks. At least surface it (warning, status or STALE).

### IMPL-7 (note)
- `readMetadata.position` and `knownAt` are installation-wide, so an out-of-scope account sees when and how much hidden data changes (a3-before.txt). For the security reviewer to judge against "never disclose hidden counts".
- `applied_batch` gets one row per delivered batch, one per live notification, and nothing prunes it (T-17 is later).
- After a rejected snapshot, `live |= job.closes_snapshot` treats the session as live, which is how the later LIVE report in IMPL-2 arises.

## Limitations
- The storage faults were injected with an external SQLite write lock, not a full disk or failing device. Power loss not tested.
- Performance budgets not measured; the machine was heavily shared.
- IMPL-2 was triggered with a value the simulator accepts outside the manifest's enumeration; I did not check which real targets send such values.
- No independent review of this report's findings was possible (delegation was excluded by my brief).
- Cleanup: my processes, containers, `/tmp/kgimpl.*` directories and the generated include/config.php are removed. A `kgraph-accept-f3be18e425` container remains that I believe belongs to another reviewer (created before my acceptance run started); I did not touch it.

## Recommendations (not binding)
- Give the store a single writer task fed by a bounded channel; that addresses IMPL-1 and gives one place to log and expose write failures.
- Include the rejection reason (already free of values by design of `StoreError`) in the connector log and `SourceStatus`.
- Add a daemon test with more sources than runtime workers.
