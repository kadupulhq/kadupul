- Leave stored SNMP, LDAP search and mail passwords out of the settings and
  user domain forms; a blank field keeps the stored value, and the user domain
  form has a "Clear Stored Search Password" option to remove the LDAP search
  password. The mask on these fields shows only when a value is stored.
- The page realm check now also covers `auth_profile.php` (realm 20),
  `clog.php` (realm 18) and `clog_user.php` (realm 19). A guest session whose
  account lacks realm 7 now receives Permission Denied on the pages it allowed
  before; grant the guest account the realms of the pages it should see.
