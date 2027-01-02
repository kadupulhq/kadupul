// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Access evaluation over the administrative scope hierarchy.
//!
//! The rules are in `docs/graph/contracts.md`, "Administrative scopes and
//! access". The application decides who holds which grant; this module only
//! answers which scopes a set of grants reaches.

use std::collections::{BTreeMap, BTreeSet, HashMap};

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, PartialOrd, Ord)]
pub enum Effect {
    Allow,
    Deny,
}

/// One decision about one scope, and with `inherit` about its descendants.
#[derive(Debug, Clone, PartialEq, Eq, Hash, PartialOrd, Ord)]
pub struct Grant {
    pub scope_id: String,
    pub effect: Effect,
    pub inherit: bool,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum MoveError {
    UnknownScope,
    /// The installation root has no parent and cannot be given one.
    Root,
    /// The new parent is the scope itself or one of its descendants.
    Cycle,
}

/// The present hierarchy. Every scope but the root has a parent in the tree.
#[derive(Debug, Clone, Default)]
pub struct ScopeTree {
    parents: HashMap<String, Option<String>>,
    children: BTreeMap<String, BTreeSet<String>>,
}

impl ScopeTree {
    /// Adds a scope or changes its parent. `None` marks the root.
    pub fn insert(&mut self, id: &str, parent: Option<&str>) {
        if let Some(Some(old)) = self.parents.get(id)
            && let Some(siblings) = self.children.get_mut(old)
        {
            siblings.remove(id);
        }
        self.parents
            .insert(id.to_owned(), parent.map(ToOwned::to_owned));
        if let Some(parent) = parent {
            self.children
                .entry(parent.to_owned())
                .or_default()
                .insert(id.to_owned());
        }
    }

    #[must_use]
    pub fn contains(&self, id: &str) -> bool {
        self.parents.contains_key(id)
    }

    #[must_use]
    pub fn parent(&self, id: &str) -> Option<&str> {
        self.parents.get(id)?.as_deref()
    }

    /// The scope and its ancestors, nearest first. The walk is bounded by the
    /// number of scopes, so a damaged tree with a cycle still terminates.
    pub fn lineage<'a>(&'a self, id: &'a str) -> impl Iterator<Item = &'a str> {
        let mut next = self.parents.get_key_value(id).map(|(key, _)| key.as_str());
        let mut left = self.parents.len();
        std::iter::from_fn(move || {
            let current = next?;
            next = if left > 1 { self.parent(current) } else { None };
            left = left.saturating_sub(1);
            Some(current)
        })
    }

    /// The scope and everything beneath it. Empty when it is unknown.
    #[must_use]
    pub fn subtree(&self, id: &str) -> BTreeSet<String> {
        let mut found = BTreeSet::new();
        let mut pending = Vec::new();
        if self.contains(id) {
            pending.push(id);
        }
        while let Some(scope) = pending.pop() {
            if found.insert(scope.to_owned())
                && let Some(children) = self.children.get(scope)
            {
                pending.extend(children.iter().map(String::as_str));
            }
        }
        found
    }

    /// Whether `id` may become a child of `new_parent`.
    pub fn check_move(&self, id: &str, new_parent: &str) -> Result<(), MoveError> {
        if !self.contains(id) || !self.contains(new_parent) {
            return Err(MoveError::UnknownScope);
        }
        if self.parent(id).is_none() {
            return Err(MoveError::Root);
        }
        if self.lineage(new_parent).any(|scope| scope == id) {
            return Err(MoveError::Cycle);
        }
        Ok(())
    }

    #[must_use]
    pub fn len(&self) -> usize {
        self.parents.len()
    }

    #[must_use]
    pub fn is_empty(&self) -> bool {
        self.parents.is_empty()
    }

    /// Every scope the access reaches.
    #[must_use]
    pub fn visible(&self, access: &Access) -> BTreeSet<String> {
        if access.grants.is_empty() {
            return BTreeSet::new();
        }
        self.parents
            .keys()
            .filter(|id| access.reaches(self, id))
            .cloned()
            .collect()
    }
}

/// What the grants on one scope say, split by whether they are inherited.
#[derive(Debug, Clone, Copy, Default)]
struct Decision {
    allow: bool,
    deny: bool,
    allow_inherited: bool,
    deny_inherited: bool,
}

/// A caller's authority for one request.
#[derive(Debug, Clone, Default)]
pub struct Access {
    grants: HashMap<String, Decision>,
}

impl Access {
    pub fn new(grants: impl IntoIterator<Item = Grant>) -> Self {
        let mut by_scope: HashMap<String, Decision> = HashMap::new();
        for grant in grants {
            let decision = by_scope.entry(grant.scope_id).or_default();
            match grant.effect {
                Effect::Allow => {
                    decision.allow = true;
                    decision.allow_inherited |= grant.inherit;
                }
                Effect::Deny => {
                    decision.deny = true;
                    decision.deny_inherited |= grant.inherit;
                }
            }
        }
        Self { grants: by_scope }
    }

    /// Whether a scope, and therefore a resource filed in it, is visible:
    /// some allow reaches it and no deny does.
    #[must_use]
    pub fn reaches(&self, tree: &ScopeTree, scope_id: &str) -> bool {
        let mut allowed = false;
        for (distance, scope) in tree.lineage(scope_id).enumerate() {
            let Some(decision) = self.grants.get(scope) else {
                continue;
            };
            let (allow, deny) = if distance == 0 {
                (decision.allow, decision.deny)
            } else {
                (decision.allow_inherited, decision.deny_inherited)
            };
            if deny {
                return false;
            }
            allowed |= allow;
        }
        allowed
    }
}

#[cfg(test)]
mod tests {
    use proptest::prelude::*;

    use super::*;

    fn allow(scope: &str, inherit: bool) -> Grant {
        Grant {
            scope_id: scope.into(),
            effect: Effect::Allow,
            inherit,
        }
    }

    fn deny(scope: &str, inherit: bool) -> Grant {
        Grant {
            scope_id: scope.into(),
            effect: Effect::Deny,
            inherit,
        }
    }

    /// root -> {a -> {a1 -> {a2}}, b}
    fn tree() -> ScopeTree {
        let mut tree = ScopeTree::default();
        tree.insert("root", None);
        tree.insert("a", Some("root"));
        tree.insert("a1", Some("a"));
        tree.insert("a2", Some("a1"));
        tree.insert("b", Some("root"));
        tree
    }

    fn visible(tree: &ScopeTree, grants: &[Grant]) -> Vec<String> {
        tree.visible(&Access::new(grants.to_vec()))
            .into_iter()
            .collect()
    }

    #[test]
    fn rule_1_an_allow_reaches_its_scope_and_with_inherit_its_descendants() {
        let tree = tree();
        assert_eq!(visible(&tree, &[allow("a", true)]), ["a", "a1", "a2"]);
        assert_eq!(visible(&tree, &[allow("a", false)]), ["a"]);
        assert_eq!(visible(&tree, &[allow("a2", true)]), ["a2"]);
        assert!(visible(&tree, &[]).is_empty());
        assert!(visible(&tree, &[allow("unknown", true)]).is_empty());
    }

    #[test]
    fn rule_2_a_deny_that_reaches_wins_over_every_allow() {
        let tree = tree();
        // Over an inherited allow.
        assert_eq!(
            visible(&tree, &[allow("root", true), deny("a", true)]),
            ["b", "root"]
        );
        // Over a nearer and more specific allow.
        assert_eq!(
            visible(&tree, &[deny("a", true), allow("a1", true)]),
            Vec::<String>::new()
        );
        // Over an allow on the same scope, whatever the order.
        assert!(visible(&tree, &[allow("b", false), deny("b", false)]).is_empty());
        // A deny without inherit stays on its own scope.
        assert_eq!(
            visible(&tree, &[allow("a", true), deny("a1", false)]),
            ["a", "a2"]
        );
    }

    #[test]
    fn rule_3_a_move_changes_what_a_grant_reaches() {
        let mut tree = tree();
        let grants = [allow("a", true)];
        assert_eq!(visible(&tree, &grants), ["a", "a1", "a2"]);
        tree.insert("a1", Some("b"));
        assert_eq!(visible(&tree, &grants), ["a"]);
        assert_eq!(visible(&tree, &[allow("b", true)]), ["a1", "a2", "b"]);
    }

    #[test]
    fn moves_that_would_make_a_cycle_are_refused() {
        let tree = tree();
        assert_eq!(tree.check_move("a", "a2"), Err(MoveError::Cycle));
        assert_eq!(tree.check_move("a", "a"), Err(MoveError::Cycle));
        assert_eq!(tree.check_move("root", "a"), Err(MoveError::Root));
        assert_eq!(tree.check_move("a", "zz"), Err(MoveError::UnknownScope));
        assert_eq!(tree.check_move("a1", "b"), Ok(()));
        assert_eq!(tree.check_move("a2", "root"), Ok(()));
    }

    #[test]
    fn a_damaged_tree_does_not_hang() {
        let mut tree = ScopeTree::default();
        tree.insert("x", Some("y"));
        tree.insert("y", Some("x"));
        assert_eq!(tree.lineage("x").count(), 2);
        assert_eq!(visible(&tree, &[allow("x", true)]), ["x", "y"]);
    }

    /// The rules written out from the contract text, sharing nothing with
    /// the implementation: paint each grant down the tree, then subtract.
    fn reference(parents: &[usize], grants: &[(usize, bool, bool)]) -> BTreeSet<String> {
        let descends = |mut scope: usize, ancestor: usize| loop {
            if scope == ancestor {
                return true;
            }
            if scope == 0 {
                return false;
            }
            scope = parents[scope];
        };
        let painted = |want_allow: bool| -> BTreeSet<usize> {
            let mut out = BTreeSet::new();
            for &(scope, is_allow, inherit) in grants {
                if is_allow == want_allow {
                    out.extend(
                        (0..parents.len())
                            .filter(|s| *s == scope || (inherit && descends(*s, scope))),
                    );
                }
            }
            out
        };
        painted(true)
            .difference(&painted(false))
            .map(|s| format!("s{s}"))
            .collect()
    }

    proptest! {
        #[test]
        fn agrees_with_the_reference(
            raw_parents in prop::collection::vec(any::<prop::sample::Index>(), 1..24),
            raw_grants in prop::collection::vec(
                (any::<prop::sample::Index>(), any::<bool>(), any::<bool>()), 0..10),
        ) {
            // Node n takes its parent from 0..n, so the result is a tree.
            let parents: Vec<usize> = raw_parents
                .iter()
                .enumerate()
                .map(|(n, index)| if n == 0 { 0 } else { index.index(n) })
                .collect();
            let mut tree = ScopeTree::default();
            tree.insert("s0", None);
            for (n, parent) in parents.iter().enumerate().skip(1) {
                tree.insert(&format!("s{n}"), Some(&format!("s{parent}")));
            }
            let grants: Vec<(usize, bool, bool)> = raw_grants
                .iter()
                .map(|(scope, allow, inherit)| (scope.index(parents.len()), *allow, *inherit))
                .collect();
            let access = Access::new(grants.iter().map(|&(scope, allow, inherit)| Grant {
                scope_id: format!("s{scope}"),
                effect: if allow { Effect::Allow } else { Effect::Deny },
                inherit,
            }));
            prop_assert_eq!(tree.visible(&access), reference(&parents, &grants));
        }
    }
}
