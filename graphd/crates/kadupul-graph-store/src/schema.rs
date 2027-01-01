// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The SQLite file: its schema and how a connection to it is configured.

use std::fs::OpenOptions;
use std::os::unix::fs::OpenOptionsExt;
use std::path::Path;
use std::time::Duration;

use rusqlite::{Connection, OpenFlags};

use crate::Durability;
use crate::error::{Result, StoreError};

/// Marks the file as a Kadupul Graph store ("KGRF").
const APPLICATION_ID: i32 = 0x4b47_5246;
const SCHEMA_VERSION: i32 = 2;

/// Time columns are nanoseconds since the Unix epoch; an open end is the
/// largest `i64`. Lifecycle, facet, state and phase columns hold the numbers
/// of the contract enums.
///
/// `version` and `fact` are the authoritative facts. They are keyed so that
/// the rows believed now and effective now for one subject are adjacent.
/// `resource` and `relationship` hold identity, which never changes, and the
/// present header, which is derived from `version` in the same commit.
///
/// This is version 1. A new file gets it and then every migration, so a new
/// store and a migrated one cannot differ.
const VERSION_1: &str = "
CREATE TABLE meta(key TEXT PRIMARY KEY, value NOT NULL) WITHOUT ROWID;

CREATE TABLE journal(
    position INTEGER PRIMARY KEY,
    recorded_at INTEGER NOT NULL,
    entity_kind TEXT NOT NULL,
    entity_id TEXT NOT NULL,
    operation TEXT NOT NULL,
    prior_revision INTEGER NOT NULL,
    revision INTEGER NOT NULL,
    source_id TEXT NOT NULL,
    principal TEXT NOT NULL,
    request_id TEXT NOT NULL,
    detail BLOB
);
CREATE INDEX journal_entity ON journal(entity_id, position);
CREATE INDEX journal_recorded ON journal(recorded_at);

CREATE TABLE scope_version(
    scope_id TEXT NOT NULL,
    position INTEGER NOT NULL,
    recorded_at INTEGER NOT NULL,
    parent_id TEXT NOT NULL,
    name TEXT NOT NULL,
    kind TEXT NOT NULL,
    revision INTEGER NOT NULL,
    PRIMARY KEY(scope_id, position)
) WITHOUT ROWID;

CREATE TABLE source(
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL UNIQUE,
    scope_id TEXT NOT NULL,
    enabled INTEGER NOT NULL,
    definition BLOB NOT NULL
) WITHOUT ROWID;

CREATE TABLE source_status(
    source_id TEXT PRIMARY KEY,
    phase INTEGER NOT NULL,
    last_success INTEGER NOT NULL DEFAULT 0,
    last_full_sync INTEGER NOT NULL DEFAULT 0,
    last_applied_position INTEGER NOT NULL DEFAULT 0,
    last_error TEXT NOT NULL DEFAULT '',
    scan_generation INTEGER,
    scan_complete INTEGER NOT NULL DEFAULT 0,
    checkpoint BLOB
) WITHOUT ROWID;

CREATE TABLE applied_batch(
    source_id TEXT NOT NULL,
    idempotency_key TEXT NOT NULL,
    position INTEGER NOT NULL,
    recorded_at INTEGER NOT NULL,
    PRIMARY KEY(source_id, idempotency_key)
) WITHOUT ROWID;

CREATE TABLE admin_request(
    idempotency_key TEXT PRIMARY KEY,
    digest BLOB NOT NULL,
    response BLOB NOT NULL,
    recorded_at INTEGER NOT NULL
) WITHOUT ROWID;

CREATE TABLE used_type(
    type TEXT NOT NULL,
    schema_version TEXT NOT NULL,
    is_relationship INTEGER NOT NULL,
    PRIMARY KEY(type, schema_version)
) WITHOUT ROWID;

CREATE TABLE resource(
    id TEXT PRIMARY KEY,
    type TEXT NOT NULL,
    scope_id TEXT NOT NULL,
    source_id TEXT NOT NULL,
    parent_id TEXT NOT NULL,
    name TEXT NOT NULL,
    lifecycle INTEGER NOT NULL,
    revision INTEGER NOT NULL
) WITHOUT ROWID;
CREATE INDEX resource_type ON resource(type, id);
CREATE INDEX resource_scope ON resource(scope_id, id);
CREATE INDEX resource_source ON resource(source_id, lifecycle);
CREATE INDEX resource_sibling ON resource(parent_id, name, type, scope_id);

CREATE TABLE relationship(
    id TEXT PRIMARY KEY,
    type TEXT NOT NULL,
    source_resource TEXT NOT NULL,
    target_resource TEXT NOT NULL,
    discriminator TEXT NOT NULL,
    source_id TEXT NOT NULL,
    lifecycle INTEGER NOT NULL,
    revision INTEGER NOT NULL
) WITHOUT ROWID;
CREATE UNIQUE INDEX relationship_key
    ON relationship(source_resource, target_resource, type, discriminator, source_id);
CREATE INDEX relationship_forward ON relationship(source_resource, id);
CREATE INDEX relationship_reverse ON relationship(target_resource, id);
CREATE INDEX relationship_type ON relationship(type, id);

CREATE TABLE version(
    subject TEXT NOT NULL,
    recorded_to INTEGER NOT NULL,
    effective_to INTEGER NOT NULL,
    effective_from INTEGER NOT NULL,
    recorded_from INTEGER NOT NULL,
    position INTEGER NOT NULL,
    confirmed INTEGER NOT NULL,
    lifecycle INTEGER NOT NULL,
    name TEXT NOT NULL,
    parent_id TEXT NOT NULL,
    schema_version TEXT NOT NULL,
    source_id TEXT NOT NULL,
    observation_id TEXT NOT NULL,
    source_time INTEGER NOT NULL,
    PRIMARY KEY(subject, recorded_to, effective_to, effective_from, recorded_from)
) WITHOUT ROWID;
CREATE INDEX version_parent ON version(parent_id, subject);
CREATE INDEX version_name ON version(parent_id, name, subject);

CREATE TABLE fact(
    subject TEXT NOT NULL,
    recorded_to INTEGER NOT NULL,
    effective_to INTEGER NOT NULL,
    facet INTEGER NOT NULL,
    name TEXT NOT NULL,
    effective_from INTEGER NOT NULL,
    recorded_from INTEGER NOT NULL,
    position INTEGER NOT NULL,
    confirmed INTEGER NOT NULL,
    state INTEGER NOT NULL,
    value BLOB,
    source_id TEXT NOT NULL,
    observation_id TEXT NOT NULL,
    schema_path TEXT NOT NULL,
    source_time INTEGER NOT NULL,
    PRIMARY KEY(subject, recorded_to, effective_to, facet, name, effective_from, recorded_from)
) WITHOUT ROWID;

CREATE TABLE alias(
    rowid INTEGER PRIMARY KEY,
    provider TEXT NOT NULL,
    authority TEXT NOT NULL,
    scope_id TEXT NOT NULL,
    resource_type TEXT NOT NULL,
    kind TEXT NOT NULL,
    value TEXT NOT NULL,
    incarnation TEXT NOT NULL,
    resource_id TEXT NOT NULL,
    valid_from INTEGER NOT NULL,
    valid_to INTEGER NOT NULL,
    recorded_from INTEGER NOT NULL,
    recorded_to INTEGER NOT NULL,
    position INTEGER NOT NULL
);
CREATE INDEX alias_key ON alias(
    authority, value, kind, provider, resource_type, scope_id, recorded_to, valid_to);
CREATE INDEX alias_resource ON alias(resource_id, recorded_to);
";

/// `confirmation` holds the times at which a source repeated a believed
/// value, other than the start of its row and the row's own `confirmed`. For
/// a header, `facet` is 0 and `name` is empty. Repeats that version 1 did not
/// keep cannot be recovered.
///
/// `refused_at` is when `last_refusal` was set. `clean_since` is when the last
/// complete scan without a refusal began; an older refusal that is written
/// late does not come back. The constants in the index are
/// `PROPERTY_STATE_UNMODELED` and the open end.
const TO_VERSION_2: &str = "
CREATE TABLE confirmation(
    subject TEXT NOT NULL,
    facet INTEGER NOT NULL,
    name TEXT NOT NULL,
    at INTEGER NOT NULL,
    PRIMARY KEY(subject, facet, name, at)
) WITHOUT ROWID;

ALTER TABLE source_status ADD COLUMN last_refusal TEXT NOT NULL DEFAULT '';
ALTER TABLE source_status ADD COLUMN refused_at INTEGER NOT NULL DEFAULT 0;
ALTER TABLE source_status ADD COLUMN clean_since INTEGER NOT NULL DEFAULT 0;
ALTER TABLE source_status ADD COLUMN advertised BLOB;
ALTER TABLE source_status ADD COLUMN advertised_at INTEGER NOT NULL DEFAULT 0;

CREATE INDEX fact_unmodeled ON fact(source_id)
    WHERE state = 6 AND recorded_to = 9223372036854775807
      AND effective_to = 9223372036854775807;
";

fn open(path: &Path) -> Result<Connection> {
    let db = Connection::open_with_flags(
        path,
        OpenFlags::SQLITE_OPEN_READ_WRITE
            | OpenFlags::SQLITE_OPEN_CREATE
            | OpenFlags::SQLITE_OPEN_NO_MUTEX,
    )?;
    db.busy_timeout(Duration::from_secs(5))?;
    db.set_prepared_statement_cache_capacity(64);
    Ok(db)
}

/// Opens the one connection that writes, creating the schema in a new file.
pub(crate) fn open_writer(path: &Path, sync: bool) -> Result<Connection> {
    // SQLite gives its log files the mode of the main file, so creating that
    // one for the owner alone covers all of them.
    OpenOptions::new()
        .create(true)
        .append(true)
        .mode(0o600)
        .open(path)
        .map_err(|error| {
            StoreError::Unavailable(format!("cannot open the store file: {}", error.kind()))
        })?;
    let mut db = open(path)?;
    let mode: String = db.pragma_update_and_check(None, "journal_mode", "WAL", |row| row.get(0))?;
    if mode != "wal" {
        return Err(StoreError::Unavailable(
            "the data directory does not support SQLite write-ahead logging".into(),
        ));
    }
    // FULL syncs the log on every commit: an acknowledged change survives a
    // power failure, not only a crash of this process.
    let synchronous = if sync { "FULL" } else { "OFF" };
    db.pragma_update(None, "synchronous", synchronous)?;
    // macOS fsync leaves data in the drive cache unless asked otherwise. The
    // setting has no effect on other systems.
    db.pragma_update(None, "fullfsync", "ON")?;
    db.pragma_update(None, "checkpoint_fullfsync", "ON")?;
    db.pragma_update(None, "cache_size", -65_536)?;
    db.pragma_update(None, "journal_size_limit", 64 << 20)?;

    let application: i32 = db.pragma_query_value(None, "application_id", |row| row.get(0))?;
    let version: i32 = db.pragma_query_value(None, "user_version", |row| row.get(0))?;
    let tables: i64 = db.query_row("SELECT COUNT(*) FROM sqlite_schema", [], |row| row.get(0))?;
    let steps: &[&str] = match (application, version) {
        (0, 0) if tables == 0 => &[VERSION_1, TO_VERSION_2],
        (APPLICATION_ID, 1) => &[TO_VERSION_2],
        (APPLICATION_ID, SCHEMA_VERSION) => &[],
        (APPLICATION_ID, other) => {
            return Err(StoreError::Precondition(format!(
                "the store has schema version {other}; this build reads versions 1 to \
                 {SCHEMA_VERSION}"
            )));
        }
        _ => {
            return Err(StoreError::Precondition(
                "the file in the data directory is not a Kadupul Graph store".into(),
            ));
        }
    };
    if !steps.is_empty() {
        // One transaction: a crash leaves the old version or the new one.
        let tx = db.transaction()?;
        for step in steps {
            tx.execute_batch(step)?;
        }
        tx.pragma_update(None, "application_id", APPLICATION_ID)?;
        tx.pragma_update(None, "user_version", SCHEMA_VERSION)?;
        tx.commit()?;
        if version != 0 {
            tracing::info!(from = version, to = SCHEMA_VERSION, "store schema migrated");
        }
    }
    Ok(db)
}

/// The durability settings a connection really has.
pub(crate) fn durability(db: &Connection) -> Result<Durability> {
    let number = |name: &str| db.pragma_query_value(None, name, |row| row.get::<_, i64>(0));
    Ok(Durability {
        journal_mode: db.pragma_query_value(None, "journal_mode", |row| row.get(0))?,
        synchronous: match number("synchronous")? {
            0 => "OFF",
            1 => "NORMAL",
            2 => "FULL",
            3 => "EXTRA",
            _ => "unknown",
        },
        fullfsync: number("fullfsync")? != 0,
        checkpoint_fullfsync: number("checkpoint_fullfsync")? != 0,
    })
}

/// Opens a connection that reads committed snapshots and cannot write.
pub(crate) fn open_reader(path: &Path) -> Result<Connection> {
    let db = open(path)?;
    db.pragma_update(None, "query_only", "ON")?;
    db.pragma_update(None, "cache_size", -16_384)?;
    Ok(db)
}
