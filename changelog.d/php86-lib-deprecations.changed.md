- Remove PHP 8.5 and 8.6 deprecations from the legacy libraries: constructors
  and destructors no longer return values, `cacti_http()` reads response
  headers through `http_get_last_response_headers()`, and the error handlers
  no longer reference the removed `E_STRICT` level. Behaviour on PHP 8.4 is
  unchanged.
