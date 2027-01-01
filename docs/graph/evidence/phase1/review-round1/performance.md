# Performance review, phase 1
Verdict: CHANGES REQUESTED
Candidate: af02a4f775be
Reviewer: claude-sonnet-5-6 (Anthropic), as reported by the runtime

All five recorded budgets pass. The change request is PERF-1: while connectors reconnect after a restart, the daemon stops answering reads for seconds and overruns the client deadline. PERF-1 is the only gating finding.

Paths below are relative to `/private/tmp/claude-501/s/447677073354/scratchpad/review/p1/performance/scratch/`.

## Coverage
Examined: the five budgets; SIGKILL durability; the bench tool and its negative control; the store evaluation (3 reruns); the real ingest path (1,000 gNMI sources with 10 interfaces each, through the release daemon); Symfony end to end; page cap, message limit, deadline, stalled request, waiting readers, idle connections; daemon, store, connector and supervisor code on those paths.

Not examined: Linux, power loss, the 1M-resource profile, `knownAt` cost with a long history (100 requests on a fresh store only), PHP-FPM, multi-client throughput.

Environment for all checks: Mac15,10, Apple M3 Max (14 cores), 36 GiB, internal SSD, macOS 27.3.1, rustc 1.98.0, release profile, SQLite 3.55.0, PHP 8.4.25 (no OPcache, no Xdebug), MariaDB 10.11 in Docker. Other reviewers were running. The one-minute load average ranged from about 5 to 123; it is given where it matters.

Durability read from the open writer in every bench run: `journal_mode=wal`, `synchronous=FULL`, `fullfsync=1`, `checkpoint_fullfsync=1`.

### Budgets
| Budget | Limit | My result | Verdict |
| --- | --- | --- | --- |
| Durable ingest, slowest phase, store level | >= 10,000 updates/s | 27,505 / 22,544 / 24,891 / 25,012 / 25,495 / 21,707 | pass |
| `GetResource` p95 at the daemon | < 5 ms | 0.115 / 0.821 / 0.120 / 0.123 / 0.112 / 0.117 ms | pass (run 2 noisy) |
| Daemon RSS after ingesting the CI profile | < 256 MiB | 217-241 MiB at end of ingest; up to 249 MiB after restarts | pass, thin margin |
| SIGKILL to `GetStatus.ready`, slowest per run | < 5 s | 7.2-12.8 ms (bench); 8-545 ms with 1,000 sources enabled | pass |
| `GET /v1/graph/resources/{id}` p95 | < 300 ms | 194.6 / 137.5 / 147.2 ms | pass |

## Checks executed

### C1. Project benchmark, six repetitions
- Requirement IDs: T-06, V-17 (phase 1 part), P-11
- Environment and tool versions: as above; load at start 11.9, 9.2, 12.5, 6.8, 6.7, 7.5
- Command: `cargo build --release --locked -p kadupul-graph-bench -p kadupul-graphd` then `./target/release/kadupul-graph-bench run --json ../../scratch/raw/bench-runN.json`
- Fixture and seed: CI profile, 1,000 nodes x 10 interfaces, batch 1,000, seed 1262568527; one writer; one read client; first 1/11 of reads is warmup; 20,000 measured reads per kind
- Expected: ledger budgets
- Actual: exit 0 in all runs; table above. Updates/s for load / change / replay ranged 49k-78k / 21.7k-27.5k / 84k-100k. `GetResource` p50/p95/p99 in run 1: 72/115/144 us; run 2: 127/821/1765 us. Daemon RSS 29.8-30.2 MiB after reads (no ingest in that process).
- Negative control: `run --unsafe-no-sync` reported `synchronous=OFF`, "INVALID FOR BUDGETS", "not judged", with load 132k and replay 231k updates/s.
- Output: `raw/bench-run1..6.{json,txt}`, `raw/nosync.{json,txt}`

### C2. Acknowledged writes survive SIGKILL
- Requirement IDs: T-11, V-06
- Command: `kadupul-graph-bench crash --rounds 20`; then `crash --rounds 1 --work-dir W` and `verify --work-dir W/crash-0`; `drv/limits.py` (admin RPC `CreateScope` in a loop, daemon killed with SIGKILL after a random 1-3 s, seed 20270101, 3 rounds)
- Expected (oracle): every write whose call returned is present after restart
- Actual: 20/20 writers passed. Admin RPC: 314, 41 and 27 acknowledged, 0 missing. In four CI-profile daemon runs, all 160,000 current facts were identical after 3 kills each (kills while idle).
- Negative control: deleting one current property (3 rows of it) from a kept store made `verify` exit 1 with "property number 4 is missing". A name never sent was reported missing.
- Output: `raw/crash.{json,txt}`, `raw/limits.json`, `raw/ingest-1000-r*.json`

### C3. CI profile through the real daemon path
- Requirement IDs: T-11, P-11
- Command: `python3 drv/ingest.py 1000 rN` (N = 1..4)
- Fixture: simulator with 10 interfaces of 16 registered leaves; 1,000 sources with distinct targets
- Expected (hand count): 1,000 + 10,000 = 11,000 resources; 10,000 x 16 = 160,000 current properties
- Actual: 11,000 and 160,000 in all four runs. RSS at end of ingest 222,144-223,056 KiB (217-218 MiB); sampled peak 234,256-246,752 KiB (229-241 MiB); after 3 restarts 231,968-254,864 KiB (227-249 MiB). One change fanned out to 1,000 sources: 6.7-14.3 s at lower load, 28-57 s under load about 90. Load time (25-98 s) is bounded by my serial source upserts, so it is not a throughput figure.
- Negative control: a 20-node smoke run gave 3,200 properties as predicted; dropping one row from the comparison set is detected.
- Output: `raw/ingest-1000-r1..r4.json` and `.daemon.log`

### C4. Symfony end to end
- Requirement IDs: P-11, T-03
- Command: `python3 drv/e2e.py` (uses `tests/graph/lib` to build the stack, then my 1,000 sources)
- Fixture and seed: CI profile; random interface ids with seed 20270101; one client; PHP built-in server, `APP_ENV=prod`; 40 warmup requests; 16 tokens to stay under the rate limit; 3 x 1,000 samples
- Expected: p95 < 300 ms. Oracle for content: 16 properties, `ifindex = 1000+i`, `oper-status UP`, `last-change` string `9300000000000000000`; out-of-scope account gets 404
- Actual: exit 0, all oracle checks true. p50/p95/p99 ms: 125.8/194.6/269.0, 119.4/137.5/170.1, 119.5/147.2/222.1 (load 7.9-11.7). `knownAt` p95 165 ms; list of 100 p95 252 ms; `resourceTypes` p95 115 ms. `pageSize` 101 and 100000 return 100 items; 0 returns 25. Daemon SIGSTOPped: 503 after 5.1 s. Daemon dead: 503 in 117 ms.
- Negative control: expecting `ifindex = 1001+i` does not match.
- Output: `raw/e2e.json`, `raw/e2e.txt`

### C5. Limits
- Requirement IDs: T-03, T-11
- Command: `python3 drv/limits.py` (hand-encoded gRPC-Web over the sockets)
- Expected (contract): page cap 500, default 50; 4 MiB message limit; deadline enforced
- Actual: page 0/500/501/1,000,000 gave 50/500/500/500 items. A request over 4 MiB had its connection closed while being sent and the daemon stayed usable (RSS 41 MiB); I did not capture the status code. 1 ms deadline on a 500-item list: status 4. 200 readers waiting on an unreached position all ended with status 4 at 2.98-2.99 s, and another read was served meanwhile. A request with no body was ended at 31.0 s. 110,525 grants: 33 ms. 2,000 idle connections: RSS 66 to 101 MiB, reads still served.
- Negative control: see C6, where the same deadline expectation fails.
- Output: `raw/limits.json`

### C6. Reads during reconnect and fan-out
- Requirement IDs: T-03, T-11, V-06
- Command: `python3 drv/stall.py <sources> <tag>`; one `GetResource` with `grpc-timeout: 5S` every 10 ms over the read socket
- Expected (contract): a call is answered or ended within its deadline
- Actual: see PERF-1
- Negative control: see PERF-1
- Output: `raw/stall-r1.json`, `stall-r2.json`, `stall-r3.json`, `stall-n50.json`, `stall-n200.json`, `stall-control-nostatus.json`, `stall-sample-r3-0..3.txt`, `stall-sample-summary.txt`

### C7. Store evaluation rerun
- Requirement IDs: T-06
- Command: `cargo build --release --locked -p kadupul-graph-store --example store_evaluation`, binary run 3 times (load 6-9)
- Expected: recorded results and conclusion reproduce
- Actual: exit 0. SQLite 13,494 / 21,235 / 20,929 observations/s (recorded 19,197-24,109); redb 29,066 / 27,732 / 21,286 (recorded 28,261-35,216). Files (178.4 / 272.0 MiB), RSS after reads (84.5 / 161 MiB), recovery (3.5-6.4 / 176-252 ms) and 450,000/450,000 after kill reproduce. Throughput is noisier and lower here; the conclusion (both sufficient, SQLite cheaper to run) holds.
- Negative control: none; this is a reproduction check.
- Output: `raw/store-eval-1..3.txt`

## Findings

### PERF-1
- Severity: major (gating)
- Location: `graphd/crates/kadupul-gnmi/src/connector.rs:116-118` (`Source::report`, called from async code at lines 91, 108, 139, 178, 252, 259); `graphd/crates/kadupul-graph-store/src/apply.rs` (`SourceStatusSink::report`, a synchronous durable write behind the writer mutex); `graphd/crates/kadupul-graphd/src/supervisor.rs:238` (one `spawn_blocking` status write per source, sharing the pool that serves reads)
- Expected: reads stay responsive while connectors reconnect, and the daemon enforces the call deadline (contracts.md, "RPC boundary").
- Observed, 1,000 sources after SIGKILL and restart, load about 5-6: idle reads max 2 ms; during reconnect, max 6.5, 9.1 and 4.8 s, p99 up to 6.5 s, for about 25 s. A call with a 5 s deadline returned OK after 9.1 s. At 200 sources max 1.7-2.3 s; at 50 sources max 0.37 s. In the Symfony run, the API needed 5.4 s after a restart to answer 200, which matches one request hitting PHP's 5 s deadline.
- Cause: every status report is an fsynced commit. The connector makes it directly on Tokio runtime workers, which then block on the writer mutex. Process samples show all runtime workers inside `Store::report` (samples 1-3), with up to 511 blocking-pool threads also inside it (sample 0 shows the pool saturated on its own).
- Reproduction: `python3 drv/stall.py 1000 x`. Control: I made `Store::report` return early during the reconnect phase only, in my clone. Reads over 1 s fell from 6-8 per window to 0, and the maximum fell to 756 and 116 ms. The clone was then restored and rebuilt.
- How to verify a fix: no blocking store call on a runtime worker, and status writes that cannot fill the pool reads use (one status writer, or coalesced writes). Rerun `stall.py` at 200 and 1,000 sources; no read may exceed its deadline, and p99 should stay near idle. Add a regression test that holds the writer while many connectors report and asserts that a read still answers.

### PERF-2
- Severity: minor
- Location: `docs/graph/performance.md` "Memory" and the ledger performance table
- Expected: the budgeted and baseline quantity is daemon RSS after ingesting the CI profile.
- Observed: the recorded 29.8 MiB is a daemon that only served reads. Through the daemon's connectors, with 1,000 sources, I measured 217-249 MiB, 85-97% of the 256 MiB budget. The budget passes, but the recorded baseline is about eight times too low for later 20% comparisons. One source with many interfaces would differ; I did not measure that shape.
- How to verify a fix: record a baseline ingested through the daemon and state the source shape.

### PERF-3
- Severity: minor (no recorded budget covers it)
- Location: `connector.rs` `deliver` and `write`; `apply.rs` `MAX_WAITING_BATCHES = 32`
- Observed: one change reaching 1,000 sources at once took p50 4.6-5.0 s, p95 12.3-12.5 s, max 13.8-14.0 s to commit (load 5.5-6.5). After the initial snapshot each notification is its own fsynced commit. Of each round, 3.6-4.7 s were gaps over 100 ms with no commit. I infer these are refused connectors sleeping in the 1-60 s reconnect backoff, which is also used for backpressure; I did not instrument the sleeps. No data was lost.
- Reproduction: `python3 drv/fanout.py 1000 x`
- How to verify a fix: writer idle gaps disappear under fan-out (a fair queue or a short backpressure delay); record a delta-path latency baseline.

### PERF-4
- Severity: note
- Location: end-to-end baseline
- Observed: the mise PHP used here has no OPcache, and `resourceTypes` alone takes about 107 ms at p50, so the roughly 120 ms figure is mostly PHP start-up and framework cost. Record OPcache state with the baseline.

## Limitations
- The machine was shared and often heavily loaded. Throughput varied by up to about 1.6 times. No result is near its budget except memory.
- The ingest budget was measured at store level (the bench calls `ObservationSink::apply` directly). The connector uses batches of up to 500 observations, and I have no daemon-path throughput figure that is not limited by my driver.
- The Symfony baseline uses the PHP built-in server without OPcache.
- Daemon-path RSS was measured with 1,000 small sources on macOS only.
- No power-loss test.
- Cleanup: my containers, processes and temporary directories are gone; `git status` in the clone shows only `tests/vendor`.

## Recommendations (not binding)
- Use `ORDER BY recorded_at DESC LIMIT 1` for the `knownAt` position in `read.rs` `metadata`; `MAX(position) ... WHERE recorded_at <= ?` probably scans with history (not measured).
- Consider a cap on connections per socket.
- Give the bench a mode that ingests through the daemon and probes reads during ingest and restart.
