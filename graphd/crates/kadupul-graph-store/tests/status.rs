// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Values the schema cannot represent, what the status of a source says about
//! refusals, and a store that does not commit.

mod common;

use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, mpsc};
use std::time::Duration;

use common::*;
use kadupul_graph_core::observation::*;
use kadupul_graph_core::value::Value;
use kadupul_graph_proto::v1;
use kadupul_graph_store::{Cancel, Store, StoreError, StoreOptions};

const UNMODELED: &str = "PROPERTY_STATE_UNMODELED";

fn source(f: &Fixture) -> TestResult<v1::SourceStatus> {
    Ok(f.store.source_status("src", &Cancel::default())?)
}

fn scan(f: &Fixture, key: &str, generation: u64, complete: bool) -> ObservationBatch {
    let mut batch = f.batch(key, vec![node("sw1", 100, vec![])]);
    batch.scan = if complete {
        ScanMarker::SnapshotComplete {
            generation,
            resource_types: vec![NODE.into()],
        }
    } else {
        ScanMarker::SnapshotPart { generation }
    };
    batch
}

#[test]
fn a_value_that_does_not_fit_is_unmodeled_and_the_rest_is_applied() -> TestResult {
    let f = Fixture::new()?;
    let good = vec![
        node("sw1", 100, vec![uint("octets", 7, 100)]),
        port(
            "sw1",
            "e1",
            100,
            vec![status("UP", 100), uint("mtu", 1500, 100)],
        ),
    ];
    assert_eq!(f.apply("b1", good)?.unmodeled, 0);

    let wrong_type = property("octets", PropertyValue::Present(Value::Int(-41)), 200);
    let applied = f.apply(
        "b2",
        vec![
            node("sw1", 200, vec![wrong_type]),
            port(
                "sw1",
                "e1",
                200,
                vec![status("SIDEWAYS", 200), uint("mtu", 9000, 200)],
            ),
            port("sw1", "e2", 200, vec![status("DOWN", 200)]),
        ],
    )?;
    assert_eq!((applied.unmodeled, applied.duplicate), (2, false));
    let ports = f.list(PORT)?;
    let e1 = ports.iter().find(|p| p.name == "e1").ok_or("no e1")?;
    let e2 = ports.iter().find(|p| p.name == "e2").ok_or("no e2")?;
    // No value, and not the earlier one either.
    assert_eq!(value_of(e1, "status"), UNMODELED);
    assert_eq!(value_of(&f.only(NODE)?, "octets"), UNMODELED);
    assert_eq!(
        (value_of(e1, "mtu"), value_of(e2, "status")),
        ("9000".into(), "DOWN".into())
    );
    // The past keeps what was true then.
    let then = v1::ReadOptions {
        effective_time_ns: 150,
        ..Default::default()
    };
    assert_eq!(value_of(&f.only_when(NODE, then)?, "octets"), "7");

    let now = source(&f)?;
    assert_eq!(now.unmodeled_properties, 2);
    for word in [PORT, "status"] {
        assert!(now.last_refusal.contains(word), "{}", now.last_refusal);
    }
    assert!(!now.last_refusal.contains("SIDEWAYS"));
    f.apply(
        "b3",
        vec![node(
            "sw1",
            200,
            vec![property(
                "octets",
                PropertyValue::Present(Value::Int(-41)),
                250,
            )],
        )],
    )?;
    let now = source(&f)?;
    assert!(now.last_refusal.contains("octets") && !now.last_refusal.contains("41"));
    assert_eq!(now.unmodeled_properties, 2);

    // A value that fits makes the property present again.
    f.apply(
        "b4",
        vec![port("sw1", "e1", 300, vec![status("DOWN", 300)])],
    )?;
    let ports = f.list(PORT)?;
    let e1 = ports.iter().find(|p| p.name == "e1").ok_or("no e1")?;
    assert_eq!(value_of(e1, "status"), "DOWN");
    assert_eq!(source(&f)?.unmodeled_properties, 1);
    // What is deleted has no present properties.
    f.apply("b5", vec![delete(node("sw1", 400, vec![]))])?;
    assert_eq!(source(&f)?.unmodeled_properties, 0);
    Ok(())
}

#[test]
fn a_number_above_the_maximum_and_an_oversize_value_are_unmodeled() -> TestResult {
    let f = Fixture::new()?;
    let label = |size: usize| {
        let text = Value::String("z".repeat(size));
        property("label", PropertyValue::Present(text), 0)
    };
    let observe = |at: i64, properties| {
        let port = port("sw1", "e1", at, properties);
        vec![node("sw1", at, vec![]), port]
    };
    let fits = observe(100, vec![uint("index", 255, 0), label(60_000)]);
    assert_eq!(f.apply("b1", fits)?.unmodeled, 0);

    let applied = f.apply(
        "b2",
        observe(200, vec![uint("mtu", 9000, 0), uint("index", 70_707, 0)]),
    )?;
    assert_eq!(applied.unmodeled, 1);
    let refusal = source(&f)?.last_refusal;
    for part in [PORT, "index", "above the registered maximum"] {
        assert!(refusal.contains(part), "{refusal}");
    }
    assert!(!refusal.contains("70707"));

    let applied = f.apply(
        "b3",
        observe(300, vec![uint("mtu", 9001, 0), label(70_000)]),
    )?;
    assert_eq!(applied.unmodeled, 1);
    let status = source(&f)?;
    for part in [PORT, "label", "larger than the value limit"] {
        assert!(
            status.last_refusal.contains(part),
            "{}",
            status.last_refusal
        );
    }
    assert!(!status.last_refusal.contains("zz"));
    assert_eq!(status.unmodeled_properties, 2);
    let port = f.only(PORT)?;
    assert_eq!(
        ["index", "label", "mtu"].map(|name| value_of(&port, name)),
        [UNMODELED, UNMODELED, "9001"]
    );
    Ok(())
}

#[test]
fn a_key_that_is_too_long_skips_only_what_it_names() -> TestResult {
    let f = Fixture::new()?;
    let long = "k".repeat(1_025);
    let just_fits = "j".repeat(1_024);
    let mut batch = f.batch(
        "b1",
        vec![
            node("sw1", 100, vec![]),
            port("sw1", &long, 100, vec![uint("mtu", 1, 0)]),
            port("sw1", &just_fits, 100, vec![]),
            port("sw1", "e1", 100, vec![uint("mtu", 2, 0)]),
            // A container that cannot be named takes its contents with it.
            node(&long, 100, vec![]),
            port(&long, "e1", 100, vec![]),
            delete(port("sw1", &long, 100, vec![])),
        ],
    );
    for to in [&long, &just_fits] {
        batch
            .relationships
            .push(link(node_key("sw1"), port_key("sw1", to), "1", 100));
    }
    let applied = f.store.apply(batch)?;
    assert_eq!((applied.unmodeled, applied.duplicate), (0, false));
    let mut ports: Vec<String> = f.list(PORT)?.into_iter().map(|p| p.name).collect();
    ports.sort();
    assert_eq!(ports, ["e1".to_owned(), just_fits]);
    assert_eq!(f.list(NODE)?.len(), 1);
    let status = f.store.status(&Cancel::default())?;
    assert_eq!(status.relationship_count, 1);
    let refusal = source(&f)?.last_refusal;
    assert!(refusal.contains(LINK) && refusal.contains("longer than"));
    assert!(!refusal.contains("kkk"));

    // Alone, it names the type of the resource.
    f.apply("b2", vec![port("sw1", &long, 100, vec![])])?;
    assert!(source(&f)?.last_refusal.contains(PORT));
    Ok(())
}

#[test]
fn a_relationship_property_can_be_unmodeled_too() -> TestResult {
    let f = Fixture::new()?;
    let mut batch = f.batch("b1", vec![node("a", 100, vec![]), node("b", 100, vec![])]);
    let mut joined = link(node_key("a"), node_key("b"), "1", 100);
    joined.change = RelationshipChange::Upsert {
        properties: vec![property(
            "octets",
            PropertyValue::Present(Value::Bool(true)),
            0,
        )],
    };
    batch.relationships.push(joined);
    assert_eq!(f.store.apply(batch)?.unmodeled, 1);
    let status = source(&f)?;
    assert_eq!(status.unmodeled_properties, 1);
    assert!(
        status.last_refusal.contains(LINK),
        "{}",
        status.last_refusal
    );
    Ok(())
}

#[test]
fn a_structural_refusal_names_the_rule_the_type_and_the_property() -> TestResult {
    let f = Fixture::new()?;
    let mut deep = uint("octets", 1, 0);
    deep.schema_path = "x".repeat(2_000);
    for (bad, words) in [
        (uint("speed", 1, 0), ["registers no property", "speed"]),
        (uint("octets", 1, -1), ["Unix epoch", "octets"]),
        (deep, ["schema path", "octets"]),
    ] {
        let refused = f
            .store
            .apply(f.batch("b", vec![node("sw1", 100, vec![bad])]));
        let Err(SinkError::Rejected { reason }) = refused else {
            return Err("the batch was not rejected".into());
        };
        for word in words.iter().chain([&NODE]) {
            assert!(reason.contains(word), "{reason}");
        }
    }
    assert!(f.list("")?.is_empty());
    Ok(())
}

#[test]
fn a_refusal_stays_until_a_scan_that_began_after_it_is_complete() -> TestResult {
    let f = Fixture::new()?;
    let refusal = |f: &Fixture| -> TestResult<String> {
        assert!(f.store.flush_status());
        Ok(source(f)?.last_refusal)
    };
    let connect = |f: &Fixture| {
        f.store.report(&f.source, SourcePhase::Connecting, 1);
        f.store.report(&f.source, SourcePhase::Synchronizing, 1);
    };
    // Skipped before the first batch of its scan was sent.
    connect(&f);
    f.store.refused(&f.source, "skipped", 1);
    f.store.apply(scan(&f, "1a", 1, false))?;
    f.store.apply(scan(&f, "1b", 1, true))?;
    assert_eq!(refusal(&f)?, "skipped");

    // A refusal says nothing about the connection, and a change that is
    // accepted or a restart does not settle it.
    f.store.report(&f.source, SourcePhase::Live, 7);
    f.store.refused(&f.source, "while live", 1);
    f.apply("d1", vec![node("sw2", 100, vec![])])?;
    let f = f.reopen()?;
    assert_eq!(refusal(&f)?, "while live");
    assert_eq!(source(&f)?.phase(), v1::source_status::Phase::Live);
    assert_eq!(source(&f)?.last_error, "");

    // A scan that is not complete settles nothing, and neither does one with
    // a refusal inside it.
    connect(&f);
    f.store.apply(scan(&f, "2a", 2, false))?;
    assert_eq!(refusal(&f)?, "while live");
    f.store.refused(&f.source, "inside", 1);
    f.store.apply(scan(&f, "2b", 2, true))?;
    assert_eq!(refusal(&f)?, "inside");
    // A clean one does, also as a second scan on one connection.
    f.store.apply(scan(&f, "3", 3, true))?;
    assert_eq!(refusal(&f)?, "");

    // A complete scan with a value that does not fit is not one without a
    // refusal, and the next clean one is.
    connect(&f);
    let mut partly = scan(&f, "4", 4, true);
    partly.resources = vec![node(
        "sw1",
        100,
        vec![property("octets", PropertyValue::Unmodeled, 0)],
    )];
    f.store.apply(partly)?;
    assert!(refusal(&f)?.contains("octets"));
    connect(&f);
    f.store.apply(scan(&f, "5", 5, true))?;
    assert_eq!(refusal(&f)?, "");
    Ok(())
}

#[test]
fn a_value_that_could_not_be_decoded_is_unmodeled() -> TestResult {
    let f = Fixture::new()?;
    let node_with = |value| vec![node("sw1", 100, vec![property("octets", value, 0)])];
    f.apply("b1", node_with(PropertyValue::Present(Value::Uint(7))))?;
    let applied = f.apply("b2", node_with(PropertyValue::Unmodeled))?;
    assert_eq!(applied.unmodeled, 1);
    let stored = &f.list(NODE)?[0].properties[0];
    assert_eq!(stored.state().as_str_name(), UNMODELED);
    assert_eq!(stored.value, None);
    let status = source(&f)?;
    assert_eq!(status.unmodeled_properties, 1);
    assert_eq!(
        status.last_refusal,
        format!("{NODE} property \"octets\" could not be decoded")
    );
    // The same again is the same state, and is counted again.
    let position = f.store.position();
    assert_eq!(
        f.apply("b3", node_with(PropertyValue::Unmodeled))?
            .unmodeled,
        1
    );
    assert_eq!(f.store.position(), position);

    f.apply("b4", node_with(PropertyValue::Present(Value::Uint(8))))?;
    assert_eq!(source(&f)?.unmodeled_properties, 0);

    let unknown = vec![node(
        "sw1",
        100,
        vec![property("speed", PropertyValue::Unmodeled, 0)],
    )];
    assert!(matches!(
        f.store.apply(f.batch("b5", unknown)),
        Err(SinkError::Rejected { .. })
    ));
    Ok(())
}

#[test]
fn advertised_models_are_replaced_and_survive_a_restart() -> TestResult {
    let f = Fixture::new()?;
    let model = |name: &str| AdvertisedModel {
        name: name.into(),
        organization: "OpenConfig\u{7} working group".into(),
        version: "1.0.0".into(),
    };
    f.store
        .advertised(&f.source, vec![model("a"), model("b")], 10);
    assert!(f.store.flush_status());
    f.store.advertised(&f.source, vec![model("c")], 20);
    // The store writes what it was given before it closes.
    let f = f.reopen()?;
    let status = source(&f)?;
    assert_eq!(status.advertised_at_ns, 20);
    let models: Vec<_> = status
        .advertised_models
        .iter()
        .map(|m| (m.name.as_str(), m.organization.as_str(), m.version.as_str()))
        .collect();
    assert_eq!(models, [("c", "OpenConfig working group", "1.0.0")]);
    Ok(())
}

#[test]
fn a_report_does_not_wait_for_a_commit() -> TestResult {
    let gate = Gate::default();
    let dir = tempfile::tempdir()?;
    let options = StoreOptions {
        commit_hook: Some(gate.hook()),
        ..StoreOptions::new(dir.path())
    };
    let f = Fixture::with(dir, Store::open(options, registry()?)?)?;
    gate.close(true);
    let (done, returned) = mpsc::channel();
    let (store, id) = (f.store.clone(), f.source.clone());
    let reporter = std::thread::spawn(move || {
        for at in 1..=1_000 {
            store.report(&id, SourcePhase::Live, at);
            store.refused(&id, &format!("reason {at}"), at);
            store.advertised(&id, Vec::new(), at);
        }
        let _ = done.send(());
    });
    let outcome = returned.recv_timeout(Duration::from_secs(5));
    gate.close(false);
    reporter.join().map_err(|_| "the reporter failed")?;
    assert_eq!(outcome, Ok(()), "a report waited for the writer");
    assert!(f.store.flush_status());
    // Only the latest state was kept, and it was not lost.
    let status = source(&f)?;
    assert_eq!(status.last_success_ns, 1_000);
    assert_eq!(status.last_refusal, "reason 1000");
    assert_eq!(status.advertised_at_ns, 1_000);
    Ok(())
}

#[test]
fn a_store_that_cannot_commit_says_so_until_it_can() -> TestResult {
    let failing = Arc::new(AtomicBool::new(false));
    let flag = failing.clone();
    let dir = tempfile::tempdir()?;
    let options = StoreOptions {
        commit_hook: Some(Arc::new(move || {
            if flag.load(Ordering::Relaxed) {
                return Err(StoreError::Unavailable("injected detail".into()));
            }
            Ok(())
        })),
        ..StoreOptions::new(dir.path())
    };
    let f = Fixture::with(dir, Store::open(options, registry()?)?)?;
    let health = |f: &Fixture| -> TestResult<(bool, String)> {
        let status = f.store.status(&Cancel::default())?;
        Ok((status.store_writable, status.store_error))
    };
    // A refused batch says nothing about the store.
    let bad = || f.batch("bad", vec![node("", 100, vec![])]);
    assert!(f.store.apply(bad()).is_err());
    assert_eq!(health(&f)?, (true, String::new()));

    failing.store(true, Ordering::Relaxed);
    f.store.report(&f.source, SourcePhase::Live, 10);
    let batch = || f.batch("b1", vec![node("sw1", 100, vec![])]);
    assert!(matches!(
        f.store.apply(batch()),
        Err(SinkError::Unavailable { .. })
    ));
    assert_eq!(health(&f)?, (false, "io".into()));
    assert!(f.store.apply(bad()).is_err());
    assert_eq!(health(&f)?, (false, "io".into()));

    failing.store(false, Ordering::Relaxed);
    f.store.apply(batch())?;
    assert_eq!(health(&f)?, (true, String::new()));
    // The report that failed meanwhile was kept.
    assert!(f.store.flush_status());
    assert_eq!(source(&f)?.last_success_ns, 1_000);
    assert_eq!(source(&f)?.phase(), v1::source_status::Phase::Live);
    Ok(())
}

#[test]
fn the_class_of_a_store_fault_comes_from_sqlite() -> TestResult {
    let dir = tempfile::tempdir()?;
    let options = StoreOptions {
        max_pages: Some(120),
        ..StoreOptions::new(dir.path())
    };
    let f = Fixture::with(dir, Store::open(options, registry()?)?)?;
    for n in 0.. {
        let nodes = (0..50).map(|i| node(&format!("b{n}-{i}"), 100, vec![]));
        if f.apply(&format!("b{n}"), nodes.collect()).is_err() {
            break;
        }
    }
    assert_eq!(f.store.status(&Cancel::default())?.store_error, "full");

    let f = Fixture::new()?;
    let other = rusqlite::Connection::open(f.dir.path().join(kadupul_graph_store::STORE_FILE))?;
    other.execute_batch("BEGIN IMMEDIATE")?;
    assert!(f.apply("b1", vec![node("sw1", 100, vec![])]).is_err());
    assert_eq!(f.store.status(&Cancel::default())?.store_error, "locked");
    other.execute_batch("ROLLBACK")?;
    f.apply("b1", vec![node("sw1", 100, vec![])])?;
    assert!(f.store.status(&Cancel::default())?.store_writable);
    Ok(())
}

#[test]
fn a_source_that_never_pauses_does_not_keep_another_waiting() -> TestResult {
    let f = Fixture::new()?;
    let other = create_source(&f.store, "other", &f.scope)?;
    let stop = AtomicBool::new(false);
    let (commits, mut overtaken) = (AtomicUsize::new(0), 0);
    std::thread::scope(|threads| {
        let busy = threads.spawn(|| {
            let mut count = 0;
            while !stop.load(Ordering::Relaxed) {
                let nodes = vec![node("sw1", 100 + count, vec![])];
                f.store
                    .apply(f.batch(&format!("busy{count}"), nodes))
                    .map_err(|e| e.to_string())?;
                count += 1;
                commits.fetch_add(1, Ordering::Relaxed);
            }
            Ok::<_, String>(())
        });
        while commits.load(Ordering::Relaxed) == 0 && !busy.is_finished() {
            std::thread::yield_now();
        }
        for n in 0..20 {
            let before = commits.load(Ordering::Relaxed);
            let waiting = batch(&other, &format!("b{n}"), vec![node("sw2", 100, vec![])]);
            let applied = f.store.apply(waiting);
            overtaken = overtaken.max(commits.load(Ordering::Relaxed) - before);
            if let Err(error) = applied {
                stop.store(true, Ordering::Relaxed);
                return Err(error.to_string());
            }
        }
        stop.store(true, Ordering::Relaxed);
        busy.join().map_err(|_| "the busy source failed")?
    })?;
    // The one that was committing, and one that came first.
    assert!(overtaken <= 3, "{overtaken} commits went first");
    Ok(())
}
