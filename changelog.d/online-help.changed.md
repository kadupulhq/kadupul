- The online help map moved out of `lib/documentation.php`. After bootstrap,
  plugins can replace `cacti_documentation_url($page)` with
  `(new \Kadupul\Platform\Infrastructure\Legacy\OnlineHelp())->url($page)`.
  Symfony services can inject `OnlineHelp`. The `help_page` hook and
  documentation destinations are unchanged.
