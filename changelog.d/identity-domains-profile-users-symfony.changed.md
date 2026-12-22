- Serve user domain, account profile, user and user group administration
  through Symfony controllers and Twig templates behind the native session
  firewall and `RealmVoter` checks. `user_domains.php`, `auth_profile.php`,
  `user_admin.php` and `user_group_admin.php` forward compatible GET links,
  while `/account/profile/legacy` preserves CSRF-protected `update_data`
  client setting writes. A plugin's own profile tab is shown in a frame with its
  own document. There, inline scripts and jQuery are not available, and
  `auth_profile.php` no longer accepts the tab's saves: a plugin must load its
  scripts from files and send its forms to a page of its own.
- The user and user group pages no longer run the plugin hooks that print legacy
  HTML: `user_admin_action`, `user_admin_tab`, `user_admin_run_action`,
  `user_admin_edit` and their `user_group_admin_*` counterparts, so a plugin
  cannot add tabs or actions there yet. The hooks that check, save and remove
  users and groups still run.
- The permission lists of a user or group show 30 rows a page, without the graph
  count and the template selector, and no longer start with "Show Exceptions"
  ticked. Passwords are checked when the form is saved, not while typing.
- When a setting of a user, a user group or the account profile has an invalid
  value, the form stores none of its settings. The old pages stored the valid
  ones.
