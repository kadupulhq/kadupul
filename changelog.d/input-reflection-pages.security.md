- Encode request values that console pages write back into page scripts,
  links, redirects and SQL: the session refresh script and page action are
  JSON-encoded, search text in pagination links is URL-encoded, and identifier
  filters in the utilities views are bound or cast to integers.
