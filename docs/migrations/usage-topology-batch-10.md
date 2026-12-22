<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Ten usage and topology views

Status: implemented. Ten Symfony/Twig
browsing views expose stored instance relationships and topology through injected
read/access ports and explicit request inputs. Existing PHP pages retain all
edits, bulk operations, plugin hooks and operational actions. LTS is unchanged.

Current state at `44e2f7071d`: several of these parent pages have since moved to
Symfony. `data_templates.php` is still PHP, and `tree.php` and
`automation_tree_rules.php` are only partly moved.

| Path under `app.php/usage/` | Existing parent page | Required feature realms |
| --- | --- | --- |
| `device-template-devices/{id}` | `host_templates.php` | 12 and 3 |
| `data-template-instances/{id}` | `data_templates.php` | 11 and 3 |
| `graph-template-instances/{id}` | `graph_templates.php` | 10 and 5 |
| `aggregate-template-instances/{id}` | `aggregate_templates.php` | 5 |
| `query-devices/{id}` | `data_queries.php` | 13 and 3 |
| `snmp-option-networks/{id}` | `automation_snmp.php` | 23 |
| `tree-rule-destination/{id}` | `automation_tree_rules.php` | 23 and 4 |
| `tree-items/{id}` | `tree.php` | 4 |
| `collector-devices/{id}` | `pollers.php` | 3 |
| `network-discoveries/{id}` | `automation_networks.php` | 23 |

All views additionally require console realm 8 and the existing current-account
policy, including enabled-group grants. Related feature grants are required when
a view shows device, graph-instance or tree metadata from another feature. The
native parent catalogs link to every new view. Editor links preserve the parent
identity, installation subdirectory and front-controller layout.

## Behavior and state ownership

The controller and application query authorize before parsing filters or looking
up the owner. Parent identities are positive integers bounded by their real
16-, 24- or 32-bit schema columns. GET/HEAD are supported; POST is refused. Search,
allowlisted sorting and pagination use the existing list filter contract:
255 UTF-8 characters, rows=-1 (the configured default) or 1 to 5,000 rows, pages 1–99999. Search follows the existing
SQL LIKE semantics. Responses are private and no-store. Invalid input, denied
access, missing owners, failed reads and successful empty results remain distinct.

The reader uses the existing routed web connection and two queries: one parent
lookup and one child projection with a lookahead row. At most one child row
more than the page size is hydrated. There are no per-record queries, count queries, new caches or workers.
This is a reader query/hydration budget, not a production latency measurement;
authorization and shared page chrome have their own queries.

Local data/graph instances retain `host_id=0` and remain visible when metadata is
missing. Metadata joins match both instance and template identity. Duplicate
metadata contributes one deterministic minimum cached name per local instance,
without multiplying list rows or borrowing names from another template or the
shared template-level row. Graph and data titles are recorded caches; this view
does not recompute them.

Query-device associations survive missing devices. Tree destinations retain
stored tree/branch IDs and show whether each target exists. A branch from another
tree contributes no title. A zero branch means the root destination; tree
existence is reported separately. Tree items are a flat, paginated projection of
stored parent/position/reference data, not a rebuilt or evaluated hierarchy.
Unsigned 64-bit child IDs remain lossless through database results and rendering.

Discovery rows come from the actual `automation_devices` fields: hostname, IP,
system name, OS, up/SNMP/known flags and observation timestamp. The timestamp is
shown as stored Unix seconds. Device and discovery SNMP credentials, connection
secrets, device notes and data-source paths are excluded from projections.
Expressions and operator-controlled values are escaped text, never evaluated.

The new controller, application query, contracts and readers do not access globals
or superglobals. Field definitions, owner identity, filters and dependencies are
explicit. Shared native authentication/session and database state remain behind
the existing compatibility boundary; legacy editor globals are not retired by
this display migration. English/French catalogs cover interface labels while
stored names, codes, IDs and expressions retain their original values.

## Verification

`UsageDetailsRoutesTest` drives every route through the real HTTP kernel with controlled readers: escaped stored text, filters, sorting, pagination, the default and explicit page sizes, malformed filters and identities (400/404 before any read), missing parents (404), denial for an account without the realm (401/403 before any read), storage failure (502 without details), POST rejection (405), French through the user's locale preference and a `/monitor/` subdirectory install. It also renders each parent catalog and follows the new link.

`UsageDetailsNativeTest` runs the DBAL reader against the shipped `cacti.sql` table definitions in a disposable MariaDB or MySQL schema: every column and sort direction, stable identities across pages, filter matching, missing parents and the query budget. CI runs it on every database in the matrix.

The `compiled-assets.spec.js` browser test renders all ten views in every shipped theme under the response CSP, checks that stored markup stays inert and submits the native GET filter. The entry-point inventory classifies every route with its realms, and the classifier self-test checks that a changed admission source is no longer certified.

## Deployment and rollback

Deploy services, routes, templates, catalog links and translations together and
rebuild normal Symfony caches. There is no schema, dependency, runtime, session
format or asset-pipeline change. The existing PHP paths are the only writers;
there are no queued operations or persisted migration markers to reconcile.

Rollback restores the previous source revision and rebuilds its caches. It
removes the new browsing views without undoing administrative operations users
performed through existing editors. No publication or deployment has occurred.
