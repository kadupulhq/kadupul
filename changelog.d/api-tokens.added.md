- Add personal API tokens for the read-only API under `/v1` (ADR 0016). An
  account creates and revokes named tokens with an expiry date on its account
  page, and administrators manage them with `kadupul:user:api-token-create`,
  `-list` and `-revoke`. Only a hash is stored. A token has no more permissions
  than its account and ends with a password change, Logout Everywhere or a
  locked or disabled account. No `/v1` resources exist yet.
