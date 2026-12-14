<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Logging from Symfony services

Symfony services, controllers, console commands and framework components log
through PSR-3: a class that needs to log asks for `Psr\Log\LoggerInterface` in
its constructor. The container's `logger` service is
`Kadupul\Platform\Infrastructure\Logging\OperatorLogger`. It writes to the
destinations that `cacti_log()` uses, so operators keep reading one log.

Legacy code still calls `cacti_log()`. Neither path replaces the other, and both
write the same line format.

## Where records go

Before this change, FrameworkBundle's default logger wrote warnings and errors
to standard error, which ended up in the web server's error log or the
terminal, and dropped everything below a warning. Records now go to the
destination that the **Log Destination** setting on the General settings tab
selects, read from the local database's `settings` table:

- the log file, `path_cactilog` or `log/cacti.log`, which **Utilities > View
  Log** shows;
- syslog or the Windows Event Log, using `cacti_log()`'s rules: errors when
  `log_perror` is on, warnings when `log_pwarn` is on, and notices when
  `log_pstats` is on (info and debug lines are not sent);
- or both.

Each record is one line in the `SYMFONY` category:

```text
03/04/2026 05:06:07 - SYMFONY ERROR: Report request failed. class=RuntimeException source=Reports.php:12 {"pid":4242}
```

The date follows the date format settings. The marker comes from the PSR-3
level. The message has its `{placeholders}` filled from the context. The
context entries that no placeholder used follow as JSON, with the process id
(`pid`), so the lines from one request or command can be grouped. Control
characters are escaped as they are in `cacti_log()`, so a value cannot start a
forged line.

## Levels and the log level setting

| PSR-3 level | Marker | Written when **Generic Log Level** is |
| --- | --- | --- |
| emergency, alert, critical, error | `ERROR:` | anything but NONE |
| warning | `WARNING:` | anything but NONE |
| notice | `NOTICE:` | MEDIUM, HIGH or DEBUG |
| info | `INFO:` | HIGH or DEBUG |
| debug | `DEBUG:` | DEBUG |

NONE writes no file lines, which is also what `cacti_log()` does. DEVEL passes
only the lines that are always written, as it does for `cacti_log()` callers.
The log viewer's Errors, Warnings and Debug filters select the matching
markers.

The level is read once for each logger instance. Symfony resets the logger
between Messenger messages; another long-running command picks up a changed
level on its next run.

Requests that end in a client error, such as a missing route, a malformed
request or denied access, are logged as notices rather than errors (see
`framework.exceptions` in `config/packages/framework.yaml`). This means that
probes for missing pages cannot flood the log with `ERROR` lines. Server errors
stay at critical.

## Secrets

What the logger guarantees:

- **Secret-named keys, at any depth.** A context value is written as
  `[redacted]` when its key names a secret: keys containing password,
  passphrase, secret, token, credential, authorization, cookie, session, sessid,
  api key, private key, csrf or dsn, and the exact keys `pass`, `pw`, `pwd`,
  `sid`, `otp` and `params` (where Doctrine's debug logging puts bound query
  values). Matching ignores case and punctuation, so `X-Auth-Token` and
  `PHPSESSID` are covered. `SensitiveParameterValue` objects are always
  redacted.
- **Exception messages are omitted.** A Throwable among the context's
  top-level values is written as class, file name and line. Its message, and
  the message of every previous exception, including the shortened form that
  Symfony's error handling writes for anonymous class names, is replaced with `[exception message withheld]` wherever it
  appears: in the record's message text and in every string value, Stringable
  value and nested array value. This covers Symfony's "Uncaught PHP Exception"
  record, which puts the message in its text. Messages shorter than four bytes
  are left alone, because replacing them would mangle the surrounding words.
- **Console arguments are omitted.** `ConsoleErrorLog` replaces Symfony's
  `console.error_listener`. A failed command is logged by command name and
  exception location only, never with its options, arguments or exception
  message, and a non-zero exit code at debug level by command name and code.

What it does not guarantee:

- A secret that a caller writes into its own message text, or puts under a
  neutral key such as `url` or `value`, is written. Callers must keep secrets
  out of both.
- An exception message is recognized only when the exception is a top-level
  value of the same record's context; one nested inside a context array is
  rendered by class and location but its message is not searched for. Text copied from an exception into a record that does not
  carry the exception is written as given.
- A value converted to a string by the caller before logging, for example a
  serialized object, is not inspected.

## When the log cannot be written

Logging never fails the request or command, even when a logged object's
`__toString()` throws. If the settings cannot be read or
the log file cannot be appended (missing directory, permissions), errors and
warnings are written to PHP's `error_log` instead, prefixed with `SYMFONY`.
That is where they went before this change. Lower levels are dropped.

A record raised while another record is being written, such as a query that
the settings connection logs, is not written to the database destination. That
prevents recursion. If it is a warning or error, it goes to `error_log`.

## For developers

- Inject `Psr\Log\LoggerInterface`. Do not call `cacti_log()`, `error_log()` or
  `OperatorLog` from new Symfony code. `OperatorLog` stays for code that must
  write a specific legacy category on the main database's settings, such as the
  alerting worker.
- Use a constant message with `{placeholders}` and put values in the context.
  Keep ids, counts, classes and fixed reasons in the context, not request bodies.
- `OperatorLoggerTest` covers level mapping, verbosity, the log viewer's own
  filter (`determine_display_log_entry()`), redaction, withheld exception
  messages in a real failing request and console command, failure fallback,
  recursion and the container wiring.

## Rollback

Remove the `logger`, `Psr\Log\LoggerInterface` and `console.error_listener` aliases from
`config/services.yaml` and the `framework.exceptions` block from
`config/packages/framework.yaml`, then clear the cache. FrameworkBundle then
registers its standard-error logger again. No schema, setting or stored data
changes.
