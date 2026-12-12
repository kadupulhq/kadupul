- Protect every legacy page with Symfony's CSRF token manager instead of
  csrf-magic. A page renders one session-bound token, `include/csrf.js` adds it
  to same-origin POST forms and as an `X-CSRF-Token` header on same-origin
  unsafe XHR and `fetch` requests, and the bootstrap refuses any request whose
  method is not GET, HEAD, OPTIONS or TRACE without a valid token before page
  code runs, with the existing expired-token redirect. PUT, PATCH and DELETE are
  now checked as well as POST. The token is replaced when the session ID changes
  at login and expires with the session rather than after two hours. The login
  form uses Symfony's stateless `authenticate` token and needs same-origin
  evidence from the browser. See `docs/migrations/csrf-symfony.md` and
  `UPGRADING.md`.
