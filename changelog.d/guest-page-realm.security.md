- Apply each page's realm to the guest account and to signed-in users on
  pages that allow guest access, instead of admitting them before the realm
  check. Grant the guest account the realms of the pages it should see. A
  plugin page that allows guest access must register its file in a plugin
  realm; one with no realm entry is now refused for everyone.
