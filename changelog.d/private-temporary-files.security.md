- Write developer debug output to the log directory, keep the net-snmp disk
  script counters in a directory only the poller account can write (on
  Windows, a `kadupul` folder under the account's LOCALAPPDATA rather than the
  possibly shared temporary directory), write downloaded packages to an
  exclusive temporary file, and read template and package uploads only when
  PHP reports them complete.
