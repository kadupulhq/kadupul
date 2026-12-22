- Offer the External profile for a data source again, start a new one with the
  default profile and without a maximum, and accept a hyphen in an item name and
  an empty field that no data template asks for.
- Let a data source change a device field that its data template leaves open, and
  report a data source save that a table did not take as failed.
- Run the plugin hook `data_source_action_bottom` and update the SNMP agent after
  a bulk action on data sources.
