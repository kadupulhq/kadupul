<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# System Utilities page in Symfony

This main-only slice, the first of the `users-import` batch, retires the
`utilities.php` page body. `utilities.php` is now a `LegacyPageForwarder` shim
to `app.php/utilities/legacy`. LTS is unchanged.

| Route below `app.php` | Methods | Purpose |
| --- | --- | --- |
| `/utilities` | GET, HEAD | The System Utilities menu, with plugin entries |
| `/utilities/maintenance/{operation}` | POST | One maintenance action, Symfony form CSRF |
| `/utilities/legacy` | GET, HEAD, POST | `utilities.php` compatibility entry |

## Legacy actions

The ten diagnostic views of the
[earlier slice](system-diagnostics-batch-10.md), the login history and the SNMP
agent cache and notification lists already existed in Symfony. Old links now
redirect to them, keeping the poller and data query cache filters those views
accept. A `rows` value becomes the nearest supported page size; sorting and
remembered-filter flags are not carried.

| `action=` | Now |
| --- | --- |
| (none) | The menu, served at the legacy URL so plugin links resolve as before |
| `view_tech` with `tab` | The matching Technical Support view; an unknown tab opens the summary |
| `view_boost_status`, `view_poller_cache`, `view_snmp_cache` | Boost, poller cache and data query cache views |
| `view_user_log`, `view_snmpagent_cache`, `view_snmpagent_events` | Login history, SNMP agent objects and notifications |
| `view_logfile`, `clear_logfile`, `purge_logfile` | `clog.php`, which shows the log and confirms a purge before its own POST |
| `clear_poller_cache`, `rebuild_resource_cache`, `purge_data_source_statistics`, `rebuild_snmpagent_cache`, `clear_user_log`, `view_snmpagent_events&purge` | The menu; nothing runs |
| `ajax_hosts`, `ajax_hosts_noany` | The same device suggestions, from `get_allowed_ajax_hosts()` |
| anything else | The `utilities_action` plugin hook. An action no plugin claims gives an empty page, as `utilities.php` did |

The six maintenance actions are ported. Each runs only from a POST to
`/utilities/maintenance/{operation}` whose `utility_maintenance` form token is
valid (`platform_utility_maintenance` is a stateless token id). There is still
no confirmation step, as before. The bodies moved unchanged from `utilities.php`
into `bin/legacy-utilities-maintenance.php`, the one writer for each. It runs
through the console handoff, which resumes the session and rechecks the account
and realm 15 before anything runs. After success the request is redirected
where `utilities.php` went: the poller cache view, the menu (which shows the
resource-cache and statistics messages once), the SNMP agent objects, the login
history or the notification list. An unconfirmed outcome answers 502 and asks
the operator to check before retrying.

Any POST to the legacy route answers 409 and is never replayed. This includes a
POST to a plugin's `utilities_action`, because the handoff runs plugin hooks as
GET.

## Authorization

Every entry calls `RrdCheckAccess::authorize()` (console realm 8, realm 15 and
the account policy) before it reads input, starts a worker or writes. The
workers recheck realm 15 through `include/auth.php`; a worker denial is a 403,
not a failure. Collectors serve the routes only online with a reachable primary,
like the other converted utilities pages. A pending upgrade
redirects to the installer, as the legacy page did.

## Plugin hooks

`bin/legacy-utilities.php` runs every hook in the legacy order with the same
arguments.

- `utilities_action` receives the action and sees the request's query string,
  so a plugin page can read its own parameters. A truthy return makes its
  output the whole page, as before; otherwise its output precedes the menu.
- `utilities_array` sees and extends the global `$utilities` after the core
  entries are defined.
- `utilities_list` rows print inside the menu table after the entries.
- `utilities_tab` prints into the Technical Support tab list.
- `custom_version_info` prints rows into the summary table ahead of the version
  row, on the summary tab only.

Plugin output is trusted in-process code. It is captured, passed through
csrf-magic so its local forms carry the legacy token, and rendered unescaped. A
page with plugin output keeps the operator's legacy Content Security Policy and
a `<base>` at the installation root; the menu alone keeps the Symfony policy.
Menu entries from `utilities_array` render as escaped text. Links resolve below
the installation root, or to an `http(s)` URL; other schemes and
network-path references get no link. A plugin's POST entry gets a form with the
legacy token only when its link stays below the installation path. A POST entry
aimed at `utilities.php` itself shows its title without a form, because the
legacy route refuses every POST.

## Intentional differences

- Log viewing and purging from System Utilities now require Log Administration
  (realm 18) at `clog.php`; realm 15 alone no longer opens the log.
- Menu titles and section headers from plugins are escaped text instead of HTML.
- Clear User Log and Purge Notification Log were buttons on views that Symfony
  now serves; they are menu entries.
- The retired views' own filters, sort orders and exports are not reachable from
  System Utilities. Technical Support no longer links to the external tool
  probes and tuning recommendations of the legacy summary.
- Device suggestions answer `application/json` instead of `text/html`; the
  JSON is unchanged.
- A plugin menu entry that posted to `utilities.php` is shown as text: the POST
  would answer 409.
- A query parameter with an array value answers 400 before any plugin action
  runs.
- Session messages on the menu render as escaped text instead of through
  `displayMessages`.
- `view_tech` without a `tab` opens the summary instead of the last tab
  remembered in the session.
- Rebuild Poller Cache runs under a one-hour worker limit instead of an
  unlimited request.
- Offline and recovery collectors no longer serve System Utilities locally; the
  CLI tools (`cli/rebuild_poller_cache.php`) remain.
- A plugin page from `utilities_action` is served as HTML with no-store caching.
  Headers or redirects the hook sets are not carried, and a hook that ends the
  request itself answers 502. Its local forms still get the legacy token, but a
  POST back to `utilities.php` answers 409 (see above).
- Technical Support starts a short read-only worker on each view to collect the
  `utilities_tab` and `custom_version_info` output.

## Verification

Run locally with PHP 8.4.25, Python 3.12.12 and Node 22.22.2 before
publication; CI must confirm the published head.

- `php include/vendor/bin/phpunit -c phpunit-symfony.xml`: 7,739 tests,
  654 skipped. The seven failures need build outputs absent from the local
  worktree: compiled assets (`CompiledLegacyAssetsTest`,
  `PermissionDeniedPresentationTest`) and the `tests/vendor` coverage library
  (`NativeCoverageCompositionTest`).
- Focused: `UtilitiesRoutesTest`, `LegacyUtilityAdaptersTest`,
  `UtilityFragmentsTest`, `SystemDiagnosticsRoutesTest`, `ConsoleMenuTest`,
  `AdministrationListRoutesTest` and `GettextMoLoaderParityTest` pass.
- `python tests/Symfony/utilities_http.py`: 59 checks against Apache and
  MariaDB 10.11. They include every maintenance action, the legacy links and
  all five plugin hooks through the real worker with the `utilities_parity`
  fixture plugin.
- `python3 tests/security/entry_point_authorization.py` covers 772 entries;
  `test_entry_point_classifier.py` checks 1,156 fixtures, which fail closed.
  The sink, hotspot, global-statement, legacy-page and gettext checks pass.
- PHPStan and deptrac (`--fail-on-uncovered`) report no errors.

Pest, Playwright and the other database engines were not run locally.

## Deployment and rollback

Deploy routes, templates, workers, translations and gettext catalogs together,
then clear the Symfony cache. There is no schema change. Reverting the commit
restores the legacy page.
