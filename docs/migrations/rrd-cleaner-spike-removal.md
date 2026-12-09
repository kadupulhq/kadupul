<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# RRD Cleaner and spike removal

This main-only slice moves `rrdcleaner.php` and `spikekill.php` to Symfony.
Both root files are now `LegacyPageForwarder` shims. LTS is unchanged.

| Page | Route below `app.php` | Legacy behaviour it replaces |
| --- | --- | --- |
| RRD Cleaner list | `GET /utilities/rrd-cleaner` | the list, filters and remembered preferences |
| Queue files | `/utilities/rrd-cleaner/actions/{delete,archive}` | `action=actions` with `drp_action` 1/3, `remall`, `arcall` |
| Rescan | `/utilities/rrd-cleaner/rescan` | `rescan=1`, `action=restart` |
| Legacy entry | `/utilities/rrd-cleaner/legacy` | `rrdcleaner.php` URLs, which now only navigate |
| Spike removal | `POST /graphing/spike-removal` and `/legacy` | the graph page's `spikekill.php` request |

## Authorization

Both pages go through the native session firewall (`NativeSessionRoutes`). The
RRD Cleaner routes keep console admission (realm 8), as `/session` does.
`RealmVoter` then decides realm 15 before any read. Spike removal admits any
signed-in account, as `include/auth.php` did, and decides realm 1043 first.
Only then does it check the same-origin CSRF token and graph visibility.
Graph visibility goes through the new `KADUPUL_VIEW_GRAPH` attribute of
`ResourceAccessVoter`. It uses the same graph projection as
`is_graph_allowed()`, read and evaluated on one connection. The spike worker
rechecks the realm and the graph with the legacy helpers before
`lib/spikekill.php` runs. It then runs as that account, so the engine fills any
parameter the request leaves empty from the account's spike settings, as
`spikekill.php` did.

The entry-point classifier admits the six routes only while their controllers,
gate, voters and the firewall keep their reviewed bytes.

## Writes

Every RRD Cleaner write is a confirmed POST with a stateless CSRF token. A GET,
including the legacy `remall`, `arcall`, `restart` and `rescan` URLs, only opens
the confirmation page. Queueing selects unused (`in_cacti = 0`) files only, at
most 100 IDs or "all". A list page shows at most 100 files for the same
reason, so every listed file can be selected at once. Each write runs in one
transaction on the primary collector, rechecks realm 15 inside it, binds every
value and audits the outcome. A rescan streams the RRA listing into 400-row
inserts inside that transaction, as `rrdcleaner.php` inserted 400 rows at a time,
so memory does not grow with the directory. A listing that fails part way rolls
back and keeps the previous list and queue. Removal itself stays with `poller_maintenance.php`,
as before.

## Remote collectors

Both route families are on the online-collector allowlist in
`InstallationConfiguration`. Spike removal works on the collector's own RRD
files, as `spikekill.php` did. The RRD Cleaner writes its scan and queue on the
primary only, so a remote collector answers 409 after admission. An offline
collector is refused by the existing configuration check.

Both workers start from a web request, so they run under the configured
`path_php_binary`, not `PHP_BINARY`. Under Apache's PHP module `PHP_BINARY`
names the server. When that interpreter is missing, spike removal answers 503
and says it did not run; nothing was read or changed. The spike worker is
stopped after an hour, `lib/spikekill.php`'s default for one RRDtool command.
The engine replaces a file by an atomic rename, so a stopped run leaves the
original in place; the 502 still asks the operator to check the graph.

## Intentional behaviour differences

- Legacy GET actions no longer write; they open confirmations. A POST to the
  legacy entry answers 409 and asks the operator to reload.
- The selected-file action ignores files in use and IDs that no longer exist.
  More than 100 IDs is a 400.
- The list shows at most 100 files a page. Page sizes of 250 to 5000 are no
  longer offered; a saved or linked larger size shows 100.
- A failed RRDtool proxy listing aborts the rescan instead of emptying the list.
  Malformed proxy lines and names longer than 128 bytes are skipped. Legacy cast
  them to zero sizes and the epoch.
- The scan is replaced with `DELETE` inside a transaction, not `TRUNCATE`.
- The RRD Cleaner refuses on a remote collector (409); legacy listed the
  collector's files into the shared tables.
- Spike removal answers 401 or 403 with a short body instead of a redirect or
  `FATAL: Spike Kill Not Allowed`. A non-integer graph ID is a 400. A request
  is refused with 403 unless it shows it comes from the same origin: a matching
  `Origin`, `Sec-Fetch-Site: same-origin`, or a same-origin `Referer`. Browsers
  send `Origin` on the graph page's POST. An empty `method=` is still refused
  with the `FATAL` message, as before.

## Verification

- `RrdCleanerRoutesTest`, `RrdCleanerDomainTest`, `RrdFileInventoryTest` and
  `SpikeRemovalRoutesTest` drive the real kernel, firewall and voters. They
  cover:
  - 401 and 403 for every route, with an admitted case;
  - confirmations, CSRF, mismatched selections and failure statuses;
  - French translations through `LocaleSubscriber`.
- `SpikeRemovalRoutesTest` replaces the native `SpikeMutationCsrfTest` and
  `SpikeControllerNativeOutcomeTest`. It covers the same CSRF, POST-only, realm
  and graph outcomes through the real entry point.
- `SpikeRemovalWorkerNativeTest` runs `bin/legacy-spike-removal.php` unchanged
  through the legacy bootstrap, against a fresh schema and a temporary RRA
  directory. It covers the account's spike settings, request parameters taking
  precedence, a data source path outside the RRA directory that the engine never
  sees, and accounts without the realm or the graph.
- `GraphVisibilityParityNativeTest` compares `KADUPUL_VIEW_GRAPH` with
  `is_graph_allowed()` on MariaDB for each `graph_auth_method`. The accounts
  cover graph, device and template exceptions, restrictive policies, and
  enabled and disabled groups with their own exceptions.
- `LegacySpikeRemoverTest` covers the worker hand-off, its time limit, and the
  denied, unknown and not-started outcomes.
- `tests/Symfony/rrd_cleaner_http.py` runs both pages against MariaDB and Apache
  in the behaviour harness, including a spike dry run through the real worker.
  CI runs it, and the session bridge registers it.

Two of these tests write RRD files. The harness writes probe RRD files into the
disposable container's `rra/`, and `SpikeRemovalWorkerNativeTest` creates its own
in a temporary directory. No test reads or changes an RRD file outside those.
- `InstallationConfigurationTest` uses the real configuration with a collector
  `config.php`. `RrdFileInventoryTest` runs the web worker runner and the local
  RRA scan against temporary fixtures.
- PHPStan, deptrac, the entry-point, sink, hotspot and global-statement
  inventories, and the gettext catalog check pass.

Not run: route profiling (`route-pairs.json` gains the RRD Cleaner pair) and a
browser run of the graph page's spike menu. `layout.js` is unchanged.

## Rollback

Revert the slice. There is no schema, configuration or dependency change.
Queued actions keep their existing format, so `poller_maintenance.php` handles
rows written by either version.
