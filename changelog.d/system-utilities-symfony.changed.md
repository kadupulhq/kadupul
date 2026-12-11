- System Utilities is now a Symfony page at `app.php/utilities`, and
  `utilities.php` only forwards there. Each maintenance action (Rebuild Poller
  Cache, Rebuild Resource Cache, Purge Data Source Statistics, Rebuild SNMP
  Agent Cache, Clear User Log and Purge Notification Log) runs only from the
  menu's POST form with a Symfony CSRF token. Old `utilities.php?action=...`
  links open the Symfony view that replaced each view, or the menu for a
  maintenance action; an old form POST answers 409 and changes nothing. Log
  viewing, clearing and purging move to the Log Administration page
  (`clog.php`), which requires the Log Administration permission. Plugin
  utility entries, actions, Technical Support tabs and version rows keep their
  hooks.
