<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Performance of the graph store and daemon

All four phase 1 budgets for the store and the daemon pass in each of six
runs. The baseline is below. The end-to-end budget through Symfony is measured
separately and is not covered here.

| Budget ([ledger](ledger.md)) | Limit | Worst of six runs | Median | Verdict |
| --- | --- | --- | --- | --- |
| Durable ingest, slowest phase | at least 10,000 updates/s | 17,325 | 25,261 | pass |
| `GetResource` by id, p95 | under 5 ms | 0.147 ms | 0.109 ms | pass |
| Daemon resident memory | under 256 MiB | 30.1 MiB | 29.7 MiB | pass, see [Memory](#memory) |
| SIGKILL to `GetStatus.ready`, slowest restart | under 5 s | 9.9 ms | 8.6 ms | pass |

These numbers come from `kadupul-graph-bench`, which uses the real schema,
store and daemon binary. The numbers in
[store-evaluation.md](store-evaluation.md) come from a simplified schema and
are not a baseline.

## Commands

Build both programs together. The benchmark starts the `kadupul-graphd` that
lies beside it, so an old one there would be measured.

```sh
cd graphd
cargo build --release --locked -p kadupul-graph-bench -p kadupul-graphd
./target/release/kadupul-graph-bench run --json /tmp/run.json
./target/release/kadupul-graph-bench crash --rounds 20
./target/release/kadupul-graph-bench run --unsafe-no-sync   # negative control
```

`kadupul-graph-bench` without arguments lists the options. `--nodes` and
`--interfaces` set the size for later phases. Only the CI profile (1,000
nodes, 10 interfaces each, batches of 1,000) has been run; relationships are
not part of the workload yet.

The program exits with a failure when any correctness check fails. A missed
budget does not change the exit code; it is in the table and in the JSON file.
It gives no verdict unless it is a release build, flushes commits, and runs the
CI profile.

`cargo test -p kadupul-graph-bench` runs all three modes at a tiny profile. It
also damages a store and checks that verification refuses it.

## What is measured

**Update.** One property observation in an acknowledged batch. An interface
has 16: six `config` and ten `state` leaves. The initial load is therefore
160,000 updates. A node has no properties and counts for none. The report also
counts resource observations, which are the nodes and interfaces named in the
batches.

**Workload.** One seed fixes every value and every batch. All nodes belong to
one source, while a gNMI source reports one node, so the daemon would see more
and smaller batches. `last-change` is always above 2^63.

| Phase | What is sent | Updates | Resource observations | Batches |
| --- | --- | --- | --- | --- |
| load | Snapshot 1, all new | 160,000 | 11,080 | 160 |
| change | Four rounds of deltas; each really changes a quarter of the 11 changeable leaves | 110,175 | 38,427 | 112 |
| replay | Snapshot 2, same values as stored | 160,000 | 11,080 | 160 |

**Ingest.** Each batch goes through the store's `ObservationSink::apply`, the
call the daemon's connectors make. The time runs from that call to its return,
which comes after the commit. Building the batch is not included. Updates per
second is the updates of a phase divided by the sum of those times. One writer
sends one batch at a time. The gNMI connector and the network are not included.

**Durability settings.** Read with `PRAGMA` from the store's open writing
connection: `journal_mode=wal`, `synchronous=FULL`, `fullfsync=1`,
`checkpoint_fullfsync=1`.

**Reads.** One native gRPC client calls the daemon over the read socket, one
call at a time. Ids, paths and order are drawn from the seed. The first
eleventh of the calls warms up and is not counted; 20,000 calls are, and 2,000
pages for `ListResources`. Percentiles are nearest-rank. *Denied* means that
the id exists and the context denies its scope. *Absent* means that no such id
exists.

**Memory.** `ps -o rss=` of the daemon when it is ready on the loaded data,
and again after the reads.

**Restart.** From just before SIGKILL until `GetStatus` answers `ready=true`,
five times in each run. The daemon is idle when it is killed, the write-ahead
log holds 8 MB, and the file is in the system's cache.

**Correctness.** After the run, a new process reads every resource through the
store and compares all 160,000 properties with the workload. It also checks
the number of resources, property rows and journal entries. During the ingest,
the position must rise with every load and change batch. It must stay the same
in the replay, which must add no row, revision or journal entry.

## Baseline

Measured on 2027-01-01 at revision `17f832b9e`, seed 1262568527.

| | |
| --- | --- |
| Hardware | Apple M3 Max, 14 cores, 36 GiB, internal SSD |
| System | macOS 27.3.1 |
| Toolchain | rustc 1.98.0, release profile, SQLite 3.55.0 |
| Load | Other agents were working. One-minute load average 8.7 to 9.4 in runs 1 to 3, and 6.4 to 6.9 in runs 4 to 6 |

Run 1 was noisy, so three more runs followed. All six are shown and all six
are in the medians.

| Measure | 1 | 2 | 3 | 4 | 5 | 6 | Median |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Load, updates/s | 49,950 | 71,915 | 67,744 | 61,223 | 75,399 | 55,301 | 64,483 |
| Load, resource observations/s | 3,459 | 4,980 | 4,691 | 4,240 | 5,221 | 3,830 | 4,465 |
| Load, commit p50 ms | 17.6 | 11.0 | 11.7 | 13.9 | 10.9 | 14.9 | 12.8 |
| Load, commit p95 ms | 38.5 | 26.0 | 27.2 | 30.1 | 24.9 | 32.0 | 28.6 |
| Load, commit p99 ms | 48.9 | 29.0 | 39.8 | 33.9 | 25.8 | 38.0 | 35.9 |
| Change, updates/s | 17,325 | 26,425 | 24,976 | 25,545 | 25,659 | 24,473 | 25,261 |
| Change, resource observations/s | 6,042 | 9,216 | 8,711 | 8,910 | 8,949 | 8,536 | 8,810 |
| Change, commit p50 ms | 53.6 | 36.2 | 38.6 | 36.8 | 37.9 | 38.8 | 38.3 |
| Change, commit p95 ms | 92.3 | 47.3 | 51.5 | 52.6 | 49.0 | 52.9 | 52.0 |
| Change, commit p99 ms | 96.6 | 49.4 | 54.5 | 53.4 | 52.4 | 55.0 | 54.0 |
| Replay, updates/s | 35,597 | 89,208 | 98,283 | 94,592 | 85,483 | 86,478 | 87,843 |
| Replay, resource observations/s | 2,465 | 6,178 | 6,806 | 6,551 | 5,920 | 5,989 | 6,083 |
| Replay, commit p50 ms | 21.7 | 8.9 | 8.4 | 8.9 | 9.1 | 9.0 | 8.9 |
| Replay, commit p95 ms | 62.0 | 22.9 | 19.8 | 22.0 | 23.1 | 23.8 | 23.0 |
| Replay, commit p99 ms | 73.6 | 26.0 | 22.7 | 24.1 | 27.5 | 27.9 | 26.7 |
| `GetResource` p50 µs | 73 | 79 | 80 | 75 | 78 | 85 | 78 |
| `GetResource` p95 µs | 105 | 108 | 147 | 105 | 109 | 118 | 109 |
| `GetResource` p99 µs | 126 | 136 | 321 | 123 | 129 | 140 | 133 |
| `GetResource` denied p50 µs | 48 | 51 | 58 | 47 | 46 | 55 | 49 |
| `GetResource` denied p95 µs | 72 | 79 | 121 | 72 | 69 | 79 | 75 |
| `GetResource` denied p99 µs | 85 | 94 | 268 | 87 | 84 | 103 | 90 |
| `GetResource` absent p50 µs | 47 | 45 | 49 | 46 | 45 | 49 | 46 |
| `GetResource` absent p95 µs | 70 | 67 | 84 | 69 | 70 | 75 | 70 |
| `GetResource` absent p99 µs | 86 | 79 | 143 | 85 | 86 | 91 | 86 |
| `ResolvePath` p50 µs | 81 | 84 | 92 | 80 | 78 | 87 | 82 |
| `ResolvePath` p95 µs | 111 | 131 | 126 | 111 | 109 | 115 | 113 |
| `ResolvePath` p99 µs | 131 | 177 | 152 | 130 | 131 | 140 | 136 |
| `ListResources`, 50 a page, p50 µs | 1,308 | 1,330 | 1,396 | 1,327 | 1,344 | 1,349 | 1,337 |
| `ListResources`, 50 a page, p95 µs | 1,464 | 1,514 | 1,561 | 1,469 | 1,613 | 1,505 | 1,510 |
| `ListResources`, 50 a page, p99 µs | 1,540 | 1,668 | 1,737 | 1,542 | 2,918 | 1,588 | 1,628 |
| Daemon memory on loaded data, MiB | 8.8 | 8.5 | 8.5 | 8.5 | 8.4 | 8.5 | 8.5 |
| Daemon memory after reads, MiB | 30.1 | 29.7 | 29.7 | 29.7 | 29.7 | 29.6 | 29.7 |
| Ingesting process, MiB | 89.3 | 89.2 | 89.3 | 89.0 | 89.2 | 89.2 | 89.2 |
| Restart min ms | 6.9 | 6.9 | 6.9 | 6.9 | 6.7 | 6.9 | 6.9 |
| Restart median ms | 7.0 | 7.0 | 7.9 | 7.9 | 7.2 | 7.0 | 7.1 |
| Restart max ms | 9.4 | 8.2 | 9.0 | 9.9 | 8.2 | 7.5 | 8.6 |

### Reading the numbers

- Load throughput differs by half between runs on this busy machine, and
  replay by more. That is above the 20 percent regression tolerance. Compare
  medians of several runs on a quiet machine, never one run with another.
- A denied read takes about the same time as a read of an absent id: the
  medians differ by 3 µs. Both are faster than a permitted read, which has a
  resource to return. This is an observation about speed. It does not prove
  that timing reveals nothing.
- The first start of a newly built daemon took 0.3 to 0.5 s in two trial runs.
  Later first starts took 7 to 30 ms. The cause was not investigated. Start the
  daemon once before measuring.

### Memory

The budget is for the daemon after it has ingested the profile. Observations
enter the daemon only through its connectors, so the benchmark ingests in a
process of its own and then starts the daemon on the result. The daemon's
memory during an ingest is therefore **not measured**. The nearest evidence is
the ingesting process, which runs the same store code together with the
workload generator and stays at 89 MiB at its end. The benchmark holds that
process to the same limit.

## Durability

### Kill and verify

`crash` starts a writer, which appends each acknowledged batch key to a file
and flushes that file before it sends the next batch. The writer is killed with
SIGKILL at a seeded point: after a number of acknowledgements and a further
part of a batch's duration. A new process then requires that:

- every acknowledged batch is recorded, and its position is not lost;
- at most one batch beyond the last acknowledged one is present, which is the
  one that was committed but not yet recorded as acknowledged;
- the store equals the workload up to that batch, value for value, so that no
  part of a later batch is visible.

On 2027-01-01, 20 of 20 writers passed. In 7 of them the kill fell between the
commit and the record of its acknowledgement.

SIGKILL does not test a power failure. The system keeps what a killed process
has written, whether or not it was flushed. For a power failure the evidence is
the settings above and the control below, which shows that the flushes happen.

### Negative control

`--unsafe-no-sync` sets `synchronous=OFF`. The report is then headed `INVALID
FOR BUDGETS` and gives no verdicts. No daemon setting leads to this mode. Four
runs, mixed with the runs above:

| Updates/s | 1 | 2 | 3 | 4 | Median | Durable median |
| --- | --- | --- | --- | --- | --- | --- |
| Load | 152,358 | 148,115 | 150,251 | 157,025 | 151,304 | 64,483 |
| Change | 42,103 | 41,838 | 41,513 | 42,353 | 41,971 | 25,261 |
| Replay | 234,589 | 234,018 | 228,371 | 230,858 | 232,438 | 87,843 |

Flushing takes more than half of the time in the load and replay phases. In
the change phase the store's own work takes about 60 percent, because a change
ends one version and writes another.
