- Remove PHP 8.5 and 8.6 deprecations from the database layer, the session
  handlers and the bundled php-gettext reader: connections are tracked by
  `spl_object_id()`, MySQL options use the `Pdo\Mysql` constants, the session
  handlers implement `create_sid()` and `validateId()`, and the php-gettext
  constructors no longer return values. Database sessions now reject a newly
  generated session ID that is already stored and replace a presented ID too
  long or malformed to store; other behaviour on PHP 8.4 is unchanged.
