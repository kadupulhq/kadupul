- Serve the log viewer (`clog.php`, `clog_user.php`), external URL link pages and `help.php` from Symfony routes and Twig. Log purges now
  require a POST with a CSRF token, and the log exclusion filter runs within a
  bounded PCRE budget and withholds lines it cannot test. Operator-installed
  content keeps the native `link.php` renderer.
