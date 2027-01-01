// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The scope hierarchy with its history, held in memory.
//!
//! Scopes are few and change rarely, and every read needs the whole tree to
//! decide visibility. The copy is tagged with the change position it came
//! from, and a read uses it only when its own snapshot has the same tag.

use std::collections::{BTreeMap, BTreeSet};

use kadupul_graph_core::access::ScopeTree;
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

    /// Names from the child of the root down. Empty for the root.
    pub fn names(&self, id: &str, when: Selection) -> Vec<String> {
        let mut names = Vec::new();
        let mut current = id.to_owned();
        while let Some(version) = self.at_or_first(&current, when) {
            if version.parent.is_empty() || names.len() > self.versions.len() {
                break;
            }
            names.push(version.name.clone());
            current.clone_from(&version.parent);
        }
        names.reverse();
        names
    }

    /// The scope that `names` led to at the selected time.
    pub fn resolve(&self, names: &[String], when: Selection) -> Option<String> {
        let mut current = self.root.clone();
        for name in names {
            current = self
                .versions
                .keys()
                .find(|id| {
                    self.at_or_first(id, when)
                        .is_some_and(|v| v.parent == current && v.name == *name)
                })?
                .clone();
        }
        Some(current)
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

    /// Renders a scope. With `visible`, a parent the caller may not see is
    /// left out, because its identifier would say that it exists.
    pub fn message(
        &self,
        id: &str,
        version: &ScopeVersion,
        when: Selection,
        visible: Option<&BTreeSet<String>>,
    ) -> v1::Scope {
        let show_parent = visible.is_none_or(|v| v.contains(&version.parent));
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
            path: encode_scope_path(&self.names(id, when)),
        }
    }
}
