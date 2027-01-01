# 0020. SQLite is the graph store

## Status

Accepted on 2027-01-01. Main only.

## Context

The daemon needs one durable, single-node store for graph facts, aliases,
both time dimensions, adjacency in both directions, the change journal,
idempotency keys and connector checkpoints, all committed atomically. The
brief asks for the choice to rest on measured workload, crash safety,
packaging, memory use and operating cost, and rules out a bespoke database.

Two embedded stores were measured with the same workload: SQLite, through
`rusqlite` with the bundled library, and redb, a key-value store written in
Rust. The method, the raw numbers of three runs and the program are in
[the store evaluation](../graph/store-evaluation.md).

## Decision

The graph store is one SQLite database file in the daemon's `data_dir`,
opened only by the daemon, in write-ahead-log mode with `synchronous=FULL`
(and `fullfsync` on macOS). A change is acknowledged after its transaction
commits. One writer applies batches; reads use their own connections.

redb was faster: about 1.3 times the durable write throughput and about half
the read latency. SQLite was chosen because both clear the phase 1 budgets
and SQLite costs less to operate:

- it reopened after `SIGKILL` in about 3 ms against about 150 ms;
- it used about half the memory and two thirds of the disk;
- secondary indexes and time-range queries are part of the engine, where
  with redb every index over two time dimensions, aliases and adjacency would
  be hand-written code that can disagree with the data;
- operators get the `sqlite3` tool for inspection, integrity checks and
  online backup, and a documented, stable file format.

The store sits behind the `kadupul-graph-store` crate. Nothing else issues
SQL, so the engine can be replaced without changing the RPC contract.

## Consequences

- The build needs a C compiler for the bundled library. No system SQLite is
  used, so behaviour does not vary with the host.
- One writer bounds ingestion. The evaluation measured roughly 19,000 to
  24,000 durable observations per second on a simplified schema; the real
  store's figure is measured each phase against the recorded budget.
- Crash recovery was shown with `SIGKILL`. Power-loss behaviour relies on the
  operating system honouring the flush and was not tested.
- Backup, restore and retention are phase 5 and phase 2 work; the choice
  makes them available through SQLite's own mechanisms.

Revisit this if measured ingestion approaches the single writer's limit at
the scale profile, or if a C toolchain becomes unacceptable in the build.

## Alternatives

- redb. Faster, pure Rust. Rejected for slower recovery, higher memory and
  disk use, hand-maintained indexes and a younger file format.
- The application's MariaDB. Rejected: it would give graph facts two
  potential writers and tie the daemon to the application's credentials and
  availability ([0018](0018-rust-graph-daemon-and-symfony-application.md)).
- A graph database server. Rejected: another service on every installation,
  and it supplies none of the identity, temporal or permission rules.
- RocksDB or LMDB. Not measured. Both would need the same hand-written
  indexes as redb and add a larger native dependency; redb stood in for the
  key-value class.
