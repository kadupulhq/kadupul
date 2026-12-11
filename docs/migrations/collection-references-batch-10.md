# Ten collection and automation reference views

Status: implemented. This architectural migration adds ten read-only
Symfony/Twig views linked from collector, query, graph-template and tree catalogs.
Existing editors, pollers and automation workers retain all changes and actions.

## Routes and permissions

Paths start with `app.php/collection-references/` and end with `/{id}`. Every
route requires console realm 8 plus all feature realms listed below.

| Path | Stored scope | Feature realms |
| --- | --- | --- |
| `collector-sites` | Device counts by site reference | 3 |
| `collector-device-templates` | Device counts by template reference | 3, 12 |
| `collector-query-assignments` | Device/query assignments | 3, 13 |
| `collector-data-templates` | Data-source instance counts by template | 3, 11 |
| `collector-graph-templates` | Graph instance counts by template | 3, 10, 5 |
| `collector-reindex-summary` | Reindex counts by device/query | 3, 13, 15 |
| `query-reindex-summary` | Reindex counts by device for a query | 13, 3, 15 |
| `tree-automation-rules` | Rules targeting the tree | 4, 23 |
| `graph-template-automation-rules` | Rules using a query mapping to the graph template | 10, 23, 13 |
| `query-automation-rules` | Rules referencing the query | 13, 23, 10 |

Existing administration policies enforce account state, guest restrictions,
console admission and direct/enabled-group grants. Authorization precedes
filter parsing and protected reads. The application query repeats admission for
non-controller callers. The enforcing policy, controller, view mapping,
application query and SQL projection are pinned in the authorization classifier.

GET/HEAD responses are private/no-store; POST returns 405. Parent IDs use positive
decimal grammar with unsigned 16-bit limits for collectors/trees and unsigned
24-bit limits for queries/graph templates. Invalid filters return 400, missing
parents 404, denied access 401/403 and backend failure 502 without internal details.

## Data and compatibility

Injected services replace direct global access in the new path. The HTTP boundary
maps explicit input to an application query and a DBAL reader on the routed web
connection. Successful reads use two queries: parent lookup and projection.
Values are bound; sort columns/directions are allowlisted. Results have stable
reference or composite identities and at most one record more than the page size.
Filters allow 255 UTF-8 characters and pages 1–99999. Search matches the displayed
name field; reindex and assignment views use the device description.

Device counts include every stored assignment to the collector, including
disabled devices; the disabled count is separate. Missing and zero site/template
references remain visible. Instance counts join local records to their recorded
device and its collector. Non-device (`host_id=0`) and missing-device instances
cannot be attributed to a collector and are excluded from its counts. Counts
use identity records directly, avoiding name-cache or metadata joins that could
multiply instances. Query assignments retain missing queries.

Reindex summaries group by recorded device/query IDs, preserving both IDs in a
composite key. They show total records, records with `present=1` and distinct
stored action IDs. They exclude `arg1`, assertion values and operators. Query
summaries retain missing devices with an unknown collector; collector summaries
include only devices currently assigned to that collector. These records do not
establish successful reindexing, worker liveness or an atomic operational snapshot.

Graph rules resolve `graph_type_id` as a query mapping, matching both mapping ID
and the rule's recorded query ID, as in `get_created_graphs()` in
`lib/api_automation.php`. A wrong-query mapping does not reveal unrelated mapping
or graph metadata. Query views retain broken mappings because rule ownership is
known. Graph-template views include only mappings whose template can be established.
Tree branches resolve only within the rule's tree; branch zero retains root
semantics. Disabled rules remain visible. The views do not evaluate criteria or
claim that a stored rule matches a device or graph.

Names and stored flags are escaped through Twig. Projections exclude device and
collector credentials, site contact fields, reindex arguments and assertion
payloads. The new reader performs no writes, starts no workers, contacts no devices and
modifies no RRD files. Existing editor URLs and actions remain available.
English/French labels use the management domain, existing locale preferences and
subdirectory/front-controller links.

No new application, domain or adapter code accesses globals or superglobals.
Existing native session/database compatibility state remains authoritative.
The global ratchet remains 882 declarations/1,611 bindings; `src/` remains at
two declarations/two bindings. This slice does not retire whole legacy editors.

## Verification

`CollectionDetailsRoutesTest` drives every route through the real HTTP kernel with controlled readers: escaped stored text, filters, sorting, pagination, the default and explicit page sizes, malformed filters and identities (400/404 before any read), missing parents (404), denial for an account without the realm (401/403 before any read), storage failure (502 without details), POST rejection (405), French through the user's locale preference and a `/monitor/` subdirectory install. It also renders each parent catalog and follows the new link.

`CollectionDetailsNativeTest` runs the DBAL reader against the shipped `cacti.sql` table definitions in a disposable MariaDB or MySQL schema: every column and sort direction, stable identities across pages, filter matching, missing parents and the query budget. CI runs it on every database in the matrix.

The `compiled-assets.spec.js` browser test renders all ten views in every shipped theme under the response CSP, checks that stored markup stays inert and submits the native GET filter. The entry-point inventory classifies every route with its realms, and the classifier self-test checks that a changed admission source is no longer certified.

## Deployment and rollback

Deploy services, routes, templates, catalog links and translations together,
then rebuild normal Symfony caches. No schema, dependency, runtime, session-format
or asset-pipeline change is required. Existing operations remain the only writers;
there is no new queued work or migration marker.

Rollback restores the previous source revision and rebuilds its caches. Removing
these views does not undo changes users performed through existing editors.
No deployment or publication has occurred.
