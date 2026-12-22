<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Automation rules

The main branch migration covers both rule families under realm 23. The
[local implementation](#local-implementation) records the current worktree.
The tables and sequence below describe the original migration plan. Release
acceptance, installed browser tests and collector checks remain pending.
LTS is unchanged.

## Starting point before the migration

This section records the state the batch started from. Slices A.1 to A.5 have since
moved every row marked **legacy**: `automation_graph_rules.php` and
`automation_tree_rules.php` only forward to the Symfony routes.

| Concern | Graph rules | Tree rules |
| --- | --- | --- |
| List, bulk delete, duplicate, enable, disable | native (#1534) | native (#1535) |
| Rule settings (create, edit) | native (#1456) | native (#1458) |
| Old settings and bulk forms | answer 409, no write | answer 409, no write |
| Device or Object Selection Criteria (`automation_match_rule_items`) | add, edit, move, remove: **legacy** | add, edit, move, remove: **legacy** |
| Graph or Tree Creation Criteria (`automation_graph_rule_items`, `automation_tree_rule_items`) | add, edit, move, remove: **legacy** | add, edit, move, remove: **legacy** |
| Rule detail page (settings summary, both criteria tables, preview toggles) | **legacy** | **legacy** |
| Previews: matching devices, matching graphs, graphs to create, eligible objects, created trees | **legacy** | **legacy** |
| Single rule removal (`action=remove`) | **legacy** (list bulk delete is native) | **legacy** |

Rule settings screens linked to the legacy detail page ("Device Selection and
Graph Creation Criteria"). That link is the join this batch replaced. The read-only
relationship lists of the criteria (`RelationshipScreen::GraphDeviceCriteria` and its
siblings, served by `DbalAutomationRelationships`) already exist; they are sortable
listings without edit, move or removal and are left as they are. The new criteria page
is the editor and lists the items in `sequence` order, which is what the matching
helpers evaluate.

## Findings that shape the plan

- **The criteria writes are plain rows.** Item save is `sql_save()` into one of three
  tables, move is a swap of two `sequence` values, removal is one `DELETE`. None of
  them calls `push_out_*`, a plugin hook or `api_*`; no other row, poller cache entry
  or device changes. The page's only hook-like entry points are the console layout
  (`top_header`, `bottom_footer`), which the Twig base template already replaces for
  every migrated screen. The characterization test records zero hook calls for every
  writer. Applying rules to devices happens elsewhere (`automation_execute_*` in
  `lib/api_automation.php`, called from device creation and `poller_automation.php`);
  the pages only read to preview it.
- **So the write path is DBAL, not a worker.** The template editors batch needs
  `bin/legacy-*.php` workers because its writes must reach `lib/template.php`
  push-out. These do not, and the same module already writes the rule settings, SNMP
  option entries and network rows through audited DBAL stores
  (`DbalGraphRuleStore`, `DbalSnmpOptionStore`) behind `AuditedPrimaryWrite`. The new
  store follows that precedent: one primary-database transaction, actor and realm
  recheck under locks, rule row locked first, revision compare, audit event per write.
  Whether the worker is nevertheless required for these writes is listed under
  "Decisions needed".
- **The previews are shared with the poller.** `get_matching_hosts()`,
  `get_matching_graphs()`, `display_new_graphs()` and friends build their SQL with
  `build_rule_item_filter()`, `build_data_query_sql()` and the data query XML. The
  poller path uses the same functions when it creates graphs and trees, so a
  second implementation in DBAL would let the preview and the real run disagree. The
  previews therefore stay on the `lib/` helpers behind a read-only worker (A.4), which
  returns data, not HTML.
- **Legacy accepts more than it offers.** A Graph Creation item whose field is not in the
  data query is stored when its name needs no quoting (the SQL-injection guard only
  fires when quoting would change the name), and item removal deletes by item ID
  without checking the rule or kind in the request. The characterization test pins
  both. The new editors refuse unoffered values and scope every write to the rule and
  kind in the URL; see "Intentional differences".

## One shared editor

The four criteria kinds are two shapes of one thing, so the editor exists once:

| Kind | Table | Distinguisher | Shape |
| --- | --- | --- | --- |
| Device Selection (graph rule) | `automation_match_rule_items` | `rule_type = 1` | operation, field, operator, pattern |
| Graph Creation | `automation_graph_rule_items` | none | operation, field, operator, pattern |
| Object Selection (tree rule) | `automation_match_rule_items` | `rule_type = 3` | operation, field, operator, pattern |
| Tree Creation | `automation_tree_rule_items` | none | field, sort type, propagate, search and replace pattern |

- `Automation\Domain\RuleCriteriaKind` names the four kinds with their table, scope
  column and rule table, so no controller or store switches on table names.
- `Automation\Application\Port\RuleCriteriaStore` has `criteria(kind, ruleId)`,
  `find`, `save`, `move` and `delete`, all keyed by kind and rule. One
  `DbalRuleCriteriaStore` implements every kind; it is written and tested for all four
  in A.1 so A.2 and A.3 add only controllers, choices and the tree creation form.
- One Symfony form type for the match and graph shapes (the three tables with the
  same columns) and one for tree creation; one Twig template for the criteria
  table (both pages) and one for the item form.
- Field choices come from the same sources as `global_item_edit()`: the `host_template`
  and `host` columns for match items; additionally the `graph_templates` columns and
  `gtg.title` and `gtg.title_cache` for a tree rule whose leaf type is Graph; and the
  data query's input fields (read from its XML file by `get_data_query_array()`) for Graph
  Creation. They are read once per request by a `RuleFieldChoices` port; the value a
  stored item already holds is always offered so an old item can be edited.
  (`host_snmp_cache` only feeds the legacy save guard, never the choices.)

## Slices

One PR each, from fresh `origin/main`, opened one at a time.

| Slice | Content | Depends on |
| --- | --- | --- |
| A.0 (this PR) | This plan and the legacy characterization test (`AutomationRuleWriterDatabaseTest`) | none |
| A.1 | `RuleCriteriaKind`, `RuleCriteriaStore` and its DBAL implementation for all four kinds, `RuleFieldChoices` for the column-based kinds. Graph rule criteria page `/automation/graph-rules/{id}/criteria` listing both tables in sequence order; native Device Selection item create, edit, move and delete. Graph Creation rows keep their legacy links until A.2. The settings screen links to the new page. | A.0 |
| A.2 | Graph Creation criteria: the data query field choices (a read-only worker around `get_data_query_array()`, because the XML loader is legacy state) and the native item screens, reusing the A.1 store, form and templates | A.1 |
| A.3 | Tree rule criteria page, Object Selection and Tree Creation item screens, using the A.1 store and templates; the tree creation form | A.1 |
| A.4 | Previews: `bin/legacy-automation-preview.php` (read-only, exits 0 only on a confirmed answer, 60 second budget, echoes actor, rule and nonce), an `AutomationRulePreview` port, the matching devices, matching graphs, graphs to create, eligible objects and created trees panels as Twig, filters and paging validated at the controller | A.2, A.3 |
| A.5 | Both root scripts become `LegacyPageForwarder::run()` shims to `/automation/graph-rules/legacy` and `/automation/tree-rules/legacy`; old item saves, moves, removals and the single rule removal answer 409 or redirect; baselines regenerated | A.4 |
| A.6 | Retirement: delete the legacy page bodies and `display_*_rule_items()` and `global_item_edit()` once their callers are gone, one release after A.5 ships | A.5 and a release |

A.1 to A.4 do not touch the root scripts, so the legacy pages work until A.5 and a
partial migration never leaves an action with no home. A.5 is not earlier because the
detail page's previews must have a native replacement before a shim can send the old
URL anywhere.

## Routes

All routes sit below `app.php`, require the console realm and realm 23 through
`AutomationTemplateAccess`, and answer `Cache-Control: private, no-store`. IDs use
`[1-9][0-9]{0,9}`. The kind segment is `device` or `graph` for graph rules and `object` or
`tree` for tree rules.

| Route | Methods | Slice |
| --- | --- | --- |
| `/automation/graph-rules/{id}/criteria` | GET, HEAD | A.1 |
| `/automation/graph-rules/{id}/criteria/device/new` | GET, HEAD, POST | A.1 |
| `/automation/graph-rules/{id}/criteria/device/{item}/edit` | GET, HEAD, POST | A.1 |
| `/automation/graph-rules/{id}/criteria/device/{item}/move/{direction}` | POST | A.1 |
| `/automation/graph-rules/{id}/criteria/device/{item}/delete` | GET (confirmation), POST | A.1 |
| the same with `graph` in place of `device` | | A.2 |
| the same under `/automation/tree-rules/{id}/criteria` with `object` and `tree` | | A.3 |
| `/automation/graph-rules/{id}/preview/{panel}`, `/automation/tree-rules/{id}/preview/{panel}` | GET, HEAD | A.4 |
| `/automation/graph-rules/legacy`, `/automation/tree-rules/legacy` | GET, HEAD, POST | A.5 |

GET never writes. Delete and move are POST with a Symfony CSRF token and the revision
the page showed.

## Authorization and integrity

- Every controller checks the console actor, then realm 23 (`authorize()`), before any
  lookup, and answers 401 or 403 with no rule data.
- The store repeats the actor and realm check inside the write transaction through
  `AuditedPrimaryWrite`, locks the rule row first and then the item rows in ID order,
  and refuses a stale revision (409) or a missing rule or item (404). A failure whose
  outcome is not confirmed answers 502 and says so.
- Input is a Symfony form with the legacy field names. Unknown fields, array values
  where a scalar belongs, a field the page did not offer, an operator or operation
  outside the shipped arrays, and a sequence outside `smallint unsigned` answer 422
  before any write. Patterns are length-checked against `varchar(255)`.
- Every write is audited with actor, action, rule, kind and item.
- Concurrency: moves lock the whole kind-and-rule group so two moves cannot both read the
  same neighbour; a save and a delete of one item serialize on the item row.

## Intentional differences

Each is listed in the slice record that introduces it.

- A field that is not offered is refused (422). Legacy stored a plain unknown name on a
  Graph Creation item (its guard only fires when quoting would change the name), stored
  a match item field with stray characters (`h.hostname'` passes because the guard
  strips them first), and refused `gtg.title` on a graph-leaf Tree Rule although the
  form offers it. A stored value that is no longer offered stays selectable on an
  existing item, as `global_item_edit()` does with its "Unknown" entry.
- Saves, removals and moves are scoped to the rule and kind in the URL; an item of another
  rule or kind is 404. Legacy deleted by item ID alone, swapped sequences across rules
  when the URL named another rule, and a save with another rule's item ID moved the row.
- The sequence number is not a field. The legacy form shows it read-only and posts it
  back; a new item takes `MAX(sequence) + 1` of its group (`get_sequence()`), an edited
  item keeps its sequence, and only a move changes it.
- Remove and move need POST, CSRF and a revision; the old GET-free `cactiPostAction`
  links are replaced, and an old post answers 409.
- The single rule removal confirmation (`action=remove`) is dropped: the list's bulk
  delete is the supported path.

## Hooks

The legacy pages and the functions they call fire no plugin hook (characterized: no
recorder call from any writer). Plugins that add rule fields do it through the shipped
arrays, which `RuleFieldChoices` reads from the same place as `global_item_edit()`.
The previews run in the legacy process in A.4, so any hook the matching helpers or the
data query XML loader call keep firing exactly as in the legacy page.

## Verification

Per slice: the characterization test on the legacy code (A.0) and then the same
scenarios on the store; route tests for success, 400 and 422 before write, 401, 403, 404,
409 on a stale revision, 502 on an unconfirmed write, 503 with the four-entry offline
menu on a Data Collector in offline mode, `url_path=/cacti/`, French through
`user_auth.lang`, and a query budget on the criteria page at the maximum item count;
use-case tests per branch; `composer run-script analyse`; the entry-point classifier and
its tests; the sink, route-authorization and global-statement baselines from their
generators; `verify_gettext_catalogs.py`; `tests/tools/check_php_style.sh origin/main`;
`tools/changelog.py check`. Results are recorded in the PR body with the exact head.

Performance: the criteria page reads the rule and its two item lists with three
queries independent of the item count; the preview worker is profiled against the legacy
page on the e2e fixture in A.4 (R8).

## Rollout and rollback

Drain requests and finish active rule operations before switching the web
entry points, workers, Twig templates and catalogs together. Rebuild the
Symfony cache. The old page URLs forward read requests. Legacy form
submissions return 409 and must be reopened. The DBAL criteria store is the
only active criteria writer for these pages. It checks the displayed revision
and the parent rule under lock. No schema migration is needed.

To roll back, drain in-flight requests and restore the previous application
and worker release together. Rebuild caches and reload open forms. Successful
saves, moves and deletions remain in the database.

## Local implementation

Both rule families have native criterion forms, matching previews, and legacy
bookmark forwarding. The preview worker uses the logged-in browser session,
rechecks realm 23, and returns typed rows. The preview adapter verifies the actor,
rule, panel and per-request nonce before rendering them. Graph previews expose
the selected query's input and bidirectional XML fields and distinguish existing
graphs. Tree header previews show the result of the poller's replacement helper
for a criterion belonging to the selected rule. Filtering and paging use GET
parameters, so each preview URL can be bookmarked independently.

The historical writer matrix reads its pre-migration functions from test
fixtures. The MariaDB store and kernel route suites exercise the active code.
