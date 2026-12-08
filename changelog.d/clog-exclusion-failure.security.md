- Keep a log line hidden from users who are not log administrators when the
  log exclusion pattern fails on it. A pattern that cannot be used (invalid,
  too long, or written without delimiters) now hides every line from those
  users and is reported once in the log, instead of once for each line; write
  the pattern with delimiters, for example `/(Admin|Login)/`.
