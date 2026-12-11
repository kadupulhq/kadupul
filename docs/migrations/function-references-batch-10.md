# Ten function reference views

Status: implemented. This architectural migration adds ten read-only
Symfony/Twig views for stored CDEF/VDEF selections, linked from existing template
and query catalogs. Existing editors retain all changes and operational actions.

## Routes and permissions

Each path starts with `app.php/function-references/` and ends with `/{id}`.
All require console realm 8 and every feature realm listed below.

| Path | Scope | Feature realms |
| --- | --- | --- |
| `graph-template-cdefs` | Graph template item CDEF selections | 10, 14 |
| `graph-template-vdefs` | Graph template item VDEF selections | 10, 14 |
| `device-template-cdefs` | Directly associated graph item CDEF selections | 12, 10, 14 |
| `device-template-vdefs` | Directly associated graph item VDEF selections | 12, 10, 14 |
| `data-template-cdefs` | CDEF selections on items using template sources | 11, 10, 14 |
| `data-template-vdefs` | VDEF selections on items using template sources | 11, 10, 14 |
| `query-cdefs` | CDEF selections on query-mapped graph templates | 13, 10, 14 |
| `query-vdefs` | VDEF selections on query-mapped graph templates | 13, 10, 14 |
| `aggregate-base-cdefs` | Base graph template CDEF selections | 5, 10, 14 |
| `aggregate-override-cdefs` | Stored aggregate item CDEF overrides | 5, 10, 14 |

The GraphDefinition public read-access contract delegates to the existing CDEF
policy, which enforces account state and the shared CDEF/VDEF realm 14. Navigation
uses that contract alongside existing template policies. It copies no account or
realm rules and invokes no transaction/write authorization method. The classifier
pins the route mapping, application query, readers and both policy bindings;
alternate implementations fail classification.

Authorization precedes filter validation and protected reads. GET/HEAD responses
are private/no-store; POST returns 405. Parent IDs use positive decimal grammar,
with the schema's unsigned 24-bit limit for templates/queries and unsigned 32-bit
limit for aggregates. Invalid filters return 400, missing parents 404, denial
401/403 and unavailable storage 502 without backend details.

## Stored data and compatibility

The controller supplies explicit inputs to an application query. An injected DBAL
reader uses the routed web connection, bound values, an allowlist for sorting and
stable item identities. The reader makes two queries per successful read: parent
lookup and bounded projection. It retrieves at most one record more than the page size. Search matches item text and accepts at most 255 UTF-8 characters; pages
range from 1 to 99999.

Only template graph items with `local_graph_id=0` are included. Data-template
references additionally require the item's recorded source to belong to that
template with `local_data_id=0`. Query views use existence predicates so multiple
mappings to the same graph do not multiply items. Device views follow direct
graph associations; they do not expand associated query graphs or device
instances. Stored function IDs survive missing CDEF/VDEF definitions. Ordinary
views exclude zero selections.

Aggregate base selections and stored overrides remain separate. The override
view includes inactive flags, zero/null selections and references to missing,
foreign or instantiated items. Item text resolves only within the aggregate's
base graph template and with `local_graph_id=0`. Composite aggregate/item IDs
preserve each override's identity. The view shows the stored override flag and
sequence; it does not apply override, skip or total rules to calculate an
effective graph. This follows the distinction in `lib/aggregate.php`, where
`t_cdef_id='on'` controls application of a stored override.

Function names and item text are escaped. No expression program is loaded,
expanded recursively or executed. Item values, credentials and process commands
are excluded. The views start no workers, contact no devices, touch no RRD files
and change no persisted selections. Existing legacy URLs and editors remain
available. English/French management labels use the existing locale preference
selection and preserve subdirectory/front-controller links.

New code uses injected dependencies and no globals or superglobals. Existing
session and database compatibility state remains authoritative. The global
ratchet remains 882 declarations/1,611 bindings, with two declarations/two
bindings in `src/`. This slice does not retire whole legacy editors.

## Verification

`FunctionReferencesRoutesTest` drives every route through the real HTTP kernel with controlled readers: escaped stored text, filters, sorting, pagination, the default and explicit page sizes, malformed filters and identities (400/404 before any read), missing parents (404), denial for an account without the realm (401/403 before any read), storage failure (502 without details), POST rejection (405), French through the user's locale preference and a `/monitor/` subdirectory install. It also renders each parent catalog and follows the new link.

`FunctionReferencesNativeTest` runs the DBAL reader against the shipped `cacti.sql` table definitions in a disposable MariaDB or MySQL schema: every column and sort direction, stable identities across pages, filter matching, missing parents and the query budget. CI runs it on every database in the matrix.

The `compiled-assets.spec.js` browser test renders all ten views in every shipped theme under the response CSP, checks that stored markup stays inert and submits the native GET filter. The entry-point inventory classifies every route with its realms, and the classifier self-test checks that a changed admission source is no longer certified.

## Deployment and rollback

Deploy services, routes, templates, catalog links and translations together,
then rebuild normal Symfony caches. There is no schema, dependency, runtime,
session-format or asset-pipeline change. Existing operations remain the only
writers; this adds no queued work or migration markers.

Rollback restores the previous source revision and rebuilds its caches. Removing
these views does not undo changes users performed through existing editors.
No deployment or publication has occurred.
