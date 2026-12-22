<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Ten template detail views

Status: implemented. These views move template browsing to Symfony and
Twig while retaining the existing PHP editors as the sole write path. LTS is
unchanged. Each path below is under `app.php/template-details/` and takes a
numeric template `{id}`.

Current state at `44e2f7071d`: graph, aggregate and device template editing has
since moved to Symfony. `data_templates.php` is still PHP.

| Path | Template owner | Required feature realms |
| --- | --- | --- |
| `data-settings/{id}` | Data template | 11 |
| `data-input-fields/{id}` | Data template | 11 |
| `data-graph-templates/{id}` | Data template | 11, 10 |
| `data-query-mappings/{id}` | Data template | 11, 13 |
| `graph-settings/{id}` | Graph template | 10 |
| `graph-data-sources/{id}` | Graph template | 10, 11 |
| `graph-query-mappings/{id}` | Graph template | 10, 13 |
| `graph-aggregate-templates/{id}` | Graph template | 10, 5 |
| `aggregate-settings/{id}` | Aggregate template | 5, 10 |
| `aggregate-graph-settings/{id}` | Aggregate template | 5 |

All routes also require console realm 8. Admission reuses the current-account,
guest, lock, password-change, direct grant and enabled-group rules of the
administration lists. Related names require the related feature grant. Denial
precedes filter parsing and template reads. Routes accept GET and HEAD only.
Links from the existing data, graph and aggregate template lists make every
view reachable; editor links retain their original action and template ID.

## Data and state boundaries

`ViewTemplateDetails` receives authorization and reader ports through dependency
injection. Request parsing stays in the Symfony controller; SQL stays in the
DBAL adapter. The new execution path does not bootstrap legacy PHP, capture
procedural HTML, read superglobals or declare globals. The application service
also checks admission when called directly. Existing form catalogs, plugin
state, saves and propagation remain on the legacy path; this slice does not
retire those globals or claim to migrate editing.

The settings views show selected stored values and override flags. They do not
compute effective runtime settings, expand expressions, resolve inherited
aggregate values or run RRDtool. Detailed remaining settings are available from
the linked editor. Input fields show definitions, excluding stored custom input
values and input command strings because they can contain credentials.

Template data and graph metadata require `local_data_id=0` and
`local_graph_id=0` respectively. Graph items referencing a local or missing data
source keep their recorded reference ID without resolving private instance
metadata. Query mappings preserve unresolved associations and their complete
mapping/source identities. No device inventory or graph-instance list is added.

Each read uses one parent lookup and one bounded child query, with a lookahead
row instead of a count query. Search is limited to 255 UTF-8 characters, page
sizes to 10/25/50/100, and pages to 1–99999. Sort keys and directions are
allowlisted, search values are bound, and composite query mappings include the
source identity in their stable order. Missing parents, empty results and failed
reads have distinct outcomes. Responses are private and not stored in caches.

Twig autoescaping remains enabled. Native GET forms, labeled controls, scoped
table headers and keyboard navigation require no new JavaScript. The existing
locale subscriber and English/French management catalogs cover the views.
Subdirectory and front-controller URLs retain their installation prefix.

## Verification

`TemplateDetailsRoutesTest` drives every route through the real HTTP kernel with controlled readers: escaped stored text, filters, sorting, pagination, the default and explicit page sizes, malformed filters and identities (400/404 before any read), missing parents (404), denial for an account without the realm (401/403 before any read), storage failure (502 without details), POST rejection (405), French through the user's locale preference and a `/monitor/` subdirectory install. It also renders each parent catalog and follows the new link.

`TemplateDetailsNativeTest` runs the DBAL reader against the shipped `cacti.sql` table definitions in a disposable MariaDB or MySQL schema: every column and sort direction, stable identities across pages, filter matching, missing parents and the query budget. CI runs it on every database in the matrix.

The `compiled-assets.spec.js` browser test renders all ten views in every shipped theme under the response CSP, checks that stored markup stays inert and submits the native GET filter. The entry-point inventory classifies every route with its realms, and the classifier self-test checks that a changed admission source is no longer certified.

## Deployment and rollback

Deploy services, routes, templates and translation catalogs together; rebuild the
normal Symfony caches and assets. There are no schema changes, dependency
updates, persisted migration markers or new workers. Existing editor URLs and
writes remain active throughout deployment. Rollback restores the previous
source revision and rebuilds its caches and assets; no data restoration is needed
for the new views.
