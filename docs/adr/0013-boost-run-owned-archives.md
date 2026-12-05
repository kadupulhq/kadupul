# 0013. Boost runs own their archive tables

## Status

Accepted. This record replaces the archive requeue and per-row acknowledged
deletion that the October 2026 Boost queue work listed as unchanged.

## Context

A scheduled Boost run rotates `poller_output_boost` into an archive table
`poller_output_boost_arch_<time>`, splits the queued data sources between
partitions and writes their samples to RRD files, either from forked
`poller_boost.php --child` processes or from Messenger queue workers. Until
this record the run also kept the archives consistent row by row:

- each child deleted the exact sample tuples it had written from every archive
  with `boost_delete_samples()`, an `OR` chain of 500 key and output
  comparisons per statement;
- each child deleted its processed sources from the assignment table
  `poller_output_boost_local_data_ids`, a `MEMORY` table in `cacti.sql`, and
  used its row count to decide when it had finished;
- after a successful run the master listed every archive in
  `information_schema`, dropped the empty ones and copied the rest back into
  `poller_output_boost` (`boost_requeue_archive()`) before dropping them.

The load harness in `tests/load/boost` measured the cost and the failure modes.
At one million data sources, 50 % to 73 % of all statement time went to
`boost_delete_samples()` (run `kbl-202610280605-429774`). A MariaDB restart in
the middle of a run emptied the `MEMORY` assignment table, the children read
that as finished work, the master reported `complete`, and 210,300 rows went
back to the live queue only because they happened to remain in the archive
(run `kbl-202610280513-0afc7d`). The master's cleanup also acted on whatever
archives existed when it finished, not on the archives the run had read.

## Decision

A run owns an immutable, explicit set of archive tables, and only the master
that claimed the set drops it, after every partition of the run reports
success.

1. **Claim.** The master stops every registered Boost process from an earlier
   run and waits up to 5 seconds for it to exit; if one is still running or
   cannot be signalled, the master stops without claiming anything. It then
   rotates the live table (`CREATE TABLE ... LIKE` and one atomic `RENAME`,
   advancing the suffix past any name a retained archive already uses), and
   claims every valid `poller_output_boost_arch_*` table, sorted by name. A
   claim holds at most 1,024 tables, and on Windows only as many as fit
   24,576 characters of the child command line (about 680 names); with more,
   it takes the oldest that fit and later runs take the rest, so each source's
   samples stay in time order.

   A claim is also bounded by queued rows. The budget is "Maximum Records"
   (`boost_rrd_update_max_records`, default 1,000,000), the queue size that
   already forces a run. The master counts the oldest archives in name order
   and stops at the first whole table that would take the claim past the
   budget; it always claims the oldest table, however large, so every run
   makes progress. Because the same value triggers a run when the queue
   exceeds it, a backlog drains roughly one rotation per run. The setting is
   free text; a value that is not a whole number of at least 1 (empty, 0,
   `1,000,000`, or one too large for an integer) disables the bound, as
   before. Each count is
   exact but reads at most one row past what is left of the budget (`SELECT
   COUNT(*) FROM (SELECT 1 FROM archive LIMIT remaining + 1)`), so a large
   backlog costs at most the budget plus one row per archive to measure. The
   estimates in `information_schema.TABLES.TABLE_ROWS` are not used: InnoDB
   reports them from sampled statistics, which can be far off or zero for a
   freshly renamed table, and would let a run claim more than it can finish. A
   failed count stops the run before anything is assigned, and the archives
   stay for the next run.
2. **Assign.** The master fills the assignment table from the claimed archives,
   placing each data source in partition `CRC32(id:run) mod boost_parallel + 1`,
   and counts each partition's rows and sources. The counts must add up to the
   archive totals or the run fails before any worker starts.
3. **Hand off.** Forked children and queue messages receive the same run id,
   partition, archive set and measured workload (`--archive-tables`,
   `--total-rows`, `--data-sources`, or the matching `FlushBoostPartition`
   fields). Workers never list archives to decide what to read.
4. **Write.** A worker reads its partition from the claimed archives in
   `local_data_id` ranges and writes RRD updates. It deletes no archive rows and
   no assignment rows. If RRDtool does not acknowledge a source's update, the
   worker copies that source's rows from the claimed archives with
   `INSERT IGNORE`, so a newer sample with the same key wins, and applies the
   existing dead-letter policy to them there. The copy goes to
   `poller_output_boost`, or, when the claim left newer archives for a later
   run, to the oldest of those, which the next run claims first; either way
   the returned samples are never written after a newer sample of the same
   source. A failed copy, or a failed archive listing, fails the worker.
5. **Finish.** When every expected partition of this run reports a
   non-negative status, the master drops exactly its claimed tables in one
   `DROP TABLE` and empties the assignment table. Otherwise it drops nothing
   and records a failed run; the next run claims the same tables again.

The assignment table becomes InnoDB with primary key
`(process_handler, local_data_id)`, which every worker range read uses, so a
database restart no longer empties it. Schema 1.2.42 converts existing tables
(below). The master also converts a non-InnoDB table at run time, so a poller
started on the new code before the upgrade runs does not depend on `MEMORY`.

## Recovery and failure contract

Duplicate writes are prevented at the RRD file, not by deleting rows. With
RRDtool 1.5 and later Boost updates use `--skip-past-updates`; with older
versions Boost drops samples at or before the file's last update. Rewriting a
retained archive therefore re-sends samples the file already holds, and
RRDtool skips them.

- **Crash or kill of the master or a worker mid-run.** No archive is dropped,
  because only a master whose partitions all succeeded drops its set. The next
  run stops the stale workers, claims the retained archives together with a
  new rotation, reassigns every source and writes them again. Samples already
  written are skipped by RRDtool. Rows a worker had carried forward before the
  crash appear both in a retained archive and in the next rotation; the run
  reads both, merges equal timestamps into one update and RRDtool skips the
  repeat.
- **Database restart mid-run.** The assignment table survives. A worker that
  loses its session notices the cleared session variable and fails, so the run
  fails and keeps its archives.
- **Stale workers.** The next master will not claim archives while a
  registered Boost process from an earlier run is still alive. A queue partition
  that starts after its master stopped waiting is refused by the existing
  `boost_active_run` check. A late worker that still reads an archive the new
  run has claimed writes only samples RRDtool accepts once; when the new run
  drops the table, the late worker's next read fails and its status row, which
  carries the old run id, is not counted.
- **Mode switch between forked children and queue workers.** The mode is read
  once per run. Both modes hand the same archive set and workload to their
  workers, so archives retained by a run in one mode are claimed and finished by
  the next run in either mode.
- **A persistently failing RRD file.** Its samples return to the live queue
  every run and are dead-lettered under `poller_rejected_hours` and
  `poller_rejected_rows`, as before. The rest of the run completes and drops
  its archives.
- **Rollback to the previous application.** See below.

## Consequences

Scheduled Boost no longer issues per-row archive deletes or per-source
assignment deletes; the master drops a run's archives with one statement. A
partition's metadata is read once per range instead of once per source. Each
run's cleanup is limited to the tables it read, so a table created after the
claim is never dropped by that run.

Intentional differences from the previous behaviour:

- A failed run is retried by claiming the same archives, not by merging them
  into the live queue. Retained archives therefore accumulate while runs keep
  failing, up to the 1,024-table claim limit per run.
- Only the samples of sources RRDtool refused, or whose metadata lookup
  failed, are copied back, by the worker, before the run can succeed. They go
  to the live queue, or to the oldest unclaimed archive when the claim was
  truncated. Dead-lettering applies to the refused sources' copies there, not
  to archive rows; lookup failures carry no RRDtool reason and are not
  dead-lettered.
- A run that fails keeps none of its progress in the database. Main deleted
  each written sample, so a run killed at its deadline still left less work;
  now the next run reads every claimed row again and RRDtool skips what the
  files already hold. The row budget keeps a backlog from making every run
  fail: rows beyond one run's budget wait in newer archives, and consecutive
  runs drain them oldest first, each one completing. A run still fails if
  its budget of rows takes longer than `boost_rrd_update_max_runtime`, or if a
  single archive is much larger than the budget; operators then lower
  "Maximum Records" or raise the run time limit or `boost_parallel`. A
  partition that fails the same way every time (a PHP fatal error or memory
  limit, not an RRDtool refusal) keeps the archives it claimed until it is
  fixed; see "What this leaves open".
- A failed `DROP TABLE` of the claimed set now fails the run: its status is
  failed, `boost_last_run_time` is not advanced, and the bottom hooks are
  skipped. Main logged a cleanup failure and still ran the hooks. The next
  run re-reads the retained tables, RRDtool skips the samples already
  written, and the hooks run when that run succeeds.
- On-demand Boost (a graph view) still deletes the archive rows it writes.
  If it does so between the master's assignment and its row count, a
  partition can have sources but no rows, or the totals stop matching. The
  run then fails; other partitions may already have written, and the next run
  retries. No sample is lost.
- The master stops with `failed - stale workers` when an earlier Boost process
  survives `SIGTERM` for 5 seconds or cannot be signalled. Before, it logged a
  warning and continued.
- A successful run drops its archives even when it wrote no samples, for
  example when every queued source was deleted. Before, such archives stayed
  until a later run wrote something. `dsstats_boost_bottom()`,
  `rrdcheck_boost_bottom()` and the `boost_poller_bottom` plugin hook still run
  in that order, after the archives are dropped, and only when the run wrote at
  least one sample.
- Removing a data source or a data query item still deletes its rows from the
  live `poller_output_boost`, locally and on the remote collector, but no longer
  from archive tables. A run skips a source that no longer has a `data_local`
  row or poller items, and drops its rows with the archive.
- The fixed 7-second pause after rotation is gone. `RENAME TABLE` waits for
  statements that hold the old table, so no insert reaches an archive after it
  is renamed.
- The status page's "rows to process" per child counts the sources assigned
  to the partition for the whole run rather than those still unprocessed.

Remote collectors are unchanged: they keep writing to the main
`poller_output_boost` or their own recovery queue as before, and queue mode
remains limited to the main collector.

What this leaves open:

- A failed run still makes no lasting progress (above); the row budget only
  keeps a large backlog from causing the failure. If repeated failures prove a
  problem in practice, a run could record per partition which sources it
  finished and skip them when the same archive set is claimed again. That is
  not part of this change.
- The budget counts whole archives, so one rotation larger than the budget
  (for example after a collector outage that queued into the live table) is
  still claimed in one run.
- The per-run claim limit means a long outage that leaves more than 1,024
  archives (fewer on Windows) takes several runs to drain.
- Exactly-once delivery to RRD files is not claimed; the contract is
  at-least-once reads with RRDtool rejecting repeats.

## Upgrade and rollback

Schema 1.2.42 converts `poller_output_boost_local_data_ids` from `MEMORY`,
or from the InnoDB table that Boost used to create at run time, to the InnoDB
definition in `cacti.sql`, in one `ALTER TABLE` that keeps every row. A NULL
partition becomes 0 first. Any other table shape stops the upgrade with an
operator message before the version is written, and a rerun starts from
whatever the last statement left. Archive tables are not changed by the
upgrade.

Rolling the application back does not undo the conversion. The previous code
works with the InnoDB table: its `INSERT IGNORE` and partition `UPDATE` still
apply, and it processes and requeues any archives this version retained. The
database still records 1.2.42, and the web interface sends every request to
the installer while the recorded version differs from the code. Before
starting the previous release, an operator must either restore the
pre-upgrade database backup or, with Boost stopped, set the recorded version
back with `UPDATE version SET cacti = '1.2.41'`. Converting the table back to
`MEMORY` is optional and only safe while Boost is stopped and the table is
empty:

```sql
TRUNCATE TABLE poller_output_boost_local_data_ids;
ALTER TABLE poller_output_boost_local_data_ids
  DROP PRIMARY KEY,
  MODIFY process_handler int(10) unsigned DEFAULT 0,
  ADD PRIMARY KEY (local_data_id),
  ADD KEY process_handler (process_handler),
  ENGINE=MEMORY;
```

## Alternatives

- **Keep per-row deletion and make it faster** with key-only predicates or
  batched deletes. Rejected: workers would still mutate shared archives, so a
  crash between write and delete still depends on RRDtool skipping repeats, and
  the master would still need a requeue pass for partial archives.
- **Requeue every retained archive at the end of each run**, as before.
  Rejected: copying whole archives back into the live table is the most
  expensive statement on a large backlog and does not bound what a later run
  claims.
- **Mark samples processed with a status column.** Rejected: it adds an update
  per row, which is the cost this record removes, and changes the queue schema
  that collectors write.
