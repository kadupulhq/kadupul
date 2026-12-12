- Mark the session and remember-me cookies `Secure` in the container image, also
  behind a TLS-terminating proxy, through one shared setting. A stack served over
  plain HTTP sets `KADUPUL_INSECURE_HTTP=1` to opt out; see
  `docs/security-headers.md`.
