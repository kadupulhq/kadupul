<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Ten report and plugin definition views

Status: implemented. Ten Symfony/Twig
views display stored report definitions and plugin registrations through explicit
inputs and injected read/access ports. Existing PHP pages retain report edits,
previews, sending and plugin lifecycle operations. LTS is unchanged.

Those operations have since moved to Symfony:
[reports](reports-administration.md) and [plugins](plugin-management.md). Their
PHP pages are now forwarding shims.

| Path under `app.php/report-plugin/` | Access policy | Legacy destination |
| --- | --- | --- |
| `report-settings/{id}` | Console 8 and report administration 21 | `reports_admin.php`, details |
| `report-schedules/{id}` | Console 8 and report administration 21 | `reports_admin.php`, details |
| `report-items/{id}` | Console 8 and report administration 21 | `reports_admin.php`, items |
| `my-report-settings/{id}` | Signed-in account, realm 22, owner scope | `reports_user.php`, details |
| `my-report-schedules/{id}` | Signed-in account, realm 22, owner scope | `reports_user.php`, details |
| `my-report-items/{id}` | Signed-in account, realm 22, owner scope | `reports_user.php`, items |
| `plugin-details/{id}` | Console 8 and plugin management 101 | `plugins.php` |
| `plugin-hooks/{id}` | Console 8 and plugin management 101 | `plugins.php` |
| `plugin-realms/{id}` | Console 8 and plugin management 101 | `plugins.php` |
| `plugin-database-changes/{id}` | Console 8 and plugin management 101 | `plugins.php` |

The existing report and recorded-plugin catalogs link to every view. Editor
links preserve installation subdirectories and front-controller layouts. Plugin
management links retain an empty query instead of changing remembered filters.

## Authorization and explicit state

The existing management policy checks current account state, guest exclusions
and direct/enabled-group realm grants. Personal routes use `AuthenticatedAccess`
and retain realm 22 without requiring console realm 8. Other routes require
console access. The controller refuses missing identity before invoking the
feature policy, and the application query authorizes before parsing filters or
reading a parent.

The authorized actor ID is passed explicitly to the reader. Personal report
parent lookups include `user_id = viewer`; the settings, schedule and item queries
repeat that predicate. An ownership transfer after the parent lookup cannot
expose details through a later child query. Another owner's personal URL returns
404 without a child read. Administrator views use their separate realm-21 path;
an administrator using a personal view still receives owner-scoped data.

The new controller, application query, contracts and adapters do not read globals
or superglobals. Report ownership, filter values and dependencies are explicit.
Shared native authentication/session and database compatibility state remain in
existing adapters. Legacy editor globals are not retired by this display slice.

## Storage and rendering contracts

The reader uses the existing routed web connection. Each successful read performs
a parent lookup and a bounded projection with one lookahead row, hydrating at
most one record more than the page size. There are no per-row queries, count queries, new locks or
caches. This is a query/hydration budget, not production latency evidence.

Report settings display recorded presentation fields and subject; recipient,
BCC and sender-email fields are omitted from SQL projections. Schedules display
stored interval/count/offset and Unix-second timestamps, including zero and
unsigned 64-bit values, without recalculating delivery times. Items preserve
ordering, negative selection sentinels, reference IDs and expressions. Stored
item HTML is escaped text. No graph access, report preview, custom format file
loading, scheduler work or mail delivery runs in these paths.

Plugin detail/status data is recorded database state, not a filesystem or live
compatibility assessment. Hooks, realms and database-change registrations use the
plugin's stored directory key, following existing database collation semantics.
They are not joined by the numeric plugin ID or a truncated directory prefix.
Files, callbacks, website values and schema-registration methods are displayed
as escaped text. Website values are not emitted as links. No plugin file is
included, callback invoked or lifecycle state changed. Trusted in-process PHP
plugins remain outside these readers; the views do not sandbox them.

Parent IDs follow the unsigned 24-bit schema columns. GET/HEAD are supported;
POST is refused. Existing list validation bounds UTF-8 search, page size and
pagination, and allowlists sort columns/directions. Search follows SQL LIKE
semantics. Responses are private/no-store and distinguish invalid input, denied
access, missing parents, failed reads and successful empty results. English and
French translate interface labels while stored values retain their bytes.

## Verification

`ReportPluginDetailsRoutesTest` drives every route through the real HTTP kernel with controlled readers: escaped stored text, filters, sorting, pagination, the default and explicit page sizes, malformed filters and identities (400/404 before any read), missing parents (404), denial for an account without the realm (401/403 before any read), storage failure (502 without details), POST rejection (405), French through the user's locale preference and a `/monitor/` subdirectory install. It also renders each parent catalog and follows the new link.

`ReportPluginDetailsNativeTest` runs the DBAL reader against the shipped `cacti.sql` table definitions in a disposable MariaDB or MySQL schema: every column and sort direction, stable identities across pages, filter matching, missing parents and the query budget. CI runs it on every database in the matrix.

The `compiled-assets.spec.js` browser test renders all ten views in every shipped theme under the response CSP, checks that stored markup stays inert and submits the native GET filter. The entry-point inventory classifies every route with its realms, and the classifier self-test checks that a changed admission source is no longer certified.

## Deployment and rollback

Deploy services, controllers, templates, catalog links and translations together,
then rebuild normal Symfony caches. No schema, dependency, runtime, session-format
or asset-pipeline change is required. Existing PHP operations remain the only
writers; this adds no queued operations or persisted migration markers.

Rollback restores the previous application revision and rebuilds its cache. It
removes these definition views without undoing report edits, sends or plugin
operations users performed through the existing pages.
