- Set `session.cookie_secure = 1` in the container image. A stack served over
  plain HTTP now sets `KADUPUL_INSECURE_HTTP=1` to opt out; see
  `docs/security-headers.md`.
