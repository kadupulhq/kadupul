- Serve the log viewer (`clog.php`, `clog_user.php`), external link pages
  (`link.php`) and `help.php` from Symfony routes and Twig. Log purges now
  require a POST with a CSRF token, and the log exclusion filter runs within a
  bounded PCRE budget and withholds lines it cannot test.
