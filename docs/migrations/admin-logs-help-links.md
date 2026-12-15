<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Log viewer, external links and help

This main-only slice moves the log and help pages to Symfony routes and Twig.
External URL links also have a Symfony viewer. `link.php` keeps the native
renderer, including operator-installed PHP content. LTS is unchanged.

| Page | Shim target below `app.php` | Native routes |
| --- | --- | --- |
| `clog.php` | `/logs/legacy` | `/logs`, `/logs/purge` (GET confirm, POST purge) |
| `clog_user.php` | `/logs/user/legacy` | `/logs/user` |
| External URL links | Native `link.php` retained | `/links/{id}/view` |
| `help.php` | `/help/legacy` | `/help` (existing) |

## Boundaries

Platform owns the log viewer, purge and help routes; Navigation owns external
link pages. Controllers authorize through voters (`KADUPUL_REALM_18`,
`KADUPUL_REALM_19`, `KADUPUL_VIEW_EXTERNAL_LINK`) before any read. Reads and the
purge run in browser workers (`bin/legacy-log-view.php`,
`bin/legacy-log-purge.php`,
`bin/legacy-help-error.php`); the purge calls the existing
`clog_purge_logfile()` unchanged. External link and log pages admit an
established guest session through `ViewerAccess`; no guest session is created.
On Symfony routes, as `cacti_auth_transition()` does, a guest account disabled for sign-in is
served and a locked one is refused. The layout reads the firewall's actor, so
rendering a guest page does not revoke the guest session.

All eight routes are on the collector allowlist, as the four pages served
collectors. An installation that cannot serve them, such as an offline
collector without its primary, answers 503.

- Purging is POST with a stateless CSRF token (`platform_log_purge`). The legacy
  `purge_continue` GET answers 405 and its POST answers 409, so no GET deletes.
- The search filter (`rfilter`) is at most 1,024 characters with no NUL, CR
  or LF. Both it and the administrator's exclusion pattern (`clog_exclude`)
  run under a PCRE match and depth limit. An exclusion pattern that fails or
  hits the limit withholds lines (fail closed) and the page says so; one that
  does not compile is logged at most once an hour.
- Log lines are parsed into text and link segments; only relative, `http` and
  `https` links survive. Twig escapes every segment; nothing uses `|raw`.
- External link content files retain the native `link.php` renderer and its
  global execution scope. The Symfony viewer redirects content links there
  after authorization, without executing their PHP or transporting their HTML
  through Twig. `link.php` checks the session, link realm and resolved path
  before including a file below `include/content`.

## Deliberate differences

- A remote collector refused on GET is sent to the logout prompt instead of
  having its session ended by the GET.
- On the Symfony route, a missing or denied external link answers 404 or 403 with a page, instead of a
  redirect to `index.php` with a message.
- `help.php` without a page redirects to the Help page; an invalid error report
  answers 400.
- An invalid or over-limit exclusion pattern withholds lines instead of showing
  them unfiltered.
- Log permissions are read for each request rather than cached in the session.
- The Symfony pages do not start a guest session. An anonymous visitor on an
  installation with a guest account is refused (401) until a native guest page,
  such as `graph_view.php`, has started the guest session; after that the pages
  serve it. A bookmark to `clog_user.php` or `help.php` opened in a
  fresh browser therefore asks for sign-in where it used to open as the guest.
  Starting the session natively waits for the Symfony Security authentication
  work.
- Disabled authentication (`auth_method` 0) is refused, as on the other
  migrated routes. Native `link.php` retains its existing authentication behavior.

## Verification

Route, voter, CSRF, guest-session and ReDoS-bound tests are in
`tests/Symfony/LogRoutesTest.php`, `tests/Symfony/Platform/LogViewerPartsTest.php`,
`tests/Symfony/HelpLegacyRoutesTest.php`,
`tests/Symfony/ExternalLinkViewRoutesTest.php` and
`tests/Symfony/IdentityAccess/LegacyViewerAccessTest.php`. The workers run
against the production helpers in `tests/Symfony/LogLinkHelpRuntimeTest.php`
and their adapters in `tests/Symfony/LogLinkWorkerAdaptersTest.php`.
`LegacyLinkSessionTest` continues to cover the native renderer's sessions;
`tests/Symfony/ExternalLinkViewSessionTest.php` covers the Symfony route,
which drives the real firewall over file and database sessions. The
`log_link_help` step in `tests/Symfony/session_bridge.py` covers the pages on
the full stack. The pages add no JavaScript, so browser coverage is unchanged.
