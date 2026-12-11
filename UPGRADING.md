# Upgrading

Steps an operator or plugin author takes when moving to a newer Kadupul release
from `main`. `lts/1.2` releases need none of them. The changelog lists every
change; this file lists only what needs action.

## Unreleased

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
