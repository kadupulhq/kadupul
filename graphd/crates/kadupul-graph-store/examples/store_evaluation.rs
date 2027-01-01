// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The measurement behind `docs/graph/store-evaluation.md`: bundled SQLite
//! against redb on one graph-shaped workload.
//!
//! ```text
//! cargo run --release -p kadupul-graph-store --example store_evaluation
//! cargo run --release -p kadupul-graph-store --example store_evaluation -- 10000 30000
//! ```
//!
//! The arguments are the resource and relationship counts. Every phase runs
//! in its own process, so memory is attributed to one store and the recovery
//! phase opens a file another process was killed while writing.

// A command-line tool reports through its standard streams.
#![allow(clippy::print_stdout, clippy::print_stderr)]

use std::collections::BTreeSet;
use std::error::Error;
use std::io::{BufRead, BufReader, Write};
use std::path::{Path, PathBuf};
use std::process::{Command, Stdio};
use std::time::{Duration, Instant};

use redb::{ReadableDatabase, ReadableTable, ReadableTableMetadata, TableDefinition};
use rusqlite::{Connection, OpenFlags, params};
use serde_json::{Value, json};

type Result<T> = std::result::Result<T, Box<dyn Error>>;

const SEED: u64 = 0x6b61_6475_7075_6c01;
const BATCH: usize = 1_000;
const LOOKUPS: usize = 50_000;
const TRAVERSALS: usize = 5_000;
/// Acknowledged commits the crash phase waits for before it kills the writer.
const CRASH_AFTER: usize = 50;

/// SplitMix64: a small generator whose sequence is fixed by its seed on every
/// platform and release, which a library generator does not promise.
struct Rng(u64);

impl Rng {
    fn next(&mut self) -> u64 {
        self.0 = self.0.wrapping_add(0x9e37_79b9_7f4a_7c15);
        let mut z = self.0;
        z = (z ^ (z >> 30)).wrapping_mul(0xbf58_476d_1ce4_e5b9);
        z = (z ^ (z >> 27)).wrapping_mul(0x94d0_49bb_1331_11eb);
        z ^ (z >> 31)
    }

    fn below(&mut self, bound: usize) -> usize {
        usize::try_from(self.next() % bound as u64).unwrap_or(0)
    }
}

/// Time-ordered like a UUIDv7: a rising prefix and a mixed tail.
fn id(prefix: &str, n: usize) -> String {
    let tail = Rng(SEED ^ n as u64).next() & 0xff_ffff_ffff;
    format!("{prefix}_{n:016x}{tail:010x}")
}

struct Edge {
    id: String,
    source: String,
    target: String,
}

fn edge(n: usize, resources: usize) -> Edge {
    let mut rng = Rng(SEED.rotate_left(17) ^ n as u64);
    Edge {
        id: id("ke", n),
        source: id("kr", rng.below(resources)),
        target: id("kr", rng.below(resources)),
    }
}

/// A body the size of a small property set; it does not compress trivially.
fn body(n: usize, len: usize) -> Vec<u8> {
    let mut rng = Rng(n as u64);
    (0..len).map(|_| rng.next().to_le_bytes()[0]).collect()
}

trait Backend {
    fn open(dir: &Path) -> Result<Self>
    where
        Self: Sized;
    /// Commits observations `[from, to)` durably. Numbers below `resources`
    /// are resources and the rest are relationships.
    fn commit(&mut self, from: usize, to: usize, resources: usize) -> Result<()>;
    fn lookup(&self, id: &str) -> Result<Option<usize>>;
    /// Distinct resources within two outgoing hops, each one read.
    fn two_hops(&self, id: &str) -> Result<usize>;
    /// The last journal position and the number of rows it accounts for.
    fn state(&self) -> Result<(u64, u64)>;
}

struct Sqlite(Connection);

impl Backend for Sqlite {
    fn open(dir: &Path) -> Result<Self> {
        let db = Connection::open_with_flags(
            dir.join("graph.sqlite3"),
            OpenFlags::SQLITE_OPEN_READ_WRITE | OpenFlags::SQLITE_OPEN_CREATE,
        )?;
        db.pragma_update(None, "journal_mode", "WAL")?;
        db.pragma_update(None, "synchronous", "FULL")?;
        // redb flushes the drive cache through F_FULLFSYNC on macOS. SQLite
        // does so only when told to, and the comparison is void otherwise.
        db.pragma_update(None, "fullfsync", "ON")?;
        db.pragma_update(None, "cache_size", -65_536)?;
        db.set_prepared_statement_cache_capacity(32);
        db.execute_batch(
            "CREATE TABLE IF NOT EXISTS resource(id TEXT PRIMARY KEY, type TEXT NOT NULL, body BLOB NOT NULL) WITHOUT ROWID;
             CREATE INDEX IF NOT EXISTS resource_type ON resource(type, id);
             CREATE TABLE IF NOT EXISTS edge(id TEXT PRIMARY KEY, source TEXT NOT NULL, target TEXT NOT NULL, body BLOB NOT NULL) WITHOUT ROWID;
             CREATE INDEX IF NOT EXISTS edge_source ON edge(source, id, target);
             CREATE INDEX IF NOT EXISTS edge_target ON edge(target, id, source);
             CREATE TABLE IF NOT EXISTS journal(position INTEGER PRIMARY KEY, entity TEXT NOT NULL);",
        )?;
        Ok(Self(db))
    }

    fn commit(&mut self, from: usize, to: usize, resources: usize) -> Result<()> {
        let tx = self.0.transaction()?;
        {
            let mut resource =
                tx.prepare_cached("INSERT INTO resource(id, type, body) VALUES (?1, ?2, ?3)")?;
            let mut edges = tx.prepare_cached(
                "INSERT INTO edge(id, source, target, body) VALUES (?1, ?2, ?3, ?4)",
            )?;
            let mut journal = tx.prepare_cached("INSERT INTO journal(entity) VALUES (?1)")?;
            for n in from..to {
                if n < resources {
                    let id = id("kr", n);
                    resource.execute(params![id, kind(n), body(n, 240)])?;
                    journal.execute([&id])?;
                } else {
                    let e = edge(n - resources, resources);
                    edges.execute(params![e.id, e.source, e.target, body(n, 60)])?;
                    journal.execute([&e.id])?;
                }
            }
        }
        tx.commit()?;
        Ok(())
    }

    fn lookup(&self, id: &str) -> Result<Option<usize>> {
        let mut statement = self
            .0
            .prepare_cached("SELECT body FROM resource WHERE id = ?1")?;
        let mut rows = statement.query([id])?;
        Ok(match rows.next()? {
            Some(row) => Some(row.get_ref(0)?.as_blob()?.len()),
            None => None,
        })
    }

    fn two_hops(&self, id: &str) -> Result<usize> {
        let mut statement = self
            .0
            .prepare_cached("SELECT target FROM edge WHERE source = ?1")?;
        let mut next = |from: &str| -> Result<Vec<String>> {
            let rows = statement.query_map([from], |row| row.get(0))?;
            Ok(rows.collect::<std::result::Result<_, _>>()?)
        };
        let mut seen = BTreeSet::new();
        for first in next(id)? {
            seen.extend(next(&first)?);
            seen.insert(first);
        }
        for id in &seen {
            self.lookup(id)?;
        }
        Ok(seen.len())
    }

    fn state(&self) -> Result<(u64, u64)> {
        Ok(self.0.query_row(
            "SELECT (SELECT COALESCE(MAX(position), 0) FROM journal),
                    (SELECT COUNT(*) FROM resource) + (SELECT COUNT(*) FROM edge)",
            [],
            |row| {
                Ok((
                    row.get::<_, i64>(0)?.unsigned_abs(),
                    row.get::<_, i64>(1)?.unsigned_abs(),
                ))
            },
        )?)
    }
}

const RESOURCE: TableDefinition<&str, &[u8]> = TableDefinition::new("resource");
const RESOURCE_TYPE: TableDefinition<(&str, &str), ()> = TableDefinition::new("resource_type");
const EDGE: TableDefinition<&str, &[u8]> = TableDefinition::new("edge");
const EDGE_SOURCE: TableDefinition<(&str, &str), &str> = TableDefinition::new("edge_source");
const EDGE_TARGET: TableDefinition<(&str, &str), &str> = TableDefinition::new("edge_target");
const JOURNAL: TableDefinition<u64, &str> = TableDefinition::new("journal");

struct Redb(redb::Database);

impl Backend for Redb {
    fn open(dir: &Path) -> Result<Self> {
        let mut builder = redb::Database::builder();
        builder.set_cache_size(64 << 20);
        let db = builder.create(dir.join("graph.redb"))?;
        // An existing file needs no commit to open, so the recovery phase
        // does not charge redb for a sync SQLite does not perform.
        if db.begin_read()?.open_table(JOURNAL).is_ok() {
            return Ok(Self(db));
        }
        let tx = db.begin_write()?;
        tx.open_table(RESOURCE)?;
        tx.open_table(RESOURCE_TYPE)?;
        tx.open_table(EDGE)?;
        tx.open_table(EDGE_SOURCE)?;
        tx.open_table(EDGE_TARGET)?;
        tx.open_table(JOURNAL)?;
        tx.commit()?;
        Ok(Self(db))
    }

    fn commit(&mut self, from: usize, to: usize, resources: usize) -> Result<()> {
        // The default durability is Immediate: commit returns after the sync.
        let tx = self.0.begin_write()?;
        {
            let mut resource = tx.open_table(RESOURCE)?;
            let mut types = tx.open_table(RESOURCE_TYPE)?;
            let mut edges = tx.open_table(EDGE)?;
            let mut sources = tx.open_table(EDGE_SOURCE)?;
            let mut targets = tx.open_table(EDGE_TARGET)?;
            let mut journal = tx.open_table(JOURNAL)?;
            let mut position = journal.last()?.map_or(0, |(key, _)| key.value());
            for n in from..to {
                position += 1;
                if n < resources {
                    let id = id("kr", n);
                    resource.insert(id.as_str(), body(n, 240).as_slice())?;
                    types.insert((kind(n), id.as_str()), ())?;
                    journal.insert(position, id.as_str())?;
                } else {
                    let e = edge(n - resources, resources);
                    edges.insert(e.id.as_str(), body(n, 60).as_slice())?;
                    sources.insert((e.source.as_str(), e.id.as_str()), e.target.as_str())?;
                    targets.insert((e.target.as_str(), e.id.as_str()), e.source.as_str())?;
                    journal.insert(position, e.id.as_str())?;
                }
            }
        }
        tx.commit()?;
        Ok(())
    }

    fn lookup(&self, id: &str) -> Result<Option<usize>> {
        let tx = self.0.begin_read()?;
        let table = tx.open_table(RESOURCE)?;
        Ok(table.get(id)?.map(|guard| guard.value().len()))
    }

    fn two_hops(&self, id: &str) -> Result<usize> {
        let tx = self.0.begin_read()?;
        let sources = tx.open_table(EDGE_SOURCE)?;
        let resources = tx.open_table(RESOURCE)?;
        let next = |from: &str| -> Result<Vec<String>> {
            let mut out = Vec::new();
            for entry in sources.range((from, "")..=(from, "\u{10ffff}"))? {
                out.push(entry?.1.value().to_owned());
            }
            Ok(out)
        };
        let mut seen = BTreeSet::new();
        for first in next(id)? {
            seen.extend(next(&first)?);
            seen.insert(first);
        }
        for id in &seen {
            std::hint::black_box(resources.get(id.as_str())?.map(|g| g.value().len()));
        }
        Ok(seen.len())
    }

    fn state(&self) -> Result<(u64, u64)> {
        let tx = self.0.begin_read()?;
        let journal = tx.open_table(JOURNAL)?;
        let last = journal.last()?.map_or(0, |(key, _)| key.value());
        let rows = tx.open_table(RESOURCE)?.len()? + tx.open_table(EDGE)?.len()?;
        Ok((last, rows))
    }
}

fn kind(n: usize) -> &'static str {
    if n.is_multiple_of(50) {
        "ietf.network/Node"
    } else {
        "openconfig.interfaces/Interface"
    }
}

fn micros(d: Duration) -> f64 {
    (d.as_secs_f64() * 1e7).round() / 10.0
}

fn percentiles(mut samples: Vec<Duration>) -> Value {
    samples.sort_unstable();
    let at = |p: usize| {
        samples
            .get((samples.len() * p / 100).min(samples.len().saturating_sub(1)))
            .map_or(0.0, |d| micros(*d))
    };
    json!({"p50_us": at(50), "p95_us": at(95), "p99_us": at(99)})
}

/// Resident memory of this process, from ps because the standard library has
/// no portable way to ask.
fn rss_mib() -> Result<f64> {
    let out = Command::new("ps")
        .args(["-o", "rss=", "-p", &std::process::id().to_string()])
        .output()?;
    let kib: f64 = String::from_utf8(out.stdout)?.trim().parse()?;
    Ok((kib / 102.4).round() / 10.0)
}

fn files_mib(dir: &Path) -> Result<f64> {
    let mut bytes = 0;
    for entry in std::fs::read_dir(dir)? {
        bytes += entry?.metadata()?.len();
    }
    Ok((bytes as f64 / 104_857.6).round() / 10.0)
}

fn measure<B: Backend>(dir: &Path, resources: usize, edges: usize) -> Result<Value> {
    let mut store = B::open(dir)?;
    let total = resources + edges;
    let mut commits = Vec::new();
    let started = Instant::now();
    for from in (0..total).step_by(BATCH) {
        let one = Instant::now();
        store.commit(from, (from + BATCH).min(total), resources)?;
        commits.push(one.elapsed());
    }
    let load = started.elapsed();
    let rss_after_load = rss_mib()?;

    let mut rng = Rng(SEED);
    let mut lookups = Vec::with_capacity(LOOKUPS);
    for _ in 0..LOOKUPS {
        let id = id("kr", rng.below(resources));
        let one = Instant::now();
        if store.lookup(&id)?.is_none() {
            return Err("a loaded resource was not found".into());
        }
        lookups.push(one.elapsed());
    }
    let mut hops = Vec::with_capacity(TRAVERSALS);
    let mut reached = 0;
    for _ in 0..TRAVERSALS {
        let id = id("kr", rng.below(resources));
        let one = Instant::now();
        reached += store.two_hops(&id)?;
        hops.push(one.elapsed());
    }
    Ok(json!({
        "observations_per_second": (total as f64 / load.as_secs_f64()).round(),
        "commit_ms": {
            "load_total_s": (load.as_secs_f64() * 100.0).round() / 100.0,
            "batch": percentiles(commits),
        },
        "point_lookup": percentiles(lookups),
        "two_hop": percentiles(hops),
        "two_hop_mean_reached": (reached as f64 / TRAVERSALS as f64 * 10.0).round() / 10.0,
        "rss_after_load_mib": rss_after_load,
        "rss_after_reads_mib": rss_mib()?,
        "files_mib": files_mib(dir)?,
    }))
}

/// Commits forever, acknowledging each commit on standard output.
fn write_forever<B: Backend>(dir: &Path, resources: usize) -> Result<Value> {
    let mut store = B::open(dir)?;
    let mut from = usize::try_from(store.state()?.0)?;
    loop {
        store.commit(from, from + BATCH, resources)?;
        from += BATCH;
        println!("{from}");
        std::io::stdout().flush()?;
    }
}

fn recover<B: Backend>(dir: &Path) -> Result<Value> {
    let files = files_mib(dir)?;
    let started = Instant::now();
    let store = B::open(dir)?;
    store.lookup(&id("kr", 0))?;
    let opened = started.elapsed();
    let (position, rows) = store.state()?;
    Ok(json!({
        "open_and_first_read_ms": micros(opened) / 1000.0,
        "files_before_open_mib": files,
        "position": position,
        "rows": rows,
    }))
}

fn worker(phase: &str, backend: &str, dir: &Path, r: usize, e: usize) -> Result<Value> {
    match (phase, backend) {
        ("measure", "sqlite") => measure::<Sqlite>(dir, r, e),
        ("measure", "redb") => measure::<Redb>(dir, r, e),
        ("write", "sqlite") => write_forever::<Sqlite>(dir, r),
        ("write", "redb") => write_forever::<Redb>(dir, r),
        ("recover", "sqlite") => recover::<Sqlite>(dir),
        ("recover", "redb") => recover::<Redb>(dir),
        _ => Err("unknown phase or backend".into()),
    }
}

fn child(phase: &str, backend: &str, dir: &Path, r: usize, e: usize) -> Result<Command> {
    let mut command = Command::new(std::env::current_exe()?);
    command
        .args(["worker", phase, backend])
        .arg(dir)
        .args([r.to_string(), e.to_string()]);
    Ok(command)
}

fn run_child(phase: &str, backend: &str, dir: &Path, r: usize, e: usize) -> Result<Value> {
    let out = child(phase, backend, dir, r, e)?
        .stderr(Stdio::inherit())
        .output()?;
    if !out.status.success() {
        return Err(format!("{backend} {phase} failed with {}", out.status).into());
    }
    Ok(serde_json::from_slice(&out.stdout)?)
}

fn evaluate(backend: &str, r: usize, e: usize) -> Result<Value> {
    let dir = tempfile::tempdir()?;
    let mut report = run_child("measure", backend, dir.path(), r, e)?;

    let mut writer = child("write", backend, dir.path(), r, e)?
        .stdout(Stdio::piped())
        .spawn()?;
    let mut lines = BufReader::new(writer.stdout.take().ok_or("no stdout")?).lines();
    let mut acknowledged = 0u64;
    for _ in 0..CRASH_AFTER {
        acknowledged = lines.next().ok_or("the writer stopped early")??.parse()?;
    }
    // Child::kill sends SIGKILL, so no destructor or checkpoint runs.
    writer.kill()?;
    writer.wait()?;
    for line in lines {
        acknowledged = line?.parse()?;
    }
    let recovery = run_child("recover", backend, dir.path(), r, e)?;
    let position = recovery["position"].as_u64().unwrap_or(0);
    let rows = recovery["rows"].as_u64().unwrap_or(0);
    // Every acknowledged commit is present, and only whole commits are.
    let sound =
        position >= acknowledged && rows == position && position.is_multiple_of(BATCH as u64);
    report["crash"] = json!({
        "acknowledged": acknowledged,
        "sound": sound,
        "recovery": recovery,
    });
    Ok(report)
}

fn main() -> Result<()> {
    let args: Vec<String> = std::env::args().skip(1).collect();
    if let [mode, phase, backend, dir, r, e] = args.as_slice()
        && mode == "worker"
    {
        println!(
            "{}",
            worker(phase, backend, &PathBuf::from(dir), r.parse()?, e.parse()?)?
        );
        return Ok(());
    }
    let resources = args.first().map_or(Ok(100_000), |a| a.parse())?;
    let edges = args.get(1).map_or(Ok(300_000), |a| a.parse())?;
    let mut report = json!({
        "seed": format!("{SEED:#x}"),
        "resources": resources,
        "relationships": edges,
        "observations_per_commit": BATCH,
        "sqlite_version": rusqlite::version(),
    });
    for backend in ["sqlite", "redb"] {
        eprintln!("measuring {backend}");
        report[backend] = evaluate(backend, resources, edges)?;
    }
    println!("{}", serde_json::to_string_pretty(&report)?);
    Ok(())
}
