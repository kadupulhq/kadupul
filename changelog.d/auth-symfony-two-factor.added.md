- Add optional time-based two-factor authentication (RFC 6238) to the Symfony
  sign-in firewall. A site setting or a group policy can require it by one
  fixed deadline. The sign-in step stays unauthenticated until the code
  verifies, and the session ID rotates at each step. Five codes per account
  per 15 minutes are allowed, and wrong codes count toward the lockout. Each
  account gets ten one-time recovery codes. Administrators can reset an
  account's second factor. Secrets are encrypted with a dedicated key file
  (`$path_two_factor_key`), which the installer and upgrade create and
  `kadupul:security:two-factor-key rotate` rotates. The firewall stays
  limited to the test environment until the cut-over stage.
