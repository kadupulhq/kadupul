<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Ten graph presentation settings views

Status: implemented. This architectural migration adds ten read-only
Symfony/Twig settings views for graph and aggregate templates. They expose
stored settings and flags from the legacy editors' scaling, grid, axis, legend
and unit controls. Existing editors retain validation, writes and propagation.
This slice does not retire `graph_templates.php` or `aggregate_templates.php`.

Both pages have since become forwarding shims to the Symfony template editors.

## Routes and access

Each path starts with `app.php/graph-presentation/` and ends with `/{id}`.
Every route requires console realm 8 plus its template realm.

| Path | Stored section | Template realm |
| --- | --- | --- |
| `graph-scaling` | Graph template scaling and limits | 10 |
| `graph-grid` | Graph template grid controls | 10 |
| `graph-axes` | Graph template axis controls | 10 |
| `graph-legend` | Graph template legend controls | 10 |
| `graph-units` | Graph template unit controls | 10 |
| `aggregate-scaling` | Aggregate template scaling overrides | 5 |
| `aggregate-grid` | Aggregate template grid overrides | 5 |
| `aggregate-axes` | Aggregate template axis overrides | 5 |
| `aggregate-legend` | Aggregate template legend overrides | 5 |
| `aggregate-units` | Aggregate template unit overrides | 5 |

The existing administration policy enforces account state, guest restrictions,
console admission and direct/enabled-group grants. Authorization precedes request
validation and protected reads, and the application query enforces admission for
non-controller callers. Aggregate views read their own stored override records;
they do not read a base graph template's settings or require access to its name.
Axis format references are raw IDs; no library names or format programs are read.

GET/HEAD responses are private/no-store and POST returns 405. Parent IDs use
positive decimal grammar and the schema's unsigned 24-bit graph-template or
unsigned 32-bit aggregate-template range. Invalid filters return 400, missing
parents 404, denied access 401/403 and unavailable storage 502 without backend
details. Existing catalog rows link to every view, with installation-relative
links back to the appropriate legacy editor.

## Projection and compatibility

Controllers map explicit inputs to an application query and an injected DBAL
reader using the routed web connection. No new code accesses globals or
superglobals. SQL identifiers come from a fixed enum-owned field allowlist;
request values are bound. The reader uses a parent lookup and one bounded
settings projection, with at most one record more than the page size. Filters retain
the existing 255 UTF-8 character and page 1–99999 limits.

The projection emits one row per stored definition/setting pair. A composite ID
retains duplicate graph-template master definitions instead of overwriting them.
Graph metadata must have `local_graph_id=0`. Aggregate metadata must belong to
the requested `aggregate_template_id`. Missing metadata produces an empty view,
without borrowing another definition or generating defaults. Search matches
storage keys. Setting values and flags sort as stored text; definition IDs sort
as database integers. Pagination uses the composite identity as its tiebreaker.

Each section shows its stored value and associated `t_` flag. Graph flags are
labeled "Allow Instance Override"; aggregate flags are labeled "Apply Aggregate
Override". Null, empty and zero values remain distinct in SQL and rendered cells.
Numeric values are represented as text for the mixed-type setting projection;
negative exponents, decimal limits, axis expressions and unrecognized stored codes
remain unchanged. Inactive aggregate values remain visible beside their flags.

The field allowlist covers 25 settings: eight scaling/limit controls, three grid
controls, five axis controls, five legend controls and four unit controls. These
correspond to controls in `include/global_form.php` and columns in the shipped
schema. Lower/upper limits also appear in the earlier basic settings view; this
slice adds their flags and the remaining section controls.

The views show stored configuration without calculating inheritance, graph
substitutions or RRDtool output. They do not load a referenced print-format
program or execute expressions. `lib/api_aggregate.php` remains responsible for
applying active aggregate flags, and the existing renderer remains responsible
for effective runtime options. The new reader performs no writes, starts no
workers, contacts no devices and modifies no RRD files. Existing session/database
compatibility state remains authoritative.

Twig escapes stored values, flags and field names. English/French labels use the
management domain and existing preference-based locale selection. There are no
new assets, schema changes, dependencies, runtime requirements or session formats.

## Verification

`GraphPresentationRoutesTest` drives every route through the real HTTP kernel with controlled readers: escaped stored text, filters, sorting, pagination, the default and explicit page sizes, malformed filters and identities (400/404 before any read), missing parents (404), denial for an account without the realm (401/403 before any read), storage failure (502 without details), POST rejection (405), French through the user's locale preference and a `/monitor/` subdirectory install. It also renders each parent catalog and follows the new link.

`GraphPresentationNativeTest` runs the DBAL reader against the shipped `cacti.sql` table definitions in a disposable MariaDB or MySQL schema: every column and sort direction, stable identities across pages, filter matching, missing parents and the query budget. CI runs it on every database in the matrix.

The `compiled-assets.spec.js` browser test renders all ten views in every shipped theme under the response CSP, checks that stored markup stays inert and submits the native GET filter. The entry-point inventory classifies every route with its realms, and the classifier self-test checks that a changed admission source is no longer certified.

## Deployment and rollback

Deploy services, routes, templates, catalog links and translations together,
then rebuild normal Symfony caches. Existing operations remain the only writers;
there is no new queued work or migration marker.

Rollback restores the previous source revision and rebuilds its caches. Removing
these views does not undo changes users performed through existing editors.
No deployment or publication has occurred. LTS is unchanged.
