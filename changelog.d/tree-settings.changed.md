- Serve the tree settings, the editing lock, the list order and the Delete,
  Publish, Un-publish and Un-lock actions through Symfony and Twig under
  `/graphing/trees`; `tree.php` keeps only the item editor. Every tree route
  and the item editor's requests now check the account's tree permissions.
  Locking or unlocking a tree needs its owner or User Management, as Un-lock
  on the list does, so only they can edit its items, and saving settings
  needs the account's own lock. Changes carry a revision per tree (a changed
  tree answers 409 and nothing is written) and are audited. Posts of the old
  settings, bulk, order and lock forms answer 409.
