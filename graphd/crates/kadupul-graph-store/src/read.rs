// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Reads: one committed snapshot, two time dimensions, and the caller's
//! access applied before anything is counted, cut or returned.

use std::collections::BTreeSet;

use kadupul_graph_core::access::Access;
use kadupul_graph_core::ids::IdKind;
use kadupul_graph_core::path::{ScopedPath, encode_segment};
use kadupul_graph_proto::v1;
use prost::Message;
use rusqlite::{OptionalExtension, Row, params};

use crate::convert::decode;
use crate::error::{Result, StoreError};
use crate::scopes::Sight;
use crate::timeline::OPEN;
use crate::{Cancel, Snapshot, Store, now_ns};

/// Candidates fetched at a time while a page is filled.
const CHUNK: usize = 256;
/// Up to this many scopes a listing reads each scope's own index range. With
/// more it walks all resources in id order and filters.
const MAX_SCOPE_RANGES: usize = 64;
/// Bounds the walk from a resource to its outermost container.
const MAX_CONTAINMENT: usize = 32;

const POSITION_AT: &str =
    "SELECT position FROM journal WHERE recorded_at <= ?1 ORDER BY recorded_at DESC, position DESC
     LIMIT 1";

const ACTIVE: i32 = v1::Lifecycle::Active as i32;
const CONTESTED: i32 = v1::Lifecycle::Contested as i32;

/// The time selection of a read. An unset time selects the open end of the
/// dimension: the present value, as far as is recorded.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Selection {
    pub effective: i64,
    pub known: i64,
}

impl Selection {
    pub const NOW: Self = Self {
        effective: OPEN,
        known: OPEN,
    };

    fn of(options: &v1::ReadOptions) -> Result<Self> {
        let pick = |time: i64| match time {
            0 => Ok(OPEN),
            time if time < 0 => Err(StoreError::Invalid(
                "a time selection lies before the Unix epoch".into(),
            )),
            time => Ok(time),
        };
        Ok(Self {
            effective: pick(options.effective_time_ns)?,
            known: pick(options.known_at_ns)?,
        })
    }

    /// SQL that selects rows by interval, with the times in `?2` and `?3`.
    /// The open ends are compared by equality, which lets the key go straight
    /// to the present rows however long the history is.
    fn sql(self) -> String {
        let known = if self.known == OPEN {
            "recorded_to = ?2"
        } else {
            "recorded_to > ?2 AND recorded_from <= ?2"
        };
        let effective = if self.effective == OPEN {
            "effective_to = ?3"
        } else {
            "effective_to > ?3 AND effective_from <= ?3"
        };
        format!("{known} AND {effective}")
    }
}

/// What every read carries.
#[derive(Debug, Clone, Default)]
pub struct ReadRequest {
    pub access: Access,
    pub options: v1::ReadOptions,
}

/// Which part of a listing to return.
#[derive(Debug, Clone, Default)]
pub struct Page {
    /// Continue after this identifier.
    pub after: String,
    pub size: usize,
    /// Encoded size at which a page ends early.
    pub max_bytes: usize,
}

#[derive(Debug, Clone)]
pub struct Paged<T> {
    pub items: Vec<T>,
    /// The identifier to continue after, when something visible follows.
    pub next: Option<String>,
    pub metadata: v1::ReadMetadata,
}

#[derive(Debug, Clone, Default)]
pub struct ResourceFilter {
    pub type_name: String,
    pub scope_id: String,
    pub include_descendant_scopes: bool,
    pub parent_id: String,
    pub include_inactive: bool,
}

#[derive(Debug, Clone, Default)]
pub struct RelationshipFilter {
    pub resource_id: String,
    pub outgoing: bool,
    pub incoming: bool,
    pub type_name: String,
    pub include_inactive: bool,
}

pub(crate) const ALIAS_COLUMNS: &str = "provider, authority, scope_id, resource_type, kind, \
     value, incarnation, valid_from, valid_to, recorded_from, resource_id";

/// Reads [`ALIAS_COLUMNS`]. An open end is still the stored sentinel.
pub(crate) fn alias_from_row(row: &Row<'_>) -> rusqlite::Result<v1::Alias> {
    Ok(v1::Alias {
        provider: row.get(0)?,
        authority: row.get(1)?,
        scope_id: row.get(2)?,
        resource_type: row.get(3)?,
        kind: row.get(4)?,
        value: row.get(5)?,
        incarnation: row.get(6)?,
        valid_from_ns: row.get(7)?,
        valid_to_ns: row.get(8)?,
        recorded_at_ns: row.get(9)?,
        resource_id: row.get(10)?,
    })
}

fn check_id(kind: IdKind, what: &str, id: &str) -> Result<()> {
    if kind.is_valid(id) {
        return Ok(());
    }
    Err(StoreError::Invalid(format!(
        "{what} is not a {} identifier",
        kind.prefix()
    )))
}

/// A resource's identity and present scope, type and revision.
struct Base {
    type_name: String,
    scope_id: String,
    revision: i64,
}

/// A resource's or relationship's header at the selected time.
struct Version {
    effective_from: i64,
    recorded_from: i64,
    lifecycle: i32,
    name: String,
    parent_id: String,
    schema_version: String,
    provenance: v1::Provenance,
}

/// One caller's view of a snapshot at one time selection.
struct View<'s> {
    snapshot: &'s Snapshot<'s>,
    when: Selection,
    include_aliases: bool,
    sight: Sight<'s>,
}

impl Store {
    fn view<T>(
        &self,
        request: &ReadRequest,
        cancel: &Cancel,
        work: impl FnOnce(&View<'_>) -> Result<T>,
    ) -> Result<(T, v1::ReadMetadata)> {
        let when = Selection::of(&request.options)?;
        self.read(cancel, |snapshot| {
            let view = View {
                snapshot,
                when,
                include_aliases: request.options.include_aliases,
                sight: snapshot.scopes.sight(&request.access, when),
            };
            let result = work(&view)?;
            Ok((result, view.metadata()?))
        })
    }

    /// The metadata of an answer that holds nothing from the graph itself.
    pub fn read_metadata(&self, cancel: &Cancel) -> Result<v1::ReadMetadata> {
        let (_, metadata) = self.view(&ReadRequest::default(), cancel, |_| Ok(()))?;
        Ok(metadata)
    }

    pub fn get_resource(
        &self,
        request: &ReadRequest,
        id: &str,
        cancel: &Cancel,
    ) -> Result<v1::GetResourceResponse> {
        check_id(IdKind::Resource, "id", id)?;
        let (resource, metadata) = self.view(request, cancel, |view| {
            view.resource(id)?.ok_or(StoreError::NotFound)
        })?;
        Ok(v1::GetResourceResponse {
            resource: Some(resource),
            metadata: Some(metadata),
        })
    }

    pub fn resolve_path(
        &self,
        request: &ReadRequest,
        path: &str,
        cancel: &Cancel,
    ) -> Result<v1::GetResourceResponse> {
        let path = ScopedPath::parse(path).map_err(|e| StoreError::Invalid(e.to_string()))?;
        let (resource, metadata) = self.view(request, cancel, |view| {
            let id = view.resolve(&path)?.ok_or(StoreError::NotFound)?;
            view.resource(&id)?.ok_or(StoreError::NotFound)
        })?;
        Ok(v1::GetResourceResponse {
            resource: Some(resource),
            metadata: Some(metadata),
        })
    }

    pub fn list_resources(
        &self,
        request: &ReadRequest,
        filter: &ResourceFilter,
        page: &Page,
        cancel: &Cancel,
    ) -> Result<Paged<v1::Resource>> {
        if !filter.scope_id.is_empty() {
            check_id(IdKind::Scope, "scope_id", &filter.scope_id)?;
        }
        if !filter.parent_id.is_empty() {
            check_id(IdKind::Resource, "parent_id", &filter.parent_id)?;
        }
        let ((items, next), metadata) =
            self.view(request, cancel, |view| view.resources(filter, page))?;
        Ok(Paged {
            items,
            next,
            metadata,
        })
    }

    pub fn list_relationships(
        &self,
        request: &ReadRequest,
        filter: &RelationshipFilter,
        page: &Page,
        cancel: &Cancel,
    ) -> Result<Paged<v1::Relationship>> {
        check_id(IdKind::Resource, "resource_id", &filter.resource_id)?;
        let ((items, next), metadata) =
            self.view(request, cancel, |view| view.relationships(filter, page))?;
        Ok(Paged {
            items,
            next,
            metadata,
        })
    }

    pub fn get_scope(
        &self,
        request: &ReadRequest,
        id: &str,
        cancel: &Cancel,
    ) -> Result<v1::GetScopeResponse> {
        check_id(IdKind::Scope, "id", id)?;
        let (scope, metadata) = self.view(request, cancel, |view| {
            if !view.sight.visible.contains(id) {
                return Err(StoreError::NotFound);
            }
            let scopes = &view.snapshot.scopes;
            let version = scopes.at(id, view.when).ok_or(StoreError::NotFound)?;
            Ok(scopes.message(id, version, view.when, Some(&view.sight)))
        })?;
        Ok(v1::GetScopeResponse {
            scope: Some(scope),
            metadata: Some(metadata),
        })
    }

    /// The visible children of `parent_id`, or with an empty `parent_id` the
    /// visible scopes whose parent is not visible.
    pub fn list_scopes(
        &self,
        request: &ReadRequest,
        parent_id: &str,
        page: &Page,
        cancel: &Cancel,
    ) -> Result<Paged<v1::Scope>> {
        if !parent_id.is_empty() {
            check_id(IdKind::Scope, "parent_id", parent_id)?;
        }
        let ((items, next), metadata) = self.view(request, cancel, |view| {
            let scopes = &view.snapshot.scopes;
            let mut filling = Filling::new(page);
            for (id, version) in scopes.all_at(view.when) {
                let listed = if parent_id.is_empty() {
                    !view.sight.visible.contains(&version.parent)
                } else {
                    version.parent == parent_id && view.sight.visible.contains(parent_id)
                };
                if id > page.after.as_str()
                    && listed
                    && view.sight.visible.contains(id)
                    && !filling.add(id, || {
                        Ok(scopes.message(id, version, view.when, Some(&view.sight)))
                    })?
                {
                    break;
                }
            }
            Ok(filling.finish())
        })?;
        Ok(Paged {
            items,
            next,
            metadata,
        })
    }
}

/// Collects one page and learns whether another item follows it.
struct Filling<T> {
    items: Vec<T>,
    size: usize,
    bytes_left: usize,
    last: String,
    more: bool,
}

impl<T: Message> Filling<T> {
    fn new(page: &Page) -> Self {
        Self {
            items: Vec::new(),
            size: page.size.max(1),
            bytes_left: page.max_bytes,
            last: String::new(),
            more: false,
        }
    }

    /// Adds an item that belongs to the listing. Returns false when the page
    /// is full; the item is then only evidence that another page exists.
    fn add(&mut self, id: &str, item: impl FnOnce() -> Result<T>) -> Result<bool> {
        if self.items.len() >= self.size {
            self.more = true;
            return Ok(false);
        }
        let item = item()?;
        // Field tag and length prefix of a repeated message.
        let bytes = item.encoded_len() + 8;
        if bytes > self.bytes_left {
            if self.items.is_empty() {
                return Err(StoreError::Exhausted(
                    "one item is larger than the message limit".into(),
                ));
            }
            self.more = true;
            return Ok(false);
        }
        self.bytes_left -= bytes;
        self.items.push(item);
        id.clone_into(&mut self.last);
        Ok(true)
    }

    fn finish(self) -> (Vec<T>, Option<String>) {
        let next = self.more.then_some(self.last);
        (self.items, next)
    }
}

impl View<'_> {
    fn metadata(&self) -> Result<v1::ReadMetadata> {
        let (position, known) = if self.when.known == OPEN {
            (self.snapshot.position, self.snapshot.recorded_at)
        } else {
            // Later entries have later times, so the last one in time is also
            // the highest, and the index leads to it. MAX(position) would
            // walk back from the newest entry to it.
            let position = self
                .snapshot
                .db
                .prepare_cached(POSITION_AT)?
                .query_row([self.when.known], |row| row.get(0))
                .optional()?;
            (position.unwrap_or(0), self.when.known)
        };
        Ok(v1::ReadMetadata {
            position: position.unsigned_abs(),
            effective_time_ns: if self.when.effective == OPEN {
                now_ns()
            } else {
                self.when.effective
            },
            known_at_ns: known,
            warnings: Vec::new(),
        })
    }

    /// The identity of a resource the caller may see.
    fn base(&self, id: &str) -> Result<Option<Base>> {
        let base = self
            .snapshot
            .db
            .prepare_cached("SELECT type, scope_id, revision FROM resource WHERE id = ?1")?
            .query_row([id], |row| {
                Ok(Base {
                    type_name: row.get(0)?,
                    scope_id: row.get(1)?,
                    revision: row.get(2)?,
                })
            })
            .optional()?;
        Ok(base.filter(|b| self.sight.visible.contains(&b.scope_id)))
    }

    fn version(&self, id: &str) -> Result<Option<Version>> {
        let sql = format!(
            "SELECT effective_from, recorded_from, lifecycle, name, parent_id, schema_version,
                    source_id, observation_id, source_time
             FROM version WHERE subject = ?1 AND {}",
            self.when.sql()
        );
        Ok(self
            .snapshot
            .db
            .prepare_cached(&sql)?
            .query_row(params![id, self.when.known, self.when.effective], |row| {
                Ok(Version {
                    effective_from: row.get(0)?,
                    recorded_from: row.get(1)?,
                    lifecycle: row.get(2)?,
                    name: row.get(3)?,
                    parent_id: row.get(4)?,
                    schema_version: row.get(5)?,
                    provenance: v1::Provenance {
                        source_id: row.get(6)?,
                        observation_id: row.get(7)?,
                        schema_path: String::new(),
                        source_time_ns: row.get(8)?,
                    },
                })
            })
            .optional()?)
    }

    fn properties(&self, id: &str) -> Result<Vec<v1::Property>> {
        let sql = format!(
            "SELECT facet, name, state, value, effective_from, recorded_from, source_id,
                    observation_id, schema_path, source_time
             FROM fact WHERE subject = ?1 AND {} ORDER BY facet, name",
            self.when.sql()
        );
        let mut statement = self.snapshot.db.prepare_cached(&sql)?;
        let mut rows = statement.query(params![id, self.when.known, self.when.effective])?;
        let mut properties = Vec::new();
        while let Some(row) = rows.next()? {
            let value: Option<Vec<u8>> = row.get(3)?;
            properties.push(v1::Property {
                facet: row.get(0)?,
                name: row.get(1)?,
                state: row.get(2)?,
                value: value.as_deref().map(decode).transpose()?,
                effective_from_ns: row.get(4)?,
                recorded_at_ns: row.get(5)?,
                provenance: Some(v1::Provenance {
                    source_id: row.get(6)?,
                    observation_id: row.get(7)?,
                    schema_path: row.get(8)?,
                    source_time_ns: row.get(9)?,
                }),
            });
        }
        Ok(properties)
    }

    fn aliases(&self, id: &str) -> Result<Vec<v1::Alias>> {
        let sql = format!(
            "SELECT {ALIAS_COLUMNS} FROM alias WHERE resource_id = ?1 AND {}
             ORDER BY provider, kind, value, incarnation, valid_from",
            self.when
                .sql()
                .replace("effective_to", "valid_to")
                .replace("effective_from", "valid_from")
        );
        let mut statement = self.snapshot.db.prepare_cached(&sql)?;
        let rows = statement.query_map(
            params![id, self.when.known, self.when.effective],
            alias_from_row,
        )?;
        rows.map(|alias| {
            let mut alias = alias?;
            if alias.valid_to_ns == OPEN {
                alias.valid_to_ns = 0;
            }
            Ok(alias)
        })
        .collect()
    }

    /// The revision a resource or relationship had at the selected knowledge.
    fn revision(&self, id: &str, present: i64) -> Result<u64> {
        if self.when.known == OPEN {
            return Ok(present.unsigned_abs());
        }
        let revision: Option<i64> = self
            .snapshot
            .db
            .prepare_cached(
                "SELECT revision FROM journal
                 WHERE entity_id = ?1 AND entity_kind IN ('resource', 'relationship')
                   AND recorded_at <= ?2 ORDER BY position DESC LIMIT 1",
            )?
            .query_row(params![id, self.when.known], |row| row.get(0))
            .optional()?;
        Ok(revision.unwrap_or(0).unsigned_abs())
    }

    fn resource(&self, id: &str) -> Result<Option<v1::Resource>> {
        let Some(base) = self.base(id)? else {
            return Ok(None);
        };
        let Some(version) = self.version(id)? else {
            return Ok(None);
        };
        self.render(id, base, version).map(Some)
    }

    fn render(&self, id: &str, base: Base, version: Version) -> Result<v1::Resource> {
        Ok(v1::Resource {
            id: id.to_owned(),
            path: self.path(&base, &version)?,
            revision: self.revision(id, base.revision)?,
            properties: self.properties(id)?,
            aliases: if self.include_aliases {
                self.aliases(id)?
            } else {
                Vec::new()
            },
            r#type: base.type_name,
            schema_version: version.schema_version,
            scope_id: base.scope_id,
            lifecycle: version.lifecycle,
            parent_id: version.parent_id,
            name: version.name,
            effective_from_ns: version.effective_from,
            recorded_at_ns: version.recorded_from,
        })
    }

    fn path(&self, base: &Base, version: &Version) -> Result<String> {
        let segment = |type_name: &str, name: &str| -> Result<String> {
            let registered = self.snapshot.registry.resource_type(type_name);
            let collection = registered
                .map_err(|e| StoreError::Unavailable(e.to_string()))?
                .collection
                .as_str();
            Ok(format!(
                "{}/{}",
                encode_segment(collection),
                encode_segment(name)
            ))
        };
        let mut segments = vec![segment(&base.type_name, &version.name)?];
        let mut parent = version.parent_id.clone();
        while !parent.is_empty() && segments.len() < MAX_CONTAINMENT {
            let (type_name, name, next): (String, String, String) = self
                .snapshot
                .db
                .prepare_cached("SELECT type, name, parent_id FROM resource WHERE id = ?1")?
                .query_row([&parent], |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)))?;
            // Evidence about a contained resource can be older than the first
            // evidence about its container, which then lends its present name.
            let (name, next) = match self.version(&parent)? {
                Some(then) => (then.name, then.parent_id),
                None => (name, next),
            };
            segments.push(segment(&type_name, &name)?);
            parent = next;
        }
        segments.reverse();
        let scope = self
            .snapshot
            .scopes
            .path(&base.scope_id, self.when, &self.sight);
        Ok(format!("{scope}:{}", segments.join("/")))
    }

    /// The visible resource a path named at the selected time.
    fn resolve(&self, path: &ScopedPath) -> Result<Option<String>> {
        let scopes = &self.snapshot.scopes;
        let Some(scope) = scopes.resolve(&path.scopes, self.when, &self.sight) else {
            return Ok(None);
        };
        let (mut parent_id, mut parent_type) = (String::new(), String::new());
        for (collection, name) in &path.resources {
            let registry = self.snapshot.registry;
            let Some(registered) = registry.type_in_collection(&parent_type, collection) else {
                return Ok(None);
            };
            let mut statement = self.snapshot.db.prepare_cached(
                "SELECT DISTINCT v.subject FROM version v JOIN resource r ON r.id = v.subject
                 WHERE v.parent_id = ?1 AND v.name = ?2 AND r.type = ?3 AND r.scope_id = ?4",
            )?;
            let candidates: Vec<String> = statement
                .query_map(
                    params![parent_id, name, registered.type_name, scope],
                    |row| row.get(0),
                )?
                .collect::<std::result::Result<_, _>>()?;
            let mut found = None;
            for id in candidates {
                let named = self.version(&id)?.is_some_and(|v| {
                    v.name == *name
                        && v.parent_id == parent_id
                        && (v.lifecycle == ACTIVE || v.lifecycle == CONTESTED)
                });
                if named {
                    found = Some(id);
                    break;
                }
            }
            let Some(id) = found else {
                return Ok(None);
            };
            parent_id = id;
            parent_type.clone_from(&registered.type_name);
        }
        Ok(Some(parent_id))
    }

    fn resources(
        &self,
        filter: &ResourceFilter,
        page: &Page,
    ) -> Result<(Vec<v1::Resource>, Option<String>)> {
        let mut filling = Filling::new(page);
        let scopes: BTreeSet<&String> = if filter.scope_id.is_empty() {
            self.sight.visible.iter().collect()
        } else if filter.include_descendant_scopes && self.sight.visible.contains(&filter.scope_id)
        {
            let below = self.snapshot.scopes.tree.subtree(&filter.scope_id);
            self.sight
                .visible
                .iter()
                .filter(|s| below.contains(*s))
                .collect()
        } else {
            self.sight
                .visible
                .iter()
                .filter(|s| **s == filter.scope_id)
                .collect()
        };
        let parent_hidden = !filter.parent_id.is_empty() && self.base(&filter.parent_id)?.is_none();
        if scopes.is_empty() || parent_hidden {
            return Ok(filling.finish());
        }

        let mut after = page.after.clone();
        loop {
            self.snapshot.cancel.check()?;
            let candidates = self.candidates(filter, &scopes, &after)?;
            for id in &candidates {
                let Some(base) = self.base(id)? else {
                    continue;
                };
                if !scopes.contains(&base.scope_id)
                    || !(filter.type_name.is_empty() || base.type_name == filter.type_name)
                {
                    continue;
                }
                let Some(version) = self.version(id)? else {
                    continue;
                };
                if !(filter.parent_id.is_empty() || version.parent_id == filter.parent_id)
                    || !(filter.include_inactive || is_listed(version.lifecycle))
                {
                    continue;
                }
                if !filling.add(id, || self.render(id, base, version))? {
                    return Ok(filling.finish());
                }
            }
            match candidates.last() {
                Some(last) if candidates.len() >= CHUNK => after.clone_from(last),
                _ => return Ok(filling.finish()),
            }
        }
    }

    /// The next identifiers, in order, that may belong to the listing. Every
    /// one that does belong is included.
    fn candidates(
        &self,
        filter: &ResourceFilter,
        scopes: &BTreeSet<&String>,
        after: &str,
    ) -> Result<Vec<String>> {
        let fetch = |sql: &str, key: &str| -> Result<Vec<String>> {
            let mut statement = self.snapshot.db.prepare_cached(sql)?;
            let rows = statement.query_map(params![after, CHUNK as i64, key], |row| row.get(0))?;
            Ok(rows.collect::<std::result::Result<_, _>>()?)
        };
        if !filter.parent_id.is_empty() {
            return fetch(
                "SELECT DISTINCT subject FROM version WHERE parent_id = ?3 AND subject > ?1
                 ORDER BY subject LIMIT ?2",
                &filter.parent_id,
            );
        }
        if scopes.len() <= MAX_SCOPE_RANGES {
            // The first CHUNK of the union are among the first CHUNK of each.
            let mut merged = BTreeSet::new();
            for scope in scopes {
                merged.extend(fetch(
                    "SELECT id FROM resource WHERE scope_id = ?3 AND id > ?1
                     ORDER BY id LIMIT ?2",
                    scope,
                )?);
            }
            return Ok(merged.into_iter().take(CHUNK).collect());
        }
        if filter.type_name.is_empty() {
            return fetch(
                "SELECT id FROM resource WHERE id > ?1 AND ?3 = '' ORDER BY id LIMIT ?2",
                "",
            );
        }
        fetch(
            "SELECT id FROM resource WHERE type = ?3 AND id > ?1 ORDER BY id LIMIT ?2",
            &filter.type_name,
        )
    }

    fn relationships(
        &self,
        filter: &RelationshipFilter,
        page: &Page,
    ) -> Result<(Vec<v1::Relationship>, Option<String>)> {
        let mut filling = Filling::new(page);
        if self.base(&filter.resource_id)?.is_none() {
            return Ok(filling.finish());
        }
        let mut after = page.after.clone();
        loop {
            self.snapshot.cancel.check()?;
            let mut merged = BTreeSet::new();
            for (wanted, sql) in [
                (
                    filter.outgoing,
                    "SELECT id FROM relationship WHERE source_resource = ?1 AND id > ?2
                     ORDER BY id LIMIT ?3",
                ),
                (
                    filter.incoming,
                    "SELECT id FROM relationship WHERE target_resource = ?1 AND id > ?2
                     ORDER BY id LIMIT ?3",
                ),
            ] {
                if wanted {
                    let mut statement = self.snapshot.db.prepare_cached(sql)?;
                    let rows = statement
                        .query_map(params![filter.resource_id, after, CHUNK as i64], |row| {
                            row.get::<_, String>(0)
                        })?;
                    for id in rows {
                        merged.insert(id?);
                    }
                }
            }
            let candidates: Vec<String> = merged.into_iter().take(CHUNK).collect();
            for id in &candidates {
                let Some((edge, lifecycle)) = self.relationship(id, &filter.type_name)? else {
                    continue;
                };
                if !(filter.include_inactive || is_listed(lifecycle)) {
                    continue;
                }
                if !filling.add(id, || self.complete(edge))? {
                    return Ok(filling.finish());
                }
            }
            match candidates.last() {
                Some(last) if candidates.len() >= CHUNK => after.clone_from(last),
                _ => return Ok(filling.finish()),
            }
        }
    }

    /// A relationship at the selected time, without its properties, when the
    /// caller may see both ends.
    fn relationship(&self, id: &str, type_name: &str) -> Result<Option<(v1::Relationship, i32)>> {
        let (kind, source_id, target_id, revision): (String, String, String, i64) = self
            .snapshot
            .db
            .prepare_cached(
                "SELECT type, source_resource, target_resource, revision
                 FROM relationship WHERE id = ?1",
            )?
            .query_row([id], |row| {
                Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?))
            })?;
        if !(type_name.is_empty() || kind == type_name)
            || self.base(&source_id)?.is_none()
            || self.base(&target_id)?.is_none()
        {
            return Ok(None);
        }
        let Some(version) = self.version(id)? else {
            return Ok(None);
        };
        Ok(Some((
            v1::Relationship {
                id: id.to_owned(),
                r#type: kind,
                source_id,
                target_id,
                lifecycle: version.lifecycle,
                revision: self.revision(id, revision)?,
                properties: Vec::new(),
                provenance: Some(version.provenance),
                effective_from_ns: version.effective_from,
                recorded_at_ns: version.recorded_from,
            },
            version.lifecycle,
        )))
    }

    fn complete(&self, mut edge: v1::Relationship) -> Result<v1::Relationship> {
        edge.properties = self.properties(&edge.id)?;
        Ok(edge)
    }
}

fn is_listed(lifecycle: i32) -> bool {
    lifecycle == ACTIVE || lifecycle == CONTESTED
}

#[cfg(test)]
mod tests {
    use rusqlite::StatementStatus;

    use super::*;

    #[test]
    fn the_position_at_a_time_does_not_cost_the_history_after_it()
    -> std::result::Result<(), Box<dyn std::error::Error>> {
        let dir = tempfile::tempdir()?;
        let db = crate::schema::open_writer(&dir.path().join("store"), true)?;
        // Two entries to a commit.
        db.execute_batch(
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 20000)
             INSERT INTO journal SELECT i, (i + 1) / 2 * 10, 'resource', '', '', 0, 1, '', '', '',
                 NULL FROM n",
        )?;
        let mut statement = db.prepare(POSITION_AT)?;
        for (known, expected) in [(9, None), (10, Some(2)), (99_999, Some(19_998))] {
            let position: Option<i64> =
                statement.query_row([known], |row| row.get(0)).optional()?;
            assert_eq!(position, expected, "{known}");
        }
        let steps = statement.get_status(StatementStatus::VmStep);
        assert!(steps < 200, "{steps} steps");
        Ok(())
    }
}
