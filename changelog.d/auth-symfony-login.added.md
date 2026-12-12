- Add the Symfony sign-in firewall for local accounts: the login form, a POST
  logout with a CSRF token, and the password change. It keeps the one-second
  login timing floor, the dummy hash for unknown accounts, the
  `secpass_lockfailed` lockout as the only account lock, the forced password
  change, `user_log` auditing and the post-login landing page. Login rate
  limiting answers 429 without counting toward the lockout, and a password
  change ends every other session through the credential generation while this
  one continues under a new session ID. The firewall is reachable only in the
  test environment until the cut-over stage.
