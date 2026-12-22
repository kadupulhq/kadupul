# Web security headers

Legacy PHP pages get their HTTP security headers from `lib/headers_secure.php`.
`include/global.php` calls `CactiSecureHeaders::emitHeaders()` once per request,
early in the pipeline, so every authenticated legacy page gets the same policy.
Pages served by Symfony routes get a different set, described in
[Symfony routes](#symfony-routes). Most of this page covers the legacy set.

## Symfony routes

`Kadupul\Platform\Infrastructure\Symfony\SecurityHeaders` sets these headers on
every Symfony response:

| Header | Value |
|---|---|
| `Content-Security-Policy` | `default-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'` |
| `X-Frame-Options` | `DENY` |
| `X-Content-Type-Options` | `nosniff` |
| `Referrer-Policy` | `same-origin` |
| `Strict-Transport-Security` | `max-age=31536000` (HTTPS only) |

There are three exceptions: the installer keeps its own policy when it sets
one, the report preview frame keeps its sandboxed policy and may be framed by
the same origin, and the console home uses the legacy operator-selected policy
when plugin compatibility content requires it.

## Session cookie in the container image

The container image marks the session and remember-me cookies `Secure`. The
entrypoint sets `KADUPUL_SESSION_COOKIE_SECURE=1` and `docker/php.ini` reads it
for `session.cookie_secure`. The application reads the same variable through
one class, `SessionCookieSecurity`, wherever it sets one of these cookies: the
legacy session and remember-me cookies in `lib/functions.php` and
`include/global.php`, and the authentication session, shared session and
remember-me cookies of the Symfony code. With the variable at `1` the flag is
always set, including behind a proxy that ends TLS and hands PHP a plain
request. The image terminates no TLS itself; put it behind a web server or proxy
that serves HTTPS.

A stack that serves the interface over plain HTTP, for example a local trial,
must opt out by setting `KADUPUL_INSECURE_HTTP=1` in the container's
environment. The entrypoint then sets the variable to `0`: the flag is no longer
forced, and the application falls back to its normal rule of marking a cookie
`Secure` only when the request itself arrived over HTTPS. Any other value of
`KADUPUL_INSECURE_HTTP`, or none, keeps the cookies `Secure`. Do not use the
opt-out on a stack that reaches users over a network: the session cookie would
travel in clear text.

A source installation outside the image does not set the variable, so nothing
is forced and the HTTPS check applies as before.

## Forced HTTPS redirects

When `force_https` is enabled, HTTP requests redirect to HTTPS using a validated
`SERVER_NAME`. The raw request path and encoded query values are preserved;
an HTTP listener port is removed. Missing or unsafe request targets use `url_path`.
An unusable authority returns HTTP 400 before rendering the page.

Configure the web server to supply the intended canonical name. For Apache, set
`ServerName` and `UseCanonicalName On`: with the default `Off`, Apache can derive
`SERVER_NAME` from the client's Host header. See the
[Apache directive documentation](https://httpd.apache.org/docs/2.4/mod/core.html#usecanonicalname).
For nginx, configure a real `server_name`; `_` is an invalid name often used in
[catch-all examples](https://nginx.org/en/docs/http/server_names.html).

If `SERVER_NAME` is empty or `_`, the redirect may use the host from the existing
administrator-configured Base URL (`base_url`, under Reports settings). Set that
URL to the installation's public address. Its scheme must be HTTP or HTTPS and
it must have no credentials; the redirect always uses HTTPS with its default
port. A missing or invalid Base URL leaves the authority invalid. The request's
Host header never supplies this fallback.

## Header set

Legacy pages:

| Header | Value |
|---|---|
| `Content-Security-Policy` | `default-src 'self'; script-src 'self' 'unsafe-inline' <alternates>; style-src 'self' 'unsafe-inline' <alternates>; img-src 'self' data: blob: <alternates>; font-src 'self' <alternates>; connect-src 'self' <alternates>; frame-src 'self' <alternates>; frame-ancestors 'self'; worker-src 'self' <alternates>; object-src 'none'; base-uri 'self'; form-action 'self'; manifest-src 'self';` |
| `X-Frame-Options` | `SAMEORIGIN` |
| `X-Content-Type-Options` | `nosniff` |
| `Referrer-Policy` | `strict-origin-when-cross-origin` |
| `Permissions-Policy` | `camera=(), geolocation=(), interest-cohort=(), microphone=(), payment=(), usb=()` |
| `Strict-Transport-Security` | `max-age=31536000; includeSubDomains` (HTTPS only) |
| `Cross-Origin-Opener-Policy` | `same-origin` |
| `Cross-Origin-Resource-Policy` | `same-origin` |
| `P3P` | `CP="CAO PSA OUR"` (legacy IE cookie handling) |
| `Cache-Control` | `no-store, no-cache, must-revalidate` |

`<alternates>` expands from `content_security_alternate_sources` in the
settings table; leave it empty unless a plugin needs to load assets from a
whitelisted CDN. `content_security_policy_script=unsafe-eval` adds
`'unsafe-eval'` to `script-src`; leave it off unless a plugin needs it.

## `'unsafe-inline'` status

Both `script-src` and `style-src` still allow `'unsafe-inline'`. Kadupul ships
~180 inline `<script>` tags across the UI that each need to be migrated to
either an external file or a `nonce=` attribute before `'unsafe-inline'` can
come out of `script-src`. Inline `<style>` tags are not part of this migration:
`style-src` retains `'unsafe-inline'` permanently (see Nonce mode section).
The nonce primitives are in place (`CactiSecureHeaders::getNonce()`,
`::getNonceAttribute()`); new code should use them and existing inline
`<script>` tags get converted as their pages are touched.

## Nonce mode

The config option `content_security_policy_script` controls how inline scripts
and styles are handled. It accepts four values:

- Empty string (default): legacy mode with `'unsafe-inline'` in both
  `script-src` and `style-src`. Existing inline tags work without change.
- `unsafe-eval`: same as empty, plus `'unsafe-eval'` in `script-src` for
  plugins that need `eval()` or similar dynamic code execution.
- `nonce-report`: enables nonce-based CSP but delivers it via the
  `Content-Security-Policy-Report-Only` header. The page renders normally but
  the browser reports violations to the configured report URI without blocking
  any content. This mode is useful for testing nonce deployment before
  enforcement.
- `nonce`: enforcing nonce-based CSP. Every inline `<script>` must include a
  `nonce` attribute matching the request nonce, or the browser blocks it.

In both nonce modes the `script-src` directive also carries `'strict-dynamic'`
and `'unsafe-eval'`. `'strict-dynamic'` lets a nonced page script transitively
trust scripts it inserts via DOM manipulation (jQuery `.html()`, `.append()`,
etc.), which would otherwise fail because injected `<script>` tags don't carry
a nonce. `'unsafe-eval'` covers jQuery's `globalEval` and `new Function()`
paths. Without these two keywords most jQuery-driven UIs and Kadupul plugins
break under nonce mode. Browser support: Chrome 52+, Firefox 60+,
Safari 15.4+.

The `style-src` directive keeps `'unsafe-inline'` in nonce modes because
jQuery `.css()`, `setAttribute('style', ...)`, and the legacy inline `style=""`
attributes scattered across Kadupul pages all rely on inline-style execution.
Style XSS is a much narrower attack surface than script XSS; the trade-off is
intentional and documented.

Plugin authors should check for nonce mode and emit the nonce attribute when
present:

```php
if (class_exists('CactiSecureHeaders') && CactiSecureHeaders::isNonceMode()) {
    echo '<script ' . CactiSecureHeaders::getNonceAttribute() . '>';
    // ... JavaScript code ...
    echo '</script>';
} else {
    echo '<script>';
    // ... JavaScript code ...
    echo '</script>';
}
```

The `class_exists` check keeps plugin code compatible with Kadupul versions that
predate the `CactiSecureHeaders` class.

In `nonce-report` mode, configure CSP violation reporting via the
`content_security_report_uri` setting (which drives the `report-uri`
directive). `content_security_alternate_sources` controls source lists
like `script-src`, `style-src`, and `img-src`; it does not affect where
violation reports are sent. Reports are POSTed to `<url_path>/csp_report.php`
by default, where `<url_path>` is the value of `$url_path` in
`include/config.php` (root installs use `/csp_report.php`). That file forwards
to the anonymous Symfony route `app.php/csp-report`, which reads no session,
setting or database row. It accepts `application/csp-report` or
`application/json` bodies up to 16 KB, answers 405 to any method but POST and
400 with a plain-text reason to an invalid report, and writes each accepted
violation to PHP's error log as `CACTI CSP-REPORT: ...`. Each client address
may log 30 reports a minute; further reports still get 204, so a client cannot
tell it was capped. The counters live in the `cache.csp_report_rate_limiter`
pool under `var/`, and a report is dropped when that pool is unavailable.

The public API for nonce handling:

- `CactiSecureHeaders::getNonce(): string`: returns a 24-character base64url
  token. The nonce is idempotent within a single request; calling it multiple
  times returns the same value.
- `CactiSecureHeaders::getNonceAttribute(): string`: returns the string
  `nonce="..."` ready for direct HTML emission.
- `CactiSecureHeaders::getCspMode(): string`: returns the normalized mode
  value (empty, `unsafe-eval`, `nonce-report`, or `nonce`).
- `CactiSecureHeaders::isNonceMode(): bool`: convenience method; returns true
  if the mode is `nonce` or `nonce-report`.

To rollback from nonce mode, switch `content_security_policy_script` back to
empty in the settings UI. The policy reverts to `'unsafe-inline'` immediately;
no code changes are needed.

The migration is incremental. The pilot phase has converted `logout.php` to use
nonces; `permission_denied.php` now renders through Symfony with no inline
script. The remaining ~180 inline tags across
the UI continue to work under the default (empty) mode. Each page adopts nonce
attributes as it gets touched for other changes. Plugins that emit inline
scripts will work under empty, `unsafe-eval`, and `nonce-report` modes, but
will break under `nonce` enforcement until the plugin calls
`getNonceAttribute()`.

## Static-file headers

PHP responses get the full header set. Static files (images, CSS, JS, and
`robots.txt`) are served by Apache/nginx without hitting PHP, so they only
carry whatever headers the web server adds.

For Apache deployments that don't manage config centrally, rename the
shipped `.htaccess.dist` to `.htaccess` at the project root. It applies
`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, and a
narrow `Content-Security-Policy` to static files. It also denies the root
paths Nginx denies (dotfiles, dot-directories such as `.git/`, and the
dependency manifests) while leaving `/.well-known/` reachable. On Apache
2.2 the dot-directory deny needs `mod_rewrite`; without it the server
answers 500 rather than serve `.git/`.

The `.htaccess` files shipped in `cache/`, `docs/`, `include/` and `lib/`
are active wherever `AllowOverride` lets Apache read them. They deny
what Nginx denies in those directories, including the local
documentation under `docs/`. The deny on everything
under `include/vendor/` except the stylesheets, scripts, images and fonts
the interface loads needs Apache 2.4, or `mod_rewrite` on Apache 2.2; a
2.2 server without `mod_rewrite` still serves those files.

For distros that install Kadupul via `.deb` or `.rpm`, put the same
directives in `/etc/httpd/conf.d/cacti.conf` or `/etc/apache2/conf-available/`
rather than shipping a per-project `.htaccess`.

For nginx:

```
location /cacti/ {
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;
}
```

## Testing CSP under plugin load

The Playwright harness in `tests/e2e/` brings up Kadupul with two third-party
compatible plugins preinstalled — `plugin_thold` and
`plugin_monitor` — and walks each plugin's admin pages with
`content_security_policy_script=nonce-report`. Any inline `<script>` tag
a plugin emits without a request nonce produces a violation report to
`<url_path>/csp_report.php`; the harness captures those reports through a
Playwright network listener and fails the test with the violating directive
and source file named. Inline `<style>` tags and inline style attributes
are not covered by this nonce reporting because the policy keeps
`'unsafe-inline'` on `style-src` (style XSS is a much narrower attack
surface and jQuery `.css()` and the legacy inline `style=""` attributes
across Kadupul pages depend on it).

Plugin sources are cloned into the PHP image at build time via the
`PLUGIN_THOLD_REPO`, `PLUGIN_THOLD_REF`, `PLUGIN_MONITOR_REPO`, and
`PLUGIN_MONITOR_REF` build args. Defaults track `develop` on both
plugins. The container entrypoint copies the cloned trees into
`plugins/<dir>` and seeds `plugin_config` rows with `status=1` (installed,
not active). Status 1 is enough for `plugins.php?plugin=<dir>` to render
the plugin's UI hooks, which is where most CSP-relevant inline tags
surface; full activation is intentionally not done because thold and
monitor's install hooks reach into rrdtool and poller paths the harness
does not seed.

To add another plugin to the matrix:

1. Extend `tests/e2e/Dockerfile` with a `git clone` for the plugin into
   `/opt/cacti-plugins/<dir>` plus matching `ARG` lines so CI can pin the
   ref.
2. Pass the build args from `tests/e2e/docker-compose.yml`.
3. Add a `plugin_config` insert and a stage-from-image copy in
   `tests/e2e/entrypoint.sh`.
4. Add a `PluginWalk` entry to `tests/e2e/tests/csp-plugins.spec.ts`
   listing the URLs the spec should walk. Start with
   `/plugins.php?plugin=<dir>`; add plugin-specific pages once you confirm
   they render with the harness's seeded state.

The harness scopes plugin coverage to "admin index loads with no CSP
violations" rather than full feature flows. A plugin that activates
cleanly under harness seeding can graduate to a deeper walk by adding more
URLs to its `PluginWalk.pages` array.

## Adding a new inline script

Don't. Put the JavaScript in an external file under
`include/themes/<theme>/` or `include/js/` and load it via
`get_md5_include_js($path)`.

If an inline tag is genuinely unavoidable, attach a nonce:

```php
echo '<script ' . CactiSecureHeaders::getNonceAttribute() . '>';
// ...
echo '</script>';
```

The nonce rotates per request; do not cache its value.
