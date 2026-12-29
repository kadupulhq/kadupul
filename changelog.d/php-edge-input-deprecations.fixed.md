- Stop PHP 8.4 and 8.5 deprecation messages when a date separator or LDAP
  attribute is unset, a data script prints nothing, a discovery prefix length
  is fractional, or the basic authentication map file has a short line. Graph
  legends use `/` when no date separator is set.
- Keep reporting PHP deprecations when a legacy gettext library is selected.
  Loading one used to turn them off for the rest of the request.
- Match account names in the basic authentication map file exactly.
