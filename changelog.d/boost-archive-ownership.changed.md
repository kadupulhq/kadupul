- Scheduled Boost runs now own the archive tables they claim: workers no longer
  delete archive rows, and the master drops exactly the claimed tables after
  every partition succeeds, or keeps them for the next run, which reads them
  again in full. Samples for a data source RRDtool refuses return to the Boost
  queue and stay under the dead-letter limits. A new run waits for earlier
  Boost processes to exit before claiming archives, and claims whole archives,
  oldest first, only up to "Maximum Records" queued rows, so a backlog larger
  than that drains over consecutive runs instead of failing each one. Schema
  1.2.42 converts `poller_output_boost_local_data_ids` to InnoDB keyed by
  partition, keeping its rows. See ADR 0013 for the recovery contract and rollback steps.
