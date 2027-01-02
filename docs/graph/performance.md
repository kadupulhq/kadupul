<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Performance of the graph store and daemon

All four phase 1 budgets for the store and the daemon pass. The baseline is
below. The end-to-end budget through Symfony is measured separately and is not
covered here.

| Budget ([ledger](ledger.md)) | Limit | Worst run | Median | Verdict |
| --- | --- | --- | --- | --- |
| Durable ingest, slowest phase | at least 10,000 updates/s | 28,317 | 28,463 | pass |
| `GetResource` by id, p95 | under 5 ms | 0.113 ms | 0.096 ms | pass |
| Daemon resident memory with 1,000 sources | under 256 MiB | 177.5 MiB | 173.6 MiB | pass, see [Memory](#memory) |
| SIGKILL to `GetStatus.ready`, slowest restart | under 5 s | 28 ms | 25 ms | pass |

Each row covers three runs. The first two come from `run`, the last two from
`sources`.

These numbers come from `kadupul-graph-bench`, which uses the real schema,
store and daemon binary. The numbers in
[store-evaluation.md](store-evaluation.md) come from a simplified schema and
are not a baseline.

## Commands

Build the programs together. The benchmark starts the `kadupul-graphd` and
`kadupul-gnmi-sim` that lie beside it, so old ones there would be measured.

```sh
cd graphd
cargo build --release --locked -p kadupul-graph-bench -p kadupul-graphd -p kadupul-gnmi-sim
./target/release/kadupul-graph-bench run --json /tmp/run.json
./target/release/kadupul-graph-bench sources --restarts 3 --json /tmp/sources.json
./target/release/kadupul-graph-bench crash --rounds 10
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

`cargo test -p kadupul-graph-bench` runs every mode at a tiny profile. It
also damages a store and checks that verification refuses it.

## What is measured

**Update.** One property observation in an acknowledged batch. An interface
has 16: six `config` and ten `state` leaves. The initial load is therefore
160,000 updates. A node has no properties and counts for none. The report also
counts resource observations, which are the nodes and interfaces named in the
batches.

**Workload.** One seed fixes every value and every batch. All nodes belong to
one source, while a gNMI source reports one node. `sources` measures that
shape. `last-change` is always above 2^63.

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

**Memory.** `ps -o rss=` of the daemon. `run` takes it when the daemon is ready
on the loaded data and again after the reads. `sources` takes it when every
source is live and all properties are stored, one second after all are live
again following a restart, and every 200 ms for the peak.

**Sources.** The daemon runs 1,000 gNMI sources, each with one node of 10
interfaces and 16 leaves an interface, against the simulator over TLS. That
gives the same 11,000 resources and 160,000 properties as the CI profile. The
sources are added one after another, so the time until all are stored is not a
throughput. One client reads one resource every 10 ms with a deadline of 5 s
while sources are added, while one change reaches all of them, and while they
reconnect after SIGKILL. The time of a change runs from just before it is made
until the store records it for each source.

**Restart.** From just before SIGKILL until `GetStatus` answers `ready=true`,
five times in each run. The daemon is idle when it is killed, the write-ahead
log holds 8 MB, and the file is in the system's cache.

**Correctness.** After the run, a new process reads every resource through the
store and compares all 160,000 properties with the workload. It also checks
the number of resources, property rows and journal entries. During the ingest,
the position must rise with every load and change batch. It must stay the same
in the replay, which must add no property row, revision or journal entry.

## Baseline

Measured on 2027-01-01 at revision `f818deef0`, seed 1262568527.

| | |
| --- | --- |
| Hardware | Apple M3 Max, 14 cores, 36 GiB, internal SSD |
| System | macOS 27.3.1 |
| Toolchain | rustc 1.98.0, release profile, SQLite 3.55.0 |
| Load | Other agents were working. One-minute load average 6.0 to 6.6 |

The last column is the median of the six runs of the first baseline, at
revision `17f832b9e` on the same day and machine, with a load average of 6.4 to
9.4.

| Measure | 1 | 2 | 3 | Median | Previous median |
| --- | --- | --- | --- | --- | --- |
| Load, updates/s | 81,598 | 79,731 | 81,575 | 81,575 | 64,483 |
| Load, resource observations/s | 5,651 | 5,521 | 5,649 | 5,649 | 4,465 |
| Load, commit p50 ms | 10.1 | 10.8 | 10.1 | 10.1 | 12.8 |
| Load, commit p95 ms | 18.9 | 18.8 | 18.8 | 18.8 | 28.6 |
| Load, commit p99 ms | 20.9 | 24.8 | 22.9 | 22.9 | 35.9 |
| Change, updates/s | 28,317 | 28,463 | 28,503 | 28,463 | 25,261 |
| Change, resource observations/s | 9,876 | 9,927 | 9,941 | 9,927 | 8,810 |
| Change, commit p50 ms | 33.8 | 33.7 | 33.9 | 33.8 | 38.3 |
| Change, commit p95 ms | 42.0 | 41.7 | 41.1 | 41.7 | 52.0 |
| Change, commit p99 ms | 43.4 | 43.8 | 42.6 | 43.4 | 54.0 |
| Replay, updates/s | 96,945 | 92,358 | 92,546 | 92,546 | 87,843 |
| Replay, resource observations/s | 6,713 | 6,396 | 6,409 | 6,409 | 6,083 |
| Replay, commit p50 ms | 8.9 | 9.0 | 9.0 | 9.0 | 8.9 |
| Replay, commit p95 ms | 17.9 | 18.1 | 18.0 | 18.0 | 23.0 |
| Replay, commit p99 ms | 18.8 | 23.8 | 19.8 | 19.8 | 26.7 |
| `GetResource` p50 µs | 83 | 86 | 83 | 83 | 78 |
| `GetResource` p95 µs | 96 | 113 | 96 | 96 | 109 |
| `GetResource` p99 µs | 106 | 160 | 104 | 106 | 133 |
| `GetResource` denied p50 µs | 53 | 54 | 53 | 53 | 49 |
| `GetResource` denied p95 µs | 64 | 66 | 64 | 64 | 75 |
| `GetResource` denied p99 µs | 72 | 80 | 71 | 72 | 90 |
| `GetResource` absent p50 µs | 52 | 52 | 53 | 52 | 46 |
| `GetResource` absent p95 µs | 63 | 64 | 64 | 64 | 70 |
| `GetResource` absent p99 µs | 71 | 74 | 72 | 72 | 86 |
| `ResolvePath` p50 µs | 88 | 89 | 89 | 89 | 82 |
| `ResolvePath` p95 µs | 102 | 107 | 103 | 103 | 113 |
| `ResolvePath` p99 µs | 112 | 139 | 119 | 119 | 136 |
| `ListResources`, 50 a page, p50 µs | 1,269 | 1,255 | 1,278 | 1,269 | 1,337 |
| `ListResources`, 50 a page, p95 µs | 1,475 | 1,345 | 1,536 | 1,475 | 1,510 |
| `ListResources`, 50 a page, p99 µs | 1,681 | 1,443 | 1,985 | 1,681 | 1,628 |
| Daemon memory on loaded data, MiB | 8.3 | 8.3 | 8.3 | 8.3 | 8.5 |
| Daemon memory after reads, MiB | 14.7 | 14.6 | 14.7 | 14.7 | 29.7 |
| Ingesting process, MiB | 29.4 | 29.6 | 29.3 | 29.4 | 89.2 |
| Restart min ms | 4.9 | 4.7 | 6.0 | 4.9 | 6.9 |
| Restart median ms | 5.0 | 5.0 | 6.5 | 5.0 | 7.1 |
| Restart max ms | 5.9 | 7.3 | 7.8 | 7.3 | 8.6 |

### Reading the numbers

- These three runs agree within 5 percent. In the first baseline, load
  throughput differed by half between runs, which is above the 20 percent
  regression tolerance. Compare medians of several runs on a quiet machine,
  never one run with another.
- Ingest is not slower than before, although the store now also keeps repeats
  of a value. The lower load of the machine may explain part of the difference. Every
  repeat of a value after the first adds one small row, so a store grows a
  little with each new snapshot.
- SQLite's caches are smaller than before: 16 MiB instead of 64 for the
  writer, and 4 MiB instead of 16 for each of up to 8 readers. One run with
  each size on the same code gave 80,907 and 79,069 updates/s for load, 27,243
  and 27,705 for change, and 98,483 and 88,845 for replay.
- A denied read takes about the same time as a read of an absent id: the
  medians differ by 1 µs. Both are faster than a permitted read, which has a
  resource to return. This is an observation about speed. It does not prove
  that timing reveals nothing.
- The first start of a newly built daemon took 0.3 to 0.5 s in two trial runs.
  Later first starts took 7 to 30 ms. The cause was not investigated. Start the
  daemon once before measuring.

### Sources through the daemon

Three runs of `sources --restarts 3`, one-minute load average 4.6 to 8.2. For
reads, the worst of the three changes or restarts in a run is shown. For the
time of a change, the median of the three changes is.

| Measure | 1 | 2 | 3 |
| --- | --- | --- | --- |
| Memory after ingest, MiB | 154.8 | 155.0 | 155.5 |
| Memory peak during ingest and changes, MiB | 159.3 | 159.6 | 160.0 |
| Memory after a restart, highest, MiB | 170.6 | 177.5 | 173.6 |
| SIGKILL to `ready`, slowest, ms | 19 | 28 | 25 |
| SIGKILL to all sources live, slowest, s | 7.6 | 12.8 | 7.9 |
| `GetResource` idle, p99 / max ms | 1.8 / 2.8 | 1.8 / 2.4 | 3.5 / 9.7 |
| `GetResource` while sources are added, p99 / max ms | 3.2 / 10.5 | 3.8 / 4.3 | 4.6 / 14.6 |
| `GetResource` while a change arrives, p99 / max ms | 1.9 / 6.5 | 3.2 / 9.9 | 6.9 / 17.6 |
| `GetResource` while sources reconnect, p99 / max ms | 3.0 / 5.9 | 5.5 / 46.2 | 4.4 / 5.5 |
| Change stored for half of the sources, s | 4.5 | 4.5 | 4.8 |
| Change stored for 95 percent, s | 11.4 | 11.7 | 12.4 |
| Change stored for all, s | 13.8 | 13.7 | 14.0 |
| Of that, no commit for more than 100 ms at a time, s | 5.9 | 5.4 | 4.7 |

No read failed and none passed its deadline.

The phase 1 performance review measured reads while sources reconnect with a
client of its own, which opens a connection for each read. Its driver was run
again on this revision:

| Sources | | Review: p99 | Review: max | Now, six restarts: p99 | Now: max |
| --- | --- | --- | --- | --- | --- |
| 200 | reconnecting | not given | 1.7 to 2.3 s | 2.4 to 8.2 ms | 3.9 to 235 ms |
| 1,000 | reconnecting | up to 6.5 s | 4.8 to 9.1 s | 2.8 to 82 ms | 4.0 to 383 ms |
| 1,000 | idle | not given | 2 ms | 2.9 and 4.1 ms | 3.5 and 8.5 ms |

Single reads still take up to 0.4 s in some restarts. In the two with 383 and
235 ms a profiler was attached to the daemon. One with 345 ms had none, and its
cause was not found.

**Time of a change.** No budget is set for it. It is a baseline for a change
that reaches every source at once. Every source's part is one commit of about
5 ms. The gaps without a commit come from connectors that were told to wait:
at most 32 batches wait for the writer, a further one is refused, and its
connector waits with the backoff it uses for reconnects. Waiting batches are
committed in the order in which they came, and a source has one batch on the
way at a time, so no source can keep another from its turn.

### Memory

| Daemon with 1,000 sources, MiB | After ingest | After a restart, highest seen |
| --- | --- | --- |
| Phase 1 review (`af02a4f77`) | 217 to 218 | 227 to 249 |
| Status reports written by one thread | 216 | 272 |
| At most 64 blocking threads instead of 512 | 216 | 244 |
| Smaller SQLite caches | 164 | 222 |
| Connectors started 3 ms apart | 164 | 178 |

Each step is one measurement and includes the steps above it. The second row
was over the budget, and the first came close to it.

After a restart every connector read its checkpoint at the same moment, on up
to 512 threads with a database connection each. That and the simultaneous
handshakes left memory behind that the allocator kept. In the steady state most
of the rest belongs to the connections: an allocation profile with 50 sources
shows roughly 130 KiB a source in the buffers and state of TLS, HTTP/2 and
gRPC. SQLite's caches may use up to 48 MiB. Memory therefore grows with the
number of sources. At 1,000 sources of 10 interfaces about 78 MiB remain under
the budget. A source with many interfaces was not measured.

The first baseline gave 29.7 MiB. That was a daemon that had only served reads
on a store that another process had filled, so it does not say what the budget
asks. Compare later measurements with the table above.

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

On 2027-01-01, 10 of 10 writers passed at revision `f818deef0`, and 20 of 20 at
`17f832b9e`. In 7 of those 20 the kill fell between the commit and the record
of its acknowledgement.

SIGKILL does not test a power failure. The system keeps what a killed process
has written, whether or not it was flushed. For a power failure the evidence is
the settings above and the control below, which shows that the flushes happen.

### Negative control

`--unsafe-no-sync` sets `synchronous=OFF`. The report is then headed `INVALID
FOR BUDGETS` and gives no verdicts. No daemon setting leads to this mode. Four
runs, mixed with the runs of the first baseline, and one at `f818deef0`:

| Updates/s | First baseline, median | Durable then | Now | Durable now |
| --- | --- | --- | --- | --- |
| Load | 151,304 | 64,483 | 166,386 | 81,575 |
| Change | 41,971 | 25,261 | 44,212 | 28,463 |
| Replay | 232,438 | 87,843 | 245,833 | 92,546 |

Flushing takes about half of the time in the load phase and more in the replay
phase. In the change phase the store's own work takes about 60 percent, because a change
ends one version and writes another.
