// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Administrative changes: scopes and source definitions.

use std::collections::BTreeMap;

use kadupul_graph_core::access::MoveError;
use kadupul_graph_core::ids::IdKind;
use kadupul_graph_proto::v1;
use prost::Message;
use rusqlite::{OptionalExtension, Row, params};
use sha2::{Digest, Sha256};

use crate::convert::decode;
use crate::error::{Fault, Result, StoreError};
use crate::read::Selection;
use crate::scopes::{ScopeVersion, Scopes};
use crate::timeline::OPEN;
use crate::{Cancel, Cause, Commit, Entry, Store};

const MAX_NAME: usize = 255;
const MAX_TEXT: usize = 1_024;
const MAX_SETTINGS: usize = 64;
/// Bounds every path and every walk up the hierarchy.
const MAX_SCOPE_DEPTH: usize = 64;
/// A setting whose name contains one of these is a credential in the wrong
/// place: settings are stored and returned by reads.
const SECRET_WORDS: &[&str] = &["password", "passwd", "secret", "token", "private_key"];

/// The settings a connector kind understands.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub struct SettingRules<'a> {
    /// The only names a source may use.
    pub names: &'a [&'a str],
    /// Those among them that say which device the source reads. They are
    /// fixed once the source has resources, which would otherwise become
    /// resources of another device.
    pub identifying: &'a [&'a str],
}

impl SettingRules<'_> {
    fn check_names(&self, source: &v1::Source) -> Result<()> {
        let mut names = source.settings.keys().map(String::as_str);
        let Some(unknown) = names.find(|name| !self.names.contains(name)) else {
            return Ok(());
        };
        // A name is repeated only when it looks like one. Anything else can be
        // a secret that was typed into the wrong field.
        let plain = unknown.len() <= 32
            && unknown
                .bytes()
                .all(|b| b.is_ascii_lowercase() || b == b'_' || b == b'-');
        let unknown = if plain { unknown } else { "(not shown)" };
        let allowed = if self.names.is_empty() {
            "none".into()
        } else {
            self.names.join(", ")
        };
        invalid(format!(
            "connector {:?} has no setting {unknown}; it has: {allowed}",
            source.connector
        ))
    }

    /// An absent setting and an empty one mean the same to a connector.
    fn changed(&self, old: &v1::Source, new: &v1::Source) -> Option<&str> {
        let value = |s: &v1::Source, name: &str| s.settings.get(name).cloned().unwrap_or_default();
        self.identifying
            .iter()
            .copied()
            .find(|name| value(old, name) != value(new, name))
    }
}

fn invalid<T>(why: impl Into<String>) -> Result<T> {
    Err(StoreError::Invalid(why.into()))
}

fn check_name(what: &str, name: &str) -> Result<()> {
    if name.is_empty() || name.chars().count() > MAX_NAME {
        return invalid(format!("{what} must have 1 to {MAX_NAME} characters"));
    }
    if name.chars().any(char::is_control) {
        return invalid(format!("{what} must not contain control characters"));
    }
    Ok(())
}

/// A path names a scope by its name or by its identifier, so no name may have
/// the shape of an identifier. The shape is taken broadly: letters of any
/// base32 alphabet, in either case.
fn check_scope_name(what: &str, name: &str) -> Result<()> {
    check_name(what, name)?;
    let prefix = IdKind::Scope.prefix();
    let looks_like_id = name
        .split_at_checked(prefix.len())
        .is_some_and(|(p, body)| {
            p.eq_ignore_ascii_case(prefix)
                && body.len() == 26
                && body.bytes().all(|b| b.is_ascii_alphanumeric())
        });
    if looks_like_id {
        return invalid(format!("{what} looks like a scope identifier"));
    }
    Ok(())
}

fn check_id(kind: IdKind, what: &str, id: &str) -> Result<()> {
    if kind.is_valid(id) {
        return Ok(());
    }
    invalid(format!("{what} is not a {} identifier", kind.prefix()))
}

/// Writes one scope version, its journal entry and the tag that makes other
/// connections reload the hierarchy.
pub(crate) fn record_scope(
    commit: &mut Commit<'_>,
    id: &str,
    operation: &str,
    version: &ScopeVersion,
) -> Result<()> {
    let position = commit.next_position();
    let revision = version.revision.cast_signed();
    commit
        .db
        .prepare_cached(
            "INSERT INTO scope_version(scope_id, position, recorded_at, parent_id, name, kind,
                 revision)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7)",
        )?
        .execute(params![
            id,
            position,
            commit.now,
            version.parent,
            version.name,
            version.kind,
            revision
        ])?;
    commit
        .db
        .prepare_cached("UPDATE meta SET value = ?1 WHERE key = 'scopes_position'")?
        .execute([position])?;
    // The path is left out: it depends on the ancestors, which have their own
    // entries.
    let detail = v1::Scope {
        id: id.to_owned(),
        parent_id: version.parent.clone(),
        name: version.name.clone(),
        kind: version.kind.clone(),
        revision: version.revision,
        effective_from_ns: commit.now,
        recorded_at_ns: commit.now,
        path: String::new(),
    };
    commit.journal(Entry {
        kind: "scope",
        id,
        operation,
        prior_revision: revision - 1,
        revision,
        detail: Some(detail.encode_to_vec()),
    })
}

/// One administrative request, reduced to what idempotency compares. The
/// actor is not part of the content: a retry may carry a new request id.
struct Request<'a> {
    method: &'a str,
    key: &'a str,
    actor: Option<v1::Actor>,
    content: Vec<u8>,
}

fn scope_change(commit: &Commit<'_>, id: &str) -> Result<v1::ScopeChange> {
    let scopes = Scopes::load(commit.db)?;
    let scope = scopes
        .current(id)
        .map(|version| scopes.message(id, version, Selection::NOW, None))
        .ok_or(StoreError::NotFound)?;
    Ok(v1::ScopeChange {
        scope: Some(scope),
        position: commit.position().unsigned_abs(),
    })
}

fn check_depth(scopes: &Scopes, parent: &str, added: usize) -> Result<()> {
    if scopes.tree.lineage(parent).count() + added > MAX_SCOPE_DEPTH {
        return Err(StoreError::Precondition(format!(
            "scopes may be nested at most {MAX_SCOPE_DEPTH} deep"
        )));
    }
    Ok(())
}

/// The present version of a scope that is about to change.
fn expect_revision(scopes: &Scopes, id: &str, expected: u64) -> Result<ScopeVersion> {
    let version = scopes.current(id).ok_or(StoreError::NotFound)?.clone();
    if version.parent.is_empty() {
        return Err(StoreError::Precondition(
            "the installation root cannot be moved or renamed".into(),
        ));
    }
    if version.revision != expected {
        return Err(StoreError::Conflict(format!(
            "the scope is at revision {}",
            version.revision
        )));
    }
    Ok(version)
}

fn check_sibling(scopes: &Scopes, parent: &str, name: &str, except: &str) -> Result<()> {
    if scopes.has_child_named(parent, name, except) {
        return Err(StoreError::AlreadyExists(
            "the parent scope already has a child with this name".into(),
        ));
    }
    Ok(())
}

impl Store {
    /// Runs a mutation once per idempotency key. A repeated request with the
    /// same content returns the first answer.
    fn admin<R: Message + Default>(
        &self,
        request: Request<'_>,
        cancel: &Cancel,
        work: impl FnOnce(&mut Commit<'_>) -> Result<R>,
    ) -> Result<R> {
        if request.key.is_empty() || request.key.len() > MAX_TEXT {
            return invalid("idempotency_key is empty or too long");
        }
        let actor = request.actor.unwrap_or_default();
        if actor.principal.len() > MAX_TEXT || actor.request_id.len() > MAX_TEXT {
            return invalid("the actor is too long");
        }
        let mut digest = Sha256::new();
        digest.update(request.method.as_bytes());
        digest.update([0]);
        digest.update(&request.content);
        let digest: [u8; 32] = digest.finalize().into();

        let cause = Cause {
            source_id: String::new(),
            principal: actor.principal,
            request_id: actor.request_id,
        };
        self.write(cause, cancel, |commit| {
            let earlier = commit
                .db
                .prepare_cached(
                    "SELECT digest, response FROM admin_request WHERE idempotency_key = ?1",
                )?
                .query_row([request.key], |row| {
                    Ok((row.get::<_, [u8; 32]>(0)?, row.get::<_, Vec<u8>>(1)?))
                })
                .optional()?;
            if let Some((known, response)) = earlier {
                if known != digest {
                    return Err(StoreError::AlreadyExists(
                        "the idempotency key was used for a different request".into(),
                    ));
                }
                return decode(&response);
            }
            let response = work(commit)?;
            commit
                .db
                .prepare_cached(
                    "INSERT INTO admin_request(idempotency_key, digest, response, recorded_at)
                     VALUES (?1, ?2, ?3, ?4)",
                )?
                .execute(params![
                    request.key,
                    digest,
                    response.encode_to_vec(),
                    commit.now
                ])?;
            Ok(response)
        })
    }

    pub fn create_scope(
        &self,
        mut request: v1::CreateScopeRequest,
        cancel: &Cancel,
    ) -> Result<v1::ScopeChange> {
        check_scope_name("name", &request.name)?;
        if !request.kind.is_empty() {
            check_name("kind", &request.kind)?;
        }
        if !request.parent_id.is_empty() {
            check_id(IdKind::Scope, "parent_id", &request.parent_id)?;
        }
        let key = std::mem::take(&mut request.idempotency_key);
        let actor = request.actor.take();
        let admin = Request {
            method: "CreateScope",
            key: &key,
            actor,
            content: request.encode_to_vec(),
        };
        self.admin(admin, cancel, |commit| {
            let scopes = Scopes::load(commit.db)?;
            let parent = if request.parent_id.is_empty() {
                scopes.root.clone()
            } else {
                request.parent_id
            };
            if !scopes.tree.contains(&parent) {
                return Err(StoreError::NotFound);
            }
            check_sibling(&scopes, &parent, &request.name, "")?;
            check_depth(&scopes, &parent, 1)?;
            let id = IdKind::Scope.generate();
            let version = ScopeVersion {
                parent,
                name: request.name,
                kind: request.kind,
                revision: 1,
                recorded_at: commit.now,
            };
            record_scope(commit, &id, "create", &version)?;
            scope_change(commit, &id)
        })
    }

    pub fn move_scope(
        &self,
        mut request: v1::MoveScopeRequest,
        cancel: &Cancel,
    ) -> Result<v1::ScopeChange> {
        check_id(IdKind::Scope, "scope_id", &request.scope_id)?;
        if !request.new_parent_id.is_empty() {
            check_id(IdKind::Scope, "new_parent_id", &request.new_parent_id)?;
        }
        let key = std::mem::take(&mut request.idempotency_key);
        let actor = request.actor.take();
        let admin = Request {
            method: "MoveScope",
            key: &key,
            actor,
            content: request.encode_to_vec(),
        };
        self.admin(admin, cancel, |commit| {
            let scopes = Scopes::load(commit.db)?;
            let id = request.scope_id;
            let mut version = expect_revision(&scopes, &id, request.expected_revision)?;
            let parent = if request.new_parent_id.is_empty() {
                scopes.root.clone()
            } else {
                request.new_parent_id
            };
            scopes.tree.check_move(&id, &parent).map_err(|e| match e {
                MoveError::UnknownScope => StoreError::NotFound,
                MoveError::Root => {
                    StoreError::Precondition("the installation root cannot be moved".into())
                }
                MoveError::Cycle => StoreError::Precondition(
                    "a scope cannot be moved into itself or one of its descendants".into(),
                ),
            })?;
            if version.parent != parent {
                check_sibling(&scopes, &parent, &version.name, &id)?;
                let base = scopes.tree.lineage(&id).count();
                let height = scopes
                    .tree
                    .subtree(&id)
                    .iter()
                    .map(|s| scopes.tree.lineage(s).count() - base + 1)
                    .max()
                    .unwrap_or(1);
                check_depth(&scopes, &parent, height)?;
                version.parent = parent;
                version.revision += 1;
                record_scope(commit, &id, "move", &version)?;
            }
            scope_change(commit, &id)
        })
    }

    pub fn rename_scope(
        &self,
        mut request: v1::RenameScopeRequest,
        cancel: &Cancel,
    ) -> Result<v1::ScopeChange> {
        check_id(IdKind::Scope, "scope_id", &request.scope_id)?;
        check_scope_name("new_name", &request.new_name)?;
        let key = std::mem::take(&mut request.idempotency_key);
        let actor = request.actor.take();
        let admin = Request {
            method: "RenameScope",
            key: &key,
            actor,
            content: request.encode_to_vec(),
        };
        self.admin(admin, cancel, |commit| {
            let scopes = Scopes::load(commit.db)?;
            let id = request.scope_id;
            let mut version = expect_revision(&scopes, &id, request.expected_revision)?;
            if version.name != request.new_name {
                check_sibling(&scopes, &version.parent, &request.new_name, &id)?;
                version.name = request.new_name;
                version.revision += 1;
                record_scope(commit, &id, "rename", &version)?;
            }
            scope_change(commit, &id)
        })
    }

    /// Creates or updates a source without rules for its settings. The daemon
    /// uses [`Store::upsert_source_with`].
    pub fn upsert_source(
        &self,
        request: v1::UpsertSourceRequest,
        cancel: &Cancel,
    ) -> Result<v1::SourceChange> {
        self.upsert(request, None, cancel)
    }

    /// Creates or updates a source whose connector kind has these rules.
    pub fn upsert_source_with(
        &self,
        request: v1::UpsertSourceRequest,
        rules: SettingRules<'_>,
        cancel: &Cancel,
    ) -> Result<v1::SourceChange> {
        self.upsert(request, Some(rules), cancel)
    }

    fn upsert(
        &self,
        request: v1::UpsertSourceRequest,
        rules: Option<SettingRules<'_>>,
        cancel: &Cancel,
    ) -> Result<v1::SourceChange> {
        let Some(mut source) = request.source else {
            return invalid("source is missing");
        };
        source.id.clear();
        source.revision = 0;
        check_source(&source)?;
        if let Some(rules) = rules {
            rules.check_names(&source)?;
        }
        let admin = Request {
            method: "UpsertSource",
            key: &request.idempotency_key,
            actor: request.actor,
            content: canonical(&source),
        };
        self.admin(admin, cancel, |commit| {
            let scopes = Scopes::load(commit.db)?;
            if !scopes.tree.contains(&source.scope_id) {
                return Err(StoreError::NotFound);
            }
            let stored: Option<Vec<u8>> = commit
                .db
                .prepare_cached("SELECT definition FROM source WHERE name = ?1")?
                .query_row([&source.name], |row| row.get(0))
                .optional()?;
            let stored: Option<v1::Source> = stored.as_deref().map(decode).transpose()?;
            let mut prior_revision = 0;
            if let Some(stored) = &stored {
                source.id.clone_from(&stored.id);
                source.revision = stored.revision;
                if source == *stored {
                    return Ok(v1::SourceChange {
                        source: Some(source),
                        position: commit.position().unsigned_abs(),
                    });
                }
                let fixed = if source.scope_id != stored.scope_id {
                    Some("its scope".to_owned())
                } else if rules.is_some() && source.connector != stored.connector {
                    // Otherwise an identifying setting could be changed by way
                    // of a kind that does not have it.
                    Some("its connector".to_owned())
                } else {
                    rules
                        .and_then(|r| r.changed(stored, &source).map(str::to_owned))
                        .map(|name| format!("setting {name:?}, which identifies the device,"))
                };
                if let Some(fixed) = fixed
                    && has_resources(commit, &stored.id)?
                {
                    return Err(StoreError::Precondition(format!(
                        "the source has reported resources, so {fixed} cannot change"
                    )));
                }
                prior_revision = stored.revision;
            } else {
                source.id = IdKind::Source.generate();
            }
            source.revision = prior_revision + 1;
            let definition = source.encode_to_vec();
            commit
                .db
                .prepare_cached(
                    "INSERT INTO source(id, name, scope_id, enabled, definition)
                     VALUES (?1, ?2, ?3, ?4, ?5)
                     ON CONFLICT(id) DO UPDATE SET scope_id = excluded.scope_id,
                         enabled = excluded.enabled, definition = excluded.definition",
                )?
                .execute(params![
                    source.id,
                    source.name,
                    source.scope_id,
                    source.enabled,
                    definition
                ])?;
            commit.journal(Entry {
                kind: "source",
                id: &source.id,
                operation: if prior_revision == 0 {
                    "create"
                } else {
                    "update"
                },
                prior_revision: prior_revision.cast_signed(),
                revision: source.revision.cast_signed(),
                detail: Some(definition),
            })?;
            Ok(v1::SourceChange {
                source: Some(source),
                position: commit.position().unsigned_abs(),
            })
        })
    }

    /// Every source definition, ordered by name.
    pub fn sources(&self, cancel: &Cancel) -> Result<Vec<v1::Source>> {
        self.read(cancel, |snapshot| {
            let mut statement = snapshot
                .db
                .prepare_cached("SELECT definition FROM source ORDER BY name")?;
            let mut rows = statement.query([])?;
            let mut sources = Vec::new();
            while let Some(row) = rows.next()? {
                sources.push(decode(row.get_ref(0)?.as_blob().map_err(malformed)?)?);
            }
            Ok(sources)
        })
    }

    /// The status of one source, named by its id or its name.
    pub fn source_status(&self, source: &str, cancel: &Cancel) -> Result<v1::SourceStatus> {
        self.read(cancel, |snapshot| snapshot.source_status(source))
    }
}

fn malformed<E>(_: E) -> StoreError {
    StoreError::Storage {
        code: "a stored row is malformed".into(),
        fault: Some(Fault::Damaged),
    }
}

impl crate::Snapshot<'_> {
    fn source_status(&self, source: &str) -> Result<v1::SourceStatus> {
        let active = v1::Lifecycle::Active as i32;
        let unmodeled = v1::PropertyState::Unmodeled as i32;
        // The state and the open ends are literals, because the index that
        // serves the count applies only to them.
        let found = self
            .db
            .prepare_cached(&format!(
                "SELECT s.id, s.enabled, t.phase, t.last_success, t.last_full_sync,
                        t.last_applied_position, t.last_error,
                        (SELECT COUNT(*) FROM resource r
                          WHERE r.source_id = s.id AND r.lifecycle = ?2),
                        (SELECT COUNT(*) FROM fact f
                          WHERE f.source_id = s.id AND f.state = {unmodeled}
                            AND f.recorded_to = {OPEN} AND f.effective_to = {OPEN}
                            AND (EXISTS(SELECT 1 FROM resource r
                                         WHERE r.id = f.subject AND r.lifecycle = ?2)
                              OR EXISTS(SELECT 1 FROM relationship r
                                         WHERE r.id = f.subject AND r.lifecycle = ?2))),
                        t.last_refusal, t.advertised_at, t.advertised
                 FROM source s LEFT JOIN source_status t ON t.source_id = s.id
                 WHERE s.id = ?1 OR s.name = ?1
                 ORDER BY s.id = ?1 DESC LIMIT 1"
            ))?
            .query_row(params![source, active], |row| {
                Ok((status_from_row(row)?, row.get::<_, Option<Vec<u8>>>(11)?))
            })
            .optional()?;
        let (mut status, advertised) = found.ok_or(StoreError::NotFound)?;
        if let Some(advertised) = advertised {
            status.advertised_models = decode::<v1::SourceStatus>(&advertised)?.advertised_models;
        }
        Ok(status)
    }
}

fn status_from_row(row: &Row<'_>) -> rusqlite::Result<v1::SourceStatus> {
    use v1::source_status::Phase;
    let enabled: bool = row.get(1)?;
    let phase: Option<i32> = row.get(2)?;
    Ok(v1::SourceStatus {
        source_id: row.get(0)?,
        phase: if enabled {
            phase.unwrap_or(Phase::Connecting as i32)
        } else {
            Phase::Disabled as i32
        },
        last_success_ns: row.get::<_, Option<i64>>(3)?.unwrap_or(0),
        last_full_sync_ns: row.get::<_, Option<i64>>(4)?.unwrap_or(0),
        last_applied_position: row.get::<_, Option<i64>>(5)?.unwrap_or(0).unsigned_abs(),
        last_error: row.get::<_, Option<String>>(6)?.unwrap_or_default(),
        resources_observed: row.get::<_, i64>(7)?.unsigned_abs(),
        unmodeled_properties: row.get::<_, i64>(8)?.unsigned_abs(),
        last_refusal: row.get::<_, Option<String>>(9)?.unwrap_or_default(),
        advertised_at_ns: row.get::<_, Option<i64>>(10)?.unwrap_or(0),
        // Decoded by the caller.
        advertised_models: Vec::new(),
    })
}

fn has_resources(commit: &Commit<'_>, source_id: &str) -> Result<bool> {
    Ok(commit
        .db
        .prepare_cached("SELECT EXISTS(SELECT 1 FROM resource WHERE source_id = ?1)")?
        .query_row([source_id], |row| row.get(0))?)
}

/// The settings map has no order, so its encoding differs between runs. The
/// digest covers them sorted.
fn canonical(source: &v1::Source) -> Vec<u8> {
    let mut plain = source.clone();
    let settings: BTreeMap<String, String> = plain.settings.drain().collect();
    let mut bytes = plain.encode_length_delimited_to_vec();
    for (key, value) in settings {
        for text in [key, value] {
            bytes.extend((text.len() as u64).to_be_bytes());
            bytes.extend(text.as_bytes());
        }
    }
    bytes
}

fn check_source(source: &v1::Source) -> Result<()> {
    check_name("source.name", &source.name)?;
    check_name("source.connector", &source.connector)?;
    check_id(IdKind::Scope, "source.scope_id", &source.scope_id)?;
    if source.endpoint.len() > MAX_TEXT || source.endpoint.contains('@') {
        return invalid("source.endpoint is too long or carries user information");
    }
    if !source.credential_ref.is_empty() {
        // Resolution under credentials_dir is checked again, symlinks
        // included, when a connection starts.
        let plain = source
            .credential_ref
            .strip_prefix("file:")
            .is_some_and(|path| {
                path.len() <= MAX_TEXT
                    && path.split('/').all(|part| !matches!(part, "" | "." | ".."))
                    && !path.chars().any(|c| c.is_control() || c == '\\')
            });
        if !plain {
            return invalid("source.credential_ref must be file:<relative path>");
        }
    }
    if source.settings.len() > MAX_SETTINGS {
        return invalid(format!(
            "source.settings has more than {MAX_SETTINGS} entries"
        ));
    }
    for (key, value) in &source.settings {
        check_name("a source.settings name", key)?;
        if value.len() > MAX_TEXT {
            return invalid(format!("source.settings {key:?} is too long"));
        }
        let lower = key.to_lowercase();
        if SECRET_WORDS.iter().any(|word| lower.contains(word)) {
            return invalid(format!(
                "source.settings {key:?} looks like a credential; use credential_ref"
            ));
        }
    }
    Ok(())
}
