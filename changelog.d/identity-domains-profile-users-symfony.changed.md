- Serve user domain, account profile, user and user group administration
  through Symfony controllers and Twig templates behind the native session
  firewall and `RealmVoter` checks. `user_domains.php`, `auth_profile.php`,
  `user_admin.php` and `user_group_admin.php` forward compatible GET links,
  while `/account/profile/legacy` preserves CSRF-protected `update_data`
  client setting writes. A plugin's own profile tab is shown in a frame, so its
  scripts see only the tab's own document.
