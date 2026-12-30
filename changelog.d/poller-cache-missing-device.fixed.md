- Rebuild Poller Cache no longer refuses the whole run when a data source
  references a device row that no longer exists; those sources are skipped and
  rebuild continues for the rest.