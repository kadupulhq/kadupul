// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The scope hierarchy with its history, held in memory.
//!
//! Scopes are few and change rarely, and every read needs the whole tree to
//! decide visibility. The copy is tagged with the change position it came
//! from, and a read uses it only when its own snapshot has the same tag.

use std::collections::{BTreeMap, BTreeSet};

use kadupul_graph_core::access::{Access, ScopeTree};
use kadupul_graph_core::ids::IdKind;
use kadupul_graph_core::path::encode_scope_path;
use kadupul_graph_proto::v1;
use rusqlite::Connection;

use crate::error::Result;
use crate::read::Selection;

#[derive(Debug, Clone)]
pub(crate) struct ScopeVersion {
    /// Empty for the installation root.
    pub parent: String,
    pub name: String,
    pub kind: String,
    pub revision: u64,
    /// An administrative change takes effect when it is recorded, so one time
    /// serves both dimensions.
    pub recorded_at: i64,
}

#[derive(Debug, Default)]
pub(crate) struct Scopes {
    pub position: i64,
    pub root: String,
    /// The hierarchy as it is now, which decides access.
    pub tree: ScopeTree,
    versions: BTreeMap<String, Vec<ScopeVersion>>,
}

/// The part of the hierarchy one caller sees at one selected time.
#[derive(Debug)]
pub(crate) struct Sight<'s> {
    /// Every scope the caller reaches.
    pub visible: BTreeSet<String>,
    /// The scopes a path of this caller can start with, by name. `None` when
    /// several have the name: it then stands for none of them, and each is
    /// written by its identifier.
    tops: BTreeMap<&'s str, Option<&'s str>>,
}

/// The position of the last scope change, which tags the in-memory copy.
pub(crate) fn scopes_position(db: &Connection) -> Result<i64> {
    Ok(db
        .prepare_cached("SELECT value FROM meta WHERE key = 'scopes_position'")?
        .query_row([], |row| row.get(0))?)
}

impl Scopes {
    pub fn load(db: &Connection) -> Result<Self> {
        let mut scopes = Self {
            position: scopes_position(db)?,
            ..Self::default()
        };
        let mut statement = db.prepare(
            "SELECT scope_id, parent_id, name, kind, revision, recorded_at
             FROM scope_version ORDER BY scope_id, position",
        )?;
        let mut rows = statement.query([])?;
        while let Some(row) = rows.next()? {
            let id: String = row.get(0)?;
            let version = ScopeVersion {
                parent: row.get(1)?,
                name: row.get(2)?,
                kind: row.get(3)?,
                revision: row.get::<_, i64>(4)?.unsigned_abs(),
                recorded_at: row.get(5)?,
            };
            if version.parent.is_empty() {
                scopes.root.clone_from(&id);
            }
            scopes.versions.entry(id).or_default().push(version);
        }
        for (id, versions) in &scopes.versions {
            if let Some(last) = versions.last() {
                let parent = Some(last.parent.as_str()).filter(|p| !p.is_empty());
                scopes.tree.insert(id, parent);
            }
        }
        Ok(scopes)
    }

    pub fn current(&self, id: &str) -> Option<&ScopeVersion> {
        self.versions.get(id)?.last()
    }

    pub fn at(&self, id: &str, when: Selection) -> Option<&ScopeVersion> {
        let limit = when.effective.min(when.known);
        self.versions
            .get(id)?
            .iter()
            .rev()
            .find(|v| v.recorded_at <= limit)
    }

    /// Like [`Self::at`], and the first version for an earlier time. A source
    /// can report a fact older than the scope it is filed under, and that
    /// fact still needs a path.
    fn at_or_first(&self, id: &str, when: Selection) -> Option<&ScopeVersion> {
        self.at(id, when)
            .or_else(|| self.versions.get(id).and_then(|v| v.first()))
    }

    /// Path segments from the child of the root down. Empty for the root.
    ///
    /// With `sight`, they start at the caller's apparent root instead: the
    /// walk up ends at the first scope whose parent is hidden. Nothing above
    /// it leaves a trace in the result, not even the number of scopes.
    fn segments(&self, id: &str, when: Selection, sight: Option<&Sight<'_>>) -> Vec<String> {
        let mut segments = Vec::new();
        let mut current = id;
        while let Some(version) = self.at_or_first(current, when) {
            if version.parent.is_empty() || segments.len() > self.versions.len() {
                break;
            }
            let Some(sight) = sight.filter(|s| self.is_top(version, &s.visible)) else {
                segments.push(version.name.clone());
                current = &version.parent;
                continue;
            };
            let unique = sight.tops.get(version.name.as_str()) == Some(&Some(current));
            segments.push(if unique { &version.name } else { current }.to_owned());
            break;
        }
        segments.reverse();
        segments
    }

    /// The path of a scope as the caller sees it.
    pub fn path(&self, id: &str, when: Selection, sight: &Sight<'_>) -> String {
        encode_scope_path(&self.segments(id, when, Some(sight)))
    }

    /// Whether a path can start with a visible scope: its parent is hidden,
    /// or is the installation root, which no path names.
    fn is_top(&self, version: &ScopeVersion, visible: &BTreeSet<String>) -> bool {
        version.parent == self.root || !visible.contains(&version.parent)
    }

    /// What one caller sees. Access is decided by the hierarchy as it is now;
    /// names and parents are those of the selected time.
    pub fn sight(&self, access: &Access, when: Selection) -> Sight<'_> {
        let visible = self.tree.visible(access);
        let mut tops = BTreeMap::new();
        // A scope that did not exist yet at the selected time does not take a
        // name from one that did.
        for existed in [true, false] {
            let mut found: BTreeMap<&str, Option<&str>> = BTreeMap::new();
            for (id, versions) in &self.versions {
                if !visible.contains(id) || self.at(id, when).is_some() != existed {
                    continue;
                }
                let version = self.at(id, when).or_else(|| versions.first());
                if let Some(version) = version.filter(|v| !v.parent.is_empty())
                    && self.is_top(version, &visible)
                {
                    found
                        .entry(&version.name)
                        .and_modify(|other| *other = None)
                        .or_insert(Some(id));
                }
            }
            for (name, id) in found {
                tops.entry(name).or_insert(id);
            }
        }
        Sight { visible, tops }
    }

    /// The scope that `segments` led to at the selected time, if the caller
    /// may see it. Each segment is an identifier or a name; no scope has a
    /// name that looks like an identifier.
    ///
    /// Only visible scopes are compared, so the name or identifier of a
    /// hidden one takes the same way, to the same answer, as any wrong one.
    pub fn resolve(
        &self,
        segments: &[String],
        when: Selection,
        sight: &Sight<'_>,
    ) -> Option<String> {
        let Some((first, below)) = segments.split_first() else {
            return Some(self.root.clone()).filter(|root| sight.visible.contains(root));
        };
        let mut current = if IdKind::Scope.is_valid(first) {
            let version = self.at_or_first(first, when)?;
            let top = !version.parent.is_empty() && self.is_top(version, &sight.visible);
            Some(first.as_str()).filter(|id| top && sight.visible.contains(*id))?
        } else {
            (*sight.tops.get(first.as_str())?)?
        };
        for segment in below {
            let by_id = IdKind::Scope.is_valid(segment);
            let child = |existed: bool| {
                self.versions.keys().find(|id| {
                    let version = if existed {
                        self.at(id, when)
                    } else {
                        self.at_or_first(id, when)
                    };
                    sight.visible.contains(*id)
                        && version.is_some_and(|v| {
                            v.parent == current && (if by_id { *id } else { &v.name }) == segment
                        })
                })
            };
            current = child(true).or_else(|| child(false))?;
        }
        Some(current.to_owned())
    }

    /// Scopes at the selected time, ordered by id.
    pub fn all_at(&self, when: Selection) -> impl Iterator<Item = (&str, &ScopeVersion)> {
        self.versions
            .keys()
            .filter_map(move |id| Some((id.as_str(), self.at(id, when)?)))
    }

    pub fn has_child_named(&self, parent: &str, name: &str, except: &str) -> bool {
        self.versions.iter().any(|(id, versions)| {
            id != except
                && versions
                    .last()
                    .is_some_and(|v| v.parent == parent && v.name == name)
        })
    }

    /// Renders a scope. With `sight`, the scope is the top of what the
    /// caller sees when its parent is hidden, and `parent_id` is then empty.
    pub fn message(
        &self,
        id: &str,
        version: &ScopeVersion,
        when: Selection,
        sight: Option<&Sight<'_>>,
    ) -> v1::Scope {
        let show_parent = sight.is_none_or(|s| s.visible.contains(&version.parent));
        v1::Scope {
            id: id.to_owned(),
            parent_id: if show_parent {
                version.parent.clone()
            } else {
                String::new()
            },
            name: version.name.clone(),
            kind: version.kind.clone(),
            revision: version.revision,
            effective_from_ns: version.recorded_at,
            recorded_at_ns: version.recorded_at,
            path: encode_scope_path(&self.segments(id, when, sight)),
        }
    }
}
