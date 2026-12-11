- Deprecate the csrf-magic functions and names that third-party plugins use:
  `csrf_get_tokens()` returns the Symfony page token, `csrf_check()` validates
  the current request, `csrf_conf()`, `csrf_startup()` and `csrf_ob_handler()`
  do nothing, the `__csrf_magic` field is read as an alias of `_csrf_token`, and
  `csrfMagicToken` is an alias of `csrfToken`. Use `kadupul_csrf_token()`, or
  rely on `include/csrf.js`, which sends the token without plugin code.
