// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Late statements between repeated ones, and a store that an earlier schema
//! version wrote.

mod common;

use common::*;
use kadupul_graph_core::observation::{ObservationSink, ResourceObservation};
use kadupul_graph_proto::v1;
use kadupul_graph_store::{Cancel, STORE_FILE};

/// The latest statement not after `time`, the last to arrive among equals.
fn expected(statements: &[(i64, u64)], time: i64) -> String {
    statements
        .iter()
        .enumerate()
        .filter(|(_, (at, _))| *at <= time)
        .max_by_key(|(arrival, (at, _))| (*at, *arrival))
        .map_or("absent".into(), |(_, (_, value))| value.to_string())
}

fn effective(time: i64) -> v1::ReadOptions {
    v1::ReadOptions {
        effective_time_ns: time,
        ..Default::default()
    }
}

#[test]
fn the_value_at_a_time_is_the_latest_statement_not_after_it() -> TestResult {
    for statements in [
        vec![(10, 1), (50, 1), (30, 3)],
        vec![(10, 1), (50, 1), (80, 2), (30, 3)],
        vec![(10, 1), (50, 1), (70, 1), (30, 3)],
        vec![(10, 1), (70, 1), (50, 1), (80, 2), (30, 3), (60, 4)],
        vec![(10, 1), (40, 1), (60, 1), (40, 2), (80, 1)],
    ] {
        let f = Fixture::new()?;
        for (n, (at, value)) in statements.iter().enumerate() {
            let observed = node("sw1", 1, vec![uint("octets", *value, *at)]);
            f.apply(&format!("b{n}"), vec![observed])?;
        }
        for time in [9, 10, 15, 35, 45, 55, 65, 75, 85] {
            let found = f.only_when(NODE, effective(time))?;
            assert_eq!(
                value_of(&found, "octets"),
                expected(&statements, time),
                "{statements:?} at {time}"
            );
        }
    }
    Ok(())
}

#[test]
fn a_late_name_ends_at_the_next_repeat_of_the_other() -> TestResult {
    let f = Fixture::new()?;
    let named = |name: &str, at: i64| -> ResourceObservation {
        let mut observed = node("sw1", at, vec![]);
        if let kadupul_graph_core::observation::ResourceChange::Upsert { name: label, .. } =
            &mut observed.change
        {
            *label = name.into();
        }
        observed
    };
    for (key, name, at) in [
        ("1", "a", 10),
        ("2", "a", 50),
        ("3", "b", 80),
        ("4", "c", 30),
    ] {
        f.apply(key, vec![named(name, at)])?;
    }
    for (time, name) in [(15, "a"), (35, "c"), (55, "a"), (85, "b")] {
        assert_eq!(f.only_when(NODE, effective(time))?.name, name, "at {time}");
    }
    Ok(())
}

#[test]
fn a_store_of_schema_version_1_is_migrated() -> TestResult {
    let dir = tempfile::tempdir()?;
    let file = dir.path().join(STORE_FILE);
    let db = rusqlite::Connection::open(&file)?;
    db.execute_batch(include_str!("data/store-v1.sql"))?;
    let source: String = db.query_row("SELECT id FROM source", [], |row| row.get(0))?;
    let scope: String = db.query_row("SELECT scope_id FROM source", [], |row| row.get(0))?;
    drop(db);

    let store = open(dir.path())?;
    let cancel = Cancel::default();
    let status = store.status(&cancel)?;
    assert_eq!((status.position, status.resource_count), (8, 2));
    let root = status.root_scope_id;
    let f = Fixture {
        dir,
        store,
        root,
        scope,
        source,
    };
    let before = f.store.source_status("src", &cancel)?;
    assert_eq!(before.phase(), v1::source_status::Phase::Degraded);
    assert_eq!(before.last_error, "tls");
    assert_eq!(
        (before.unmodeled_properties, before.last_refusal.as_str()),
        (0, "")
    );
    assert_eq!(f.store.checkpoint(&f.source)?, Some(vec![7]));
    for (time, status) in [(15, "UP"), (65, "DOWN")] {
        let port = f.only_when(PORT, effective(time))?;
        assert_eq!(value_of(&port, "status"), status);
        assert_eq!(value_of(&port, "mtu"), "1500");
    }

    // A batch from before is still known, and the repeat that the old version
    // kept still ends a late statement.
    assert!(f.apply("b1", vec![])?.duplicate);
    f.apply("b5", vec![node("sw1", 80, vec![uint("octets", 2, 80)])])?;
    f.apply("b6", vec![node("sw1", 30, vec![uint("octets", 3, 30)])])?;
    let check = |f: &Fixture| -> TestResult {
        for (time, value) in [(15, "1"), (35, "3"), (55, "1"), (85, "2")] {
            let found = f.only_when(NODE, effective(time))?;
            assert_eq!(value_of(&found, "octets"), value, "at {time}");
        }
        Ok(())
    };
    check(&f)?;
    let f = f.reopen()?;
    check(&f)?;

    // The result has the schema of a new store.
    let fresh = Fixture::new()?;
    let schema = |f: &Fixture| -> TestResult<Vec<String>> {
        let db = rusqlite::Connection::open(f.dir.path().join(STORE_FILE))?;
        let mut rows = db.prepare("SELECT name || ': ' || COALESCE(sql, '') FROM sqlite_schema")?;
        let mut found = rows
            .query_map([], |row| row.get(0))?
            .collect::<Result<Vec<String>, _>>()?;
        found.sort();
        found.push(db.query_row("PRAGMA user_version", [], |row| {
            Ok(row.get::<_, i64>(0)?.to_string())
        })?);
        Ok(found)
    };
    assert_eq!(schema(&f)?, schema(&fresh)?);
    Ok(())
}
