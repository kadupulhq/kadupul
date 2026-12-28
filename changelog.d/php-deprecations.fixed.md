- Restore the error reporting level and error handler after data source
  statistics, data source checks and Boost run, so later errors in the same
  process are reported again.
- Stop PHP deprecation messages from empty command output in ping checks, the
  installer's PHP checks and `splice_rrd.php`, and from an unset date separator
  under PHP 8.5.
- Run the installer's PHP checks without a shell, and let them finish when PHP
  has no `php.ini` file.
- Keep the output of an SNMP command or installer check that a signal ended,
  and report it as a failed command instead of stopping with an error.
