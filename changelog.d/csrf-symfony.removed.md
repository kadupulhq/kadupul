- Remove csrf-magic, its output rewriting, the CSRF secret (`$path_csrf_secret`
  and `$path_csrf_web_root` in `include/config.php`, the `csrf_secret` setting
  and the installer step that created it) and `cli/refresh_csrf.php`, which a
  session-bound Symfony token makes unnecessary.
