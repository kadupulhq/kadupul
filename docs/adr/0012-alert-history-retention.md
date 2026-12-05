# 0012. Opt-in alert history retention

## Status

Proposed. Implemented on top of Phase 1 (#1474); not released. This supplements [ADR 0011](0011-native-alert-evaluation.md).

## Context

Phase 1 retains incidents and notifications indefinitely. Operators need to
remove old history without losing pending mail, an active incident or the
incident a delivery worker is reading. There is no foreign key between these
tables and no settlement timestamp for suppressed or failed notifications.

## Decision

Provide `kadupul:alerting:prune`, a trusted command-line maintenance operation
on the primary collector. It previews by default. `--execute` explicitly opts
into deletion. A required `--before=YYYY-MM-DD` sets an exclusive midnight UTC
cutoff. There is no default retention period or automatic poller cleanup.

An eligible incident is closed or orphaned, has no active rule reference,
has a consistent end time before the cutoff and has no acknowledgement at or
after the cutoff. All its notifications must be sent, suppressed or failed,
and their queue time, next-attempt/lease time and any sent time must precede
the cutoff. Sent notifications need a sent timestamp. Unknown statuses and
queued or sending notifications retain the entire incident group, including
expired claims. A failed notification's settlement date cannot be inferred:
this is retention by recorded incident and delivery timestamps, not a promise
to keep every failure for a number of days after it was marked failed.

Each call examines the next 1 to 500 incident IDs (100 by default) after
`--after-id`, including retained incidents. It reads at most 1,001 notifications
using the existing incident index. A page exceeding 1,000 notifications fails
without deleting anything; use a smaller page. A single incident exceeding
that cap requires separate operator investigation. The returned cursor is
the last examined ID, not the last deleted ID. An empty page ends the sweep.
Start the next sweep at zero to revisit incidents retained earlier. The
preview is a snapshot; execution rechecks the page, so counts can change.

The DBAL adapter owns one transaction on the main connection. It refuses an
existing transaction, a remote collector, non-InnoDB tables and temporary
shadows. Metadata locks protect the checked table definitions through commit.
Execution reads the page without locks, then locks only the closed or
orphaned candidates and rechecks them, followed by their notification range
locks at REPEATABLE READ, including gaps with no notifications. Every incident
writer filters on a non-null `active_rule_id`, so active incidents are never
locked and the evaluator's orphan sweep, which locks by rule, cannot deadlock
with a sweep. On MariaDB 11.6 or later, `innodb_snapshot_isolation` makes the
locking read fail with error 1020 if a candidate changed after the page read;
nothing is deleted, and the call can be repeated. It deletes notifications
before incidents and checks both affected-row counts. A read, delete or commit
failure is an error, never a successful deletion count. A lost connection at
commit can leave the outcome uncertain; inspect again before retrying.

Every execute attempt emits `alerting.history.prune` through the existing
audit contract, with a null actor for trusted CLI and a cutoff/cursor/page-size
target. Audit failures are logged without converting a confirmed commit into
a failed operation. The command exposes neither SQL nor driver messages.

## Consequences

No schema or dependency upgrade is needed. Deploy after Phase 1. Active
incidents and their settled opening notifications remain indefinitely;
pre-existing notifications whose incident is missing are outside this sweep.
Operators must schedule or repeat bounded calls according to their retention
policy. Row bounds do not impose a wall-clock deadline: database lock waits
still follow the server's configured timeout.

Take a database backup before executing a retention sweep. Disabling alerting
does not disable this explicit maintenance command. Reverting the command
stops future cleanup but cannot restore deleted history; restoration requires
the backup. No web endpoint, new privilege or device write is introduced.

## Alternatives

Automatic deletion with a fixed retention would remove existing history
without an operator choosing a policy. An unbounded date-filtered delete would
scan accumulated history and hold locks for an unbounded batch. Independent
notification deletion would discard incident detail and could strand queued
mail. A settlement timestamp and scheduled retention can be added in a later
schema change if operators need that different policy.
