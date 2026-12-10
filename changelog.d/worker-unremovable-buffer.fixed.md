- Device, data input, data query, installer and poller cache rebuild workers
  no longer run until their timeout when an output buffer cannot be removed.
  They stop at that buffer, and each worker that discards its output reports
  failure.
