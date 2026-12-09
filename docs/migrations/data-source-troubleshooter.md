# Data Source Troubleshooter in Symfony and Twig

This main-only slice is the first part of Phase 2, Graphs and data sources, of
the [Twig completion plan](twig-completion-plan.md), batch
`graphs-datasources`. It moves `data_debug.php` into Symfony and Twig and adds
the shared pieces the other Phase 2 pages need: Security Voters for graphs,
data sources and devices, and console admission for routes that use
`#[IsGranted]`. The page becomes a forwarding shim. `graphs.php`,
`graphs_items.php`, `graphs_new.php`, `data_sources.php` and
`aggregate_graphs.php` are not part of this slice.

| Workflow | Route below `app.php` | Replaces |
| --- | --- | --- |
| List checks with filters | `GET /graphing/data-source-debug` | the default screen and its filter |
| One check | `GET /graphing/data-source-debug/{id}` | `?action=view&id=N` |
| Run or delete the selected checks | `POST /graphing/data-source-debug/actions/{run\|delete}` | `action=actions` with `drp_action` 1 or 2 |
| Rerun or repair one check | `POST /graphing/data-source-debug/actions/{rerun\|repair}` | `action=run_debug` and `action=run_repair` |
| Purge every permitted check | `POST /graphing/data-source-debug/actions/purge` | `?purge=1` |
| Run checks for the filtered list | `POST /graphing/data-source-debug/actions/run-all` | `?action=runall` |
| Legacy URLs | `/graphing/data-source-debug/legacy` | `data_debug.php` through `LegacyPageForwarder` |

## Authorization

Every route sets the route default `_native_session: console`. The
`native_session` firewall then authenticates it with the console admission that
`/session` uses (`CurrentActor`, console realm 8), and answers 401 when there is
no console account. `#[IsGranted('KADUPUL_REALM_15')]` is decided by
`RealmVoter`, so the Settings/Utilities realm gates every route, the legacy one
included, before the controller runs; a refusal is 403. The firewall's new entry
point and access denied handler give both answers as plain text with
`Cache-Control: private, no-store`.

Object authorization uses `ManagedObjectVoter`. Its subject, `ManagedObjects`,
is a validated, de-duplicated list of ids of one kind: graph, data source,
Troubleshooter data source or device. The voter grants only when every id is
permitted, through `DbalManagedObjectScope`, which applies
`ManagementGraphScope::predicate()`. That predicate is the one rule the
management lists already used (`get_allowed_management_selection()`): a graph
needs graph permission and, when it has one, its device; a data source needs its
device when it has one; a Troubleshooter check needs a device the account may
manage; a device needs device permission. `DbalGraphingManagementCatalog` now
reads the same predicate, so lists and actions cannot disagree. A selection with
one forbidden or missing id is refused whole with 403 and nothing is written.

Writes go through `AuditedPrimaryWrite` (primary collector, InnoDB tables,
audit target `data_source_debug`). Inside the transaction the store rechecks
that the console account is the same, still eligible and still holds realm 15,
then rechecks the selection's scope with locking reads before it writes. Purge
deletes every check when the account may manage every device (a direct User
Management grant, or the allow device policy without exceptions), as the legacy
Purge did, as does an install without authentication; otherwise it deletes only
checks on permitted devices.

Every state change is a POST with the `data_source_debug` Symfony CSRF token
(stateless token id, as for the other migrated forms). GET never writes.

## Repair

Apply Suggested Fixes runs `bin/legacy-data-source-repair.php` through
`LegacyWorkerRunner` with a 30 second budget, under InnoDB's default 50 second lock wait, inside the audited write (audit
action `graphing.data_source_debug.repair`): the collector, account, realm and
data source are rechecked, with the data source row locked, before the worker
starts, so a remote collector or a revoked grant never reaches the RRDfile. The
worker calls
`dsdebug_apply_repair()`, the legacy repair without its session check: it still
refuses an RRDfile outside the RRA directory, an unwritable file, a stored
command that does not name the data source's RRDfile, and a command with a line
break or NUL. The route authorizes the data source first; after the worker,
the same transaction restarts the check so the poller confirms the result, as
`run_repair` did. A worker that does not report is an unknown outcome (502),
and the check is not restarted. An RRDfile change cannot be rolled back: if the
restart or commit fails after `rrdtool tune` succeeded, the file stays changed,
the audit records a failed repair and the page answers 502.

## Outcomes

| Outcome | Status |
| --- | --- |
| No console account | 401 |
| Realm 15 or console realm 8 missing | 403 |
| A selected data source is missing or on a device the account may not manage | 403 |
| Unknown or forbidden data source on the check page | 404 |
| Malformed filters, selection or legacy request | 400 |
| Invalid form, CSRF failure or an unexpected field | 422 |
| Remote collector, or a write whose outcome is unknown (including a repair whose RRDfile change could not be followed by the restart) | 502 |
| A form posted to `data_debug.php` | 409 |
| Action done | 303 to the list or the check page |

## Intentional differences

- Opening a check page never starts a check; a data source without one shows a
  Run Check button. The legacy view started a check on GET.
- Purge and Run All are POST forms. The legacy page ran them on GET.
- Filters live in the URL instead of the session; `data_debug.php` links,
  including the base64 search the legacy filter sent, redirect to the
  equivalent list URL.
- The device filter is a select of at most 1,000 permitted devices, replacing
  the `ajax_hosts` autocomplete, which is refused (405).
- The valid data cell shows the poller's stored `valid_data` judgement instead
  of re-running `prepare_validate_result()` on every polled value.
- The status icons come from `config/icons.json` (`check-*` entries) through
  the new `icon_class()` Twig function and carry an accessible name; the inline
  colour styles are gone.
- Writes run only on the primary collector, like other migrated writes.
- Run All restarts the data sources the list's filters select, including the
  Debugging filter; the legacy button always ignored that filter.
- The profile filter accepts only a listed profile id; `profile=0`, which the
  page never offered, is refused with 400.

## Verification

- `DataSourceDebugRoutesTest` (9 tests): 401 and 403 before any read, escaping,
  forms and CSRF, filter and selection validation, whole-selection refusal,
  outcome mapping, the repair handoff, and the legacy redirects and 409.
- `DataSourceDebugDomainTest` (22 tests): filters, check states, statuses,
  report rows, selections, the scope predicate per kind, the voter, the repair
  command and the worker adapter.
- `DataSourceDebugStoreDatabaseTest` (8 tests, MariaDB 11.8 on the `cacti.sql`
  schema): scoped lists with every filter bound, start, rerun and delete with
  whole-selection refusal, Run All, scoped and unrestricted Purge, refusal on a
  changed account, a revoked realm, a disabled account and a remote collector,
  a repair that runs only after the recheck and is audited, Run All over
  repeated check rows, and the voter scope for each kind.
- `DsdebugRepairResultTest` keeps the RRA containment and stored-command cases
  for `dsdebug_apply_repair()`.
- The entry-point classifier certifies the four routes as console realm 8 plus
  `#[IsGranted]` realm 15, pinned to the firewall and `RealmVoter` sources.

Not verified locally: the repair worker against a real RRDfile, browser
interaction under the CSP, and the authorization sweep in the CI image.
