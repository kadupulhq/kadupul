<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Ten account and template reference views

Status: implemented. Ten Symfony/Twig
views expose stored account and template references through injected read/access
ports and explicit request inputs. Existing PHP pages retain account, report and
template changes. No directory lookup, report generation or expression evaluation
runs in these views. LTS is unchanged.

Current state at `44e2f7071d`: report changes and several template editors have
since moved to Symfony. Account administration is still PHP.

| Path under `app.php/references/` | Owner | Feature realms |
| --- | --- | --- |
| `domain-directory-settings/{id}` | Authentication domain | 1 |
| `domain-accounts/{id}` | Authentication domain | 1 |
| `user-login-history/{id}` | Account | 1 and 15 |
| `user-owned-reports/{id}` | Account | 1 and 21 |
| `data-template-output-fields/{id}` | Data template | 11 |
| `graph-template-colors/{id}` | Graph template | 10 and 5 |
| `graph-template-source-definitions/{id}` | Graph template | 10 and 11 |
| `graph-template-input-bindings/{id}` | Graph template | 10 |
| `graph-template-print-formats/{id}` | Graph template | 10 and 5 |
| `aggregate-template-color-items/{id}` | Aggregate template | 5 and 10 |

All views additionally require console realm 8 and the existing current-account
policy, including direct and enabled-group grants. Required related grants are
checked before filter parsing or parent lookup. Account report browsing invokes
the existing report-administration policy as well as user administration. It is
an administrative inventory, distinct from realm-22 personal report browsing.
The native parent catalogs link to every view. Editor links retain their exact
parent key, including `domain_id`, installation subdirectory and front controller.

## Explicit inputs and storage contracts

The new controller, application query, contracts and adapters do not read globals
or superglobals. Owner identity, filters and dependencies are explicit. Shared
native authentication/session and database compatibility state remain in existing
adapters; legacy editor globals are not retired by this display migration.

The reader uses the existing routed web connection. Each successful read makes
one parent lookup and one bounded projection with a lookahead row, hydrating at
most one record more than the page size. There are no per-row queries, count queries, new caches, locks
or workers. This budget excludes authorization and shared page chrome and does
not establish production latency at large data volumes.

Directory settings include stored endpoint/protocol and attribute mappings.
Bind identities/passwords, group/search DNs and filters are omitted from the
projection. The view does not contact LDAP or claim the settings are active.
Domain accounts follow the existing `realm = 1000 + domain_id` storage convention;
account passwords and recovery metadata are not selected.

Account login history matches both recorded account ID and username. Rows for
another ID, or a reused ID with a different username, do not become the current
account's history. The log table has no realm column; the view does not infer a
historical realm from current account settings.
The log table has no primary key, so a row's identity is its username, account ID
and time; two logins by one account in the same second share an identity and may
shift between pages. The global history view remains
available for records without a current matching account. Search supports logged
username, time and IP. Account reports use the report's recorded `user_id` and
omit sender/recipient/BCC fields; referenced reports are not rendered or sent.

Data output fields are definition metadata from the template-level input method.
An EXISTS predicate avoids duplicate field rows when template metadata repeats;
local-instance rows and input-direction fields are excluded. Stored input values
and command strings are never selected. Validation expressions remain text.

Graph colors, source definitions and print formats are scoped to the requested
graph template with `local_graph_id=0`. Source metadata must also have
`local_data_id=0`. Missing referenced records leave the owning graph item visible.
Color/alpha values and print formats are escaped text, not CSS or executable
formatting instructions.

Input bindings preserve their `(input_id, item_id)` identity. Target graph items
must belong to the input's graph template and have no local instance. Missing,
foreign-template or local-instance targets retain their recorded IDs while
contributing no unrelated item metadata. Aggregate color expansion preserves each
`(graph_item_id, palette_item_id)` association, including missing palette/color
records. Graph-item metadata must match the aggregate's graph template and be a
template-level item. Palette ordering is shown as stored rather than applied to
a generated graph.

GET/HEAD are supported; POST is refused. Parent IDs follow actual 24-/32-bit schema
limits. Existing UTF-8 filter, page-size, pagination and sort allowlists apply.
Search follows SQL LIKE semantics. Missing parents, denied access, invalid input,
failed reads and successful empty results remain distinct. Responses are private
and no-store. English/French labels are translated; stored values, expressions,
reference IDs, negative/unknown limits and unsigned timestamps retain their bytes.

## Verification

`ReferenceDetailsRoutesTest` drives every route through the real HTTP kernel with controlled readers: escaped stored text, filters, sorting, pagination, the default and explicit page sizes, malformed filters and identities (400/404 before any read), missing parents (404), denial for an account without the realm (401/403 before any read), storage failure (502 without details), POST rejection (405), French through the user's locale preference and a `/monitor/` subdirectory install. It also renders each parent catalog and follows the new link.

`ReferenceDetailsNativeTest` runs the DBAL reader against the shipped `cacti.sql` table definitions in a disposable MariaDB or MySQL schema: every column and sort direction, stable identities across pages, filter matching, missing parents and the query budget. CI runs it on every database in the matrix.

The `compiled-assets.spec.js` browser test renders all ten views in every shipped theme under the response CSP, checks that stored markup stays inert and submits the native GET filter. The entry-point inventory classifies every route with its realms, and the classifier self-test checks that a changed admission source is no longer certified.

## Deployment and rollback

Deploy services, routes, templates, catalog links and translations together,
then rebuild normal Symfony caches. No schema, dependency, runtime, session-format
or asset-pipeline change is required. Existing operations remain the only writers;
this adds no queued work or persisted migration markers.

Rollback restores the previous source revision and rebuilds its caches. It removes
the new reference views without undoing account, report or template changes users
performed through existing pages. No publication or deployment has occurred.
