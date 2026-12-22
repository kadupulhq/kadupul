- Ask on the New Graphs page for the device values that a Data Template leaves
  open, such as the SNMP community. A credential that the template stores is not
  shown or logged, and leaving its field blank keeps it. Values that a Data
  Input refuses are named and asked for again with the other answers, except
  that a credential has to be typed again, and only what the templates leave
  open is taken from the form. A page past the end of a Data Query shows its
  first page, and a numeric parameter name in the address no longer causes an
  error.
- Leave the data source trace out of the log when a page creates or changes data
  sources, because it can hold credentials. The poller and the command line
  tools still write it.
