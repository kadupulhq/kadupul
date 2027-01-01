# Graph store evaluation

Kadupul Graph stores its facts in SQLite, through `rusqlite` with the bundled
library. This page records the measurement behind that choice. The alternative
was redb, an embedded key-value store written in Rust.

redb was faster on every latency and throughput measure. SQLite was chosen
because both are fast enough and SQLite costs less to operate. Each store held
more than 19,000 durable observations per second, and phase 1 ingests interface
state as it changes, without counters. SQLite recovers in milliseconds, uses about half the memory and two thirds
of the disk, and gives the daemon secondary indexes and operators a command-line
tool.

## Method

The program is
[`store_evaluation.rs`](../../graphd/crates/kadupul-graph-store/examples/store_evaluation.rs).
It runs the same workload against both stores:

- 100,000 resources with a 240-byte body and 300,000 relationships with a
  60-byte body, uniformly random endpoints, and one journal row for each.
- Secondary indexes for resource type and for both relationship directions.
- Commits of 1,000 observations, each durable before the next starts.
- 50,000 point lookups by random identifier.
- 5,000 two-hop reads: the targets of a resource's outgoing relationships,
  their targets, and each distinct resource found (11.9 on average).
- A writer process killed with `SIGKILL` after 50 more acknowledged commits,
  then a new process that opens the files and reads one resource.

Each phase runs in its own process. Both stores have a 64 MiB cache. Both flush
the drive cache on commit: redb does this on macOS by default, and SQLite was
set to `synchronous=FULL` with `fullfsync=ON` to match. Random data comes from a
generator written in the program, with seed `0x6b61647570756c01`.

Reproduce it with:

```sh
cd graphd
cargo run --release -p kadupul-graph-store --example store_evaluation
```

## Results

Three runs on 1 January 2027 on an Apple M3 Max with 36 GiB of memory, macOS,
internal SSD, Rust 1.98.0, SQLite 3.55.0 and redb 5.0.1. Other builds were
running on the machine, so treat differences under about 20% as noise.

| Measure | SQLite 1 | SQLite 2 | SQLite 3 | redb 1 | redb 2 | redb 3 |
| --- | --- | --- | --- | --- | --- | --- |
| Durable observations per second | 24,109 | 19,197 | 23,091 | 35,216 | 31,083 | 28,261 |
| Load of 400 commits, s | 16.59 | 20.84 | 17.32 | 11.36 | 12.87 | 14.15 |
| Commit of 1,000, ms, p50 / p95 / p99 | 48.9 / 70.4 / 78.6 | 49.8 / 86.3 / 96.9 | 47.9 / 74.5 / 87.2 | 30.4 / 49.1 / 51.1 | 38.5 / 54.9 / 57.8 | 37.1 / 57.0 / 75.7 |
| Point lookup, µs, p50 / p95 / p99 | 1.8 / 2.8 / 4.0 | 1.8 / 3.0 / 4.0 | 1.8 / 3.0 / 5.7 | 0.7 / 2.8 / 3.5 | 0.7 / 2.8 / 3.6 | 0.8 / 3.0 / 3.8 |
| Two-hop read, µs, p50 / p95 / p99 | 29.2 / 63.7 / 80.5 | 32.5 / 71.5 / 92.3 | 29.3 / 63.8 / 79.7 | 12.6 / 27.3 / 35.0 | 13.1 / 29.0 / 38.3 | 13.3 / 29.3 / 37.1 |
| Open and first read after SIGKILL, ms | 2.9 | 3.4 | 3.1 | 191.8 | 144.9 | 149.9 |
| Files after load, MiB | 178.4 | 178.4 | 178.4 | 272.0 | 272.0 | 272.0 |
| Resident memory after reads, MiB | 84.5 | 84.6 | 84.6 | 160.6 | 160.9 | 160.7 |
| Acknowledged at kill / found | 450,000 / 450,000 | 450,000 / 450,000 | 450,000 / 450,000 | 450,000 / 450,000 | 450,000 / 450,000 | 450,000 / 450,000 |
| Only whole commits found | yes | yes | yes | yes | yes | yes |

The schema here is simpler than the one the store uses, so these numbers compare
the two engines. They are not the throughput of the finished store.

`SIGKILL` proves recovery from a process crash. It does not prove recovery from
a power failure, which was not tested; for that, both stores rely on the
operating system honouring the flush.

## Decision

| Criterion | SQLite | redb |
| --- | --- | --- |
| Write throughput | Sufficient | 1.3 times higher at the median |
| Read latency | Microseconds | About half of SQLite's |
| Recovery | About 3 ms | About 150 ms |
| Memory and disk | Lower | Higher |
| Secondary indexes and time-range queries | Part of the engine | Maintained by hand in every write |
| Inspection, integrity check, online backup | `sqlite3` command line | Needs our own tools |
| File format | Documented and stable across releases | Newer, with format changes between major versions |
| Build | Needs a C compiler | Pure Rust |

Hand-maintained indexes weigh most. The store keeps two time dimensions, aliases
and adjacency, and with redb each index would be code that can disagree with the
data it describes.

Reconsider the choice if measured ingestion approaches the single writer's
limit, or if a C toolchain becomes unacceptable in the build.
