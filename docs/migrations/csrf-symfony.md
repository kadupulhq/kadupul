# CSRF protection with Symfony Security CSRF

This record describes how `main` protects every state-changing browser request
with Symfony's `symfony/security-csrf` component. It replaces csrf-magic on
`main`. `lts/1.2` keeps csrf-magic and is not affected.

## One token manager

There is one token manager: Symfony's `security.csrf.token_manager`. Its token
storage is `NativeSessionTokenStorage` (namespace `_csrf`), because Symfony's own
session bag is disabled (`framework.session: false`) and legacy pages, Symfony
controllers and the authentication code all share the native PHP session. Its
stateless token IDs use `SameOriginCsrfTokenManager`.

`Kadupul\Platform\Infrastructure\Symfony\Csrf\CsrfTokenIds` names every token ID,
form field and header below. `CsrfTokenManagerConfiguration` (registered by the
kernel) gives the manager its native-session storage, because FrameworkBundle
builds a stateless-only manager when the session is disabled. The legacy
bootstrap reads its stateless list from `CsrfTokenIds::STATELESS`, and
`RequestForgeryProtectionTest` asserts that `framework.yaml` lists the same IDs
and that the container and the legacy guard accept each other's tokens.

Legacy pages reach the manager through one application port,
`Kadupul\Platform\Application\Port\RequestForgeryProtection`, implemented by
`Kadupul\Platform\Infrastructure\Symfony\Csrf\SymfonyRequestForgeryProtection`.
The legacy bootstrap builds the same adapter around the same storage and
generator without booting the kernel; inside the Symfony container (and in the
legacy page worker that authentication stage d introduces) the adapter is the
container service, unchanged.

## Token IDs

| Token ID | Kind | Used by | Field or header |
| --- | --- | --- | --- |
| `kadupul_page` | Session-bound | Every legacy page submission and same-origin AJAX request | `_csrf_token` field or `X-CSRF-Token` header |
| `authenticate` | Stateless, same-origin evidence | The login form (legacy now, Symfony `form_login` after authentication stage b) | `_csrf_token` field |
| `logout` | Stateless, same-origin evidence | Symfony `logout` (authentication stage b) | `_csrf_token` field |
| `password_change` | Session-bound | Password change and forced change (authentication stage b) | `_csrf_token` field |
| `two_factor` | Session-bound | The second-factor form (authentication stage b) | `_csrf_token` field |
| One ID per form | Stateless, as listed in `framework.yaml` | Symfony Forms (`csrf_protection` option) | `<form>[_token]` |

Rules:

- A legacy page renders the `kadupul_page` token once, in
  `<meta name="csrf-token">` and the `csrfToken` script variable, both from
  `html_common_header()` and `include/global_session.php`. `include/csrf.js`
  adds it to every same-origin POST form and as the `X-CSRF-Token` header on
  same-origin unsafe XHR and `fetch` requests. A Twig page rendered inside a
  legacy page, where the legacy session is already open, may print it with
  `{{ csrf_token('kadupul_page') }}`. Inside the Symfony kernel no native
  session is open, and the token storage would start one with PHP's defaults
  rather than the legacy cookie settings, so kernel pages use Symfony Forms or
  a stateless token ID instead.
- A plugin's own profile tab is a `srcdoc` frame that carries the page token in
  its own `<meta name="csrf-token">`. Such a frame has no origin in its
  location, so `include/csrf.js` compares targets with `window.origin`.
- The token changes whenever a sign-in changes the session ID, through either
  `cacti_session_regenerate()` or the authentication transition session used
  by remember-me, Basic and guest sign-ins.
- Login is the only legacy submission that is not session-bound: with database
  sessions an anonymous session is never stored, so it uses `authenticate`. Its
  value is Symfony's stateless marker and it is valid only with same-origin
  evidence (`Sec-Fetch-Site`, `Origin` or `Referer`).
- `password_change` and `two_factor` are session-bound because a session always
  exists at those steps. The authentication forms must not add other IDs; add a
  new one to `CsrfTokenIds` and this table first.
- A Symfony Form's `csrf_token_id` must be added to
  `framework.csrf_protection.stateless_token_ids`. The manager treats an
  unlisted ID as session-bound, and the kernel has no session to hold it, so
  the form's own token is refused with 422. `RequestForgeryProtectionTest`
  checks the IDs that forms and templates name.
- The session-bound token ends with the session. It has no separate time
  limit.
- `__csrf_magic` is accepted as a deprecated alias of `_csrf_token` for
  third-party plugins, and `csrfMagicToken` stays defined as an alias of
  `csrfToken`. Both carry the Symfony token.

## Server check

`include/global.php` calls `kadupul_csrf_enforce()` after the session starts
and before any page code runs. Every request whose method is not GET, HEAD,
OPTIONS or TRACE needs a valid token. A token in the query string is ignored.
When validation fails, Kadupul rotates the active session ID and checks the
following conditions in order.

- The installer's JSON requests get a 403 with a fresh token.
- A signed-out client that sends other cookies but omits the session cookie
  gets a plain-text 403. Check the browser's cookie settings, the installation
  URL path and the configured cookie domain.
- A signed-in session or a remaining `XMLHttpRequest` gets a 302 redirect
  to the same URL after `validate_redirect_url()` checks the host.
- Other signed-out browser requests get a 303 redirect to `login.php` under
  the configured `url_path`. The redirect carries no return URL or posted
  data. A guest sees the login form. A visitor with a valid remembered
  login signs back in and lands on `index.php`.

Only the redirects raise the `csrf_timeout` message. On LTS, a browser
that sends no cookies at all also gets the missing-cookie 403.

## Plugin compatibility

These csrf-magic functions remain as deprecated shims: `csrf_get_tokens()`
returns the `kadupul_page` token, `csrf_check($fatal = true)` validates the
current request, and `csrf_conf()`, `csrf_startup()` and `csrf_ob_handler()` do
nothing. They will be removed in a later major release.
