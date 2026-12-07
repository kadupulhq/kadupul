# 0015: Replace legacy authentication with Symfony Security

## Status

Accepted by maintainer decision on 2026-12-07. Supersedes
[0010](0010-symfony-security-authentication.md). Main only; `lts/1.2` keeps its
legacy authentication. The staged delivery is in the
[replacement plan](../migrations/symfony-security-replacement-plan.md). Items
under "Decisions still open" need maintainer confirmation before the stage that
depends on them.

## Context

ADR 0010 adopted Symfony Security in stages while identity stayed in the legacy
PHP session, the `cacti_remembers` token format was reproduced byte for byte, and
the 22 authentication plugin hooks kept their names and call shapes. That design
keeps two implementations of credential issuance alive for as long as any legacy
page exists, and the [inventory](../migrations/authentication-inventory.md) shows
how much of each implementation is duplicated (`SharedSession`,
`LegacyBrowserAuthentication`, the native session handlers, the native
lockout/complexity/credential facades and their Symfony counterparts).

The maintainer decided to remove the legacy authentication framework from `main`
and use Symfony Security as the only implementation, accepting a forced re-login
at upgrade and a breaking plugin API change.

## Decision

1. **Sessions.** Symfony's session and its security token replace the legacy
   payload (`sess_user_id`, `sess_user_credential`, `sess_remember_token` and
   related keys). Symfony's RememberMe handler replaces `cacti_remembers` and
   `user_auth_cache`. Every user signs in again after the upgrade, and old
   remembered-login cookies are ignored. The legacy session, shared-session and
   remembered-login code is deleted once nothing calls it.

2. **One user model at the security boundary.** `AccountUser` is an immutable
   snapshot of a `user_auth` row: id, username, account realm, password hash,
   enabled and locked flags, the guest marker and the credential generation
   (`CredentialGeneration`, resolved from `settings_user` exactly as today). Its
   identifier is the numeric user id, because a username is unique only within a
   realm. A DBAL user provider loads it by id; login authenticators resolve a
   username and realm themselves and hand the provider the id.

3. **Revocation stays generation-based.** `AccountUser` implements
   `EquatableInterface`. When Symfony refreshes the user from the session on each
   request, the stored snapshot is equal to the fresh row only when the id,
   username and realm match, the account is not locked, it is enabled (the guest
   account may be disabled, as today), and the credential generation matches.
   Otherwise Symfony drops the token, which ends the session. Password change,
   Logout Everywhere and a lockout therefore end every other session on that
   session's next request, as `auth_session_check_eligibility()` does now. Two
   differences are intentional and stricter: a change of username or account
   realm, and a change of which account the `guest_user` setting names, also end
   the session. RememberMe includes the credential generation in its signature,
   so the same events invalidate remembered logins; open decision 2 covers the
   per-device properties of the current token that a signature alone does not
   keep. The user checker rejects locked and disabled accounts after credentials
   are verified and before any authenticator (including RememberMe and Basic)
   issues a token, so a refusal does not reveal account state earlier than a
   wrong password would.

4. **Session ID rotation.** The main firewall uses Symfony's `migrate` session
   fixation strategy. Each authentication step (password, the second factor,
   Basic, RememberMe restore, guest entry) migrates the session ID, and so does a
   privilege change of the current user (password change, realm or group change
   applied to the signed-in account).

5. **Passwords.** The hasher configured for `AccountUser` (`PhpPasswordHasher`)
   calls PHP's `password_hash()` with `PASSWORD_DEFAULT` on the raw password bytes, as every
   current caller does. It does not use Symfony's `auto` hasher, because that
   prehashes long or NUL-containing bcrypt input and would produce hashes older
   releases cannot verify. `migrate_from: [legacy_md5]` accepts the unsalted MD5
   format; a successful login with an MD5 hash, or with a hash that
   `password_needs_rehash()` flags, is rehashed through `PasswordUpgraderInterface`
   (local accounts only, as before).
   The upgrader writes through the existing transaction that keeps the credential
   generation, so a rehash never logs other sessions out. Verification of a hash
   that `password_get_info()` does not name (MD5, `crypt()` formats, empty or
   invalid) still does padding work at the current default cost before it calls
   `password_verify()`. An account with no stored hash must get the same padding
   from the login authenticator, because Symfony refuses it before hashing.

6. **Login policy kept as behavior.** The local login authenticator keeps the
   1000 ms timing floor (`auth_login_timing_floor_ms`), dummy verification for
   unknown users, the authoritative lockout counters (`secpass_lockfailed`,
   `secpass_unlocktime`, per username and realm, with timed unlock), forced
   password change, complexity and history rules, the guest account policy and
   `user_log` rows with the same result codes. Rate limiting through
   `login_throttling` with the existing `SymfonyLoginRateLimiter` stays additive:
   it never changes the lockout counters, it checks the address bucket (IPv4-mapped
   IPv6 canonicalized) before it allocates a username bucket, and it fails closed
   when its storage is unavailable.

7. **External methods.** LDAP (methods 3 and 4) moves to `symfony/ldap` behind
   the existing `DirectoryAuthenticator` port and keeps the TLS requirement,
   search-then-bind and direct bind, group checks, realm `1000 + domain_id`,
   creation from the template account, the guest fallback and non-disclosing
   errors. Web-server Basic authentication is a custom authenticator that trusts
   only `REMOTE_USER`, then `REDIRECT_REMOTE_USER`; the `Authorization` header and
   `PHP_AUTH_USER` never authenticate.

8. **Second factor.** A time-based one-time password (RFC 6238) step is built in
   the repository on Symfony's authenticator system, without a 2FA bundle. After
   the first factor succeeds for an enrolled account, the firewall holds a
   restricted token that grants nothing except the verification route; the
   verification authenticator issues the full token and migrates the session ID.
   Open design points are listed below.

9. **Every page behind the firewall.** Every remaining legacy page is served
   through the Symfony front controller. A catch-all route hands the request to a
   legacy page controller after the firewall and `access_control` have run, and
   realm checks for the page go through the existing `RealmVoter`.
   `include/auth.php` shrinks to reading the authenticated user from that
   handoff. `include/global.php` refuses a web request that did not arrive through
   the front controller, so a direct request to a legacy `.php` file fails closed
   even on a misconfigured web server. CLI, poller, remote collector and other
   non-web paths do not depend on the firewall.

10. **The guest account.** Guest entry is an authenticator that runs only on
    pages marked guest-capable, issues a token with `ROLE_GUEST` (never
    `ROLE_USER`) and is still subject to the page's realm check. A guest token on
    a page that is not guest-capable is treated as unauthenticated. The guest may
    not open the profile page, as `include/auth.php` enforces today. A disabled
    guest account serves guest pages but cannot sign in with its password; the
    user checker admits it only for a token marked as guest entry.

11. **CSRF.** Login, logout, password change and the second-factor form use
    Symfony CSRF tokens. Logout is POST only. csrf-magic is removed from each form
    as it moves to Symfony.

12. **REST routes.** Any route under `/v1` sits behind a stateless firewall and an
    `access_control` rule that requires full authentication, so a new API route is
    denied unless it is explicitly opened.

13. **Plugin hooks become events.** The 25 authentication hooks (the 22 in ADR
    0010 plus `get_template_account`, `nav_login_before` and `nav_login_after`) are
    removed. Their replacements are Symfony's `CheckPassportEvent`,
    `LoginSuccessEvent`, `LoginFailureEvent` and `LogoutEvent`, plus custom events
    where Symfony has none. The mapping is in the plan; the stage that removes the
    hooks adds it to `docs/upgrading-authentication.md`, `VERSIONING.md` and the
    changelog. This is a breaking plugin API change.

14. **Packages.** `symfony/security-bundle`, `symfony/ldap` and
    `symfony/rate-limiter` (all `7.4.*`) are already required. No other
    authentication dependency is added without a further decision.

## Consequences

- One issuer of credentials. The duplicated session bridge, native facades and
  their compatibility tests are deleted in the last stage.
- Upgrade signs everyone out once and drops remembered logins. Rolling the
  application back does not restore sessions: legacy releases cannot read Symfony
  session tokens, so a rollback signs everyone out again. Password hashes and
  credential generations stay in their current formats, so rollback does not
  lock anyone out.
- Plugins that use any of the 25 hooks stop working until they subscribe to the
  replacement events. This forces a major version under `VERSIONING.md`.
- Every legacy page request goes through the kernel. Web server configurations
  change (shipped examples, the Docker image and the documentation), and the
  per-request cost of booting the kernel applies to legacy pages.
- The guest account becomes an explicit role, so guest access is decided by
  route configuration plus the realm check, never by a page-level flag alone.

## Decisions still open

These change security behavior beyond the maintainer's decisions and are not
assumed. Each blocks only the stage named.

1. **Second factor design (stage b).** Proposed: TOTP with SHA-1, six digits,
   30-second steps and one step of drift; replay refused by storing the last
   accepted step; the secret encrypted at rest (there is no shared application
   encryption key today, so the key source needs a decision); ten single-use
   recovery codes stored as password hashes;
   enrollment by the user from the profile; reset by an administrator with the
   user management realm; optional per account, with a setting to require it for
   local accounts. Needs a schema addition (a `user_auth_tfa` table) through the
   installer. Enrollment shows the `otpauth://` URI and key as text, because a QR
   code needs a new dependency.
2. **Remembered-login token properties (stage c).** The current token has four
   properties that Symfony's signature cookie does not: it is bound to the client
   address; logging out on one device deletes that device's row; each restore
   deletes the token and issues a new one, so a copied cookie works at most once;
   and forging one needs a database row, not only `APP_SECRET`. Proposed: use
   Symfony's persistent token provider (series and token, rotated on each use,
   deleted at logout) on a new table, with the credential generation still in the
   signature and an address check on the RememberMe passport. The alternative is
   the signature cookie alone, which drops all four properties.
3. **Plugin subscription mechanism (stage b).** Legacy plugins register hooks in
   `plugin_hooks`; they have no way to register Symfony listeners. Proposed:
   an enabled plugin may ship an event subscriber class named in its `INFO`
   file, registered when the container is rebuilt after enable or disable.
4. **Legacy page execution (stage d).** Proposed: the legacy page controller
   requires the page script in-process after the firewall, with a shutdown
   handler that saves the session when a page calls `exit`. The alternative is
   the isolated worker pattern used for plugin menus, which is slower and loses
   streamed output.

## Alternatives

- **ADR 0010 (legacy session as the identity store).** Superseded by the
  maintainer's decision; it keeps two credential issuers until the last page moves.
- **Symfony's `auto` password hasher.** Rejected; see decision 5.
- **The signature RememberMe cookie alone.** It revokes on a generation change
  but loses per-device logout, single use and address binding; see open
  decision 2.
- **scheb/2fa-bundle.** Excluded by the maintainer.
