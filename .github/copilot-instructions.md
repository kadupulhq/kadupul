Copilot instructions for this repo (Kadupul)

Use these notes to navigate and contribute productively to this PHP codebase.

## Pull-request feedback

Follow the GitHub review feedback rules in [AGENTS.md](../AGENTS.md): respond in
the original GitHub thread with commit/test evidence, resolve only addressed
findings, request re-review, and verify latest-head CI before an authorized merge.

## Big picture
- Kadupul is a PHP web app + CLI poller/daemon that stores state in MySQL/MariaDB and graphs via RRDtool.
- Bootstrap: `include/global.php` loads config, DB connection (`lib/database.php`), core libs, and sets `$config` globals. Web pages typically include `include/auth.php` first; CLI scripts include `include/cli_check.php`.
- Major areas:
  - Web UI (top-level `*.php`, helpers in `lib/html*.php`, `include/top_*_header.php`/`bottom_footer.php`).
  - Core APIs in `lib/api_*.php` and domain modules in `lib/*.php` (devices, data sources, graphs, templates, poller, plugins).
  - CLI tools in `cli/` (install, manage, poller operations), used by CI and admins.
  - Poller runners: `poller.php` (single run) and `cactid.php` (systemd-friendly loop; see `service/README.md`).
  - Plugin framework in `lib/plugins.php` with hooks; plugins live under `plugins/`.

## Data access and patterns
- Always use DB helpers from `lib/database.php`. Prefer prepared variants: `db_fetch_cell_prepared`, `db_fetch_assoc_prepared`, `db_execute_prepared`. For inserts/updates, use `sql_save($array, $table)` when possible.
- Under the hood uses PDO; `global.php` decides between local/remote DB for remote pollers.
- Logging: `cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '')`; log path via `cacti_log_file()`.

## Web page conventions
- Legacy pages start with `include('./include/auth.php');` to enforce auth/session/CSRF. Migrated entry points such as `host_templates.php` only forward to a Symfony route.
- Flow pattern: `set_default_action(); switch (get_request_var('action')) { ... }` with helpers like `top_header()` and `bottom_footer()` for layout (see `data_sources.php`).
- Request/validation: use `get_request_var/get_filter_request_var/get_nfilter_request_var`, `form_input_validate(...)`, and utilities like `sanitize_unserialize_selected_items(...)`. Don’t read `$_REQUEST` directly.
- CSRF: `include/csrf.js` adds the page token (`csrfToken`) to same-origin POST forms and as the `X-CSRF-Token` header on same-origin unsafe AJAX; see `docs/migrations/csrf-symfony.md`.
- i18n: wrap UI strings with `__('...')`.

## CLI and daemon workflows
- Installer: provide the shared `APP_SECRET` and an eligible operator as described in `docs/installer-1.3.md`, then use `php bin/console kadupul:install --accept-eula --install --automationmode=0`. The legacy `cli/install_cacti.php` entry translates flags to this workflow. DB upgrade utility when needed: `php -q cli/upgrade_database.php --forcever=<version upgrading from>`.
- Polling:
  - One-shot: `php poller.php --poller=1 --force --debug`.
  - Daemon loop: `./cactid.php --foreground --debug` or systemd via `tests/tools/cactid.service` and `service/README.md`.
- Common maintenance: `cli/rebuild_poller_cache.php`, `cli/poller_reindex_hosts.php`, `cli/plugin_manage.php`, etc.

## Plugin framework
- Hooks are declared in DB and executed via `api_plugin_hook(...)` and `api_plugin_hook_function(...)` (see `lib/plugins.php`).
- Plugins must reside in `plugins/<name>/` with `setup.php` and `INFO`; enabled/ordered via `plugin_config` table. Plugin lifecycle and hook implementations are in `lib/plugins.php`; inspect callers before changing their contracts.
- Use hooks like `page_head`, `poller_top`, `device_remove`, `create_complete_graph_from_template` to integrate (grep for `api_plugin_hook_function` in `lib/`).

## Testing, CI, and local checks
- Install the isolated PHP test runner with `composer install --working-dir=tests`. `tests/README.md` lists the suites and their PHPUnit configurations; inspect their bootstrap requirements before running them. Use only test scripts declared in the checked-out root `composer.json`; a `composer test` CI step alone does not establish that a runnable suite exists.
- Run the focused CSP unit and integration checks with the commands and PHP runtime in `.github/workflows/csp-e2e.yml`.
- Run theme tests from `tests/e2e`: `npm ci`, `npx playwright install chromium`, then `npm run test:themes -- --config=playwright.config.js`. The TypeScript configuration in the same directory is for the separate Docker CSP suite.
- New tests should execute production behavior rather than assert on source-file substrings. Existing source-scan tests are not evidence that runtime behavior works.
- Local quick checks:
  - PHP lint: `find . -name '*.php' -exec php -l {} \; | grep -iv 'no syntax errors detected'` (CI uses similar).
  - Minimal smoke: create `include/config.php` from `.dist`, import `cacti.sql`, then run install + `poller.php` as above; tail `log/cacti.log` for `SYSTEM STATS`.

## Coding do’s in this repo
- Use prepared DB helpers and input validators; follow patterns in `data_sources.php`.
- Reuse HTML helpers (`lib/html_*.php`) for forms, filters, pagination.
- Raise UI messages via `raise_message(...)` and redirect with `header('Location: ...')`.
- Respect remote poller modes and `$config['is_web']`/CLI guards (`$no_http_header_files` in `include/global.php`).

## Coding standards
- On `main`, PHP files move to PHP-FIG PER-CS 2.0 as configured in `.php-cs-fixer.php`, one file at a time. Files already on PER-CS and new files the Finder includes (it excludes `include/vendor` and `tests/Fixtures`) must stay formatted; a small change to a file not yet converted may keep its current formatting. Do not reformat unrelated code.
  - Convert a file in its own formatting-only commit, and convert it completely. That commit changes whitespace only; token changes such as `array()` to `[]` or trailing commas go in separate commits.
  - `tests/tools/check_php_style.sh` checks changed PHP files that were already formatted at the merge base, new files, and whitespace-only conversions; CI runs the same script. Do not flag an unconverted tab-indented file that a small change edits.
  - `lts/1.2` keeps upstream Cacti formatting (tabs, same-line function braces) so upstream fixes cherry-pick cleanly. Do not reformat files there.
  - Start each file with SPDX tags, not the old GPL box. Files inherited from Cacti keep `SPDX-FileCopyrightText: <years> The Cacti Group` with its existing years and `SPDX-License-Identifier: GPL-2.0-or-later`; add `SPDX-FileCopyrightText: 2026 The Kadupul project and contributors` when you make a substantive change. Files Kadupul creates carry only the Kadupul line and `GPL-3.0-or-later`.
  - Use snake_case functions and procedural structure consistent with the codebase; retain legacy structure in legacy files; use the existing namespaces and services in Symfony code.
  - Maintain the PHP >=8.4.1 requirement in `composer.json`; the CI validates PHP 8.4 on main.
  - Don’t change public function signatures in `lib/api_*.php` or widely used helpers without auditing usages.
  - For dependencies, prefer Composer-managed libs under `include/vendor` and keep versions pinned by `composer.lock`.

## Useful references
- Bootstrap/config: `include/global.php`, `include/config.php.dist`.
- Core libs: `lib/database.php`, `lib/functions.php`, `lib/poller.php`, `lib/template.php`, `lib/plugins.php`.
- Exemplars: `data_sources.php` (legacy CRUD page with validation), `cactid.php` (daemon loop), `src/Platform/Application/Installer/InstallerWorkflow.php` (shared installer use cases), with `cli/install_cacti.php` as a compatibility shim.

## Main migration review

Read [AGENTS.md](../AGENTS.md) and the repository coding guide for current-main
architecture and commands. Use the versions pinned by `mise.toml`. Review both
Symfony services and legacy adapters; protect session/resource authorization,
RRD/database integrity and remote-poller scope. Golden updates need substantive
review, not automatic acceptance. Live installer/poller examples above require
explicit disposable fixtures or deployment authorization. Preserve LTS separately.
