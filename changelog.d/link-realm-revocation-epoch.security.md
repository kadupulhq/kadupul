- Deleting an external link now advances the permission generation of every
  user who held its realm, directly or through a group, in the same
  transaction, so signed-in sessions reload their realm permissions on the
  next request.
