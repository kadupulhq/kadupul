// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Sends the workload through the store's `ObservationSink`, as a connector
//! in the daemon does.

use std::fs::File;
use std::io::Write;
use std::time::Instant;

use kadupul_graph_core::observation::ObservationSink;
use kadupul_graph_proto::v1;
use kadupul_graph_store::{Cancel, Store};
use rusqlite::Connection;
use serde_json::{Value as Json, json};

use crate::Result;
use crate::env::{Work, count, percentiles, rss_kib};
use crate::workload::{Phase, Profile, SCOPE};

/// Creates the scope and the source. The source is disabled again after the
/// ingest: no connector of its kind exists, and for an enabled source the
/// measured daemon would write a status that says so.
fn prepare(store: &Store) -> Result<(String, String)> {
    let cancel = Cancel::default();
    let scope = v1::CreateScopeRequest {
        idempotency_key: "bench-scope".into(),
        name: SCOPE.into(),
        kind: "bench".into(),
        ..Default::default()
    };
    let scope = store.create_scope(scope, &cancel)?;
    let scope = scope.scope.ok_or("the store returned no scope")?.id;
    let source = define_source(store, &scope, true)?;
    Ok((scope, source))
}

fn define_source(store: &Store, scope: &str, enabled: bool) -> Result<String> {
    let request = v1::UpsertSourceRequest {
        idempotency_key: format!("bench-source-{enabled}"),
        source: Some(v1::Source {
            name: "bench".into(),
            connector: "bench".into(),
            scope_id: scope.into(),
            enabled,
            ..Default::default()
        }),
        ..Default::default()
    };
    let change = store.upsert_source(request, &Cancel::default())?;
    Ok(change.source.ok_or("the store returned no source")?.id)
}

#[derive(Default)]
struct Measured {
    updates: u64,
    resources: u64,
    nanos: Vec<u64>,
}

impl Measured {
    fn report(self) -> Json {
        let seconds = self.nanos.iter().sum::<u64>() as f64 / 1e9;
        let rate = |n: u64| {
            if seconds > 0.0 {
                n as f64 / seconds
            } else {
                0.0
            }
        };
        json!({
            "batches": self.nanos.len(),
            "updates": self.updates,
            "resource_observations": self.resources,
            "seconds": seconds,
            "updates_per_second": rate(self.updates),
            "resource_observations_per_second": rate(self.resources),
            "commit": percentiles(self.nanos),
        })
    }
}

/// Everything that a new version, revision or journal entry would change.
fn versions(db: &Connection) -> Result<[u64; 4]> {
    Ok([
        count(db, "SELECT COUNT(*) FROM fact")?,
        count(db, "SELECT COUNT(*) FROM version")?,
        count(db, "SELECT COALESCE(SUM(revision), 0) FROM resource")?,
        count(db, "SELECT COUNT(*) FROM journal")?,
    ])
}

/// Runs in a process of its own. With `acks`, every acknowledged batch is
/// written to the acknowledgement file, which costs a flush of its own, so a
/// measuring run goes without.
pub fn ingest(work: &Work, acks: bool) -> Result<()> {
    let profile: Profile = work.read("profile.json")?;
    let store = work.open_store(profile.unsafe_no_sync)?;
    let durability = store.durability()?;
    let (scope, source) = prepare(&store)?;
    let db = work.open_sql()?;
    let mut ack_file = acks.then(|| File::create(work.acks())).transpose()?;

    let mut phases = [
        Measured::default(),
        Measured::default(),
        Measured::default(),
    ];
    let mut position = store.position();
    let mut before_replay = None;
    for planned in profile.plan() {
        let replay = planned.phase == Phase::Replay;
        if replay && before_replay.is_none() {
            before_replay = Some(versions(&db)?);
        }
        let batch = profile.batch(&source, &planned);
        let resources = batch.resources.len() as u64;
        // The batch is ready: only the engine's work is timed.
        let started = Instant::now();
        let applied = store.apply(batch)?;
        let elapsed = started.elapsed();

        let advanced = applied.position > position;
        if applied.duplicate || advanced == replay {
            return Err(format!(
                "batch {} was acknowledged at position {} after {position}",
                planned.key, applied.position
            )
            .into());
        }
        position = applied.position;
        if let Some(file) = &mut ack_file {
            writeln!(file, "{} {position}", planned.key)?;
            file.sync_all()?;
        }
        let phase = &mut phases[match planned.phase {
            Phase::Load => 0,
            Phase::Change(_) => 1,
            Phase::Replay => 2,
        }];
        phase.updates += planned.updates.len() as u64;
        phase.resources += resources;
        phase.nanos.push(u64::try_from(elapsed.as_nanos())?);
    }
    if before_replay != Some(versions(&db)?) {
        return Err("the replay of unchanged data wrote a new version".into());
    }
    let rss = rss_kib(std::process::id())?;
    drop(db);
    define_source(&store, &scope, false)?;

    let [load, change, replay] = phases.map(Measured::report);
    work.write(
        "ingest.json",
        &json!({
            "scope_id": scope,
            "durability": {
                "journal_mode": durability.journal_mode,
                "synchronous": durability.synchronous,
                "fullfsync": durability.fullfsync,
                "checkpoint_fullfsync": durability.checkpoint_fullfsync,
            },
            "load": load,
            "change": change,
            "replay": replay,
            "position": position,
            "process_rss_kib": rss,
            "files": work.sizes(),
        }),
    )?;
    // Ends like a killed process: a clean close would empty the write-ahead
    // log, and the daemon's start would have nothing to recover.
    std::mem::forget(store);
    Ok(())
}
