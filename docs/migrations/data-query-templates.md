# Data query actions and graph template associations in Symfony and Twig

This main-only slice is the first part of Phase 1, Templates, of the
[Twig completion plan](twig-completion-plan.md). It moves the rest of
`data_queries.php` into Symfony and Twig: the bulk Delete and Duplicate actions,
the Associated Graph Templates page, the association editor with its data source
mappings, and the graph and data source suggested values. The list and the
settings editor were already native. The page becomes a forwarding shim. The
other Phase 1 pages (`graph_templates.php`, `graph_templates_items.php`,
`data_templates.php`, `host_templates.php` and `aggregate_templates.php`) are not
part of this slice.

| Workflow | Route below `app.php` | Feature realm | Replaces |
| --- | --- | --- | --- |
| Delete or duplicate selected data queries | `/data-collection/queries/actions/{delete\|duplicate}` | 13 | `action=actions` with `drp_action` 1 or 2 |
| Associated graph templates and XML file status | `/data-collection/queries/{id}/graphs` | 13 | `?action=edit&id=N` |
| Create an association | `/data-collection/queries/{id}/graphs/new` | 13 | `?action=item_edit&snmp_query_id=N` and `action=save` |
| Edit an association and its mappings | `/data-collection/queries/{id}/graphs/{graphId}/edit` | 13 | `?action=item_edit&id=G` and `action=save` |
| Delete an association | `/data-collection/queries/{id}/graphs/{graphId}/delete` | 13 | `item_remove_confirm` and `item_remove` |
| Add a suggested value | `/data-collection/queries/{id}/graphs/{graphId}/suggestions/{graph\|data}/{template}/new` | 13 | `action=save` with `svg_*` or `svds_*` fields |
| Move or delete a suggested value | `/data-collection/queries/{id}/graphs/{graphId}/suggestions/{graph\|data}/{valueId}/{up\|down\|delete}` | 13 | `item_moveup_gsv`, `item_movedown_gsv`, `item_remove_gsv` and the `dssv` forms |
| Legacy URLs | `/data-collection/queries/legacy` | 13 | `data_queries.php` through `LegacyPageForwarder` |

Graphing owns the workflow, through the `DataQueryTemplateStore` port and its
DBAL adapter. `DataQueryTemplateAccess` authenticates the console account and
checks console realm 8 and the Data Queries realm (13) through `DbalRealmPolicy`
before any data query, association or value is read. Every route, including the
legacy route, starts with that check, which the entry-point classifier
certifies. Writes go through `AuditedPrimaryWrite`: they need the primary
collector and InnoDB tables, recheck the account and both realms with locking
reads inside the transaction, and record one audit event per attempt, with the
outcome, under target `data_query`.

Every state change is a POST with a Symfony CSRF token. GET never writes. Bulk
actions take at most 100 IDs in the `[1-9][0-9]{0,7}` grammar and carry a
revision per data query; a query that changed since the confirmation page was
rendered refuses the whole selection with 409, and nothing is written. The
association form carries its revision as well. The output columns of the XML
file come from `bin/legacy-data-query-fields.php`, which runs the unchanged
`get_data_query_array()` in a worker started with the `path_php_binary`
interpreter, since `PHP_BINARY` names the web server in a request. That function owns the `<path_cacti>`
substitution and the `resource/` containment, so a path it refuses reads as a
missing file and the editor offers no columns. The settings editor and its
worker are unchanged.

| Outcome | Status |
| --- | --- |
| No console account | 401 |
| Realm 13 or console realm 8 missing, or the account is disabled, locked, a guest or must change its password | 403 |
| Unknown data query, association or value | 404 |
| Malformed selection or legacy request; a value move or delete without its token | 400 |
| Invalid form, CSRF failure or an unexpected field | 422 |
| Stale revision, a selection that no longer exists, a query or association in use by graphs, or an XML file that cannot be read when columns are needed | 409 |
| A write whose outcome is unknown | 502 |
| Bulk action done | 303 to the data query list |
| Association saved | 303 to its editor |

Responses use `Cache-Control: private, no-store`. Strings use the `data_query`
Symfony domain in all 71 shipped locales; the new messages reuse the legacy
`.po` translation of the same English text where one existed. Stored names,
field names and suggested values are autoescaped and not translated. The pages
have no inline scripts or event handlers. `layout.js` opens `data_queries.php`
and the `/data-collection/queries` routes as full documents rather than legacy
AJAX fragments. `data_queries.php` had no plugin hooks.

## Behaviour differences

- Deleting a data query that a graph uses is refused on the server, for the
  whole selection. Legacy only disabled the list checkbox. The checkbox is now
  enabled, so a used query can still be duplicated.
- A data query is also refused when a graph references one of its
  associations, and an association when any graph references it, whatever
  graph template that graph has. These checks take share locks, so a graph
  being created at the same time waits for the delete.
- Deleting a data query also removes the suggested values of its associations,
  which `data_query_remove()` left behind.
- Duplicating a data query also updates `poller_replicate_snmp_query_crc`, so
  remote collectors pick up the copy at their next sync.
- An association that graphs use cannot be deleted or moved to another graph
  template; either answers 409. Legacy only disabled the delete marker. Its
  name and mappings can still be saved.
- Opening the editor no longer renumbers suggested values. A move renumbers the
  values of that field from 1.
- An empty suggested value or field name answers 422 with the form error.
  Legacy redirected back with the same message.
- The XML status line checks the file through `get_data_query_array()`, so it
  matches what the loader will read.
- `data_queries.php?action=edit&id=N` opens the associations page;
  `?action=edit` without an ID opens the settings editor for a new query, as
  before. A form posted to `data_queries.php` answers 409 and writes nothing.

## Verification

- `DataQueryTemplateStoreTest` (10 cases, 76 assertions, SQLite) covers delete
  with every child table, refusal of used and missing queries, stale revisions,
  duplicate with children and name formats, association create, retarget and
  in-use refusal, mapping replacement, suggested value add, move and delete,
  revoked access, and the audit records.
- `DataQueryTemplateRoutesTest` (10 cases) boots the kernel. It covers 401 and
  403 before any read, selection validation, escaping, CSRF and extra-field
  refusal, outcome mapping, association save and delete, suggested values, the
  legacy redirects and the 400, 405 and 409 legacy answers.
- `LegacyDataQueryXmlFieldsTest` (4 cases) checks the worker handoff, the interpreter choice and the container wiring.
  `DataQueryFieldsWorkerNativeTest` (3 cases, MariaDB) runs the real worker with
  the `include/global.php` bootstrap for found, missing and outside-`resource`
  paths and malformed commands, and runs in the database contracts job.
- `data_query_template_scenarios.py` runs in the installed-app session bridge:
  anonymous and withdrawn-realm refusals, legacy forwarding and the replayed
  legacy form, duplicate with and without CSRF, an association save that keeps
  its mappings, a stale form, suggested values, and deleting the copy with
  every child row while the source stays unchanged.
- `AdministrationListRoutesTest`, `DataQueryRoutesTest`, `LegacyPageForwarderTest`,
  `sites-navigation.test.mjs` and `TranslationCatalogTest` cover the list, the
  shim, navigation and the catalogs.

The Pest tests and golden forms for the retired page body were removed with it.
`DataQueryXmlPathTest` keeps its template-import and path-containment cases.

## Deployment and rollback

Deploy the PHP, the worker, routes, Twig templates, translation catalogs,
gettext catalogs and `layout.js` together. There is no schema, runtime or
dependency change. Only the Symfony routes write these rows; the shim forwards
every request, and a form posted to the old page during deployment gets 409.

Reverting restores the PHP page. Rows written through either path use the same
tables. Application rollback does not undo a delete or duplicate already made.
LTS is unchanged.

## Final diff review

An independent review compared the routes with the legacy page and
`lib/data_query.php`. It found that saving an association required every data
source of each data template to be mapped, while `api_data_query_errors()`
required only the sources the graph template draws; the store now uses the
legacy rule and a regression saves a template with an unused source. It found
that the association in-use check read without a lock; deletion and retargeting
now take a share lock on the referencing graphs, and deleting a data query also
checks graphs that reference its associations. Regressions for both fail against
the previous store. The installed-app scenario then found that the XML column
worker started `PHP_BINARY`, which is the web server under Apache; it now uses
the configured interpreter, and a test checks the container wiring. An existing
association whose graph template no longer qualifies still cannot be saved
unchanged, which matches the legacy form, whose drop-down applied the same
filter.
