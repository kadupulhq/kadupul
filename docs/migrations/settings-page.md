<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Configuration > Settings

This main-only slice serves Configuration > Settings through Symfony and an
autoescaped Twig page. LTS is unchanged.

| Route below `app.php` | Purpose |
| --- | --- |
| `/settings` | Opens the tab this session used last |
| `/settings/{tab}` | Shows (GET) or saves (POST with CSRF) one tab |
| `/settings/mail/test-email` | Sends a test email (POST with CSRF) |
| `/legacy/settings` | Target of the `settings.php` forwarder: redirects `?tab=`, answers 409 to an old form post and 405 to `action=send_test` |

## Boundaries

- Console access and realm 15 are checked before the worker starts. The worker,
  `bin/legacy-settings.php`, checks them again against the native session.
  It starts through `path_php_binary`.
- The worker builds the effective `$settings` and `$tabs` after plugin hooks,
  so tabs and fields that plugins add render and save with the same rules.
  `lib/settings_worker.php` holds the worker body.
- Saves use bound statements. Rows that are not local are written in one
  transaction on the main database. Local path rows go to the local connection.
  The rows are then copied to each enabled remote collector with one bound
  statement per collector. Each collector is reported as skipped (heartbeat) or
  failed; the local save is not rolled back.
- On a remote collector that cannot reach the main database, every route answers
  503 before any read or write.

## Differences from legacy

- A save is all-or-nothing. Legacy saved the valid fields and refused the
  invalid ones; now one invalid field refuses the whole tab, writes nothing and
  redisplays the submitted values (never secrets).
- Stored passwords and secrets, including the OAuth2 client secret, are never
  sent to the browser. A blank box keeps the stored value. A password must match
  its confirmation. A blank password was already skipped by legacy. A text
  secret (such as the OAuth2 client secret) has a "Clear the stored value" box
  instead, because legacy cleared it when the box was blanked; a typed value wins
  over the box.
- A choice must be one of the listed options or the stored value. Multi-selects
  accept only listed options. Values are limited to 4,096 characters.
- Path fields refuse stream wrappers and NUL bytes and are only checked for
  existence; nothing is executed.
- Viewing the Boost tab with more than one enabled collector no longer writes
  `boost_rrd_update_enable` and `boost_redirect`. An enabled box is shown
  locked and keeps its stored value; a disabled one stays editable. The poller
  (`poller.php` and `multiple_poller_boost_check()`) turns Boost back on every
  cycle while more than one collector is enabled, so nothing depends on the page
  writing it.
- Plugin fields using `drop_callback`, `drop_tree` or `drop_color` are plain
  selects, and `custom` fields a text box with the stored value, so they still
  save. `file`, `button` and `submit` fields are shown read-only, as they never
  had a stored value to edit.
- The page has no JavaScript. The legacy scripts that hid fields depending on
  other choices are not carried over; every field is shown.
- The test email is a POST with a CSRF token instead of a GET.

## Rollout

Deploy the routes, worker, template and catalogs together and rebuild the
Symfony cache. No schema or dependency change. Reverting restores
`settings.php`; settings already saved stay as stored.
