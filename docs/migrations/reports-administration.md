# Report administration in Symfony

This slice moves `reports_admin.php` (realm 21) and `reports_user.php` (realm 22) to Symfony routes under `app.php/reports/{admin|user}`. Both root scripts are now `LegacyPageForwarder` shims to `/reports/{scope}/legacy`. That route redirects bookmarked GET URLs (`action=edit`, `item_edit`, tabs) to the new routes. It refuses legacy mutating GET actions with 400 and legacy POSTs with 409.

## Scope

Moved to Symfony: the list, the Details, Items, Events and Preview tabs, the item editor, item move and delete, Send Report, and the bulk actions (send, duplicate, enable, disable, delete and take ownership). Persistence uses `DbalReportStore` on the web connection. Rendering, event times, mail delivery and the permission-filtered choice lists still run the unchanged `lib/reports.php` and `lib/html_reports.php` code. They run in the `bin/legacy-report-{admin,user}.php` workers, through `legacy-console-handoff.php` and the native session.

## Authorization

Each action begins with `ReportGate::admit()`. It requires an authenticated actor (401 otherwise), then the realm voter for realm 21 or 22 depending on scope (403 otherwise). Every report-specific read or write then passes `KADUPUL_MANAGE_REPORT`, the resource voter over `canManageReport`. On the user scope, an actor manages only their own reports. Take Ownership needs realm 21. Bulk actions keep only the reports the actor may manage and refuse with 403 when none remain. The workers recheck each report with `cacti_authorize_resource()`. Every state change is a POST with a stateless CSRF token. Responses are `private, no-store`.

## Intentional differences

- Report item ids are validated on save. Tree, branch, site, device template, device, graph template and graph must be in the actor's permission-filtered sets, as the pickers already were. The exceptions are the sentinels (-1, 0) and an unchanged stored value. Anything else gets 422 with no write. A `tree_id` query value outside the allowed trees gets 400. Legacy saved any submitted id.
- The labels of stored devices, graph templates and graphs the actor may not see show as `#id`. Legacy displayed their names.
- Report and item saves carry a revision. A save from a stale form gets 409.
- The preview is a same-origin frame with a sandboxed, script-free CSP. `SecurityHeaders` keeps that policy only for the `reporting_report_preview` route.
- A bulk selection is limited to 1000 reports.
- Send results are reported per report from the worker's actual outcome, including mail failures. As before, only a report's owner can send it now.
- A remote collector without a reachable primary answers 503 on every report route.

## Verification

- `ReportRoutesTest` (11 cases) runs the kernel, firewall and voters with the real `DbalReportStore` on SQLite. It covers 401/403/404, ownership on both scopes, take-ownership without realm 21, CSRF, invalid input, stale revisions, item id checks, send outcomes, preview headers, legacy redirects, `/cacti/` and French.
- `ReportStoreTest` and `ReportStoreNativeTest` (MariaDB 11.8, strict mode) cover revisions, item scoping, renumbering and the bulk operations.
- `ReportWorkerNativeTest` runs the unchanged workers with the real `include/global.php` and `include/auth.php` against `cacti.sql` and a real session. It uses a sendmail stand-in that keeps or refuses mail. It also covers send, preview, events, choices and checks under a deny-by-default device policy, and the realm refusal.
- `ReportCollectorTest` uses the real `InstallationConfiguration`.
- The entry-point classifier admits the twelve routes only through the pinned gate. Its fail-closed fixtures cover changed pins and a missing gate call.

## Deployment and rollback

There is no schema or dependency change. Deploy routes, services, templates, translations, workers and shims together. Rolling back restores the native pages. Data written through either path stays compatible. Reports already sent are not undone.
