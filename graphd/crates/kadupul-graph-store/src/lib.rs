// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Durable storage for Kadupul Graph.
//!
//! One [`Store`] owns one SQLite file. One connection writes; readers use
//! their own connections and see the last committed snapshot. Every change,
//! whether a connector's batch or an administrative command, is one
//! transaction that also writes its journal entries, so a change, its
//! position and its idempotency record are durable together or not at all.
//!
//! The choice of SQLite is recorded in `docs/graph/store-evaluation.md`.

mod admin;
mod apply;
mod convert;
mod error;
mod read;
mod schema;
mod scopes;
mod status;
mod timeline;

use std::collections::HashMap;
use std::path::PathBuf;
use std::sync::atomic::{AtomicBool, AtomicI64, AtomicUsize, Ordering};
use std::sync::{Arc, Condvar, Mutex, MutexGuard, PoisonError};
use std::thread::JoinHandle;
use std::time::{SystemTime, UNIX_EPOCH};

use kadupul_graph_core::ids::IdKind;
use kadupul_graph_core::registry::Registry;
use kadupul_graph_proto::v1;
use rusqlite::{Connection, OptionalExtension, Transaction, TransactionBehavior, params};
use tokio::sync::watch;

pub use admin::SettingRules;
pub use convert::value_to_proto;
pub use error::{Fault, Result, StoreError};
pub use read::{Page, Paged, ReadRequest, RelationshipFilter, ResourceFilter, Selection};

use scopes::{Scopes, scopes_position};
use status::{Health, Reports};

/// The name of the store file inside the data directory.
pub const STORE_FILE: &str = "graph.sqlite3";

/// Batches that may wait for the writer before a connector is told to slow
/// down. Each waiting batch is held in memory.
const MAX_WAITING_BATCHES: usize = 32;
/// Readers kept open between requests.
const MAX_IDLE_READERS: usize = 8;
/// SQLite instructions between two looks at the cancellation flag.
const CANCEL_CHECK_INSTRUCTIONS: i32 = 10_000;

/// The scan a source is in, by times from [`Inner::stamp`].
#[derive(Debug, Default)]
struct Scan {
    /// The scan the last batch belonged to, and when that scan began.
    generation: Option<u64>,
    began: i64,
    /// When the connection began that the next new scan will come from. What
    /// was refused since then belongs to that scan, although the refusal can
    /// arrive before the scan's first batch.
    opened: Option<i64>,
}

/// Serves writers in the order they came. A mutex alone promises no order, so
/// one source could wait while others commit again and again.
#[derive(Default)]
struct Queue {
    /// The next number to hand out, and the one whose turn it is.
    numbers: Mutex<(u64, u64)>,
    moved: Condvar,
}

struct Place<'a>(&'a Queue);

impl Queue {
    fn wait(&self) -> Place<'_> {
        let mut numbers = lock(&self.numbers);
        let own = numbers.0;
        numbers.0 += 1;
        let _served = self
            .moved
            .wait_while(numbers, |numbers| numbers.1 != own)
            .unwrap_or_else(PoisonError::into_inner);
        Place(self)
    }
}

impl Drop for Place<'_> {
    fn drop(&mut self) {
        lock(&self.0.numbers).1 += 1;
        self.0.moved.notify_all();
    }
}

/// Tells a running operation that nobody waits for its answer any more.
#[derive(Debug, Clone, Default)]
pub struct Cancel(Arc<AtomicBool>);

impl Cancel {
    pub fn cancel(&self) {
        self.0.store(true, Ordering::Relaxed);
    }

    #[must_use]
    pub fn is_cancelled(&self) -> bool {
        self.0.load(Ordering::Relaxed)
    }

    pub(crate) fn check(&self) -> Result<()> {
        if self.is_cancelled() {
            return Err(StoreError::Cancelled);
        }
        Ok(())
    }
}

/// Called after a transaction has written everything and before it commits.
/// An error makes the commit fail, which is how the tests stand in for a
/// device that stops accepting writes.
pub type CommitHook = Arc<dyn Fn() -> Result<()> + Send + Sync>;

#[derive(Clone)]
pub struct StoreOptions {
    pub data_dir: PathBuf,
    /// Upper bound of the store file in 4 KiB pages. Writes beyond it fail as
    /// on a full disk. `None` leaves the size to the file system.
    pub max_pages: Option<u32>,
    pub commit_hook: Option<CommitHook>,
    /// Does not flush commits to the device, so a power failure can lose or
    /// damage acknowledged changes. It exists for the benchmark's negative
    /// control; no daemon setting leads to it.
    pub unsafe_no_sync: bool,
}

/// How the connection that writes makes a commit durable, as SQLite reports
/// it.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Durability {
    pub journal_mode: String,
    pub synchronous: &'static str,
    /// Whether a flush reaches past the drive's own cache on macOS. Other
    /// systems ignore both flags.
    pub fullfsync: bool,
    pub checkpoint_fullfsync: bool,
}

impl StoreOptions {
    pub fn new(data_dir: impl Into<PathBuf>) -> Self {
        Self {
            data_dir: data_dir.into(),
            max_pages: None,
            commit_hook: None,
            unsafe_no_sync: false,
        }
    }
}

impl std::fmt::Debug for StoreOptions {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("StoreOptions")
            .field("data_dir", &self.data_dir)
            .field("max_pages", &self.max_pages)
            .field("unsafe_no_sync", &self.unsafe_no_sync)
            .finish_non_exhaustive()
    }
}

/// The graph store. Cloning shares it.
///
/// Every method may wait for a lock or the disk, and so may dropping the last
/// clone, so async code calls them on a blocking thread. The exceptions are
/// the methods of `SourceStatusSink`, [`Store::position`],
/// [`Store::watch_position`], [`Store::registry`] and
/// [`Store::page_token_key`].
#[derive(Clone)]
pub struct Store(Arc<Handle>);

/// Ends the status thread with the last [`Store`], so that the file is closed
/// when that one is gone.
struct Handle {
    inner: Arc<Inner>,
    status: Option<JoinHandle<()>>,
}

impl std::ops::Deref for Handle {
    type Target = Inner;

    fn deref(&self) -> &Inner {
        &self.inner
    }
}

impl Drop for Handle {
    fn drop(&mut self) {
        self.inner.reports.stop();
        if let Some(status) = self.status.take() {
            // It ends by a panic only if this crate has a defect, and the
            // panic was reported then.
            let _ = status.join();
        }
    }
}

struct Inner {
    path: PathBuf,
    registry: Arc<Registry>,
    writer: Mutex<Connection>,
    readers: Mutex<Vec<Connection>>,
    scopes: Mutex<Arc<Scopes>>,
    waiting: AtomicUsize,
    queue: Queue,
    position: watch::Sender<u64>,
    reports: Reports,
    health: Mutex<Health>,
    scans: Mutex<HashMap<String, Scan>>,
    /// The last time [`Inner::stamp`] gave.
    stamped: AtomicI64,
    commit_hook: Option<CommitHook>,
    installation_id: String,
    page_token_key: [u8; 32],
}

impl std::fmt::Debug for Store {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Store")
            .field("position", &self.position())
            .finish_non_exhaustive()
    }
}

/// A panic while holding one of these locks leaves nothing half done: a
/// transaction rolls back when it is dropped, and the other values are
/// replaced whole.
fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex.lock().unwrap_or_else(PoisonError::into_inner)
}

pub(crate) fn now_ns() -> i64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .ok()
        .and_then(|d| i64::try_from(d.as_nanos()).ok())
        .unwrap_or(0)
}

fn random<const N: usize>() -> Result<[u8; N]> {
    let mut bytes = [0; N];
    getrandom::fill(&mut bytes)
        .map_err(|_| StoreError::Unavailable("the system has no random source".into()))?;
    Ok(bytes)
}

/// Who or what caused a change, as the journal records it.
#[derive(Debug, Default)]
pub(crate) struct Cause {
    pub source_id: String,
    pub principal: String,
    pub request_id: String,
}

/// One journal entry as a change feed or a replay reads it. The versions a
/// resource or relationship change wrote carry the same position.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Change {
    pub position: u64,
    /// Equal for every change of one commit, and for no other commit.
    pub recorded_at_ns: i64,
    /// `resource`, `relationship`, `alias`, `scope` or `source`. An alias
    /// entry carries the identifier of the resource the alias names.
    pub entity_kind: String,
    pub entity_id: String,
    pub operation: String,
    pub prior_revision: u64,
    pub revision: u64,
    pub source_id: String,
    pub principal: String,
    pub request_id: String,
    /// The encoded `Alias`, `Scope` or `Source` after the change.
    pub detail: Option<Vec<u8>>,
}

pub(crate) struct Entry<'a> {
    pub kind: &'a str,
    pub id: &'a str,
    pub operation: &'a str,
    pub prior_revision: i64,
    pub revision: i64,
    pub detail: Option<Vec<u8>>,
}

/// An open write transaction and the positions it has assigned.
pub(crate) struct Commit<'a> {
    pub db: &'a Transaction<'a>,
    pub cause: Cause,
    /// The recording time of everything in this commit. Later commits have
    /// strictly later times even when the clock steps back, so a `known_at`
    /// selection always falls between commits.
    pub now: i64,
    last: i64,
    first: i64,
}

impl<'a> Commit<'a> {
    fn begin(db: &'a Transaction<'a>, cause: Cause) -> Result<Self> {
        let (last, recorded) = last_change(db)?;
        Ok(Self {
            db,
            cause,
            now: now_ns().max(recorded.saturating_add(1)),
            last,
            first: last,
        })
    }

    /// The position the next journal entry will take. Rows written for a
    /// change carry it before the entry itself is written.
    pub fn next_position(&self) -> i64 {
        self.last + 1
    }

    pub fn position(&self) -> i64 {
        self.last
    }

    pub fn changed(&self) -> bool {
        self.last != self.first
    }

    pub fn journal(&mut self, entry: Entry<'_>) -> Result<()> {
        self.last += 1;
        self.db
            .prepare_cached(
                "INSERT INTO journal(position, recorded_at, entity_kind, entity_id, operation,
                     prior_revision, revision, source_id, principal, request_id, detail)
                 VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?11)",
            )?
            .execute(params![
                self.last,
                self.now,
                entry.kind,
                entry.id,
                entry.operation,
                entry.prior_revision,
                entry.revision,
                self.cause.source_id,
                self.cause.principal,
                self.cause.request_id,
                entry.detail,
            ])?;
        Ok(())
    }
}

/// The last position and its recording time; zeros in an empty journal.
fn last_change(db: &Connection) -> Result<(i64, i64)> {
    Ok(db
        .prepare_cached("SELECT position, recorded_at FROM journal ORDER BY position DESC LIMIT 1")?
        .query_row([], |row| Ok((row.get(0)?, row.get(1)?)))
        .optional()?
        .unwrap_or((0, 0)))
}

/// A consistent read of one committed state.
pub(crate) struct Snapshot<'a> {
    pub db: &'a Connection,
    pub registry: &'a Registry,
    pub scopes: Arc<Scopes>,
    pub cancel: &'a Cancel,
    pub position: i64,
    pub recorded_at: i64,
}

impl Store {
    /// Opens the store, recovering whatever a crashed process left in the
    /// write-ahead log, or creates it with its installation root.
    ///
    /// The caller guarantees that no other process has the data directory
    /// open for writing; the daemon holds a lock file for that.
    pub fn open(options: StoreOptions, registry: Arc<Registry>) -> Result<Self> {
        let path = options.data_dir.join(STORE_FILE);
        let mut writer = schema::open_writer(&path, !options.unsafe_no_sync)?;
        if let Some(pages) = options.max_pages {
            writer.pragma_update_and_check(None, "max_page_count", pages, |_| Ok(()))?;
        }
        initialize(&mut writer)?;
        check_types(&writer, &registry)?;
        let scopes = Scopes::load(&writer)?;
        let (position, _) = last_change(&writer)?;
        let installation_id = meta(&writer, "installation_id")?;
        let page_token_key = meta(&writer, "page_token_key")?;
        let inner = Arc::new(Inner {
            path,
            registry,
            writer: Mutex::new(writer),
            readers: Mutex::new(Vec::new()),
            scopes: Mutex::new(Arc::new(scopes)),
            waiting: AtomicUsize::new(0),
            queue: Queue::default(),
            position: watch::Sender::new(position.unsigned_abs()),
            reports: Reports::default(),
            health: Mutex::new(Health::default()),
            scans: Mutex::new(HashMap::new()),
            stamped: AtomicI64::new(0),
            commit_hook: options.commit_hook,
            installation_id,
            page_token_key,
        });
        let status = Some(status::start(inner.clone())?);
        Ok(Self(Arc::new(Handle { inner, status })))
    }

    /// The last durable change position.
    #[must_use]
    pub fn position(&self) -> u64 {
        *self.0.position.borrow()
    }

    /// Follows the last durable change position.
    #[must_use]
    pub fn watch_position(&self) -> watch::Receiver<u64> {
        self.0.position.subscribe()
    }

    #[must_use]
    pub fn registry(&self) -> &Registry {
        &self.0.registry
    }

    /// Authenticates page tokens. It lives as long as the store, so a token
    /// outlives a restart of the daemon.
    #[must_use]
    pub fn page_token_key(&self) -> &[u8; 32] {
        &self.0.page_token_key
    }

    /// The durability settings in force, read from the open connection that
    /// writes.
    pub fn durability(&self) -> Result<Durability> {
        schema::durability(&lock(&self.0.writer))
    }

    /// Runs `work` in one durable transaction.
    pub(crate) fn write<T>(
        &self,
        cause: Cause,
        cancel: &Cancel,
        work: impl FnOnce(&mut Commit<'_>) -> Result<T>,
    ) -> Result<T> {
        self.0.write(cause, cancel, work)
    }

    /// Runs `work` against one committed snapshot.
    pub(crate) fn read<T>(
        &self,
        cancel: &Cancel,
        work: impl FnOnce(&Snapshot<'_>) -> Result<T>,
    ) -> Result<T> {
        cancel.check()?;
        let idle = lock(&self.0.readers).pop();
        let mut db = match idle {
            Some(db) => db,
            None => schema::open_reader(&self.0.path)?,
        };
        let flag = cancel.clone();
        db.progress_handler(CANCEL_CHECK_INSTRUCTIONS, Some(move || flag.is_cancelled()))?;
        let result = self.read_with(&mut db, cancel, work);
        db.progress_handler(0, None::<fn() -> bool>)?;
        let mut readers = lock(&self.0.readers);
        if readers.len() < MAX_IDLE_READERS {
            readers.push(db);
        }
        result
    }

    fn read_with<T>(
        &self,
        db: &mut Connection,
        cancel: &Cancel,
        work: impl FnOnce(&Snapshot<'_>) -> Result<T>,
    ) -> Result<T> {
        let tx = db.transaction()?;
        let (position, recorded_at) = last_change(&tx)?;
        let snapshot = Snapshot {
            scopes: self.scopes_for(&tx)?,
            db: &tx,
            registry: &self.0.registry,
            cancel,
            position,
            recorded_at,
        };
        work(&snapshot)
    }

    fn scopes_for(&self, db: &Connection) -> Result<Arc<Scopes>> {
        let wanted = scopes_position(db)?;
        let cached = lock(&self.0.scopes).clone();
        if cached.position == wanted {
            return Ok(cached);
        }
        let loaded = Arc::new(Scopes::load(db)?);
        let mut cache = lock(&self.0.scopes);
        if cache.position < loaded.position {
            *cache = loaded.clone();
        }
        Ok(loaded)
    }

    /// Identity, position and counts for the status call.
    pub fn status(&self, cancel: &Cancel) -> Result<v1::GetStatusResponse> {
        self.read(cancel, |snapshot| {
            let count = |table: &str| -> Result<u64> {
                let sql = format!("SELECT COUNT(*) FROM {table} WHERE lifecycle = ?1");
                let active = v1::Lifecycle::Active as i32;
                let count: i64 = snapshot
                    .db
                    .prepare_cached(&sql)?
                    .query_row([active], |row| row.get(0))?;
                Ok(count.unsigned_abs())
            };
            let fault = lock(&self.0.health).fault();
            Ok(v1::GetStatusResponse {
                contract_versions: kadupul_graph_proto::CONTRACT_VERSIONS
                    .iter()
                    .map(ToString::to_string)
                    .collect(),
                daemon_version: env!("CARGO_PKG_VERSION").to_owned(),
                position: snapshot.position.unsigned_abs(),
                ready: true,
                resource_count: count("resource")?,
                relationship_count: count("relationship")?,
                installation_id: self.0.installation_id.clone(),
                root_scope_id: snapshot.scopes.root.clone(),
                store_writable: fault.is_none(),
                store_error: fault.map_or("", Fault::class).to_owned(),
            })
        })
    }

    /// Journal entries after `position`, oldest first.
    pub fn changes_after(&self, position: u64, limit: u32) -> Result<Vec<Change>> {
        self.read(&Cancel::default(), |snapshot| {
            let mut statement = snapshot.db.prepare_cached(
                "SELECT position, recorded_at, entity_kind, entity_id, operation, prior_revision,
                        revision, source_id, principal, request_id, detail
                 FROM journal WHERE position > ?1 ORDER BY position LIMIT ?2",
            )?;
            let after = i64::try_from(position).unwrap_or(i64::MAX);
            let rows = statement.query_map(params![after, limit], |row| {
                Ok(Change {
                    position: row.get::<_, i64>(0)?.unsigned_abs(),
                    recorded_at_ns: row.get(1)?,
                    entity_kind: row.get(2)?,
                    entity_id: row.get(3)?,
                    operation: row.get(4)?,
                    prior_revision: row.get::<_, i64>(5)?.unsigned_abs(),
                    revision: row.get::<_, i64>(6)?.unsigned_abs(),
                    source_id: row.get(7)?,
                    principal: row.get(8)?,
                    request_id: row.get(9)?,
                    detail: row.get(10)?,
                })
            })?;
            Ok(rows.collect::<std::result::Result<_, _>>()?)
        })
    }
}

impl Inner {
    /// The time now, later than every time given before. Refusals and the
    /// beginnings of scans are ordered by it and not by what connectors
    /// report, so a clock that steps back cannot put a refusal before the
    /// scan it belongs to.
    fn stamp(&self) -> i64 {
        let now = now_ns();
        let last = self.stamped.fetch_max(now, Ordering::Relaxed);
        if now > last {
            return now;
        }
        self.stamped.fetch_add(1, Ordering::Relaxed) + 1
    }

    /// A source connects, and its next scan begins.
    fn scan_opened(&self, source_id: &str) {
        if IdKind::Source.is_valid(source_id) {
            let now = self.stamp();
            lock(&self.scans)
                .entry(source_id.to_owned())
                .or_default()
                .opened = Some(now);
        }
    }

    /// A scan is complete. A further one on the same connection begins with
    /// its first batch.
    fn scan_ended(&self, source_id: &str, began: i64) {
        if let Some(scan) = lock(&self.scans).get_mut(source_id)
            && scan.opened == Some(began)
        {
            scan.opened = None;
        }
    }

    /// Runs `work` in one durable transaction and notes whether the store
    /// could commit.
    fn write<T>(
        &self,
        cause: Cause,
        cancel: &Cancel,
        work: impl FnOnce(&mut Commit<'_>) -> Result<T>,
    ) -> Result<T> {
        let _place = self.queue.wait();
        let mut writer = lock(&self.writer);
        let result = self.transact(&mut writer, cause, cancel, work);
        // Before the writer is free, so that outcomes are noted in order.
        lock(&self.health).attempt(result.as_ref().err());
        result
    }

    fn transact<T>(
        &self,
        writer: &mut Connection,
        cause: Cause,
        cancel: &Cancel,
        work: impl FnOnce(&mut Commit<'_>) -> Result<T>,
    ) -> Result<T> {
        cancel.check()?;
        let tx = writer.transaction_with_behavior(TransactionBehavior::Immediate)?;
        let mut commit = Commit::begin(&tx, cause)?;
        let result = work(&mut commit)?;
        let position = commit.position().unsigned_abs();
        if let Some(hook) = &self.commit_hook {
            hook()?;
        }
        cancel.check()?;
        // An error here leaves the outcome to recovery: SQLite reports the
        // change as not committed, and a retry with the same idempotency key
        // is correct whichever way a crash at this moment would decide.
        tx.commit()?;
        self.position.send_if_modified(|current| {
            let advanced = position > *current;
            *current = position;
            advanced
        });
        Ok(result)
    }
}

fn meta<T: rusqlite::types::FromSql>(db: &Connection, key: &str) -> Result<T> {
    Ok(
        db.query_row("SELECT value FROM meta WHERE key = ?1", [key], |row| {
            row.get(0)
        })?,
    )
}

/// Gives a new store its identity and its installation root.
fn initialize(writer: &mut Connection) -> Result<()> {
    let tx = writer.transaction_with_behavior(TransactionBehavior::Immediate)?;
    let initialized: bool = tx.query_row(
        "SELECT EXISTS(SELECT 1 FROM meta WHERE key = 'installation_id')",
        [],
        |row| row.get(0),
    )?;
    if initialized {
        return Ok(());
    }
    let installation_id: String = random::<16>()?.iter().map(|b| format!("{b:02x}")).collect();
    let mut insert = tx.prepare("INSERT INTO meta(key, value) VALUES (?1, ?2)")?;
    insert.execute(params!["installation_id", installation_id])?;
    insert.execute(params!["page_token_key", random::<32>()?])?;
    insert.execute(params!["scopes_position", 0])?;
    drop(insert);
    let mut commit = Commit::begin(&tx, Cause::default())?;
    let recorded_at = commit.now;
    admin::record_scope(
        &mut commit,
        &IdKind::Scope.generate(),
        "create",
        &scopes::ScopeVersion {
            parent: String::new(),
            name: "installation".into(),
            kind: "installation".into(),
            revision: 1,
            recorded_at,
        },
    )?;
    tx.commit()?;
    Ok(())
}

/// Refuses a registry that can no longer interpret a stored fact.
fn check_types(db: &Connection, registry: &Registry) -> Result<()> {
    let mut statement =
        db.prepare("SELECT type, schema_version, is_relationship FROM used_type")?;
    let mut rows = statement.query([])?;
    while let Some(row) = rows.next()? {
        let name: String = row.get(0)?;
        let version: String = row.get(1)?;
        let known = if row.get(2)? {
            registry.relationship_type(&name).map(|_| ())
        } else {
            registry.resource_type(&name).map(|_| ())
        };
        known
            .and_then(|()| registry.check_schema_version(&name, &version))
            .map_err(|why| {
                StoreError::Precondition(format!("the store holds facts that need it: {why}"))
            })?;
    }
    Ok(())
}
