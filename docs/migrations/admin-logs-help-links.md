<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Log viewer, external links and help

This main-only slice moves four root pages to Symfony routes and Twig. Each
root file is now a `LegacyPageForwarder` shim. LTS is unchanged.

| Page | Shim target below `app.php` | Native routes |
| --- | --- | --- |
| `clog.php` | `/logs/legacy` | `/logs`, `/logs/purge` (GET confirm, POST purge) |
| `clog_user.php` | `/logs/user/legacy` | `/logs/user` |
| `link.php` | `/links/view/legacy` | `/links/{id}/view` |
| `help.php` | `/help/legacy` | `/help` (existing) |

## Boundaries

Platform owns the log viewer, purge and help routes; Navigation owns external
link pages. Controllers authorize through voters (`KADUPUL_REALM_18`,
`KADUPUL_REALM_19`, `KADUPUL_VIEW_EXTERNAL_LINK`) before any read. Reads and the
purge run in browser workers (`bin/legacy-log-view.php`,
`bin/legacy-log-purge.php`, `bin/legacy-external-link.php`,
`bin/legacy-help-error.php`); the purge calls the existing
`clog_purge_logfile()` unchanged. External link and log pages admit an
established guest session through `ViewerAccess`; no guest session is created.

- Purging is POST with a stateless CSRF token (`platform_log_purge`). The legacy
  `purge_continue` GET answers 405 and its POST answers 409, so no GET deletes.
- The exclusion pattern is bounded: at most 1,024 characters with no NUL, CR or LF,
  and evaluated with a PCRE match and depth limit. A pattern that fails
  or hits the limit withholds lines (fail closed) and the page says so.
- Log lines are parsed into text and link segments; only relative, `http` and
  `https` links survive. Twig escapes every segment; nothing uses `|raw`.
- External link content files are operator-installed PHP included after a
  realm recheck and path containment. They are trusted code, not sandboxed.

## Deliberate differences

- A remote collector refused on GET is sent to the logout prompt instead of
  having its session ended by the GET.
- A missing or denied external link answers 404 or 403 with a page, instead of a
  redirect to `index.php` with a message.
- `help.php` without a page redirects to the Help page; an invalid error report
  answers 400.
- An invalid or over-limit exclusion pattern withholds lines instead of showing
  them unfiltered.
- Log permissions are read for each request rather than cached in the session.

## Verification

Route, voter, CSRF, guest-session and ReDoS-bound tests are in
`tests/Symfony/LogRoutesTest.php`, `tests/Symfony/Platform/LogViewerPartsTest.php`,
`tests/Symfony/HelpLegacyRoutesTest.php`,
`tests/Symfony/ExternalLinkViewRoutesTest.php` and
`tests/Symfony/IdentityAccess/LegacyViewerAccessTest.php`. The entry-point, sink
and global-statement inventories are regenerated. Integration scenarios in
`tests/Symfony/session_bridge.py` do not yet cover these routes.
