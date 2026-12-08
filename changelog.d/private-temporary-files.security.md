- Write developer debug output beside the configured log file (or in the
  installation's log directory), keep the net-snmp disk script counters in a
  directory only the poller account can write (on Windows, a `kadupul` folder
  under the account's LOCALAPPDATA rather than the possibly shared temporary
  directory), and read template and package uploads only when PHP reports them
  complete. A failed upload now shows an error, and a package import never
  falls back to an earlier package held in the session. When the disk scripts
  cannot use a private state directory they log a warning with the reason, at
  most once an hour.
