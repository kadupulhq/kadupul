- Serve user domain, account profile, user and user group administration
  through Symfony controllers and Twig templates behind the native session
  firewall and `RealmVoter` checks. `user_domains.php`, `auth_profile.php`,
  `user_admin.php` and `user_group_admin.php` forward compatible GET links,
  while `/account/profile/legacy` preserves CSRF-protected `update_data`
  client setting writes. A plugin's own profile tab is shown in a frame with its
  own document. There, inline scripts and jQuery are not available, and
  `auth_profile.php` no longer accepts the tab's saves: a plugin must load its
  scripts from files and send its forms to a page of its own.
