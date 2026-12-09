<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Ten polling and queue inspection views

Status: implemented. Ten read-only Symfony/Twig views expose recorded
polling-cache entries, schedule counts and sample queue summaries. Existing
pollers, recovery, rejection handling and Boost workers retain ownership of writes.

Paths below start with `app.php/queue-inspection/` and end with `/{id}`.
All require console realm 8 and utilities realm 15. Collector views additionally
require realm 3; data-template views require realms 11 and 3.

| Collector path | Data-template path |
| --- | --- |
| `collector-polling-cache` | `data-template-polling-cache` |
| `collector-polling-schedules` | `data-template-polling-schedules` |
| `collector-pending-samples` | `data-template-pending-samples` |
| `collector-rejected-samples` | `data-template-rejected-samples` |
| `collector-boost-backlog` | `data-template-boost-backlog` |

The existing administration policy enforces identity, account state, guest
restrictions and direct/enabled-group grants before validation and protected
reads. Services receive explicit inputs; no new globals or superglobals are used.
GET/HEAD responses are private/no-store; POST returns 405. Collector IDs use the
unsigned 16-bit range and template IDs the unsigned 24-bit range. Invalid filters,
missing parents, denial and unavailable storage remain distinct 400/404/401–403/502
outcomes. Existing catalog rows link to every view and retain legacy editor links.

Cache views use the recorded `poller_item.poller_id`, including inactive and
dangling entries. Their composite identity includes local data ID and RRD field
name. Schedule summaries group recorded step and next-step values and count both
records and distinct local data IDs, preserving zero and negative stored values.
They do not interpret these offsets as timestamps or forecast a poll cycle.

Sample queues contain no collector ID. Collector summaries therefore follow the
current device assignment through `data_local`, while template summaries follow
the recorded data-template ID. Moving a device can change queue attribution
without changing cache ownership. Non-device and missing-device samples remain
visible under their template with an unknown collector. Queue rows with missing
local-data identities cannot be attributed and are excluded without deletion.

Pending, rejected and Boost summaries count sample rows and distinct RRD fields,
with first/last stored sample times. Rejected summaries separately expose first
and last rejection times. They exclude output payloads, rejection reasons,
credentials, RRD paths and command arguments. Counts are observations of mutable
tables, not atomic snapshots or proof of worker health.
Each summary aggregates every queued sample for the selected collector or data
template before paging, so a large Boost backlog makes the page scan that backlog.
This cost has not been measured on a production-sized table. Twig escapes stored names
and values; English/French labels use the existing locale selection path.

DBAL uses the routed web connection with bound values, allowlisted sorting and
stable identities. Each successful reader uses a parent lookup and one bounded
projection, retrieving at most one record more than the page size. Existing filter
limits remain 255 UTF-8 characters and page 1–99999. Aggregation examines matching
records in the database; production-volume latency remains an acceptance check.
No workers, device requests, RRD writes or cleanup run during these views.

## Verification and rollout

`QueueInspectionRoutesTest` drives every route through the real HTTP kernel with controlled readers: escaped stored text, filters, sorting, pagination, the default and explicit page sizes, malformed filters and identities (400/404 before any read), missing parents (404), denial for an account without the realm (401/403 before any read), storage failure (502 without details), POST rejection (405), French through the user's locale preference and a `/monitor/` subdirectory install. It also renders each parent catalog and follows the new link.

`QueueInspectionNativeTest` runs the DBAL reader against the shipped `cacti.sql` table definitions in a disposable MariaDB or MySQL schema: every column and sort direction, stable identities across pages, filter matching, missing parents and the query budget. CI runs it on every database in the matrix.

The `compiled-assets.spec.js` browser test renders all ten views in every shipped theme under the response CSP, checks that stored markup stays inert and submits the native GET filter. The entry-point inventory classifies every route with its realms, and the classifier self-test checks that a changed admission source is no longer certified.

Deploy the application, routes, service wiring, templates and translation catalogs together. There is no schema, runtime or dependency change. Rolling back the application removes the views; the existing PHP pages remain the write path throughout.
