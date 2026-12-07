<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Trees: settings, lock, order and bulk actions

This main-only batch is the first of two for the Trees row of the
[Twig completion plan](twig-completion-plan.md). The tree list was already
served by `/graphing/trees` ([administration lists batch 20](administration-lists-batch-20.md));
this batch moves everything on `tree.php` except the item editor, which the
second batch moves with its drag-and-drop script and AJAX endpoints.

| Function | Legacy | Now |
| --- | --- | --- |
| Tree list | `tree.php` | `/graphing/trees`; `tree.php` forwards there with `filter`, `rows`, `page`, `sort_column` and `sort_direction` |
| New tree, tree settings (name, sorting type, Publish) | `tree.php?action=edit`, `action=save` | `/graphing/trees/new`, `/graphing/trees/{id}/edit` |
| Editing lock (Edit Tree, Finish Editing Tree) | `action=lock`, `action=unlock` | POST `/graphing/trees/{id}/lock`, `/graphing/trees/{id}/unlock` |
| Delete, Publish, Un-publish, Un-lock | `action=actions` | `/graphing/trees/actions/{delete\|publish\|unpublish\|unlock}` |
| Order (arrows, drag-and-drop on the list, Sort Trees Ascending/Descending) | `tree_up`, `tree_down`, `ajax_dnd`, `sortasc`, `sortdesc` | POST `/graphing/trees/{id}/move/{up\|down}`, `/graphing/trees/sort/{asc\|desc}` |
| Tree items (branches, devices, graphs, sites, branch sorting) | `tree.php?action=edit&id=` and its AJAX actions | Unchanged in this batch |

## Authorization and integrity

Every route checks console access and the Trees realm (4) through the reviewed
`TreeAccess` port before reading anything, then checks the account's tree
permissions for the tree involved, computed as `is_tree_allowed()` does: the
user's `policy_trees` with their tree exceptions, then each enabled group's
policy with its exceptions. A tree the account may not see answers 403 without
its name. Saves, locks, moves and bulk actions recheck the account, realm and
tree permissions inside their transaction on the primary collector, lock the
tree rows and are audited as `graphing.tree.<operation>`.

Changing a tree's settings, locking or unlocking it, deleting it or changing
its publication needs the tree's owner or an account with User Management
(realm 1) granted directly, as the legacy bulk confirmation required. One store
rule applies it, after the row lock and before any write, for the single-tree
routes and the bulk actions alike. Saving settings also needs the account's
own editing lock. Forms carry a Symfony CSRF token and a revision of the tree;
a tree changed since the form was shown answers 409 and nothing is written. A
selection holds 1 to 100 trees. A failure the store cannot confirm answers 502
and says the outcome is uncertain.

Changing the sorting type to anything but Manual sorts the branches that
inherit it, through `bin/legacy-tree-save.php` (kind `resort`), which calls
`api_tree_sort_recursive()` as the legacy save did. That function moved from
`tree.php` to `lib/api_tree.php` unchanged.

The item editor on `tree.php` now refuses, with 403 and before any read or
write, a tree the account's tree permissions exclude, for the page and for
every item request (`copy_node`, `create_node`, `delete_node`, `move_node`,
`rename_node`, `get_node` and the host and branch sorting requests). Before,
these requests did not check tree permissions. Its node ID parameters now
must match their whole value, and the site and device lists it builds into
SQL are cast to integers.

## Differences from legacy

- Saving settings needs the account's own lock; legacy saved with any lock
  state.
- Saving a tree whose sorting type is not Manual sorts its inheriting
  branches on every save, after the save commits; legacy sorted only when the
  type changed, in the same request. If the sort fails, the page says the
  tree was saved; reload the page and save again to retry the sort.
- An unpublished tree is stored with an empty `enabled`, not `off`. The column
  is `char(2)`: a strict SQL mode refuses `off`, and a non-strict one cut it to
  `of`. Every reader tests for `on`, so all three mean unpublished.
- Locking a tree locked by another account is refused (409); unlock it first.
  Legacy took the lock over.
- Locking and unlocking one tree need the owner or direct User Management, the
  same rule as Un-lock on the list; legacy allowed any account with the Trees
  realm. Other accounts see the settings read-only, without the lock control.
  An account that holds a lock on a tree it does not manage cannot release it;
  the owner or a user administrator can.
  Because the item editor on `tree.php` is editable only under the account's
  own lock, accounts that do not manage a tree can no longer edit its items
  through the page; legacy let any account with the Trees realm lock a tree
  and edit its items. The item requests themselves still do not require the
  lock until the item editor moves in the second Trees batch, which applies
  the same rule to them.
- Moving trees in the list and sorting the list by name still need only the
  Trees realm and tree permissions, as in legacy: they change the shared list
  order, not one tree's settings.
- A selection containing a tree the account may not change is refused (403)
  as a whole; legacy dropped those trees from the confirmation.
- The list's drag-and-drop ordering is replaced by Up and Down buttons
  (POST forms) shown when the list is sorted by its order. Moving and sorting
  renumber the trees densely from 1.
- Tree permissions apply to the settings, lock, order, bulk actions and item
  editor; legacy applied them only to graph viewing.
- Posts of the old settings form, bulk form, order links, lock buttons and
  list drag-and-drop to `tree.php` answer 409 and write nothing.
- The item editor shows a link to the settings page instead of the settings
  form and lock buttons. A tree locked by another account is read-only there;
  legacy left its items editable.
- Symfony voters and `#[IsGranted]` are not used: the realm and per-tree
  checks run through the `TreeAccess` port, which the entry-point classifier
  certifies, as on the other converted pages.

## Verification

- `TreeStoreTest` (SQLite): new and edited trees, validation before any write,
  the lock and revision rules, ownership, User Management and tree permission
  refusals, unowned trees, all-or-none bulk actions, moves and stale
  positions, sorting by name, revoked access and the tree permission policy
  matrix.
- `TreeRoutesTest` runs the kernel: 401 and 403 before any read, a tree outside
  the account's tree permissions, lock states and escaping, invalid and extra
  fields, refusal and uncertain-outcome statuses, saves and bulk actions.
- `AdministrationListRoutesTest`: the list's selection, bulk buttons, move
  forms and the French rendering.
- `TreePresentationNativeTest`, `ItemActionMutationCsrfTest` and
  `TreeViewerEnabledCallerTest`: the legacy item editor's lock markers and
  settings link, 409 for the moved actions, and the tree permission check on
  the item requests.
- `verify_trees` in `tests/Symfony/tree_scenarios.py` drives the installed
  application over HTTP on MariaDB: creation, the lock, re-sorting through the
  worker, a stale form, tree permissions, the bulk actions, moves and realm
  revocation.
- `TreeConfirmationAuthorizationTest` and its fixtures tested the legacy bulk
  confirmation, which this batch retires; its ownership cases are in
  `TreeStoreTest`.

## Deployment and rollback

Deploy the application, routes, templates and both translation catalogs
together. There is no schema or dependency change. Rolling back restores the
legacy page; nothing written through the new routes needs conversion.
