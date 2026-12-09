# Ten template dependency views

Status: implemented. This architectural migration adds ten read-only
Symfony/Twig views linked from the device, data and graph template catalogs.
Existing editors and workers retain all writes and operational actions.

## Routes and access

Each path below starts with `app.php/template-dependencies/` and ends with
`/{id}`. All require console realm 8 plus every listed feature realm.

| Path | Stored records | Feature realms |
| --- | --- | --- |
| `device-template-automation-selectors` | Automation selector expressions and availability method | 12, 23 |
| `data-template-profile-settings` | Referenced profile settings | 11, 9 |
| `data-template-consolidation-functions` | Referenced profile consolidation functions | 11, 9 |
| `data-template-retention` | Referenced profile archives | 11, 9 |
| `data-template-output-mappings` | Template source output-field mappings | 11 |
| `graph-template-query-suggestions` | Query graph suggestions | 10, 13 |
| `graph-template-data-suggestions` | Query data-source suggestions | 10, 13, 11 |
| `data-template-query-suggestions` | Suggestions targeting the data template | 11, 13 |
| `device-template-print-formats` | Directly associated graph item print formats | 12, 10, 5 |
| `device-template-source-definitions` | Directly associated graph item source definitions | 12, 10, 11 |

The three profile views use a Graphing read-access contract that delegates to
the existing profile authorization policy, including realm 9. Navigation imports
the public contract rather than another module's application port. No profile
authorization rules are copied. Both contracts' enforcing implementations are
included in the authorization classifier's source pins and uniqueness checks.

Authorization precedes filter parsing and protected reads. Routes accept GET
and HEAD, reject POST and send private/no-store responses. Parent IDs must be
positive decimal unsigned 24-bit identities. Missing parents return 404;
invalid filters return 400; denied access returns 401/403; failed reads return
502 without exposing backend details.

## Data and compatibility

Controllers map HTTP input to an application query with injected authorization
and reader contracts. DBAL uses the routed web connection with bound values,
allowlisted sorting and stable identities. A successful read uses one parent
lookup and one bounded projection, returning at most one row more than the page size.
Filters retain the existing limits of 255 UTF-8 characters and page 1–99999.

Profile views show the recorded profile ID. Zero or missing references do not
resolve to an installation default. Template-level metadata rows remain distinct;
consolidation functions and archives use existence predicates so repeated master
metadata does not multiply them. Missing profile records remain visible.

Output-field mappings resolve only output fields belonging to the recorded input
method. Wrong-method or input-direction references retain their IDs without
displaying unrelated field metadata. Graph suggestions are scoped through their
query mapping's graph template. Data-template suggestions retain orphan mappings
when their owning data-template ID is known.

Device-template print/source views traverse direct graph associations and
template-level graph items only. They exclude instantiated graphs and sources;
they do not expand graph definitions reached through associated SNMP queries.
Broken graph links remain visible. Composite graph/item identities preserve
separate associations during sorting and pagination.

Stored expressions, suggested values and printf formats are escaped text and
are never evaluated. Negative minima, `U` maxima, zero and nullable settings keep
their stored values. Projections exclude credentials, stored input values and
input commands. These views start no workers, contact no devices and modify no
RRD files. English/French labels use the Symfony management domain and the
existing locale selection path.

New application, domain and adapter paths contain no globals or superglobals.
The existing native session/database compatibility state remains authoritative.
The whole-tree ratchet remains 882 global declarations/1,611 bindings; `src/`
remains at two declarations/two bindings. This slice does not retire whole
legacy editors or claim removal of their remaining state.

## Verification

`TemplateDependenciesRoutesTest` drives every route through the real HTTP kernel with controlled readers: escaped stored text, filters, sorting, pagination, the default and explicit page sizes, malformed filters and identities (400/404 before any read), missing parents (404), denial for an account without the realm (401/403 before any read), storage failure (502 without details), POST rejection (405), French through the user's locale preference and a `/monitor/` subdirectory install. It also renders each parent catalog and follows the new link.

`TemplateDependenciesNativeTest` runs the DBAL reader against the shipped `cacti.sql` table definitions in a disposable MariaDB or MySQL schema: every column and sort direction, stable identities across pages, filter matching, missing parents and the query budget. CI runs it on every database in the matrix.

The `compiled-assets.spec.js` browser test renders all ten views in every shipped theme under the response CSP, checks that stored markup stays inert and submits the native GET filter. The entry-point inventory classifies every route with its realms, and the classifier self-test checks that a changed admission source is no longer certified.

## Deployment and rollback

Deploy services, routes, templates, catalog links and translations together,
then rebuild normal Symfony caches. No schema, dependency, runtime, session
format or asset-pipeline change is required. There is no new write path,
queued work or persisted migration marker.

Rollback restores the previous source revision and rebuilds its caches. It
removes these views without undoing administrative changes performed through
existing editors. No deployment or publication has occurred.
