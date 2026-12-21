# Template editors batch plan

Phase 1, batch "Templates" of `twig-completion-plan.md`, main only. This batch moves
the editors and actions of five root pages to Symfony controllers and Twig. The
lists and read-only detail views already exist natively; the graph item input
editor shipped in #1443 and the data query settings in #1470. LTS is unchanged.

This is a plan, not a record of shipped behavior. Each section below becomes the
`docs/migrations/` record of its slice (recipe step R10) when the slice merges.

Status at `44e2f7071d`: T1 (`host_templates.php`), T2
(`aggregate_templates.php`) and T3 (`graph_templates.php`) have merged, with
routes under `/templates/devices`, `/templates/aggregates` and
`/templates/graphs` instead of the names proposed under [Routes](#routes). T3
includes graph item move and removal; the rest of T4
(`graph_templates_items.php`), T5 (`data_templates.php`) and T6 have not. Of the
[automation follow-on](#follow-on-batch-automation-rules), only the graph rule
[Device Selection criteria](automation-rule-criteria.md) have moved.

| Page | Lines | Realm | Writers to move | Plan slice |
| --- | --- | --- | --- | --- |
| `host_templates.php` | 1015 | 12 | save (name, class); add and remove graph template and data query; bulk delete, duplicate, sync | T1 |
| `aggregate_templates.php` | 784 | 5 | save with item and color tables and push-out to aggregate graphs; bulk delete, duplicate | T2 |
| `graph_templates.php` | 937 | 10 | save with push-out to graphs; bulk delete, duplicate, resize, retemplate; item list | T3 |
| `graph_templates_items.php` | 748 | 10 | item save with push-out, move up and down, remove, data source lookup | T4 |
| `data_templates.php` | 1343 | 11 | save with push-out to data sources, input values and field mappings; RRD item add and remove; bulk delete, duplicate, change profile | T5 |
| all five | | | retirement: delete the legacy page bodies once shims have shipped a release | T6 |

`graph_templates_inputs.php` and `data_queries.php` are already native and out of scope.
Automation rules (`automation_graph_rules.php`, `automation_tree_rules.php`) are the
follow-on batch, planned at the end of this document.

## Key invariant: one push-out implementation

Pushing a template change out to existing graphs, data sources, devices and the
poller cache is the riskiest behavior of these pages. It must exist once.

- The single implementation stays in `lib/template.php` (`push_out_graph`,
  `push_out_graph_item`, `push_out_graph_input`, `push_out_data_source`,
  `push_out_data_source_item`, `push_out_data_source_custom_data`),
  `lib/utility.php` (`push_out_host`), `lib/api_aggregate.php`
  (`push_out_aggregates`) and `lib/api_device.php`
  (`api_device_template_sync_template`, `api_duplicate_device_template`), plus
  `api_duplicate_graph` and `api_duplicate_data_source`.
- The legacy page and the new controller both reach it. The legacy page calls it
  directly until its shim ships. The controller calls it through an Application
  port (`<Noun>Editor`) whose first implementation is an
  `Infrastructure/Legacy/Legacy<Noun>Editor` that starts a `bin/legacy-<noun>.php`
  worker through `LegacyBrowserWorker`, as `LegacyDataQueryGateway` and the CDEF
  and VDEF editors do. The worker runs the form's validation and writes inside one
  primary-database transaction, as `bin/legacy-data-query.php` does.
- No slice reimplements a push-out step in DBAL while the legacy page still calls
  the `lib/` function. Replacing the legacy function with a DBAL editor is the
  retirement slice (T6), after which the page and the function are gone together.
  The DBAL editor for graph item inputs (#1443) is the precedent: it replaced
  the legacy writer and the page in the same change.
- The worker contract: the actor ID, an action, the record ID, a nonce and a
  validated payload in; a result marker out. It runs with
  `KADUPUL_THROW_DATABASE_ERRORS` and `KADUPUL_REDACT_DATABASE_LOGS`, requires
  the primary collector, rechecks the actor's console realm and page realm with
  locking reads inside the transaction, and rolls everything back on failure.

Side effects that every writer must keep, each pinned by a characterization test
before any controller exists:

- Validation order and messages of `form_input_validate()`, including the
  template-field flags (`t_*`) that make a value optional.
- Row writes through `sql_save()` including the hash from `get_hash_*()`.
- Push-out to child rows, including the title-unchanged rule of
  `graph_templates.php` (`$push_title`) and `push_out_graph_input()` from
  `graph_templates_items.php`.
- Data input values rewritten for the data template, `push_out_host()` for each
  device using it, and the `poller_data_template_field_mappings` rebuild.
- Cascading delete and "undo" updates that detach graphs, data sources and
  devices instead of deleting them.
- Duplication through `api_duplicate_*` with `title_format`.
- Plugin hooks named in the page: `device_template_top` and `device_template_edit`
  for host templates, plus the hooks `api_*` and `sql_save` call.
- Poller cache effects of `push_out_host()` and of sync, including remote
  collector replication through the existing replication checksum.
- Messages raised with `raise_message()` and where the redirect lands.

## Authorization

Each controller checks the console account first through `ConsoleAccess` or the
module's access port, then the page realm from `include/global_arrays.php`
(12, 5, 10, 10, 11 above), before any lookup. The legacy route repeats the check.
The worker repeats both inside the write transaction. Disabled, locked, guest and
must-change-password accounts are refused as in `GraphTemplateInputAccess`.

## Routes

Routes sit below `app.php`, under the module that owns the record. Names follow
`/graphing/graph-templates/inputs/...`.

| Slice | Routes (all realm shown above) |
| --- | --- |
| T1 | `/inventory/device-templates/{id}/edit`, `/new`, item `add` and `remove` for graph templates and data queries (POST, with GET confirmation for remove), `/actions` (bulk), `/legacy` |
| T2 | `/graphing/aggregate-templates/{id}/edit`, `/new`, `/actions`, `/legacy` |
| T3 | `/graphing/graph-templates/{id}/edit`, `/new`, `/actions`, `/legacy` |
| T4 | `/graphing/graph-templates/{templateId}/items/{itemId}/edit`, `/new`, `/{itemId}/move`, `/{itemId}/delete`, `/legacy` |
| T5 | `/graphing/data-templates/{id}/edit`, `/new`, `/{id}/rrd/add`, `/{id}/rrd/{rrdId}/remove`, `/actions`, `/legacy` |

Final names are fixed by each slice from the neighbouring routes on main at that
time. Route IDs use the grammar `[1-9][0-9]{0,7}` bounded by the column range, as
the input editor does. GET never writes. Removal and bulk confirmation are POST
with a Symfony CSRF token and the record revision.

## Per-slice shape

Every slice follows recipe steps R1 to R10 and ships as one PR from fresh
`origin/main`.

1. **Characterization first** (R1). `tests/integration/<Page>WriterDatabaseTest.php`
   runs the page's real functions and the real `lib/` push-out against a
   disposable schema built from `cacti.sql` on MariaDB, in a child process through
   a native fixture. Registered in `tests/phpunit-database.xml`. It passes on the
   legacy code before any other change and is kept afterwards: the same assertions
   run again through the worker, which is what proves the Symfony path equals the
   legacy path.
2. **Read model** (R2). The edit form's current values and its child collections
   (items, RRD items, associated templates, input fields) in one DBAL reader per
   screen with one query per collection. Template details from #1581 are linked,
   not duplicated.
3. **Write path** (R3). `Application/Command/Save<Noun>`, `Delete<Nouns>`,
   `Duplicate<Nouns>` and so on, a `Port/<Noun>Editor`, and the legacy worker
   adapter described above. Commands carry validated values, never `Request`.
4. **Controller and form** (R4). One `final readonly` invokable controller per
   screen kind. Fields come from a Symfony Form type whose field names equal the
   legacy names the worker validates, so one validator, `form_input_validate()`,
   decides. Unknown fields and array values where scalars belong return 422 before
   any write.
5. **Template** (R5). `templates/<module>/<page>_edit.html.twig` reusing the legacy
   IDs and classes in `docs/symfony-migration.md` "Console layout and list
   templates", `_action_confirm.html.twig` and `_item_delete.html.twig`. No inline
   handlers. Template-field checkboxes (`t_*`) stay real inputs with the legacy
   names.
6. **Tests** (R6). Route tests for success, 400 and 422 before write, 401, 403,
   404, 409 on stale revision, 503 with the four-entry offline menu and
   `Retry-After`, `url_path=/cacti/`, French via `user_auth.lang`, and a query
   budget on the edit page and on the bulk confirmation at the maximum row count.
   Use-case tests per branch. Changed executable lines reach 100%.
7. **Shim and baselines** (R7, R8, R9). The root script becomes a
   `LegacyPageForwarder::run()` shim to the `.../legacy` route, which maps the old
   `action`, `id`, `drp_action` and `selected_items` parameters. Regenerate with
   their generators, in this order: entry-point inventory (and the classifier),
   sink inventory, route-authorization baseline, architectural hotspots,
   `global_statement_inventory.php`, then gettext (`.pot`, `.po`, `.mo`) and the
   Symfony catalogs. Add the page's pairs to `tests/tools/route-pairs.json`.
8. **Document** (R10). A section in this document's slice record, a
   `docs/symfony-migration.md` section, the `docs/enterprise-readiness.md` row,
   and a `changelog.d/<slug>.changed.md` fragment.

## Order and dependencies

T1 first: it has the smallest save (two fields), exercises every pattern (edit,
item add and remove, three bulk actions including one push-out in sync) and gives
the others a reviewed controller, form and worker. T2 follows because its
push-out is already isolated in `push_out_aggregates()`. T3 and T4 are sequenced
because the item editor links to the template editor and both use
`push_out_graph*`. T5 is last because it is the largest, and it reuses the input
value form that T3 and T4 settle. T6 retirement is a separate PR one release
after T1 to T5 ship.

PR #1581 (read-only detail views, branch `sonar/twig-ninth-ten`) adds the
template detail readers that each editor links to. A slice can be built and
tested without it; where it is not yet on main, the slice stacks on its branch and
says so with the merge order in the PR body. Slices do not edit its files.

Slices touch different root pages and different `src/` module directories but
share generated files (`ci.yml`, baselines, gettext). Open one slice at a time and
rebase on main before regenerating baselines.

## Behavior to carry over deliberately

- The page default action is the list. `action=edit` or `template_edit` with an
  empty or zero ID opens the new-record form.
- Saving a template with `rrd_minimum >= rrd_maximum` in `data_templates.php`
  re-renders the form with message 43 instead of saving.
- A data template save with `data_template_id = 0` skips push-out, as the legacy
  save does; a data template with an input field set but no output field raises a
  warning per data source name.
- The delete action detaches children (`graph_template_id = 0`,
  `local_graph_template_graph_id = 0`) instead of deleting graphs or data sources.
- `aggregate_templates.php` runs `push_out_aggregates()` after a save and reports
  its failure; `tests/Fixtures/aggregate-caller-save-refusal.php` is the existing
  reference for that refusal.

Recorded for the device template slices (T1, T1b):

- The list keeps the old Class, Graph Template and Devices-in-use filters under
  their old link parameters (`class`, `graph_template`, `has_hosts`). They are a
  page-specific extension of the shared list filters, so no other administration
  list changes. Other template lists with such filters (graph, data and
  aggregate templates) reuse the same extension point in their own slices.
- Known race, deferred: `host.host_template_id` has no index, so Delete cannot
  lock out a device saved with the template by a concurrent request after the
  dependency check. The legacy page had the same gap. The fix (an index or foreign
  key) is a schema change and belongs in a separate PR, not in these slices.
- Sync Devices runs its push-out in the request, as the old page did, with a 600
  second worker timeout. The web server and PHP-FPM request limits for that route
  must be at least as long, or the answer is an unknown outcome (repeating is
  safe).

Recorded for the aggregate template slices (T2):

- Saving an aggregate template runs `push_out_aggregates()`, which resets the
  aggregate graphs' `title_format`. The graphs' own `title` and `title_cache` stay
  as they were, so no visible title is lost. Rewriting graphs that do not follow
  the template would need `aggregate_template_id > 0` with
  `template_propogation = ''`, a combination no writer produces. The behavior is
  identical on `lts/1.2`. No fix is planned; the editor slice calls
  `push_out_aggregates()` as it is and does not reimplement it.

Intentional differences are listed per slice in its own record, with the reason.
Candidates already known: GET no longer performs a confirmed removal; unknown
form fields return 422; names and descriptions are length-checked against their
column widths.

## Verification

Per slice: the characterization test on legacy code, then on the worker; the
route, form and use-case tests above; `composer run-script analyse` (PHPStan and
deptrac); the entry-point classifier and its tests; `tests/security` verifiers;
`verify_gettext_catalogs.py`; `tests/tools/check_php_style.sh origin/main`;
`tools/changelog.py check`; and the patch-coverage gate on a `sonar/` branch.
Results are recorded in the PR body with the exact head they ran against.

Performance (R8) is recorded where the e2e fixture seeds a template of that kind;
a pair that would measure two 404s is listed as unprofiled with that reason, as
for graph template inputs.

## Rollout and rollback

No schema, dependency or runtime change. Deploy PHP, routes, wiring, templates,
catalogs and the shim together. Only the Symfony routes write once a shim is in
place; a form posted to the old URL during deployment gets 409. Reverting restores
the PHP page and its forms; rows saved by either path stay valid. Application
rollback does not undo a save, push-out or delete already made.

## Follow-on batch: automation rules

`automation_graph_rules.php` (533 lines, realm 23) and `automation_tree_rules.php`
(522 lines, realm 23) share one rule-item editor. The rule lists, bulk actions and
rule settings are native already (#1534, #1535, #1456, #1458). The remaining work
is the rule item editor (add, edit, move, delete criteria and match items) and the
rule-to-graph and rule-to-tree-item editors. Plan:

- A.1 the shared item model and `Port/AutomationRuleItemEditor`, characterized
  against both pages, with a worker adapter first.
- A.2 graph rules item screens, then A.3 tree rules item screens, reusing the
  A.1 form type and template; the match preview stays on the existing legacy
  helper behind the worker.
- A.4 retirement, in the same release rule as T6.

It starts after T1 to T5 so the controller, form and worker conventions are
settled, and gets its own batch record.

## Decisions needed

- Whether the worker is acceptable as the only write path for T1 to T5 until
  retirement, or whether T1 should ship the DBAL editor directly. This plan
  assumes the worker, because it keeps one push-out implementation.
- Which release carries the shims, since the retirement PR waits one release.
