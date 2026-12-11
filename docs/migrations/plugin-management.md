# Plugin Management in Twig

This main-only slice moves the Plugin Management page (`plugins.php`) to Symfony controllers and Twig. It covers the list and every plugin action. Installing, enabling, disabling, uninstalling and ordering still run through `lib/plugins.php`, inside the authenticated legacy worker, so plugin hooks fire with the same names, arguments and order. Plugins remain trusted code in the same PHP process; the worker does not isolate them.

| Screen or action | Route below `app.php` | Methods | Legacy `plugins.php` mode |
| --- | --- | --- | --- |
| List with filters | `/plugins` | GET, HEAD | no mode, `check` |
| Uninstall confirmation | `/plugins/uninstall?plugin=` | GET, HEAD | jQuery dialog before `uninstall` |
| Install, Uninstall, Enable, Disable | `/plugins/{action}` | POST | `install`, `uninstall`, `enable`, `disable` |
| Order before or after | `/plugins/moveup`, `/plugins/movedown` | POST | `moveup`, `movedown` |
| Collector enable or disable | `/plugins/remote_enable`, `/plugins/remote_disable` | POST | `remote_enable`, `remote_disable` |
| Old URLs and bookmarks | `/plugins/legacy` | GET, HEAD, POST | every mode |

`plugins.php` is a `LegacyPageForwarder` shim to `/plugins/legacy`. That route redirects list URLs to `/plugins` with their filters, redirects `mode=uninstall` to the confirmation page, answers 405 to any other plugin change sent by GET (including `installold` and `uninstallold`), as `plugins.php` did, and answers 409 to a POST of the old form. Parameters `plugins.php` never read, such as `?plugin=thold`, are dropped there; the native list refuses them with 400.

## Authorization and request handling

`SecurityPluginManagementAccess` asks `RealmVoter` for Console Access (realm 8) and Plugin Management (realm 101) before the request is read. The four routes are in `NativeSessionRoutes`, so the native session firewall supplies the voter's token; that one-line route list is the only shared authentication change. The entry-point classifier pins the adapter, the voter and the route list. Each worker then runs `include/auth.php` for the same session, and the handoff checks realm 101 again before `lib/plugins.php` loads. Both workers opt in to the typed realm denial in [browser-worker-denials.md](browser-worker-denials.md), so a realm revoked between the two checks returns 403 before any plugin code runs.

Actions need a POST with the `extensions_plugin_action` CSRF token. A missing, forged, array or query-string token, or a cross-origin request, gets 403. The plugin directory must match `[A-Za-z0-9_]{1,64}`, the grammar `plugins.php` accepted; anything else gets 400. All of these refusals happen before the worker starts and write nothing. Responses are `private, no-store`. On an offline remote collector, `InstallationConfiguration::requireOnlinePrimaryRoute()` refuses the four routes like the other administration routes.

## Outcomes

| Outcome | Status | Page |
| --- | --- | --- |
| Done, no messages | 303 to the list | the list; after an install while the list was filtered by status, the Installed filter, as `plugins.php` did |
| Done with informational plugin messages | 200 | result page with each message as text |
| Install refused by a dependency or core version check | 422 | "Unable to Install Plugin: reason" |
| `api_plugin_install()` returned false, or an error message was raised | 422 | result page with the messages, or "Plugin Error" |
| Directory not recorded in `plugin_config` (all but install) | 404 | "Invalid selection." |
| Integrated plugin reordered | 409 | result page |
| Collector enable or disable on the main poller | 409 | "Collector plugin status can only change on a Remote Data Collector."; nothing is written |
| Installation needs an upgrade | 302 | the installer, as `ConsoleHomeExceptionSubscriber` redirects |
| Native session no longer matches the admitted actor | 401 | "Access denied."; no worker started |
| Realm revoked after admission | 403 | "Access denied."; no plugin code ran |
| Worker request too large | 400 | "Invalid selection."; no worker started |
| Worker could not start (PHP binary, worker, version or configuration missing) | 503 | "The form was not submitted. Reload before retrying." |
| Worker failed after it started, including a plugin that throws or calls `exit` | 502 | "Operation outcome is unknown. Reload before retrying." |

The list uses the same mapping, except that 503 and 502 both say "Unable to load this list. Reload before retrying." The refused install is decided by `api_plugin_can_install()` before `api_plugin_install()` is called, so it writes nothing. A failed install may have written: `api_plugin_install()` records the plugin before it looks for the install function. Only a worker that failed after starting reports an unknown outcome, because the plugin's own code may already have run.

## Differences from legacy

- The uninstall confirmation is a page with a POST form instead of a jQuery dialog. The page has no JavaScript or inline handlers.
- Results are shown on a result page instead of being raised as session messages before a redirect. Messages raised earlier by other pages stay for the next legacy page.
- An action on a directory `plugin_config` does not hold returns 404; `plugins.php` silently returned to the list.
- Filters are still stored under `sess_plugins_*` through `validate_store_request_vars()`, and a GET of the list still runs `plugin_clean_old_plugin_info()`, as `plugins.php` did on every view. A HEAD request checks access and filters, then answers without starting the worker, so it stores and cleans nothing.
- Access requires Console Access (realm 8) as well as realm 101. `include/auth.php` checked only realm 101 for `plugins.php`; the other console features already require realm 8. This is intentional.
- A failed install answers 422 instead of returning to the list, and a collector enable or disable on the main poller answers 409 instead of a silent redirect.
- `remote_enable` and `remote_disable` write only the collector's own `plugin_config`, with no propagation, as `plugins.php` did. The list never offers that control: `plugins.php` tested a misspelled `capabilities` field, so its condition was never true, and the Twig list keeps that behavior.
- Plugin text and status labels come from the `plugins` Symfony translation domain (72 locale files). The 42 gettext messages only `plugins.php` used were removed from the gettext catalogs.
- `plugins.php` loaded no GitHub or other remote request path on main; this slice adds none.

## Verification

- `PluginManagementRoutesTest` runs every route through the kernel. It covers 401 and 403 before the worker, the CSRF matrix for all eight actions, invalid input, each outcome status, escaping, French locale selection, the `/cacti/app.php` subdirectory and the legacy entry.
- The route test uses the real `SecurityPluginManagementAccess` and `RealmVoter` with stored realm grants replaced. Realm 101 without realm 8, realm 8 without 101, and no realms each get 403 before the worker.
- The route test maps each worker failure type: upgrade 302, session mismatch 401, denial 403, too large 400, not started 503, and only a started worker's failure 502. HEAD on the list starts no worker.
- `PluginManagementNativeTest` loads `cacti.sql` into a random MySQL schema and runs the real workers, `include/auth.php`, the handoff and `lib/plugins.php` against fixture plugins. It checks:
  - hook order (version, install, check_config);
  - hook status through enable and disable, and hook removal on uninstall;
  - refused installs with no hook calls, and a failed install reported as failed;
  - a revoked realm returning the typed denial from both workers;
  - load order in `plugin_config` and the list through install, `moveup` and `movedown`, which replaces the removed `plugins_load_temp_table` cases;
  - an install function that throws, or calls `exit`, leaving no successful result;
  - the directory grammar.
- The database contract job in CI runs `PluginManagementNativeTest`. Under coverage, each worker child's pcov report is admitted only with the registered producer, scenario, source hashes and completion marker.

The Playwright specs `plugin-functional.spec.ts` and `csp-plugins.spec.ts` were updated for the forms but not run locally. The route profile pair for `plugins.php` is registered but not yet measured.

## Deployment and rollback

Deploy the shim, routes, services, templates, translation catalogs and workers together, then rebuild the Symfony cache. There is no schema or dependency change. Reverting restores the PHP page. Plugin state changed through either page stays in `plugin_config` and `plugin_hooks`, and a revert does not undo installs or uninstalls. LTS is unchanged.
