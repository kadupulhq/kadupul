# Symfony Security replacement plan

This plan delivers [ADR 0015](../adr/0015-replace-legacy-authentication-with-symfony-security.md)
on `main`. It replaces the incremental plan in
[symfony-security-authentication.md](symfony-security-authentication.md), which
stays as the record of the earlier slices. `lts/1.2` is not affected.

## Stages

Each stage is one pull request on a `sonar/auth-symfony-<stage>` branch, testable
on its own, under about 20,000 changed lines. A stage that needs an earlier one
is stacked on it and says so in its description. Shared prerequisites merge first.

| Stage | Scope | Production behavior change | Depends on |
| --- | --- | --- | --- |
| 0 | ADR 0015, this plan, ADR 0010 marked superseded | None | None |
| a | `AccountUser`, the DBAL user provider and password upgrader, the `kadupul_password`/`legacy_md5` hashers, the user checker, and a deny-by-default `/v1` firewall. The native-session authenticator is unchanged. | Only `/v1` paths, none of which exist on `main` today | None |
| b | Symfony login (local), logout (POST), password change and forced change, the TOTP second factor with recovery codes, enrolment policy and its schema, `login_throttling`, the security events that replace the hooks and plugin subscriber discovery. Forms use the shared Symfony CSRF manager. Built on a `main` firewall that is not yet enabled for production routes. | Schema addition only; no sign-in change until stage e | a; the Symfony CSRF change for the token ID scheme |
| c | LDAP (methods 3 and 4) through `symfony/ldap`, the Basic (`REMOTE_USER`) authenticator, RememberMe with persistent tokens and its table, and guest entry | Schema addition only; no sign-in change until stage e | a, b |
| d | The catch-all legacy page route, the worker that runs each page with an explicit identity handoff, the `include/global.php` front-controller guard, and updated web server examples, Docker image and documentation, with a latency measurement. Legacy authentication still decides inside the page. | Deployment: web server configuration must route `.php` requests to the front controller | a |
| e1 | Cut-over: Symfony session enabled, the `main` firewall covers every route including legacy pages, `include/auth.php` reads the authenticated user, realm checks go through `RealmVoter`, `ConsoleAccess` and related contracts read the security token | Forced re-login, old remembered logins ignored, plugin hooks removed | b, c, d |
| e2 | Delete the legacy authentication code and its compatibility tests | None beyond e1 | e1 |

Stages b and c add authenticators that only functional tests reach until e1
turns them on. This keeps one issuer of credentials in production at every point:
there is no release in which both the legacy code and Symfony issue logins.

## What each stage must prove

Every stage runs the full authentication suites (`tests/Unit/Security/Auth`,
`tests/Symfony` identity and security tests), the Symfony functional tests,
PHPStan, deptrac with `--fail-on-uncovered`, the `tests/security` verifiers and
inventories (regenerated only through their generators), and
`python3 tools/changelog.py check`. Stages b to e also run the installed-app
behavior harness (`tests/Support/Behavior/harness.py`) and the Playwright login,
logout and second-factor flows in Docker with MariaDB.

Legacy tests that assert behavior are kept until the behavior moves; then each is
replaced by a Symfony-level test that asserts the same outcome, and the
replacement is named in the pull request.

## Audit findings and required regression tests

| Requirement | Mechanism | Stage | Regression test |
| --- | --- | --- | --- |
| Logout Everywhere, password change and lockout end other sessions | `AccountUser::isEqualTo()` compares the credential generation, locked and enabled state on every refresh | a (mechanism), e1 (live) | Equality matrix (a); live session revocation in the functional suite (e1) |
| The same events end remembered logins | Persistent tokens with the credential generation in the signature; the user checker rejects locked and disabled accounts | c | Remember-me revocation after each event; logout on one device revokes only that token; a rotated token cannot be reused |
| Session ID changes on login and on the second factor | `session_fixation_strategy: migrate`; the verification authenticator is a separate authentication | b | Session cookie value differs after each step; the restricted token reaches nothing but verification; code attempts are rate limited |
| Lockout and disabled accounts rejected on every request | Equality check plus the user checker | a (mechanism), e1 (live) | Checker and equality tests (a); the stage a firewalls are stateless, so nothing refreshes a session until e1 |
| Guest never bypasses the page realm | `ROLE_GUEST` plus `RealmVoter` on every page; no guest access to the profile | c, e1 | Guest denied on a realm it lacks, on a guest-capable page, and on the profile; a disabled guest cannot sign in with its password (a) |
| Basic trusts only the web server | Authenticator reads `REMOTE_USER`, then `REDIRECT_REMOTE_USER` | c | Spoofed `Authorization` and `PHP_AUTH_USER` without `REMOTE_USER` stay anonymous |
| LDAP filter escaping and non-disclosure | `Ldap::escape()` with the filter flag; one failure message for every directory error | c | Injection usernames; identical messages for unknown user, bad password and server error |
| 1000 ms timing floor and dummy verification | Kept in the local authenticator, wrapping the whole passport check | b | Floor present for success, wrong password, unknown user, locked, disabled and empty-hash accounts |
| Rate limit ordering | `SymfonyLoginRateLimiter` through `login_throttling`, address first | b | No username bucket created once the address bucket is exhausted; IPv4-mapped equivalence; lockout counters unchanged by a 429 |
| `/v1` behind the firewall, deny by default | `api` firewall and `access_control` | a | Access map requires full authentication for `/v1` and below |
| Direct legacy `.php` requests pass the firewall | Catch-all route plus the `include/global.php` guard; the worker accepts identity only from the controller | d | A web request that bypasses the front controller is refused; a worker-supplied identity is ignored |
| Collector, poller and CLI do not depend on the firewall | The guard applies only to web SAPIs; collector endpoints keep their own checks | d | CLI bootstrap and the remote agent still work |

## Plugin hooks and their replacement events

| Hook | Replacement |
| --- | --- |
| `login_process` | `CheckPassportEvent` (a listener may resolve the credentials badge) |
| `login_options_navigate` | `LoginSuccessEvent::setResponse()` |
| `logout_pre_session_destroy` | `LogoutEvent`, listener priority above 0 |
| `logout_post_session_destroy` | `LogoutEvent`, listener priority below 0 |
| `custom_logout_message` | `LogoutEvent::setResponse()` |
| `custom_login`, `login_title`, `login_before`, `login_after`, `login_realms` | `LoginFormEvent` (custom): title, realm choices, markup before and after the form, or a replacement response |
| `custom_password`, `change_password_title` | `PasswordChangeFormEvent` (custom) |
| `custom_denied` | `AccessDeniedPageEvent` (custom), dispatched by the access denied handler |
| `auth_alternate_realms` | `PageRealmMapEvent` (custom), dispatched when the page-to-realm map is built |
| `get_template_account` | `TemplateAccountEvent` (custom) |
| `copy_user`, `user_remove` | `UserCopiedEvent`, `UserRemovedEvent` (custom) |
| `nav_login_before`, `nav_login_after` | `GuestMenuEvent` (custom) |
| `auth_profile_update_data`, `auth_profile_tabs`, `auth_profile_run_action`, `auth_profile_reset`, `auth_profile_reset_value`, `auth_profile_save` | `ProfileTabsEvent`, `ProfileActionEvent`, `ProfileSaveEvent`, `ProfileResetEvent` (custom) |

Failed logins also dispatch `LoginFailureEvent`, which no hook covered before.
`AuthenticationHookInventoryTest` is replaced in e1 by a test that pins this table.

## Rollout

1. Merge stages 0, a, b, c and d in that order. None of them changes who can sign
   in. Stage d requires the web server change; its release notes say so, and an
   unchanged server configuration fails closed (the guard refuses direct
   requests) rather than open.
2. Release e1 as a major version. Release notes state: every user signs in again;
   remembered logins are dropped; plugins using any hook in the table above must
   be updated; the web server must already route through the front controller.
3. Release e2 after e1 has been in a release without a regression report.

## Rollback

- Stages a, b, c: revert the code. Nothing is stored in a new format.
- Stage d: revert the code and the web server configuration together. Reverting
  only the configuration is safe (the guard fails closed); reverting only the
  code leaves the old direct execution path, as before d.
- Stage e1: an application rollback does not restore sessions. Legacy releases
  cannot read Symfony's session token, so every user signs in again, and
  RememberMe cookies issued after e1 are ignored. Password hashes and credential
  generations keep their formats, so no account is locked out by the rollback.
  If the second factor was enrolled after e1, a rollback ignores it until the
  version is restored; the release notes must say so. Any schema addition (the
  second factor table) is additive and stays in place.
- Stage e2: roll back to e1. Rolling back further than e1 has the consequences
  listed for e1.

## Decisions taken

The maintainer decided the four open points on 2026-12-07; ADR 0015 decisions 8,
9, 13 and 15 record them. In short:
- TOTP with recovery codes, enforceable by site setting and group policy with a
  grace period.
- Persistent RememberMe tokens; the address binding is dropped.
- Plugin event subscriber classes from enabled plugins.
- Legacy pages in a worker.

The maintainer settled the remaining second-factor and plugin points on
2026-12-07; ADR 0015 decisions 8 and 13 record them:
- 5 wrong codes per account in 15 minutes; wrong codes count toward the account
  lockout. The half-signed-in step expires after 5 minutes.
- 10 hashed one-time recovery codes, regenerated on demand. An administrator
  can reset a user's second factor, and the user enrols again at the next login.
- The grace period runs from when the policy is turned on, with one deadline
  for everyone in scope, stored with the policy.
- A dedicated key file in the existing secret-key location, generated at
  install and upgrade and never derived from `APP_SECRET`. A resumable CLI
  command rotates it and keeps the old key until re-encryption finishes.
- Plugin subscriber discovery fails closed when the enabled-plugin list cannot
  be read. Enabling or disabling a plugin clears the local container cache;
  remote collectors rebuild when sync shows a changed plugin list.

Stage b is published in two parts: b1 (local sign-in, logout and password
change) and b2 (second factor and plugin events).

CSRF for these forms comes from the separate Symfony CSRF replacement.
