// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Applying a connector's batch: identity, facts, journal and checkpoint in
//! one transaction.

use std::collections::BTreeSet;
use std::sync::atomic::{AtomicUsize, Ordering};

use kadupul_graph_core::ids::IdKind;
use kadupul_graph_core::observation::{
    AliasKey, Applied, Authority, ObservationBatch, ObservationSink, PropertyObservation,
    RelationshipChange, RelationshipObservation, ResourceChange, ResourceObservation, ScanMarker,
    SinkError, SourcePhase, SourceStatusSink,
};
use kadupul_graph_core::registry::{PropertyType, Registry, check_property};
use kadupul_graph_proto::v1;
use prost::Message;
use rusqlite::{OptionalExtension, params};

use crate::convert::{encode_property, facet_number};
use crate::error::{Result, StoreError};
use crate::timeline::{Covering, Interval, OPEN, Plan, plan};
use crate::{Cancel, Cause, Commit, Entry, MAX_WAITING_BATCHES, Store};

const MAX_OBSERVATIONS: usize = 100_000;
const MAX_TEXT: usize = 1_024;
const MAX_VALUE: usize = 64 << 10;
/// An alias may be scoped by a resource that is itself named by an alias.
const MAX_ALIAS_DEPTH: usize = 16;

const ACTIVE: i32 = v1::Lifecycle::Active as i32;
const DELETED: i32 = v1::Lifecycle::Deleted as i32;
const RETIRED: i32 = v1::Lifecycle::Retired as i32;
const PROPERTY_DELETED: i32 = v1::PropertyState::Deleted as i32;

fn reject<T>(reason: impl Into<String>) -> Result<T> {
    Err(StoreError::Invalid(reason.into()))
}

fn sink_error(error: StoreError) -> SinkError {
    match error {
        StoreError::Unavailable(reason) => SinkError::Unavailable { reason },
        StoreError::Cancelled => SinkError::Unavailable {
            reason: "the engine is stopping".into(),
        },
        other => SinkError::Rejected {
            reason: other.to_string(),
        },
    }
}

/// A place among the batches that wait for the writer, given back on drop.
struct Turn<'a>(&'a AtomicUsize);

impl<'a> Turn<'a> {
    fn take(waiting: &'a AtomicUsize) -> Option<Self> {
        let turn = Self(waiting);
        (waiting.fetch_add(1, Ordering::Relaxed) < MAX_WAITING_BATCHES).then_some(turn)
    }
}

impl Drop for Turn<'_> {
    fn drop(&mut self) {
        self.0.fetch_sub(1, Ordering::Relaxed);
    }
}

impl ObservationSink for Store {
    fn apply(&self, batch: ObservationBatch) -> std::result::Result<Applied, SinkError> {
        validate(&batch, self.registry()).map_err(sink_error)?;
        let _turn = Turn::take(&self.0.waiting).ok_or(SinkError::Backpressure)?;
        let cause = Cause {
            source_id: batch.source_id.clone(),
            ..Cause::default()
        };
        self.write(cause, &Cancel::default(), |commit| apply(commit, &batch))
            .map_err(sink_error)
    }

    fn checkpoint(&self, source_id: &str) -> std::result::Result<Option<Vec<u8>>, SinkError> {
        self.read(&Cancel::default(), |snapshot| {
            Ok(snapshot
                .db
                .prepare_cached("SELECT checkpoint FROM source_status WHERE source_id = ?1")?
                .query_row([source_id], |row| row.get(0))
                .optional()?
                .flatten())
        })
        .map_err(sink_error)
    }
}

impl SourceStatusSink for Store {
    fn report(&self, source_id: &str, phase: SourcePhase, at_ns: i64) {
        let (number, error) = match phase {
            SourcePhase::Connecting => (v1::source_status::Phase::Connecting, None),
            SourcePhase::Synchronizing => (v1::source_status::Phase::Synchronizing, None),
            SourcePhase::Live => (v1::source_status::Phase::Live, Some(String::new())),
            SourcePhase::Degraded { error_class } => (
                v1::source_status::Phase::Degraded,
                Some(safe_error_class(error_class)),
            ),
        };
        let live = number == v1::source_status::Phase::Live;
        let outcome = self.write(Cause::default(), &Cancel::default(), |commit| {
            // A report for a source that does not exist has nowhere to go.
            commit
                .db
                .prepare_cached(
                    "INSERT INTO source_status(source_id, phase, last_success, last_error)
                     SELECT id, ?2, ?3, COALESCE(?4, '') FROM source WHERE id = ?1
                     ON CONFLICT(source_id) DO UPDATE SET
                         phase = excluded.phase,
                         last_success = MAX(last_success, excluded.last_success),
                         last_error = COALESCE(?4, last_error)",
                )?
                .execute(params![
                    source_id,
                    number as i32,
                    if live { at_ns } else { 0 },
                    error
                ])?;
            Ok(())
        });
        if let Err(error) = outcome {
            tracing::warn!(source_id, %error, "source status was not recorded");
        }
    }
}

/// An error class is a fixed word. Anything else might carry an address or a
/// credential, so it is not stored.
fn safe_error_class(class: String) -> String {
    let fixed_word = (1..=32).contains(&class.len())
        && class
            .bytes()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'-' || b == b'_');
    if fixed_word { class } else { "other".into() }
}

/// Everything that can be decided without the stored state.
fn validate(batch: &ObservationBatch, registry: &Registry) -> Result<()> {
    if !IdKind::Source.is_valid(&batch.source_id) {
        return reject("the batch does not name a source id");
    }
    if batch.idempotency_key.is_empty() || batch.idempotency_key.len() > MAX_TEXT {
        return reject("the idempotency key is empty or too long");
    }
    if batch.resources.len() + batch.relationships.len() > MAX_OBSERVATIONS {
        return reject("the batch has too many observations");
    }
    check_time(batch.received_at_ns)?;
    for observed in &batch.resources {
        let name = &observed.key.resource_type;
        let registered = registry.resource_type(name).map_err(invalid)?;
        registry
            .check_schema_version(name, &observed.schema_version)
            .map_err(invalid)?;
        check_time(observed.observed_at_ns)?;
        check_alias(&observed.key, registry, 0)?;
        for alias in &observed.other_aliases {
            if alias.resource_type != *name {
                return reject(format!("an alias of a {name} names another type"));
            }
            check_alias(alias, registry, 0)?;
        }
        if let Some(parent) = &observed.parent {
            if parent.resource_type != registered.parent_type {
                return reject(format!("a {name} was reported inside a wrong type"));
            }
            check_alias(parent, registry, 0)?;
        }
        if let ResourceChange::Upsert {
            name: label,
            properties,
        } = &observed.change
        {
            if observed.parent.is_none() && !registered.parent_type.is_empty() {
                return reject(format!("a {name} was reported without its parent"));
            }
            if label.is_empty() || label.len() > MAX_TEXT {
                return reject(format!("the name of a {name} is empty or too long"));
            }
            check_properties(name, &registered.properties, properties)?;
        }
    }
    for observed in &batch.relationships {
        let key = &observed.key;
        let name = &key.relationship_type;
        let registered = registry.relationship_type(name).map_err(invalid)?;
        registry
            .check_schema_version(name, &observed.schema_version)
            .map_err(invalid)?;
        check_time(observed.observed_at_ns)?;
        if key.discriminator.len() > MAX_TEXT {
            return reject(format!("the discriminator of a {name} is too long"));
        }
        for (end, allowed) in [
            (&key.source, &registered.source_types),
            (&key.target, &registered.target_types),
        ] {
            check_alias(end, registry, 0)?;
            if !allowed.is_empty() && !allowed.contains(&end.resource_type) {
                return reject(format!("a {name} may not join a {}", end.resource_type));
            }
        }
        if let RelationshipChange::Upsert { properties } = &observed.change {
            check_properties(name, &registered.properties, properties)?;
        }
    }
    Ok(())
}

fn invalid(error: kadupul_graph_core::registry::RegistryError) -> StoreError {
    StoreError::Invalid(error.to_string())
}

fn check_time(time: i64) -> Result<()> {
    if time < 0 {
        return reject("a time lies before the Unix epoch");
    }
    Ok(())
}

fn check_alias(alias: &AliasKey, registry: &Registry, depth: usize) -> Result<()> {
    let registered = registry
        .resource_type(&alias.resource_type)
        .map_err(invalid)?;
    if !registered.alias_kinds.contains(&alias.kind) {
        return reject(format!(
            "{} registers no alias kind {:?}",
            alias.resource_type, alias.kind
        ));
    }
    if alias.provider.is_empty() || alias.value.is_empty() {
        return reject("an alias has no provider or no value");
    }
    if [&alias.provider, &alias.value, &alias.incarnation]
        .iter()
        .any(|text| text.len() > MAX_TEXT)
    {
        return reject("an alias is too long");
    }
    match &alias.authority {
        Authority::Source => Ok(()),
        Authority::Resource(_) if depth >= MAX_ALIAS_DEPTH => reject("an alias is nested too deep"),
        Authority::Resource(parent) => check_alias(parent, registry, depth + 1),
    }
}

fn check_properties(
    owner: &str,
    registered: &[PropertyType],
    observed: &[PropertyObservation],
) -> Result<()> {
    for property in observed {
        check_time(property.source_time_ns)?;
        check_property(owner, registered, property).map_err(invalid)?;
        let (_, value) = encode_property(&property.value);
        if value.is_some_and(|v| v.len() > MAX_VALUE) || property.schema_path.len() > MAX_TEXT {
            return reject(format!("{owner} property {:?} is too large", property.name));
        }
    }
    Ok(())
}

fn apply(commit: &mut Commit<'_>, batch: &ObservationBatch) -> Result<Applied> {
    let source = commit
        .db
        .prepare_cached("SELECT scope_id, enabled FROM source WHERE id = ?1")?
        .query_row([&batch.source_id], |row| {
            Ok((row.get::<_, String>(0)?, row.get::<_, bool>(1)?))
        })
        .optional()?;
    let Some((scope_id, enabled)) = source else {
        return reject("the batch names a source that does not exist");
    };
    let first: Option<i64> = commit
        .db
        .prepare_cached(
            "SELECT position FROM applied_batch WHERE source_id = ?1 AND idempotency_key = ?2",
        )?
        .query_row([&batch.source_id, &batch.idempotency_key], |row| row.get(0))
        .optional()?;
    if let Some(position) = first {
        return Ok(Applied {
            position: position.unsigned_abs(),
            duplicate: true,
            unmodeled: 0,
        });
    }
    if !enabled {
        return reject("the source is disabled");
    }

    let received = if batch.received_at_ns == 0 {
        commit.now
    } else {
        batch.received_at_ns
    };
    let mut applier = Applier {
        commit,
        source_id: &batch.source_id,
        scope_id: &scope_id,
        received,
        touched: BTreeSet::new(),
    };
    applier.resources(&batch.resources)?;
    for observed in &batch.relationships {
        applier.relationship(observed)?;
    }
    applier.check_sibling_names()?;
    record_progress(commit, batch, received)?;
    Ok(Applied {
        position: commit.position().unsigned_abs(),
        duplicate: false,
        unmodeled: 0,
    })
}

/// The idempotency key, checkpoint and scan state, in the batch's commit.
fn record_progress(commit: &Commit<'_>, batch: &ObservationBatch, received: i64) -> Result<()> {
    let (generation, complete) = match &batch.scan {
        ScanMarker::Delta => (None, false),
        ScanMarker::SnapshotPart { generation } => (Some(*generation), false),
        ScanMarker::SnapshotComplete { generation, .. } => (Some(*generation), true),
    };
    commit
        .db
        .prepare_cached(
            "INSERT INTO source_status(source_id, phase, last_success, last_full_sync,
                 last_applied_position, scan_generation, scan_complete, checkpoint)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8)
             ON CONFLICT(source_id) DO UPDATE SET
                 last_success = MAX(last_success, excluded.last_success),
                 last_full_sync = MAX(last_full_sync, excluded.last_full_sync),
                 last_applied_position = MAX(last_applied_position, excluded.last_applied_position),
                 scan_complete = IIF(excluded.scan_generation IS NULL,
                     scan_complete, excluded.scan_complete),
                 scan_generation = COALESCE(excluded.scan_generation, scan_generation),
                 checkpoint = COALESCE(excluded.checkpoint, checkpoint)",
        )?
        .execute(params![
            batch.source_id,
            v1::source_status::Phase::Connecting as i32,
            received,
            if complete { received } else { 0 },
            if commit.changed() {
                commit.position()
            } else {
                0
            },
            // A generation is an opaque counter; SQLite keeps its bits.
            generation.map(u64::cast_signed),
            complete,
            batch.checkpoint,
        ])?;
    commit
        .db
        .prepare_cached(
            "INSERT INTO applied_batch(source_id, idempotency_key, position, recorded_at)
             VALUES (?1, ?2, ?3, ?4)",
        )?
        .execute(params![
            batch.source_id,
            batch.idempotency_key,
            commit.position(),
            commit.now
        ])?;
    Ok(())
}

/// An alias row that names a resource at, or next after, some time.
struct AliasMatch {
    rowid: i64,
    resource_id: String,
    valid: Interval,
}

/// The part of a resource or relationship that has its own history.
#[derive(Debug, Clone, PartialEq, Eq)]
struct Header {
    lifecycle: i32,
    name: String,
    parent_id: String,
    schema_version: String,
}

/// Where a recorded row came from.
#[derive(Debug, Clone)]
struct Origin {
    source_id: String,
    observation_id: String,
    source_time: i64,
}

struct HeaderRow {
    interval: Interval,
    confirmed: i64,
    header: Header,
    origin: Origin,
}

struct FactRow {
    interval: Interval,
    confirmed: i64,
    state: i32,
    value: Option<Vec<u8>>,
    schema_path: String,
    origin: Origin,
}

struct Applier<'c, 'a> {
    commit: &'c mut Commit<'a>,
    source_id: &'c str,
    scope_id: &'c str,
    received: i64,
    /// Resources whose name or lifecycle may have changed.
    touched: BTreeSet<String>,
}

impl Applier<'_, '_> {
    /// When a statement became true. A time after this commit can only come
    /// from a source whose clock runs ahead, and would hide every later
    /// statement until that time has passed, so it counts as now. The
    /// provenance keeps the time the source gave.
    fn effective(&self, source_time: i64, fallback: i64) -> i64 {
        let time = if source_time == 0 {
            fallback
        } else {
            source_time
        };
        time.min(self.commit.now)
    }

    /// Applies resources in order. One whose parent is reported later in the
    /// same batch waits for it; observations of one resource share a parent,
    /// so they keep their order among themselves.
    fn resources(&mut self, observed: &[ResourceObservation]) -> Result<()> {
        let mut pending: Vec<&ResourceObservation> = observed.iter().collect();
        loop {
            let before = pending.len();
            let mut deferred = Vec::new();
            for one in pending {
                if !self.resource(one)? {
                    deferred.push(one);
                }
            }
            if deferred.is_empty() {
                return Ok(());
            }
            if deferred.len() == before {
                return reject("a resource was reported inside one that is not known");
            }
            pending = deferred;
        }
    }

    /// Returns false when the containing resource is not known yet.
    fn resource(&mut self, observed: &ResourceObservation) -> Result<bool> {
        let at = self.effective(observed.observed_at_ns, self.received);
        let Some(authority) = self.authority(&observed.key.authority, at)? else {
            // Nothing to delete inside something that was never seen.
            return Ok(matches!(observed.change, ResourceChange::Delete));
        };
        let origin = Origin {
            source_id: self.source_id.to_owned(),
            observation_id: IdKind::Observation.generate(),
            source_time: observed.observed_at_ns,
        };
        match &observed.change {
            ResourceChange::Delete => {
                if let Some(found) = self.find(&observed.key, &authority, at)? {
                    self.set_lifecycle(&found.resource_id, at, DELETED, &origin)?;
                }
                Ok(true)
            }
            ResourceChange::Upsert { name, properties } => {
                let parent_id = match &observed.parent {
                    None => String::new(),
                    Some(parent) => match self.resolve(parent, at)? {
                        Some(found) => found.resource_id,
                        None => return Ok(false),
                    },
                };
                let header = Header {
                    lifecycle: ACTIVE,
                    name: name.clone(),
                    parent_id,
                    schema_version: observed.schema_version.clone(),
                };
                self.upsert(observed, &authority, at, &header, properties, &origin)
            }
        }
    }

    fn upsert(
        &mut self,
        observed: &ResourceObservation,
        authority: &str,
        at: i64,
        header: &Header,
        properties: &[PropertyObservation],
        origin: &Origin,
    ) -> Result<bool> {
        let key_match = self.find(&observed.key, authority, at)?;
        let mut id = key_match.as_ref().map(|m| m.resource_id.clone());
        let mut missing = Vec::new();
        for alias in &observed.other_aliases {
            let Some(authority) = self.authority(&alias.authority, at)? else {
                return Ok(false);
            };
            match self.find(alias, &authority, at)? {
                None => missing.push((alias, authority)),
                Some(found) => match &id {
                    Some(known) if *known != found.resource_id => {
                        return reject(format!(
                            "the aliases of one {} name different resources",
                            alias.resource_type
                        ));
                    }
                    _ => id = Some(found.resource_id),
                },
            }
        }
        let created = id.is_none();
        let id = id.unwrap_or_else(|| IdKind::Resource.generate());
        if created {
            self.commit
                .db
                .prepare_cached(
                    "INSERT INTO resource(id, type, scope_id, source_id, parent_id, name,
                         lifecycle, revision)
                     VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, 0)",
                )?
                .execute(params![
                    id,
                    observed.key.resource_type,
                    self.scope_id,
                    self.source_id,
                    header.parent_id,
                    header.name,
                    header.lifecycle
                ])?;
            self.use_type(&observed.key.resource_type, &header.schema_version, false)?;
        }

        let position = self.commit.next_position();
        let mut changed = self.revive(&id, at, origin, position)?;
        changed |= self.record_header(&id, at, header, origin, position)?;
        for property in properties {
            changed |= self.record_property(&id, at, property, origin, position)?;
        }
        if changed {
            self.finish("resource", "resource", &id)?;
            self.touched.insert(id.clone());
            self.use_type(&observed.key.resource_type, &header.schema_version, false)?;
        }

        match key_match {
            Some(found) if at < found.valid.0 => self.extend_alias(&observed.key, &found, at)?,
            Some(_) => {}
            None => {
                let until = self.add_alias(&observed.key, authority, &id, at, Some(origin))?;
                if until != OPEN {
                    // A later incarnation already holds the value, so this
                    // resource's time ended when that one began.
                    self.set_lifecycle(&id, until, RETIRED, origin)?;
                }
            }
        }
        for (alias, authority) in missing {
            self.add_alias(alias, &authority, &id, at, None)?;
        }
        Ok(true)
    }

    /// When a resource comes back after an explicit deletion, whatever it had
    /// before went with the deletion. Without this, a property that the
    /// source does not report again would reappear as present.
    fn revive(&self, id: &str, at: i64, origin: &Origin, position: i64) -> Result<bool> {
        let Some(row) = self.header_at(id, at)? else {
            return Ok(false);
        };
        if row.header.lifecycle == ACTIVE {
            return Ok(false);
        }
        let gone = row.interval.0;
        let stale: Vec<(i32, String, String)> = self
            .commit
            .db
            .prepare_cached(
                "SELECT facet, name, schema_path FROM fact
                 WHERE subject = ?1 AND recorded_to = ?2
                   AND effective_from <= ?3 AND effective_to > ?3 AND state <> ?4",
            )?
            .query_map(params![id, OPEN, gone, PROPERTY_DELETED], |row| {
                Ok((row.get(0)?, row.get(1)?, row.get(2)?))
            })?
            .collect::<std::result::Result<_, _>>()?;
        let mut changed = false;
        for (facet, name, schema_path) in stale {
            let statement = Statement {
                facet,
                name: &name,
                state: PROPERTY_DELETED,
                value: None,
                schema_path: &schema_path,
            };
            changed |= self.record_fact(id, gone, &statement, origin, position)?;
        }
        Ok(changed)
    }

    fn set_lifecycle(&mut self, id: &str, at: i64, lifecycle: i32, origin: &Origin) -> Result<()> {
        // Before its first evidence the resource has no name to carry over;
        // a deletion of something not yet seen says nothing.
        let Some(row) = self.header_at(id, at)? else {
            return Ok(());
        };
        let header = Header {
            lifecycle,
            ..row.header
        };
        let position = self.commit.next_position();
        if self.record_header(id, at, &header, origin, position)? {
            self.finish("resource", "resource", id)?;
            self.touched.insert(id.to_owned());
        }
        Ok(())
    }

    fn relationship(&mut self, observed: &RelationshipObservation) -> Result<()> {
        let key = &observed.key;
        let at = self.effective(observed.observed_at_ns, self.received);
        let ends = (
            self.resolve(&key.source, at)?,
            self.resolve(&key.target, at)?,
        );
        let deleted = matches!(observed.change, RelationshipChange::Delete);
        let (Some(from), Some(to)) = ends else {
            if deleted {
                return Ok(());
            }
            return reject(format!(
                "a {} was reported with an end that is not known",
                key.relationship_type
            ));
        };
        let found: Option<String> = self
            .commit
            .db
            .prepare_cached(
                "SELECT id FROM relationship
                 WHERE source_resource = ?1 AND target_resource = ?2 AND type = ?3
                   AND discriminator = ?4 AND source_id = ?5",
            )?
            .query_row(
                params![
                    from.resource_id,
                    to.resource_id,
                    key.relationship_type,
                    key.discriminator,
                    self.source_id
                ],
                |row| row.get(0),
            )
            .optional()?;
        let id = match found {
            Some(id) => id,
            None if deleted => return Ok(()),
            None => {
                let id = IdKind::Relationship.generate();
                self.commit
                    .db
                    .prepare_cached(
                        "INSERT INTO relationship(id, type, source_resource, target_resource,
                             discriminator, source_id, lifecycle, revision)
                         VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, 0)",
                    )?
                    .execute(params![
                        id,
                        key.relationship_type,
                        from.resource_id,
                        to.resource_id,
                        key.discriminator,
                        self.source_id,
                        ACTIVE
                    ])?;
                id
            }
        };
        let origin = Origin {
            source_id: self.source_id.to_owned(),
            observation_id: IdKind::Observation.generate(),
            source_time: observed.observed_at_ns,
        };
        let header = Header {
            lifecycle: if deleted { DELETED } else { ACTIVE },
            name: String::new(),
            parent_id: String::new(),
            schema_version: observed.schema_version.clone(),
        };
        let position = self.commit.next_position();
        let mut changed = false;
        if !deleted {
            changed |= self.revive(&id, at, &origin, position)?;
        }
        changed |= self.record_header(&id, at, &header, &origin, position)?;
        if let RelationshipChange::Upsert { properties } = &observed.change {
            for property in properties {
                changed |= self.record_property(&id, at, property, &origin, position)?;
            }
        }
        if changed {
            self.finish("relationship", "relationship", &id)?;
            self.use_type(&key.relationship_type, &header.schema_version, true)?;
        }
        Ok(())
    }

    /// Updates the present header and revision and writes the journal entry
    /// for the rows recorded at the next position.
    fn finish(&mut self, kind: &str, table: &str, id: &str) -> Result<()> {
        let (prior, was): (i64, i32) = self
            .commit
            .db
            .prepare_cached(&format!(
                "SELECT revision, lifecycle FROM {table} WHERE id = ?1"
            ))?
            .query_row([id], |row| Ok((row.get(0)?, row.get(1)?)))?;
        let present = self.header_at(id, OPEN - 1)?;
        let now = match present {
            Some(row) => {
                let header = row.header;
                if table == "resource" {
                    self.commit
                        .db
                        .prepare_cached(
                            "UPDATE resource SET lifecycle = ?2, name = ?3, parent_id = ?4,
                                 revision = revision + 1 WHERE id = ?1",
                        )?
                        .execute(params![id, header.lifecycle, header.name, header.parent_id])?;
                } else {
                    self.commit
                        .db
                        .prepare_cached(
                            "UPDATE relationship SET lifecycle = ?2, revision = revision + 1
                             WHERE id = ?1",
                        )?
                        .execute(params![id, header.lifecycle])?;
                }
                header.lifecycle
            }
            None => was,
        };
        let operation = match (prior, was, now) {
            (0, _, _) => "create",
            (_, was, now) if was == now => "update",
            (_, _, DELETED) => "delete",
            (_, _, RETIRED) => "retire",
            _ => "restore",
        };
        self.commit.journal(Entry {
            kind,
            id,
            operation,
            prior_revision: prior,
            revision: prior + 1,
            detail: None,
        })
    }

    fn use_type(&self, name: &str, version: &str, relationship: bool) -> Result<()> {
        self.commit
            .db
            .prepare_cached(
                "INSERT OR IGNORE INTO used_type(type, schema_version, is_relationship)
                 VALUES (?1, ?2, ?3)",
            )?
            .execute(params![name, version, relationship])?;
        Ok(())
    }

    /// Checked after the whole batch, so that two resources can exchange
    /// names in one commit.
    fn check_sibling_names(&self) -> Result<()> {
        for id in &self.touched {
            let clash: Option<String> = self
                .commit
                .db
                .prepare_cached(
                    "SELECT r.type FROM resource r JOIN resource o
                       ON o.parent_id = r.parent_id AND o.name = r.name AND o.type = r.type
                      AND o.scope_id = r.scope_id
                     WHERE r.id = ?1 AND o.id <> r.id AND r.lifecycle = ?2 AND o.lifecycle = ?2
                     LIMIT 1",
                )?
                .query_row(params![id, ACTIVE], |row| row.get(0))
                .optional()?;
            if let Some(type_name) = clash {
                return reject(format!(
                    "another active {type_name} beside it already has this name"
                ));
            }
        }
        Ok(())
    }

    // Aliases.

    fn authority(&self, authority: &Authority, at: i64) -> Result<Option<String>> {
        match authority {
            Authority::Source => Ok(Some(self.source_id.to_owned())),
            Authority::Resource(alias) => Ok(self.resolve(alias, at)?.map(|m| m.resource_id)),
        }
    }

    fn resolve(&self, alias: &AliasKey, at: i64) -> Result<Option<AliasMatch>> {
        match self.authority(&alias.authority, at)? {
            Some(authority) => self.find(alias, &authority, at),
            None => Ok(None),
        }
    }

    /// The resource an alias names at `at`, or else the first one it names
    /// afterwards: evidence older than the first sighting is still about the
    /// same thing. An alias whose validity ended before `at` names nothing.
    ///
    /// The lookup stays inside the source's scope. A container filed in
    /// another scope is therefore unknown here, and a resource always has the
    /// scope of its container.
    fn find(&self, alias: &AliasKey, authority: &str, at: i64) -> Result<Option<AliasMatch>> {
        self.find_row(alias, authority, at, "incarnation = ?8")
    }

    fn find_row(
        &self,
        alias: &AliasKey,
        authority: &str,
        at: i64,
        incarnation: &str,
    ) -> Result<Option<AliasMatch>> {
        Ok(self
            .commit
            .db
            .prepare_cached(&format!(
                "SELECT rowid, resource_id, valid_from, valid_to FROM alias
                 WHERE authority = ?1 AND value = ?2 AND kind = ?3 AND provider = ?4
                   AND resource_type = ?5 AND scope_id = ?6 AND recorded_to = {OPEN}
                   AND valid_to > ?7 AND {incarnation}
                 ORDER BY valid_from LIMIT 1"
            ))?
            .query_row(
                params![
                    authority,
                    alias.value,
                    alias.kind,
                    alias.provider,
                    alias.resource_type,
                    self.scope_id,
                    at,
                    alias.incarnation
                ],
                |row| {
                    Ok(AliasMatch {
                        rowid: row.get(0)?,
                        resource_id: row.get(1)?,
                        valid: (row.get(2)?, row.get(3)?),
                    })
                },
            )
            .optional()?)
    }

    /// Records that `alias` names `id` from `at`, and returns until when.
    ///
    /// If another incarnation of the value is valid at `at`, its validity
    /// ends there. With `replaced` set the alias is the resource's own key,
    /// and the resource that held the value before is retired: the source
    /// has said that the value now names something else.
    fn add_alias(
        &mut self,
        alias: &AliasKey,
        authority: &str,
        id: &str,
        at: i64,
        replaced: Option<&Origin>,
    ) -> Result<i64> {
        let mut until = OPEN;
        if let Some(other) = self.find_row(alias, authority, at, "incarnation <> ?8")? {
            if other.valid.0 > at {
                until = other.valid.0;
            } else {
                until = other.valid.1;
                self.replace_alias(&other, (other.valid.0, at), "close")?;
                if let Some(origin) = replaced {
                    self.set_lifecycle(&other.resource_id, at, RETIRED, origin)?;
                }
            }
        }
        let recorded = v1::Alias {
            provider: alias.provider.clone(),
            authority: authority.to_owned(),
            scope_id: self.scope_id.to_owned(),
            resource_type: alias.resource_type.clone(),
            kind: alias.kind.clone(),
            value: alias.value.clone(),
            incarnation: alias.incarnation.clone(),
            valid_from_ns: at,
            valid_to_ns: until,
            recorded_at_ns: self.commit.now,
            resource_id: id.to_owned(),
        };
        self.insert_alias(recorded, "create")?;
        Ok(until)
    }

    /// Older evidence moves the start of the validity back, unless another
    /// incarnation held the value then.
    fn extend_alias(&mut self, alias: &AliasKey, found: &AliasMatch, at: i64) -> Result<()> {
        let authority: String = self
            .commit
            .db
            .prepare_cached("SELECT authority FROM alias WHERE rowid = ?1")?
            .query_row([found.rowid], |row| row.get(0))?;
        let held = self
            .find_row(alias, &authority, at, "incarnation <> ?8")?
            .is_some_and(|other| other.valid.0 < found.valid.0);
        if held {
            return Ok(());
        }
        self.replace_alias(found, (at, found.valid.1), "extend")
    }

    /// Ends the recording interval of an alias row and records the same alias
    /// with another validity.
    fn replace_alias(
        &mut self,
        old: &AliasMatch,
        valid: Interval,
        operation: &'static str,
    ) -> Result<()> {
        let mut alias = self
            .commit
            .db
            .prepare_cached(&format!(
                "SELECT {} FROM alias WHERE rowid = ?1",
                crate::read::ALIAS_COLUMNS
            ))?
            .query_row([old.rowid], crate::read::alias_from_row)?;
        alias.valid_from_ns = valid.0;
        alias.valid_to_ns = valid.1;
        alias.recorded_at_ns = self.commit.now;
        self.commit
            .db
            .prepare_cached("DELETE FROM alias WHERE rowid = ?1 AND recorded_from = ?2")?
            .execute(params![old.rowid, self.commit.now])?;
        self.commit
            .db
            .prepare_cached("UPDATE alias SET recorded_to = ?2 WHERE rowid = ?1")?
            .execute(params![old.rowid, self.commit.now])?;
        if valid.0 < valid.1 {
            return self.insert_alias(alias, operation);
        }
        alias.valid_to_ns = valid.0;
        self.journal_alias(alias, operation)
    }

    /// `valid_to_ns` is [`OPEN`] here for an open end; the message that
    /// leaves the store says zero.
    fn insert_alias(&mut self, alias: v1::Alias, operation: &str) -> Result<()> {
        self.commit
            .db
            .prepare_cached(
                "INSERT INTO alias(provider, authority, scope_id, resource_type, kind, value,
                     incarnation, resource_id, valid_from, valid_to, recorded_from, recorded_to,
                     position)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?11, ?12, ?13)",
            )?
            .execute(params![
                alias.provider,
                alias.authority,
                alias.scope_id,
                alias.resource_type,
                alias.kind,
                alias.value,
                alias.incarnation,
                alias.resource_id,
                alias.valid_from_ns,
                alias.valid_to_ns,
                alias.recorded_at_ns,
                OPEN,
                self.commit.next_position()
            ])?;
        self.journal_alias(alias, operation)
    }

    fn journal_alias(&mut self, mut alias: v1::Alias, operation: &str) -> Result<()> {
        if alias.valid_to_ns == OPEN {
            alias.valid_to_ns = 0;
        }
        self.commit.journal(Entry {
            kind: "alias",
            id: &alias.resource_id,
            operation,
            prior_revision: 0,
            revision: 0,
            detail: Some(alias.encode_to_vec()),
        })
    }

    // Timelines.

    fn header_at(&self, id: &str, at: i64) -> Result<Option<HeaderRow>> {
        Ok(self
            .commit
            .db
            .prepare_cached(&format!(
                "SELECT effective_from, effective_to, confirmed, lifecycle, name, parent_id,
                        schema_version, source_id, observation_id, source_time
                 FROM version WHERE subject = ?1 AND recorded_to = {OPEN}
                   AND effective_to > ?2 AND effective_from <= ?2"
            ))?
            .query_row(params![id, at], |row| {
                Ok(HeaderRow {
                    interval: (row.get(0)?, row.get(1)?),
                    confirmed: row.get(2)?,
                    header: Header {
                        lifecycle: row.get(3)?,
                        name: row.get(4)?,
                        parent_id: row.get(5)?,
                        schema_version: row.get(6)?,
                    },
                    origin: Origin {
                        source_id: row.get(7)?,
                        observation_id: row.get(8)?,
                        source_time: row.get(9)?,
                    },
                })
            })
            .optional()?)
    }

    fn record_header(
        &self,
        id: &str,
        at: i64,
        header: &Header,
        origin: &Origin,
        position: i64,
    ) -> Result<bool> {
        let db = self.commit.db;
        let now = self.commit.now;
        let row = self.header_at(id, at)?;
        let covering = row.as_ref().map(|r| Covering {
            interval: r.interval,
            confirmed: r.confirmed,
            same: r.header == *header,
        });
        let next = if row.is_some() {
            None
        } else {
            db.prepare_cached(&format!(
                "SELECT MIN(effective_from) FROM version
                 WHERE subject = ?1 AND recorded_to = {OPEN} AND effective_from > ?2"
            ))?
            .query_row(params![id, at], |row| row.get(0))?
        };
        let (before, new, after) = match plan(at, covering, next) {
            Plan::Confirm(None) => return Ok(false),
            Plan::Confirm(Some(confirmed)) => {
                if let Some(row) = row {
                    db.prepare_cached(&format!(
                        "UPDATE version SET confirmed = ?4 WHERE subject = ?1
                         AND recorded_to = {OPEN} AND effective_to = ?2 AND effective_from = ?3"
                    ))?
                    .execute(params![
                        id,
                        row.interval.1,
                        row.interval.0,
                        confirmed
                    ])?;
                }
                return Ok(false);
            }
            Plan::Record { before, new, after } => (before, new, after),
        };
        let insert = |interval: Interval, confirmed: i64, h: &Header, o: &Origin| -> Result<()> {
            db.prepare_cached(
                "INSERT INTO version(subject, recorded_to, effective_to, effective_from,
                     recorded_from, position, confirmed, lifecycle, name, parent_id,
                     schema_version, source_id, observation_id, source_time)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?11, ?12, ?13, ?14)",
            )?
            .execute(params![
                id,
                OPEN,
                interval.1,
                interval.0,
                now,
                position,
                confirmed,
                h.lifecycle,
                h.name,
                h.parent_id,
                h.schema_version,
                o.source_id,
                o.observation_id,
                o.source_time
            ])?;
            Ok(())
        };
        if let Some(row) = row {
            let (from, to) = row.interval;
            // A row recorded by this same commit was never visible.
            for sql in [
                "DELETE FROM version WHERE subject = ?1 AND recorded_to = ?5
                     AND effective_to = ?2 AND effective_from = ?3 AND recorded_from = ?4",
                "UPDATE version SET recorded_to = ?4 WHERE subject = ?1 AND recorded_to = ?5
                     AND effective_to = ?2 AND effective_from = ?3",
            ] {
                db.prepare_cached(sql)?
                    .execute(params![id, to, from, now, OPEN])?;
            }
            if let Some(interval) = before {
                insert(interval, interval.0, &row.header, &row.origin)?;
            }
            if let Some(interval) = after {
                insert(interval, row.confirmed, &row.header, &row.origin)?;
            }
        }
        insert(new, at, header, origin)?;
        Ok(true)
    }

    fn record_property(
        &self,
        id: &str,
        observed_at: i64,
        property: &PropertyObservation,
        origin: &Origin,
        position: i64,
    ) -> Result<bool> {
        let (state, value) = encode_property(&property.value);
        let statement = Statement {
            facet: facet_number(property.facet),
            name: &property.name,
            state,
            value,
            schema_path: &property.schema_path,
        };
        let origin = Origin {
            source_time: property.source_time_ns,
            ..origin.clone()
        };
        let at = self.effective(property.source_time_ns, observed_at);
        self.record_fact(id, at, &statement, &origin, position)
    }

    fn record_fact(
        &self,
        id: &str,
        at: i64,
        statement: &Statement<'_>,
        origin: &Origin,
        position: i64,
    ) -> Result<bool> {
        let db = self.commit.db;
        let now = self.commit.now;
        let (facet, name) = (statement.facet, statement.name);
        let row = db
            .prepare_cached(&format!(
                "SELECT effective_from, effective_to, confirmed, state, value, schema_path,
                        source_id, observation_id, source_time
                 FROM fact WHERE subject = ?1 AND recorded_to = {OPEN}
                   AND effective_to > ?2 AND effective_from <= ?2 AND facet = ?3 AND name = ?4"
            ))?
            .query_row(params![id, at, facet, name], |row| {
                Ok(FactRow {
                    interval: (row.get(0)?, row.get(1)?),
                    confirmed: row.get(2)?,
                    state: row.get(3)?,
                    value: row.get(4)?,
                    schema_path: row.get(5)?,
                    origin: Origin {
                        source_id: row.get(6)?,
                        observation_id: row.get(7)?,
                        source_time: row.get(8)?,
                    },
                })
            })
            .optional()?;
        let covering = row.as_ref().map(|r| Covering {
            interval: r.interval,
            confirmed: r.confirmed,
            same: r.state == statement.state && r.value == statement.value,
        });
        let next = if row.is_some() {
            None
        } else {
            db.prepare_cached(&format!(
                "SELECT MIN(effective_from) FROM fact WHERE subject = ?1
                 AND recorded_to = {OPEN} AND effective_from > ?2 AND facet = ?3 AND name = ?4"
            ))?
            .query_row(params![id, at, facet, name], |row| row.get(0))?
        };
        let (before, new, after) = match plan(at, covering, next) {
            Plan::Confirm(None) => return Ok(false),
            Plan::Confirm(Some(confirmed)) => {
                if let Some(row) = row {
                    db.prepare_cached(&format!(
                        "UPDATE fact SET confirmed = ?6 WHERE subject = ?1
                         AND recorded_to = {OPEN} AND effective_to = ?2 AND facet = ?3
                         AND name = ?4 AND effective_from = ?5"
                    ))?
                    .execute(params![
                        id,
                        row.interval.1,
                        facet,
                        name,
                        row.interval.0,
                        confirmed
                    ])?;
                }
                return Ok(false);
            }
            Plan::Record { before, new, after } => (before, new, after),
        };
        let insert = |row: &FactRow| -> Result<()> {
            db.prepare_cached(
                "INSERT INTO fact(subject, recorded_to, effective_to, facet, name,
                     effective_from, recorded_from, position, confirmed, state, value,
                     source_id, observation_id, schema_path, source_time)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?11, ?12, ?13, ?14, ?15)",
            )?
            .execute(params![
                id,
                OPEN,
                row.interval.1,
                facet,
                name,
                row.interval.0,
                now,
                position,
                row.confirmed,
                row.state,
                row.value,
                row.origin.source_id,
                row.origin.observation_id,
                row.schema_path,
                row.origin.source_time
            ])?;
            Ok(())
        };
        if let Some(mut row) = row {
            let (from, to) = row.interval;
            // A row recorded by this same commit was never visible.
            for sql in [
                "DELETE FROM fact WHERE subject = ?1 AND recorded_to = ?7 AND effective_to = ?2
                     AND facet = ?3 AND name = ?4 AND effective_from = ?5 AND recorded_from = ?6",
                "UPDATE fact SET recorded_to = ?6 WHERE subject = ?1 AND recorded_to = ?7
                     AND effective_to = ?2 AND facet = ?3 AND name = ?4 AND effective_from = ?5",
            ] {
                db.prepare_cached(sql)?
                    .execute(params![id, to, facet, name, from, now, OPEN])?;
            }
            if let Some(interval) = after {
                row.interval = interval;
                insert(&row)?;
            }
            if let Some(interval) = before {
                row.interval = interval;
                row.confirmed = interval.0;
                insert(&row)?;
            }
        }
        insert(&FactRow {
            interval: new,
            confirmed: at,
            state: statement.state,
            value: statement.value.clone(),
            schema_path: statement.schema_path.to_owned(),
            origin: origin.clone(),
        })?;
        Ok(true)
    }
}

/// What a source said about one property, as it is stored.
struct Statement<'a> {
    facet: i32,
    name: &'a str,
    state: i32,
    value: Option<Vec<u8>>,
    schema_path: &'a str,
}
