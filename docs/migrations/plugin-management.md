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

Console access (realm 8) and Plugin Management (realm 101) are checked by `DbalPluginManagementAccess` before the request is read: an enabled, unlocked, non-guest account under a supported authentication method, holding realm 101 directly or through an enabled group. The entry-point classifier pins that adapter. Each worker then runs `include/auth.php` for the same session, and the handoff checks realm 101 again before `lib/plugins.php` loads, so a revocation between the two checks stops the worker before any plugin code runs.

Actions need a POST with the `extensions_plugin_action` CSRF token. A missing, forged, array or query-string token, or a cross-origin request, gets 403. The plugin directory must match `[A-Za-z0-9_]{1,64}`, the grammar `plugins.php` accepted; anything else gets 400. All of these refusals happen before the worker starts and write nothing. Responses are `private, no-store`. On an offline remote collector, `InstallationConfiguration::requireOnlinePrimaryRoute()` refuses the four routes like the other administration routes.

## Outcomes

| Outcome | Status | Page |
| --- | --- | --- |
| Done, no messages | 303 to the list | the list; after an install while the list was filtered by status, the Installed filter, as `plugins.php` did |
| Done with plugin messages | 200 | result page with each message as text |
| Install refused by a dependency or core version check | 422 | "Unable to Install Plugin: reason" |
| Directory not recorded in `plugin_config` (all but install) | 404 | "Invalid selection." |
| Integrated plugin reordered | 409 | result page |
| Worker failed after it started | 502 | "Operation outcome is unknown. Reload before retrying." |

The refused install is decided by `api_plugin_can_install()` before `api_plugin_install()` is called, so it writes nothing. Only a worker that failed after starting reports an unknown outcome, because the plugin's own code may already have run.

## Differences from legacy

- The uninstall confirmation is a page with a POST form instead of a jQuery dialog. The page has no JavaScript or inline handlers.
- Results are shown on a result page instead of being raised as session messages before a redirect. Messages raised earlier by other pages stay for the next legacy page.
- An action on a directory `plugin_config` does not hold returns 404; `plugins.php` silently returned to the list.
- Filters are still stored under `sess_plugins_*` through `validate_store_request_vars()`, and the list still runs `plugin_clean_old_plugin_info()`, as `plugins.php` did on every view.
- Plugin text and status labels come from the `plugins` Symfony translation domain (72 locale files). The 42 gettext messages only `plugins.php` used were removed from the gettext catalogs.
- `plugins.php` loaded no GitHub or other remote request path on main; this slice adds none.

## Verification

- `PluginManagementRoutesTest` runs every route through the kernel. It covers 401 and 403 before the worker, the CSRF matrix for all eight actions, invalid input, each outcome status, escaping, French locale selection, the `/cacti/app.php` subdirectory and the legacy entry.
- `DbalPluginManagementAccessTest` covers direct, group, disabled-group, disabled, locked, guest, password-expired and unsupported-method accounts.
- `PluginManagementNativeTest` loads `cacti.sql` into a random MySQL schema and runs the real workers, `include/auth.php`, the handoff and `lib/plugins.php` against fixture plugins. It checks:
  - hook order (version, install, check_config);
  - hook status through enable and disable, and hook removal on uninstall;
  - refused and failed installs with no hook calls;
  - a revoked realm stopping both workers;
  - the directory grammar.
- The database contract job in CI runs `PluginManagementNativeTest`. Under coverage, each worker child's pcov report is admitted only with the registered producer, scenario, source hashes and completion marker.

The Playwright specs `plugin-functional.spec.ts` and `csp-plugins.spec.ts` were updated for the forms but not run locally. The route profile pair for `plugins.php` is registered but not yet measured.

## Deployment and rollback

Deploy the shim, routes, services, templates, translation catalogs and workers together, then rebuild the Symfony cache. There is no schema or dependency change. Reverting restores the PHP page. Plugin state changed through either page stays in `plugin_config` and `plugin_hooks`, and a revert does not undo installs or uninstalls. LTS is unchanged.
