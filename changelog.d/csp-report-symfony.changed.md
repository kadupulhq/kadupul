- Serve CSP violation reports through Symfony. `csp_report.php` now forwards to
  the anonymous `app.php/csp-report` route, which keeps the 16 KB body limit,
  the 405, 400 and 204 replies and the 30 reports per address and minute, and
  keeps its counters in a Symfony rate limiter under `var/` instead of the
  system temporary directory.
