- Rebuild Poller Cache no longer refuses the whole run when a data source
  references a device row that no longer exists; those sources are skipped,
  logged under PCACHE, their selected stale cache rows are removed, and
  rebuild continues for the rest.