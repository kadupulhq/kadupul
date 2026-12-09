<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Ten discovery and collector status views

Status: implemented. Ten Symfony/Twig
views display recorded discovery and collector state through explicit inputs and
injected access/read ports. Existing pages and workers retain operational actions,
queue maintenance, notification delivery and synchronization. LTS is unchanged.

| Path under `app.php/operations/` | Parent | Feature realms |
| --- | --- | --- |
| `network-notifications/{id}` | Discovery network | 23 |
| `network-last-run/{id}` | Discovery network | 23 |
| `network-scan-queue/{id}` | Discovery network | 23 |
| `network-processes/{id}` | Discovery network | 23 |
| `collector-timings/{id}` | Collector | 3 and 15 |
| `collector-networks/{id}` | Collector | 3 and 23 |
| `collector-discovery-processes/{id}` | Collector | 3 and 23 |
| `collector-command-summary/{id}` | Collector | 3 and 15 |
| `collector-polling-statistics/{id}` | Collector | 3 and 15 |
| `collector-synchronization/{id}` | Collector | 3 and 15 |

All views also require console realm 8 and the existing current-account policy,
including direct and enabled-group grants. Collector diagnostics require the
utilities grant; discovery metadata requires the automation grant. Authorization
precedes filter parsing and parent lookup. The corresponding network/collector
catalogs link to every new view, and each view links back to its existing editor.
Installation subdirectories and front-controller paths remain supported.

## State and storage boundaries

Controllers map HTTP input to the application query; filters and owner identity
are passed explicitly. The new controller, query, contracts and readers do not
access globals or superglobals. Existing native authentication/session and
connection state remain behind their compatibility adapters. Legacy editor
and worker globals are not retired by this display migration.

The DBAL reader uses the existing routed web connection. A successful read makes
two queries: one parent lookup and one bounded data projection. At most one row
more than the page size is hydrated. There are no per-row queries, duplicate count/list
queries, new transactions, caches or workers. Command counts are computed within
the single data query. Authorization and shared page chrome have their own queries;
this budget is not production latency or throughput evidence.

The shipped schema determines field names and identity rules. Network queues keep
string IP identities, nullable PID/thread/status values and hostname-to-IP display
fallbacks. Process rows retain their `(pid, network_id)` identity; collector-wide
sorting includes both fields so unchanged equal-PID rows do not overlap pages.
Process scope follows its recorded collector/network fields, including references
whose network metadata has changed or disappeared. Timing IDs remain lossless
unsigned 64-bit values. Collector-network assignment uses the network's recorded
collector ID rather than equating network and collector primary keys.

Command summaries group stored rows by action code and expose only counts and
queue/update timestamps. Command contents and process command fields are excluded
from projections, search and sorting. Collector database credentials and notes are
also excluded. Network notification addresses are visible only under the existing
automation policy; the view sends no notifications. Stored result messages and
other operator-controlled values are escaped text.

These are database records, not process-liveness probes or an effective health
assessment. Status codes, flags, zero dates, timestamps, null values and counters
are shown as recorded. Completed process rows remain visible; reads perform no
cleanup or queue mutation. Existing cleanup routines remain responsible for
deletion. The MEMORY tables and worker-maintained records can change between
reads; no atomic snapshot across the two queries or across pages is promised.

Parent identities follow 32-bit network and 16-bit collector columns. GET/HEAD are
supported; POST is refused. The existing filter contract bounds UTF-8 search,
page size and pagination and allowlists sorting. Search follows SQL LIKE semantics.
Missing parents, malformed input, denied access, unavailable reads and successful
empty queues remain distinct. Responses are private/no-store. English and French
translate labels; stored values retain their original representation.

## Verification

`OperationalStatusRoutesTest` drives every route through the real HTTP kernel with controlled readers: escaped stored text, filters, sorting, pagination, the default and explicit page sizes, malformed filters and identities (400/404 before any read), missing parents (404), denial for an account without the realm (401/403 before any read), storage failure (502 without details), POST rejection (405), French through the user's locale preference and a `/monitor/` subdirectory install. It also renders each parent catalog and follows the new link.

`OperationalStatusNativeTest` runs the DBAL reader against the shipped `cacti.sql` table definitions in a disposable MariaDB or MySQL schema: every column and sort direction, stable identities across pages, filter matching, missing parents and the query budget. CI runs it on every database in the matrix.

The `compiled-assets.spec.js` browser test renders all ten views in every shipped theme under the response CSP, checks that stored markup stays inert and submits the native GET filter. The entry-point inventory classifies every route with its realms, and the classifier self-test checks that a changed admission source is no longer certified.

## Deployment and rollback

Deploy services, routes, templates, catalog links and translation files together,
then rebuild normal Symfony caches. There are no schema, dependency, runtime,
session-format or asset-pipeline changes. Existing PHP/worker paths remain the
only writers; this adds no queued operations or persistent migration markers.

Rollback restores the previous application revision and rebuilds its caches. It
removes the new status views without undoing discovery, collector or notification
operations performed through existing paths. No publication or deployment has
occurred.
