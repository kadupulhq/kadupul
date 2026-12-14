- Log from Symfony services and framework components through PSR-3 into the
  configured cacti.log and syslog destinations, in the `SYMFONY` category and
  the existing line format. Notice, info and debug records follow the Generic
  Log Level setting. Context values under secret-named keys are redacted, and
  exception messages and console command arguments are left out.
  Warnings and errors go to PHP's error log only when the log cannot be written.
  Client errors such as missing routes are logged as notices.
