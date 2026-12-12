# Data Collectors and SNMP notification receivers in Twig

This main-only slice finishes the `pollers.php` and `managers.php` workflows in
Symfony and Twig. Both root scripts are now `LegacyPageForwarder` shims. The
lists stay at `/data-collection/collectors` (`admin_collectors`) and
`/utilities/notification-receivers` (`admin_notification_receivers`); this slice
adds their editors, bulk actions and tabs.

| Legacy action | Route below `app.php` | Realm |
| --- | --- | --- |
| `pollers.php` list and filters | `/data-collection/collectors` (existing) | 8 + 3 |
| `pollers.php?action=edit`, `save` | `/data-collection/collectors/{id}/edit` | 8 + 3 |
| `pollers.php?action=ping` (Test Connection) | `/data-collection/collectors/{id}/connection-test` (POST) | 8 + 3 |
| `pollers.php?action=ajax_tz` | `/data-collection/collectors/timezones` | 8 + 3 |
| `pollers.php` bulk Delete, Disable, Enable, Full Sync, Clear Statistics | `/data-collection/collectors/actions/{operation}` | 8 + 3 |
| Any other `pollers.php` URL | `/data-collection/collectors/legacy` | 8 + 3 |
| `managers.php` list | `/utilities/notification-receivers` (existing) | 8 + 15 |
| `managers.php?action=edit` General tab | `/utilities/notification-receivers/{id}/edit` and `/new` (existing) | 8 + 15 |
| `managers.php` bulk Delete, Enable, Disable | `/utilities/notification-receivers/actions/{operation}` | 8 + 15 |
| Notifications tab and its forward/stop actions | `/utilities/notification-receivers/{id}/notifications`, `.../notifications/{forward,stop}` | 8 + 15 |
| Logs tab and its purge | `/utilities/notification-receivers/{id}/logs`, `.../logs/purge` (POST) | 8 + 15 |
| Any other `managers.php` URL | `/utilities/notification-receivers/legacy` | 8 + 15 |

## Authorization and writes

Every action refuses a missing console actor (401), then checks console realm 8
and the feature realm (403) before parsing filters or reading a record. Writes
run through `AuditedPrimaryWrite`: the account and realm are checked again inside
the transaction, the rows are locked, the write needs the primary collector, and
each change is audited without credential values. Bulk actions take at most 100
rows, show a confirmation page and post back a keyed revision per row; a changed
row answers 409 and nothing is written. Every form, including Test Connection,
the forwarding actions and the log purge, carries a CSRF token.

On a remote collector, these routes join the online-primary allowlist in
`InstallationConfiguration`, as the lists already did, so their pages read the
primary database. An offline collector refuses them. Changes are made only on the
main collector: a POST that would write, on a remote collector, answers 409
before the form is processed.

The collector delete reassigns devices, discovery networks and queued poller work
to the main collector and writes the same `WEBUI` log line as `pollers.php`.
Reassigning running discovery processes and the log line follow the commit; if
either fails, the page says the change was saved and a follow-up step failed. Full
Sync runs `bin/legacy-collector-sync.php`, which calls `replicate_out()` for each
selected remote collector as before. The result page lists synchronized, failed
and skipped collectors separately, and any failure answers 502, because a
replication cannot be rolled back. An unknown worker outcome is reported as
uncertain, never as success.

The duplicate hostname check binds every candidate address and name. LIKE
searches escape their wildcards.

## Behavior differences

- The main collector cannot be deleted or disabled; the confirmation says so.
- There is no new-collector form, as in `pollers.php`; collectors register
  themselves. A legacy edit URL without an ID answers 400.
- Test Connection is a POST with a CSRF token that renders its result on the
  editor. It never saves, never echoes the password, makes at most three
  attempts within a bounded time, limits each read as well as the connect, and
  never uses a local socket: `localhost` fails.
- Test Connection uses the stored password only when the host, port, user,
  database name and SSL settings all match the stored collector. With any of
  them changed, it asks for the password (422).
- A blank password keeps the stored one; the stored password is never sent to
  the browser. `pollers.php` prefilled the password, so blanking it cleared the
  stored password; a "Clear the stored password" box now does that. A typed
  password wins over the box. The SSL fields are always shown.
- On a remote collector, `pollers.php` and `managers.php` wrote through the
  online primary. The new routes refuse those writes with 409 and a message to
  make the change on the main collector, because the audited write runs only
  there.
- The duplicate database host message now names the submitted host.
- Notification and log searches match `%` and `_` literally; `managers.php`
  passed them to LIKE as wildcards.
- Sync Interval accepts only the listed choices, and the port must be 1 to 65535.
- A short hostname is compared with the other collectors as `pollers.php`
  intended; a typo there made it match every collector.
- Notification forwarding checks for an existing row instead of
  `INSERT IGNORE`. The old Notifications-tab bulk form was keyed by MIB and name;
  posting it now redirects to the tab without a write.
- The log purge shows no separate notice. Tab headers do not show counts.
- Posts of the old forms answer 409 and write nothing.

## Verification

- `CollectorRoutesTest`, `NotificationReceiverRoutesTest` and
  `NotificationReceiverTabRoutesTest` run the real kernel. They cover anonymous
  and denied access before any read, admitted access, invalid input, missing
  records, CSRF refusal, escaping, legacy URL mapping, and passwords never
  rendered.
- `CollectorEditorTest` and `NotificationReceiverActivityTest` run the DBAL
  adapters against SQLite. They cover the duplicate checks with bound values,
  stale revisions, revoked access, delete reassignment, bulk updates,
  forwarding, purge, and MIB-scoped log descriptions.
- `CollectorWorkerAdaptersTest` covers the Full Sync handoff, including partial
  and unknown outcomes, and the connection test's retry cap, read timeout and
  retry window. `CollectorSyncWorkerNativeTest` runs a copy of
  `bin/legacy-collector-sync.php` with a fixture bootstrap.
- `CollectorAddressesTest` covers the reverse, forward, DNS-record and short-name
  branches of the duplicate candidates with injected resolvers.
- `InstallationConfigurationTest` checks the collector allowlist with the real
  configuration loader.
- The entry-point classifier certifies every new route, and the sink, hotspot
  and global-statement baselines are regenerated.

## Deployment and rollback

Deploy the application, routes, templates and translation catalogs together.
There is no schema or dependency change. Reverting the slice restores the
legacy scripts. Rows already written through the new routes stay valid, because
they use the same columns and values.
