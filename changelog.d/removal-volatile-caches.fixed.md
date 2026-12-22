- Delete graphs and data sources on MySQL 9.7, which refuses changes to the hourly
  statistics caches inside a transaction. The caches are now cleared after the
  removal has been saved, and stay when it has not. A cache that cannot be cleared
  is logged.
- Log a graph or data source removal that failed after a remote collector was
  already changed, so that the collector can be reconciled.
