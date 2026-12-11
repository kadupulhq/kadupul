# Report administration in Symfony

This slice moves `reports_admin.php` (realm 21) and `reports_user.php` (realm 22) to Symfony routes under `app.php/reports/{admin|user}`. Both root scripts are now `LegacyPageForwarder` shims to `/reports/{scope}/legacy`. That route redirects bookmarked GET URLs (`action=edit`, `item_edit`, tabs) to the new routes. It refuses legacy mutating GET actions with 400 and legacy POSTs with 409.

## Scope

Moved to Symfony: the list, the Details, Items, Events and Preview tabs, the item editor, item move and delete, Send Report, and the bulk actions (send, duplicate, enable, disable, delete and take ownership). Persistence uses `DbalReportStore` on the web connection. Rendering, event times, mail delivery and the permission-filtered choice lists still run the unchanged `lib/reports.php` and `lib/html_reports.php` code. They run in the `bin/legacy-report-{admin,user}.php` workers, through `legacy-console-handoff.php` and the native session. Like the console home worker, they define `CACTI_LINK_SYNC_PERMISSIONS`. After an administrator changes an account, `include/auth.php` then refreshes the cached grants instead of asking the browser to reload, which a worker cannot do.

## Authorization

Each action begins with `ReportGate::admit()`. It requires an authenticated actor (401 otherwise), then the realm voter for realm 21 or 22 depending on scope (403 otherwise). Every report-specific read or write then passes `KADUPUL_MANAGE_REPORT`, the resource voter over `canManageReport`. On the user scope, an actor manages only their own reports. Take Ownership needs realm 21. Bulk actions keep only the reports the actor may manage and refuse with 403 when none remain. The workers recheck each report with `cacti_authorize_resource()`. Every state change is a POST with a stateless CSRF token. Responses are `private, no-store`.

## Intentional differences

- Report item ids are validated on save. Tree, branch, site, device template, device, graph template and graph must be in the actor's permission-filtered sets, as the pickers already were. The exceptions are the sentinels (-1, 0) and an unchanged stored value. Anything else gets 422 with no write. A branch is always checked against the tree it is saved with, and a new tree re-checks the kept branch. A `tree_id` query value outside the allowed trees gets 400. Legacy saved any submitted id.
- Stored trees, branches, devices, graph templates and graphs the actor may not see show as `#id`, in the item editor and on the Items tab. Legacy displayed their names. Sites and device templates are not permission-controlled and keep their names.
- Report and item saves carry a revision. A save from a stale form gets 409.
- The preview is a same-origin frame with a sandboxed, script-free CSP. `SecurityHeaders` keeps that policy only for the `reporting_report_preview` route.
- A bulk selection is limited to 1000 reports. Its ownership is decided once for the actor's own reports and once for everyone else's, so the realm queries do not grow with the selection.
- To and BCC accept up to the TEXT column size (65,535 bytes). Legacy's 255-character limit was only a browser `maxlength`. Subject, From Name and From Email reject line breaks. The 99-character report name limit is the legacy form's.
- A duplicate whose generated name exceeds the 100-character `reports.name` column gets a form error (422) and nothing is copied. Legacy failed in strict mode.
- As in `include/auth.php`, the Console admin realm (1) does not open the admin page without realm 21. It does manage any report on the user page, as `cacti_authorize_is_admin()` did.
- Send results are reported per report from the worker's actual outcome, including mail failures. As before, only a report's owner can send it now.
- A remote collector without a reachable primary answers 503 on every report route.
- The branch choices for no particular tree list every allowed tree's branches. Under per-device permissions `get_allowed_branches('')` built invalid SQL, so the runtime passes `gt.id > 0`, which also leaves out disabled trees.
- The Events tab's table names its column (Next Timestamp for Sending Mail Report).

## Verification

- `ReportRoutesTest` (23 cases) runs the kernel, firewall and voters with the real `DbalReportStore` on SQLite. It covers 401/403/404, ownership on both scopes, take-ownership without realm 21, CSRF, invalid input, stale revisions, item id and branch checks, Items-tab masking, field and duplicate-name limits, the bulk ownership budget, send outcomes, preview headers, legacy redirects, `/cacti/`, French, an item save through the real engine under the worker method contract, and on both scopes the native controllers' rules: no mutation on GET, and each mutation returns to its own page. An unavailable worker or setting answers 502, a failed write (an SQLite trigger) 502 with nothing kept, and a report or item deleted after the request loaded it 404.
- `ReportStoreTest` and `ReportStoreNativeTest` (MariaDB 11.8, strict mode) cover revisions, item scoping, renumbering and the bulk operations. `ReportStoreConfirmationTest` rolls back a write whose new id the driver does not confirm. `ReportSettingsTest` and `ReportMailtimeTest` cover the settings defaults, format files and the next-send rule, and `LegacyReportEngineTest` refuses worker answers outside each operation's shape.
- `ReportWorkerNativeTest` runs the unchanged workers with the real `include/global.php` and `include/auth.php` against `cacti.sql` and a real session. It uses a sendmail stand-in that keeps or refuses mail. It also covers send, preview, events, choices, checks and Items-tab masking under a deny-by-default device policy, the realm refusal, a command outside the runtime contract, the option lists, and a session whose permissions an administrator changed. While PHPUnit collects coverage, each worker runs under `tests/Fixtures/report-worker-coverage.php` and its coverage is imported only with the producer, scenario and source hashes registered in `ReportWorkerCoverageRegistration`.
- `ReportCollectorTest` uses the real `InstallationConfiguration`.
- The Symfony HTTP harness step `reports` (`tests/Symfony/report_scenarios.py`) follows native bookmarks through both root shims, then drives `public/js/reports.js` in Chromium under the served CSP, with file and database sessions, through `app.php` and `public/index.php`. It covers the format toggle, the item type fields, the device picker, the tree reload and an item save. `report_browser_probe.cjs` publishes that browser coverage to the Sonar merger, which requires all four scenarios.
- The entry-point classifier admits the twelve routes only through the pinned gate. Its fail-closed fixtures cover changed pins and a missing gate call.

## Deployment and rollback

There is no schema or dependency change. Deploy routes, services, templates, translations, workers and shims together. Rolling back restores the native pages. Data written through either path stays compatible. Reports already sent are not undone.
