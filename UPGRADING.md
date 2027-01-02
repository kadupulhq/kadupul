# Upgrading

Steps an operator or plugin author takes when moving to a newer Kadupul release
from `main`. It does not cover `lts/1.2`, which has its own upgrade steps. The
changelog lists every change; this file lists only what needs action.

## Unreleased

### Before upgrading

Back up the database, the RRD files, `include/config.php` and any key files.
Restoring that backup is the only rollback: replacing the application files does
not roll the database back.

A git checkout must rebuild its generated files after every update. Without
them, pages and charts break:

```sh
mise exec -- php "$(command -v composer)" install
mise exec -- npm ci --ignore-scripts
mise exec -- npm run build
mise exec -- php bin/console asset-map:compile
```

The installer needs the same `APP_SECRET` for web and CLI
([details](docs/installer-1.3.md)).

### Accounts and permissions

- **Web Basic authentication:** the user now comes only from `REMOTE_USER` or
  `REDIRECT_REMOTE_USER`. A web server that passes only `PHP_AUTH_USER` must
  pass `REMOTE_USER`.
- **Guest account:** page realms now apply to it. Grant it the realms of the
  pages it should see. Plugin authors: a plugin page that allows guest access
  must register its file in a plugin realm. A page with no realm entry is
  refused for everyone.
- **Command-line scripts:** scripts that now run through Symfony Console act as
  an operator account, given by `--as=<username>` or the `admin_user` setting.
  It must be enabled, unlocked, have no password change pending, and hold
  Console Access plus the realm of the matching web page. Check scheduled jobs before upgrading
  ([details](docs/migrations/cli-symfony-console.md)).
- **Two-factor sign-in is not active yet.** Sign-in still uses the password
  only. The `kadupul:user:two-factor-policy` command stores a policy and reports
  that enrolment is required, but nothing enforces it in this version.

- **API tokens:** Apache with PHP-FPM or CGI needs `CGIPassAuth On` before
  programs can use them ([details](docs/api-tokens.md#web-server)).
- **Graph Resources permission:** the upgrade grants it to the `admin` account
  only. It shows nothing without a scope grant
  ([details](docs/graph/api.md)).
- **Graph administration socket:** do not give the web process
  `KADUPUL_GRAPH_ADMIN_SOCKET`. Run it as a different user from
  `kadupul-graphd`, absent from the daemon's `admin_uids`
  ([details](docs/graph/api.md#configuration)).

### Storage

- RRD files outside the RRA directory stop updating unless their directory is
  listed in `$config['rrd_additional_paths']`
  ([details](docs/rrd-path-containment.md)).
- On Windows, RRDtool commands need writable temporary storage.

### Container database variables

`KADUPUL_DB_HOST`, `KADUPUL_DB_PORT`, `KADUPUL_DB_USER` and
`KADUPUL_DB_PASSWORD` only make the container wait for the database. The
application reads its connection from `include/config.php`, which the image does
not contain. Mount one, or the application falls back to `localhost`.

### Container cookies are marked `Secure`

The container image now marks the session and remember-me cookies `Secure`,
also behind a TLS-terminating proxy. A stack served over plain HTTP must set
`KADUPUL_INSECURE_HTTP=1` in the container environment
([details](docs/security-headers.md)).

### CSRF protection uses Symfony

csrf-magic is gone. Legacy pages now use Symfony's CSRF token manager with one
session-bound token per session ([details](docs/migrations/csrf-symfony.md)).

Operators:

- Remove `$path_csrf_secret` and `$path_csrf_web_root` from
  `include/config.php`. They are ignored. The file they named and the
  `csrf_secret` row in `settings` are no longer read and can be deleted.
- Remove any scheduled run of `cli/refresh_csrf.php`; the script no longer
  exists. A token now ends with its session, and a new one is issued at login.
- Pages that were open during the upgrade show the "CSRF Timeout" message once
  on their next submission and reload with a new token.
- Login checks that the browser submitted the form from the same origin
  (`Sec-Fetch-Site`, or `Origin`/`Referer` on older browsers). Behind a reverse
  proxy that ends TLS, a browser without `Sec-Fetch-Site` needs the proxy to
  forward the original host and scheme to PHP.

Plugin authors:

- No change is needed for forms and jQuery, XMLHttpRequest or `fetch()` requests
  to Kadupul pages: `include/csrf.js` adds the token.
- `csrf_get_tokens()`, `csrf_check()`, the `__csrf_magic` field and the
  `csrfMagicToken` variable still work and are deprecated. Use
  `kadupul_csrf_token()`, the `_csrf_token` field or the `X-CSRF-Token` header,
  and `csrfToken`. `csrf_conf()`, `csrf_startup()` and `csrf_ob_handler()` do
  nothing; pages are no longer rewritten, so a form that a plugin prints after
  page load into markup that `include/csrf.js` cannot see must carry
  `kadupul_csrf_token()` itself.
- Requests with PUT, PATCH or DELETE now need the token too.

### Legacy JavaScript libraries are deprecated

Plugin authors: declare Chart.js, dygraphs, sparkline or colorpicker use with
`html_require_legacy_js()`. The page head still loads all four today; a later
release will load only the declared ones
([details](docs/plugin-legacy-javascript.md)).

### Plugin hooks that no longer run

These hooks were called on `lts/1.2` and are no longer called by core pages on
`main`:

| Page | Hooks |
|---|---|
| Device list | `device_filters`, `device_filter_start`, `device_filter_end`, `device_sql_where`, `device_display_text`, `device_table_replace`, `device_table_bottom` |
| Device editor | `device_top`, `device_edit_top_links`, `device_edit_pre_bottom`, `device_change_javascript`, `host_edit_top`, `host_edit_bottom` |
| Device actions | `device_action_array`, `device_action_prepare`, `device_action_execute` |
| Device templates | `device_template_top`, `device_template_edit` |
| Settings | `settings_bottom` |

There is no direct replacement. A plugin that relied on one needs its own page.
The list comes from comparing hook names in the source of both branches, so a
hook whose name is built at run time would not appear in it.
