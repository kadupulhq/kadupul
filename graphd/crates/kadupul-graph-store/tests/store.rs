// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Identity, history, idempotency and failure behaviour of the store.

mod common;

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};

use common::*;
use kadupul_graph_core::access::{Access, Effect};
use kadupul_graph_core::observation::*;
use kadupul_graph_core::registry::Registry;
use kadupul_graph_core::value::{Facet, Value};
use kadupul_graph_proto::v1;
use kadupul_graph_store::{
    Cancel, ReadRequest, RelationshipFilter, ResourceFilter, Store, StoreError, StoreOptions,
};

fn at(effective: i64, known: i64) -> v1::ReadOptions {
    v1::ReadOptions {
        effective_time_ns: effective,
        known_at_ns: known,
        ..Default::default()
    }
}

/// The recording time of the last commit.
fn last_recorded(store: &Store) -> TestResult<i64> {
    let changes = store.changes_after(store.position().saturating_sub(1), 1)?;
    Ok(changes.last().ok_or("no change")?.recorded_at_ns)
}

fn rejected<T: std::fmt::Debug>(result: Result<T, SinkError>) -> bool {
    matches!(result, Err(SinkError::Rejected { .. }))
}

fn edges(
    fixture: &Fixture,
    access: Access,
    resource: &str,
    outgoing: bool,
    incoming: bool,
) -> TestResult<Vec<v1::Relationship>> {
    let request = ReadRequest {
        access,
        ..Default::default()
    };
    let filter = RelationshipFilter {
        resource_id: resource.into(),
        outgoing,
        incoming,
        ..Default::default()
    };
    Ok(fixture
        .store
        .list_relationships(&request, &filter, &page(500), &Cancel::default())?
        .items)
}

#[test]
fn a_batch_creates_resources_with_aliases_paths_and_journal_entries() -> TestResult {
    let f = Fixture::new()?;
    // The child comes first: order within a batch does not matter for parents.
    let applied = f.apply(
        "b1",
        vec![
            port("sw1", "Ethernet1/1", 100, vec![uint("mtu", 1500, 100)]),
            node("sw1", 100, vec![]),
        ],
    )?;
    assert!(!applied.duplicate);
    assert_eq!(applied.position, f.store.position());

    let parent = f.only(NODE)?;
    let child = f.only_when(
        PORT,
        v1::ReadOptions {
            include_aliases: true,
            ..Default::default()
        },
    )?;
    assert_eq!(parent.path, "lab:nodes/sw1");
    assert_eq!(child.path, "lab:nodes/sw1/ports/Ethernet1%2F1");
    assert_eq!(child.parent_id, parent.id);
    assert_eq!(child.scope_id, f.scope);
    assert_eq!(child.revision, 1);
    assert_eq!(child.aliases.len(), 1);
    assert_eq!(child.aliases[0].authority, parent.id);
    assert_eq!(child.aliases[0].valid_to_ns, 0);

    let request = ReadRequest {
        access: everything(&f.root),
        ..Default::default()
    };
    let resolved = f
        .store
        .resolve_path(&request, &child.path, &Cancel::default())?;
    assert_eq!(resolved.resource.map(|r| r.id), Some(child.id.clone()));

    let changes = f.store.changes_after(0, 100)?;
    let positions: Vec<u64> = changes.iter().map(|c| c.position).collect();
    assert_eq!(positions, (1..=applied.position).collect::<Vec<_>>());
    let kinds: Vec<(&str, &str)> = changes
        .iter()
        .map(|c| (c.entity_kind.as_str(), c.operation.as_str()))
        .collect();
    assert_eq!(
        kinds,
        [
            ("scope", "create"),
            ("scope", "create"),
            ("source", "create"),
            ("resource", "create"),
            ("alias", "create"),
            ("resource", "create"),
            ("alias", "create"),
        ]
    );
    Ok(())
}

#[test]
fn a_repeated_idempotency_key_is_applied_once() -> TestResult {
    let f = Fixture::new()?;
    let first = f.apply("same", vec![node("sw1", 100, vec![uint("octets", 1, 100)])])?;
    f.apply("other", vec![node("sw2", 100, vec![])])?;
    let again = f.apply("same", vec![node("sw1", 200, vec![uint("octets", 2, 200)])])?;
    assert_eq!(
        again,
        Applied {
            position: first.position,
            duplicate: true,
            unmodeled: 0,
        }
    );
    let f = f.reopen()?;
    let after_restart = f.apply("same", vec![])?;
    assert!(after_restart.duplicate);
    assert_eq!(f.list(NODE)?.len(), 2);
    Ok(())
}

/// A reconnect sends the same snapshot under new keys and a new generation.
#[test]
fn replayed_snapshot_content_under_a_new_key_changes_no_fact() -> TestResult {
    let f = Fixture::new()?;
    let snapshot = |key: &str, generation: u64, received: i64, source_time: i64| {
        let mut batch = f.batch(
            key,
            vec![
                node("sw1", source_time, vec![uint("octets", 7, source_time)]),
                port("sw1", "e1", source_time, vec![status("UP", source_time)]),
                port(
                    "sw1",
                    "e1",
                    source_time,
                    vec![uint("mtu", 9000, source_time)],
                ),
            ],
        );
        batch.received_at_ns = received;
        batch.scan = ScanMarker::SnapshotComplete {
            generation,
            resource_types: vec![PORT.into()],
        };
        batch.checkpoint = Some(generation.to_be_bytes().to_vec());
        batch
    };
    f.store.apply(snapshot("g1", 1, 1_000, 100))?;
    let before = (f.list(NODE)?, f.list(PORT)?);
    let position = f.store.position();
    let status = |f: &Fixture| f.store.source_status(&f.source, &Cancel::default());
    let first = status(&f)?;
    assert_eq!(before.1[0].revision, 2);

    // The same values, once with the same source times and once with newer.
    for (key, generation, received, source_time) in [("g2", 2, 2_000, 100), ("g3", 3, 3_000, 900)] {
        let applied = f
            .store
            .apply(snapshot(key, generation, received, source_time))?;
        assert!(!applied.duplicate);
        assert_eq!(applied.position, position);
        // Equal in full: ids, revisions, versions, times and provenance.
        assert_eq!((f.list(NODE)?, f.list(PORT)?), before);
        assert!(f.store.changes_after(position, 10)?.is_empty());
        let now = status(&f)?;
        assert_eq!(now.last_full_sync_ns, received);
        assert_eq!(now.last_success_ns, received);
        assert_eq!(now.last_applied_position, first.last_applied_position);
        assert_eq!(
            f.store.checkpoint(&f.source)?,
            Some(generation.to_be_bytes().to_vec())
        );
    }

    let db = rusqlite::Connection::open(f.dir.path().join(kadupul_graph_store::STORE_FILE))?;
    let (generation, facts, versions): (i64, i64, i64) = db.query_row(
        "SELECT (SELECT scan_generation FROM source_status), (SELECT COUNT(*) FROM fact),
                (SELECT COUNT(*) FROM version)",
        [],
        |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
    )?;
    assert_eq!((generation, facts, versions), (3, 3, 2));
    Ok(())
}

#[test]
fn a_repeated_value_protects_the_present_from_late_evidence() -> TestResult {
    let f = Fixture::new()?;
    f.apply("b1", vec![node("sw1", 10, vec![uint("octets", 1, 10)])])?;
    f.apply("b2", vec![node("sw1", 50, vec![uint("octets", 1, 50)])])?;
    f.apply("b3", vec![node("sw1", 30, vec![uint("octets", 2, 30)])])?;
    let value = |t| -> TestResult<String> { Ok(value_of(&f.only_when(NODE, at(t, 0))?, "octets")) };
    assert_eq!(
        [value(29)?, value(30)?, value(50)?, value(0)?],
        ["1", "2", "1", "1"]
    );
    Ok(())
}

#[test]
fn observations_of_one_resource_apply_in_order_within_a_batch() -> TestResult {
    let f = Fixture::new()?;
    f.apply(
        "b1",
        vec![
            node("sw1", 100, vec![]),
            port("sw1", "e1", 100, vec![status("UP", 100)]),
            port("sw1", "e1", 100, vec![status("DOWN", 100)]),
            delete(port("sw1", "e1", 100, vec![])),
            port("sw1", "e1", 100, vec![uint("mtu", 9000, 100)]),
        ],
    )?;
    let child = f.only(PORT)?;
    assert_eq!(child.lifecycle(), v1::Lifecycle::Active);
    assert_eq!(value_of(&child, "mtu"), "9000");
    // What it had before the deletion did not come back with it.
    assert_eq!(value_of(&child, "status"), "PROPERTY_STATE_DELETED");
    Ok(())
}

#[test]
fn a_rejected_batch_leaves_nothing_behind() -> TestResult {
    let f = Fixture::new()?;
    let before = f.store.position();
    let good = || node("sw1", 100, vec![]);
    let bad_type = {
        let mut o = node("x", 100, vec![]);
        o.key.resource_type = "test.net/Unknown".into();
        o
    };
    let bad_kind = {
        let mut o = node("x", 100, vec![]);
        o.key.kind = "hostname".into();
        o
    };
    let orphan = {
        let mut o = port("sw1", "e1", 100, vec![]);
        o.parent = None;
        o
    };
    let old_schema = ResourceObservation {
        schema_version: "0".into(),
        ..good()
    };
    for (case, bad) in [
        ("type", bad_type),
        ("alias kind", bad_kind),
        ("no parent", orphan),
        ("schema version", old_schema),
        ("unknown parent", port("missing", "e1", 100, vec![])),
        ("property", node("x", 100, vec![uint("mtu", 1, 0)])),
        (
            "value type",
            node(
                "x",
                100,
                vec![property("octets", PropertyValue::Present(Value::Int(1)), 0)],
            ),
        ),
        ("enum", port("sw1", "e1", 100, vec![status("SIDEWAYS", 0)])),
        ("negative time", node("x", -1, vec![])),
        ("empty name", node("", 100, vec![])),
    ] {
        let result = f.store.apply(f.batch("k", vec![good(), bad]));
        assert!(rejected(result), "{case}");
        assert_eq!(f.store.position(), before, "{case}");
        assert!(f.list("")?.is_empty(), "{case}");
    }
    // The key was not consumed by the refusals.
    assert!(!f.apply("k", vec![good()])?.duplicate);
    Ok(())
}

#[test]
fn a_source_writes_only_as_itself_and_only_while_enabled() -> TestResult {
    let f = Fixture::new()?;
    let other = create_scope(&f.store, "", "other")?;
    let second = create_source(&f.store, "second", &other)?;
    f.apply("b1", vec![node("sw1", 100, vec![])])?;
    // The same alias value from another source is another resource, filed in
    // that source's own scope.
    f.store
        .apply(batch(&second, "b1", vec![node("sw1", 100, vec![])]))?;
    let nodes = f.list(NODE)?;
    assert_eq!(nodes.len(), 2);
    assert_eq!(nodes[0].scope_id, f.scope);
    assert_eq!(nodes[1].scope_id, other);

    let unknown = "kc_00000000000000000000000000";
    assert!(rejected(f.store.apply(batch(unknown, "b", vec![]))));
    assert!(rejected(f.store.apply(batch("src", "b", vec![]))));

    let upsert = |scope: &str, enabled: bool, key: &str| v1::UpsertSourceRequest {
        idempotency_key: key.into(),
        source: Some(v1::Source {
            name: "src".into(),
            connector: "test".into(),
            scope_id: scope.into(),
            enabled,
            ..Default::default()
        }),
        ..Default::default()
    };
    // Its resources are filed in the old scope and would be left behind.
    assert!(matches!(
        f.store
            .upsert_source(upsert(&other, true, "move"), &Cancel::default()),
        Err(StoreError::Precondition(_))
    ));
    f.store
        .upsert_source(upsert(&f.scope, false, "off"), &Cancel::default())?;
    assert!(rejected(f.store.apply(f.batch("b2", vec![]))));
    let status = f.store.source_status("src", &Cancel::default())?;
    assert_eq!(status.phase(), v1::source_status::Phase::Disabled);
    assert_eq!(status.resources_observed, 1);
    Ok(())
}

#[test]
fn a_late_correction_is_answered_by_both_time_dimensions() -> TestResult {
    let f = Fixture::new()?;
    f.apply(
        "b1",
        vec![
            node("sw1", 100, vec![]),
            port("sw1", "e1", 100, vec![status("UP", 100)]),
        ],
    )?;
    f.apply("b2", vec![port("sw1", "e1", 300, vec![status("UP", 300)])])?;
    let known_before = last_recorded(&f.store)?;
    f.apply(
        "b3",
        vec![port("sw1", "e1", 200, vec![status("DOWN", 200)])],
    )?;

    let when =
        |t, k| -> TestResult<String> { Ok(value_of(&f.only_when(PORT, at(t, k))?, "status")) };
    assert_eq!(when(250, 0)?, "DOWN", "as of 250 by present evidence");
    assert_eq!(when(250, known_before)?, "UP", "as of 250 as known then");
    assert_eq!(when(150, 0)?, "UP");
    assert_eq!(
        when(0, 0)?,
        "UP",
        "the correction did not change the present"
    );
    assert_eq!(f.only_when(PORT, at(0, known_before))?.revision, 1);
    assert_eq!(f.only(PORT)?.revision, 2);
    // Before the first evidence, and before the first record, there is none.
    assert!(f.list_when(PORT, at(99, 0))?.is_empty());
    assert!(f.list_when(PORT, at(0, 1))?.is_empty());

    let f = f.reopen()?;
    assert_eq!(
        value_of(&f.only_when(PORT, at(250, known_before))?, "status"),
        "UP"
    );
    Ok(())
}

#[test]
fn facets_and_states_stay_distinct() -> TestResult {
    let f = Fixture::new()?;
    let config = PropertyObservation {
        facet: Facet::ReportedConfig,
        ..uint("mtu", 9000, 100)
    };
    f.apply(
        "b1",
        vec![
            node(
                "sw1",
                100,
                vec![property("octets", PropertyValue::Unknown, 100)],
            ),
            port(
                "sw1",
                "e1",
                100,
                vec![uint("mtu", 1500, 100), config, status("UP", 100)],
            ),
        ],
    )?;
    f.apply(
        "b2",
        vec![
            node(
                "sw1",
                200,
                vec![property("octets", PropertyValue::Unsupported, 200)],
            ),
            port(
                "sw1",
                "e1",
                200,
                vec![property("status", PropertyValue::Deleted, 200)],
            ),
        ],
    )?;
    let child = f.only(PORT)?;
    let mtu: Vec<v1::Facet> = child
        .properties
        .iter()
        .filter(|p| p.name == "mtu")
        .map(v1::Property::facet)
        .collect();
    assert_eq!(mtu, [v1::Facet::ReportedConfig, v1::Facet::ObservedState]);
    assert_eq!(value_of(&child, "status"), "PROPERTY_STATE_DELETED");
    assert_eq!(
        value_of(&f.only(NODE)?, "octets"),
        "PROPERTY_STATE_UNSUPPORTED"
    );
    assert_eq!(
        value_of(&f.only_when(NODE, at(150, 0))?, "octets"),
        "PROPERTY_STATE_UNKNOWN"
    );
    Ok(())
}

#[test]
fn unsigned_64_bit_values_survive_storage_exactly() -> TestResult {
    let f = Fixture::new()?;
    for (n, value) in [(1 << 53) + 1, 1 << 63, u64::MAX, 0]
        .into_iter()
        .enumerate()
    {
        let time = 100 + i64::try_from(n)?;
        f.apply(
            &format!("b{n}"),
            vec![node("sw1", time, vec![uint("octets", value, time)])],
        )?;
        assert_eq!(value_of(&f.only(NODE)?, "octets"), value.to_string());
    }
    let f = f.reopen()?;
    assert_eq!(
        value_of(&f.only_when(NODE, at(102, 0))?, "octets"),
        "18446744073709551615"
    );
    Ok(())
}

#[test]
fn a_reused_alias_with_another_incarnation_inherits_nothing() -> TestResult {
    let f = Fixture::new()?;
    let generation = |incarnation: &str, time: i64, properties| {
        let mut o = node("sw1", time, properties);
        o.key.incarnation = incarnation.into();
        o
    };
    f.apply(
        "b1",
        vec![generation("serial-a", 100, vec![uint("octets", 5, 100)])],
    )?;
    let old = f.only(NODE)?;
    f.apply("b2", vec![generation("serial-b", 200, vec![])])?;

    let nodes = f.list(NODE)?;
    assert_eq!(nodes.len(), 2);
    let new = nodes.iter().find(|n| n.id != old.id).ok_or("no new node")?;
    assert!(new.properties.is_empty());
    assert_eq!(new.effective_from_ns, 200);
    let old_now = nodes.iter().find(|n| n.id == old.id).ok_or("no old node")?;
    assert_eq!(old_now.lifecycle(), v1::Lifecycle::Retired);

    // Evidence about the time before the change still reaches the old one.
    f.apply(
        "b3",
        vec![generation("serial-a", 150, vec![uint("octets", 6, 150)])],
    )?;
    assert_eq!(f.list(NODE)?.len(), 2);
    // At one effective time the value names one resource.
    for (time, owner) in [(150, &old.id), (250, &new.id)] {
        let options = v1::ReadOptions {
            include_aliases: true,
            ..at(time, 0)
        };
        let named: Vec<String> = f
            .list_when(NODE, options)?
            .into_iter()
            .filter(|n| !n.aliases.is_empty())
            .map(|n| n.id)
            .collect();
        assert_eq!(named, [owner.as_str()], "at {time}");
    }
    Ok(())
}

#[test]
fn further_aliases_name_the_same_resource_and_never_two() -> TestResult {
    let f = Fixture::new()?;
    let serial = |value: &str| AliasKey {
        kind: "serial".into(),
        ..node_key(value)
    };
    let mut first = node("sw1", 100, vec![]);
    first.other_aliases.push(serial("S1"));
    f.apply("b1", vec![first, node("sw2", 100, vec![])])?;
    // Known by serial, seen under a new name: the same resource, renamed.
    let mut renamed = node("sw1-new", 200, vec![]);
    renamed.other_aliases.push(serial("S1"));
    f.apply("b2", vec![renamed])?;
    let names: Vec<String> = f.list(NODE)?.into_iter().map(|n| n.name).collect();
    assert_eq!(names, ["sw1-new", "sw2"]);

    let mut conflicting = node("sw2", 300, vec![]);
    conflicting.other_aliases.push(serial("S1"));
    assert!(rejected(f.store.apply(f.batch("b3", vec![conflicting]))));
    Ok(())
}

#[test]
fn sibling_names_are_unique_among_active_resources() -> TestResult {
    let f = Fixture::new()?;
    let named = |key: &str, name: &str, time: i64| {
        let mut o = node(key, time, vec![]);
        o.change = ResourceChange::Upsert {
            name: name.into(),
            properties: vec![],
        };
        o
    };
    f.apply("b1", vec![named("a", "A", 100), named("b", "B", 100)])?;
    assert!(rejected(
        f.store.apply(f.batch("b2", vec![named("c", "A", 200)]))
    ));
    // The same from another source in the same scope.
    let second = create_source(&f.store, "second", &f.scope)?;
    let clash = batch(&second, "b1", vec![named("c", "A", 200)]);
    assert!(rejected(f.store.apply(clash)));
    // Two resources may exchange names in one commit.
    f.apply("b3", vec![named("a", "B", 300), named("b", "A", 300)])?;
    // A deleted resource gives its name up.
    f.apply(
        "b4",
        vec![delete(named("a", "", 400)), named("c", "B", 400)],
    )?;
    assert_eq!(f.list(NODE)?.len(), 3);
    Ok(())
}

#[test]
fn a_deletion_is_recorded_and_a_return_keeps_the_identity() -> TestResult {
    let f = Fixture::new()?;
    f.apply(
        "b1",
        vec![
            node("sw1", 100, vec![]),
            port(
                "sw1",
                "e1",
                100,
                vec![status("UP", 100), uint("mtu", 1500, 100)],
            ),
        ],
    )?;
    let id = f.only(PORT)?.id;
    f.apply("b2", vec![delete(port("sw1", "e1", 200, vec![]))])?;
    let deleted = f.only(PORT)?;
    assert_eq!(deleted.lifecycle(), v1::Lifecycle::Deleted);
    assert_eq!(
        f.only_when(PORT, at(150, 0))?.lifecycle(),
        v1::Lifecycle::Active
    );

    let request = ReadRequest {
        access: everything(&f.root),
        ..Default::default()
    };
    let active = f.store.list_resources(
        &request,
        &ResourceFilter {
            type_name: PORT.into(),
            ..Default::default()
        },
        &page(10),
        &Cancel::default(),
    )?;
    assert!(active.items.is_empty());
    assert_eq!(
        f.store
            .resolve_path(&request, &deleted.path, &Cancel::default())
            .err(),
        Some(StoreError::NotFound)
    );

    f.apply(
        "b3",
        vec![port("sw1", "e1", 300, vec![status("DOWN", 300)])],
    )?;
    let back = f.only(PORT)?;
    assert_eq!(back.id, id);
    assert_eq!(value_of(&back, "status"), "DOWN");
    assert_eq!(value_of(&back, "mtu"), "PROPERTY_STATE_DELETED");
    // Deleting something never seen records nothing.
    let position = f.store.position();
    f.apply("b4", vec![delete(port("sw1", "e9", 400, vec![]))])?;
    assert_eq!(f.store.position(), position);
    Ok(())
}

#[test]
fn a_scan_marker_retires_nothing() -> TestResult {
    let f = Fixture::new()?;
    f.apply(
        "b1",
        vec![node("sw1", 100, vec![]), node("sw2", 100, vec![])],
    )?;
    let mut scan = f.batch("b2", vec![node("sw1", 200, vec![])]);
    scan.scan = ScanMarker::SnapshotComplete {
        generation: 2,
        resource_types: vec![NODE.into()],
    };
    f.store.apply(scan)?;
    assert!(
        f.list(NODE)?
            .iter()
            .all(|n| n.lifecycle() == v1::Lifecycle::Active)
    );
    Ok(())
}

#[test]
fn a_source_clock_that_runs_ahead_does_not_hide_later_changes() -> TestResult {
    let f = Fixture::new()?;
    let tomorrow = i64::try_from(
        std::time::SystemTime::now()
            .duration_since(std::time::UNIX_EPOCH)?
            .as_nanos(),
    )? + 86_400_000_000_000;
    f.apply(
        "b1",
        vec![node("sw1", tomorrow, vec![uint("octets", 1, tomorrow)])],
    )?;
    // The clock was corrected; the next statement carries a smaller time.
    f.apply("b2", vec![node("sw1", 0, vec![])])?;
    let mut later = f.batch("b3", vec![node("sw1", 0, vec![uint("octets", 2, 0)])]);
    later.received_at_ns = tomorrow;
    f.store.apply(later)?;
    let resource = f.only(NODE)?;
    assert_eq!(value_of(&resource, "octets"), "2");
    let first = f.only_when(NODE, at(0, resource.properties[0].recorded_at_ns - 1))?;
    let provenance = first.properties[0].provenance.as_ref();
    assert_eq!(provenance.map(|p| p.source_time_ns), Some(tomorrow));
    assert!(first.properties[0].effective_from_ns < tomorrow);
    Ok(())
}

#[test]
fn parallel_edges_cycles_and_both_directions() -> TestResult {
    let f = Fixture::new()?;
    let mut b = f.batch("b1", vec![node("a", 100, vec![]), node("b", 100, vec![])]);
    b.relationships = vec![
        link(node_key("a"), node_key("b"), "1", 100),
        link(node_key("a"), node_key("b"), "2", 100),
        link(node_key("b"), node_key("a"), "1", 100),
        link(node_key("a"), node_key("a"), "self", 100),
    ];
    f.store.apply(b)?;
    let nodes = f.list(NODE)?;
    let (a, b) = (&nodes[0].id, &nodes[1].id);
    let all = || everything(&f.root);
    assert_eq!(edges(&f, all(), a, true, false)?.len(), 3);
    assert_eq!(edges(&f, all(), a, false, true)?.len(), 2);
    assert_eq!(edges(&f, all(), a, true, true)?.len(), 4);
    assert_eq!(edges(&f, all(), b, true, true)?.len(), 3);

    let mut change = f.batch("b2", vec![]);
    change.relationships = vec![
        RelationshipObservation {
            change: RelationshipChange::Delete,
            ..link(node_key("a"), node_key("b"), "1", 200)
        },
        RelationshipObservation {
            change: RelationshipChange::Upsert {
                properties: vec![uint("octets", u64::MAX, 200)],
            },
            ..link(node_key("a"), node_key("b"), "2", 200)
        },
    ];
    f.store.apply(change)?;
    let between = edges(&f, all(), b, false, true)?;
    assert_eq!(between.len(), 1);
    assert_eq!(between[0].revision, 2);
    assert_eq!(between[0].properties.len(), 1);

    let mut dangling = f.batch("b3", vec![]);
    dangling.relationships = vec![link(node_key("a"), node_key("zz"), "", 300)];
    assert!(rejected(f.store.apply(dangling)));
    Ok(())
}

#[test]
fn rule_4_a_relationship_needs_both_ends_visible() -> TestResult {
    let f = Fixture::new()?;
    let hidden = create_scope(&f.store, "", "hidden")?;
    let mut b = f.batch("b1", vec![node("a", 100, vec![]), node("b", 100, vec![])]);
    b.relationships = vec![link(node_key("a"), node_key("b"), "", 100)];
    f.store.apply(b)?;
    let nodes = f.list(NODE)?;
    let lab = || access(&[(&f.scope, Effect::Allow, false)]);
    assert_eq!(edges(&f, lab(), &nodes[0].id, true, true)?.len(), 1);

    // Move one end into another scope underneath the store, since phase 1
    // has no operation that does it.
    let db = rusqlite::Connection::open(f.dir.path().join(kadupul_graph_store::STORE_FILE))?;
    db.execute(
        "UPDATE resource SET scope_id = ?1 WHERE id = ?2",
        [&hidden, &nodes[1].id],
    )?;
    assert!(edges(&f, lab(), &nodes[0].id, true, true)?.is_empty());
    // Asking from the hidden end is like asking about nothing.
    assert!(edges(&f, lab(), &nodes[1].id, true, true)?.is_empty());
    assert_eq!(
        edges(&f, everything(&f.root), &nodes[1].id, true, true)?.len(),
        1
    );
    Ok(())
}

#[test]
fn access_is_applied_before_counting_and_paging() -> TestResult {
    let f = Fixture::new()?;
    let other = create_scope(&f.store, "", "other")?;
    let second = create_source(&f.store, "second", &other)?;
    for n in 0..5 {
        f.apply(&format!("a{n}"), vec![node(&format!("v{n}"), 100, vec![])])?;
        f.store.apply(batch(
            &second,
            &format!("b{n}"),
            vec![node(&format!("h{n}"), 100, vec![])],
        ))?;
    }
    let request = ReadRequest {
        access: access(&[(&f.scope, Effect::Allow, false)]),
        ..Default::default()
    };
    let mut page = page(2);
    let mut seen = Vec::new();
    let mut pages = 0;
    loop {
        let filter = ResourceFilter::default();
        let part = f
            .store
            .list_resources(&request, &filter, &page, &Cancel::default())?;
        seen.extend(part.items.into_iter().map(|r| r.name));
        pages += 1;
        match part.next {
            Some(next) => page.after = next,
            None => break,
        }
    }
    // The last page knows that only hidden resources follow it.
    assert_eq!(seen, ["v0", "v1", "v2", "v3", "v4"]);
    assert_eq!(pages, 3);

    // Hidden and absent are the same answer.
    let all = f.list(NODE)?;
    let hidden = all.iter().find(|r| r.name == "h0").ok_or("no h0")?;
    let absent = "kr_00000000000000000000000000";
    for id in [hidden.id.as_str(), absent] {
        let got = f.store.get_resource(&request, id, &Cancel::default());
        assert_eq!(got.err(), Some(StoreError::NotFound));
    }
    for path in ["other:nodes/h0", "other:nodes/none", "none:nodes/h0"] {
        let got = f.store.resolve_path(&request, path, &Cancel::default());
        assert_eq!(got.err(), Some(StoreError::NotFound), "{path}");
    }
    for scope in [other.as_str(), "ks_00000000000000000000000000"] {
        let got = f.store.get_scope(&request, scope, &Cancel::default());
        assert_eq!(got.err(), Some(StoreError::NotFound));
    }
    Ok(())
}

#[test]
fn the_many_scope_listing_returns_the_same_as_the_ranged_one() -> TestResult {
    let f = Fixture::new()?;
    for n in 0..70 {
        create_scope(&f.store, "", &format!("s{n}"))?;
    }
    f.apply(
        "b",
        (0..300)
            .map(|n| node(&format!("n{n}"), 100, vec![]))
            .collect(),
    )?;
    let list = |grants: &[(&str, Effect, bool)], type_name: &str| -> TestResult<Vec<String>> {
        let request = ReadRequest {
            access: access(grants),
            ..Default::default()
        };
        let filter = ResourceFilter {
            type_name: type_name.into(),
            ..Default::default()
        };
        let listed = f
            .store
            .list_resources(&request, &filter, &page(500), &Cancel::default())?;
        Ok(listed.items.into_iter().map(|r| r.id).collect())
    };
    let ranged = list(&[(&f.scope, Effect::Allow, true)], "")?;
    assert_eq!(ranged.len(), 300);
    assert_eq!(list(&[(&f.root, Effect::Allow, true)], "")?, ranged);
    assert_eq!(list(&[(&f.root, Effect::Allow, true)], NODE)?, ranged);
    assert!(list(&[(&f.root, Effect::Allow, true)], PORT)?.is_empty());
    Ok(())
}

#[test]
fn scopes_move_rename_and_keep_their_history() -> TestResult {
    let f = Fixture::new()?;
    let store = &f.store;
    let cancel = Cancel::default();
    let east = create_scope(store, "", "east")?;
    let site = create_scope(store, &east, "site")?;
    let west = create_scope(store, "", "west")?;
    let move_to = |scope: &str, parent: &str, revision, key: &str| {
        store.move_scope(
            v1::MoveScopeRequest {
                idempotency_key: key.into(),
                scope_id: scope.into(),
                new_parent_id: parent.into(),
                expected_revision: revision,
                ..Default::default()
            },
            &Cancel::default(),
        )
    };
    let only_east = ReadRequest {
        access: access(&[(&east, Effect::Allow, true)]),
        ..Default::default()
    };
    assert!(store.get_scope(&only_east, &site, &cancel).is_ok());
    let before = last_recorded(store)?;

    assert!(matches!(
        move_to(&east, &site, 1, "m1"),
        Err(StoreError::Precondition(_))
    ));
    assert!(matches!(
        move_to(&f.root, &site, 1, "m2"),
        Err(StoreError::Precondition(_))
    ));
    assert!(matches!(
        move_to(&site, &west, 7, "m3"),
        Err(StoreError::Conflict(_))
    ));
    let moved = move_to(&site, &west, 1, "m4")?;
    assert_eq!(
        moved.scope.as_ref().map(|s| s.path.as_str()),
        Some("west/site")
    );
    // A repeat returns the first answer although the revision has moved on.
    assert_eq!(move_to(&site, &west, 1, "m4")?, moved);
    assert!(matches!(
        move_to(&site, &east, 2, "m4"),
        Err(StoreError::AlreadyExists(_))
    ));

    // Access follows the present position, also for a historical read.
    for known in [0, before] {
        let request = ReadRequest {
            options: at(0, known),
            ..only_east.clone()
        };
        let got = store.get_scope(&request, &site, &cancel);
        assert_eq!(got.err(), Some(StoreError::NotFound));
    }
    let all_before = ReadRequest {
        access: everything(&f.root),
        options: at(0, before),
    };
    let then = store.get_scope(&all_before, &site, &cancel)?;
    assert_eq!(then.scope.map(|s| s.path), Some("east/site".into()));

    let renamed = store.rename_scope(
        v1::RenameScopeRequest {
            idempotency_key: "r1".into(),
            scope_id: site.clone(),
            new_name: "a/b".into(),
            expected_revision: 2,
            ..Default::default()
        },
        &cancel,
    )?;
    assert_eq!(
        renamed.scope.map(|s| (s.path, s.revision)),
        Some(("west/a%2Fb".into(), 3))
    );
    assert!(create_scope(store, &west, "a/b").is_err());

    // A parent the caller cannot see is not named.
    let only_site = ReadRequest {
        access: access(&[(&site, Effect::Allow, false)]),
        ..Default::default()
    };
    let roots = store.list_scopes(&only_site, "", &page(10), &cancel)?;
    assert_eq!(roots.items.len(), 1);
    assert_eq!(roots.items[0].parent_id, "");
    let children = store.list_scopes(&only_site, &west, &page(10), &cancel)?;
    assert!(children.items.is_empty());
    Ok(())
}

#[test]
fn administrative_changes_are_journaled_with_their_actor() -> TestResult {
    let f = Fixture::new()?;
    let change = f.store.create_scope(
        v1::CreateScopeRequest {
            actor: Some(v1::Actor {
                principal: "user:1".into(),
                request_id: "req-9".into(),
            }),
            idempotency_key: "k".into(),
            name: "audited".into(),
            ..Default::default()
        },
        &Cancel::default(),
    )?;
    let entry = f.store.changes_after(change.position - 1, 1)?;
    assert_eq!(entry[0].principal, "user:1");
    assert_eq!(entry[0].request_id, "req-9");
    Ok(())
}

#[test]
fn source_definitions_that_carry_a_credential_are_refused() -> TestResult {
    let f = Fixture::new()?;
    let valid = v1::Source {
        name: "gnmi-1".into(),
        connector: "gnmi".into(),
        scope_id: f.scope.clone(),
        endpoint: "192.0.2.1:9339".into(),
        credential_ref: "file:gnmi/sw1".into(),
        settings: [
            ("target", "sw1"),
            ("node_name", "sw1"),
            ("origin", "openconfig"),
        ]
        .map(|(k, v)| (k.into(), v.into()))
        .into(),
        ..Default::default()
    };
    let upsert = |source: &v1::Source, key: &str| {
        let request = v1::UpsertSourceRequest {
            idempotency_key: key.into(),
            source: Some(source.clone()),
            ..Default::default()
        };
        f.store.upsert_source(request, &Cancel::default())
    };
    let first = upsert(&valid, "k")?;
    // The settings map has no order; the repeat must still be recognised.
    for _ in 0..20 {
        assert_eq!(upsert(&valid.clone(), "k")?, first);
    }
    assert_eq!(upsert(&valid, "k2")?.source, first.source);

    let mut cases = Vec::new();
    for reference in [
        "file:/etc/passwd",
        "file:a/../b",
        "file:",
        "hunter2",
        "file:a//b",
    ] {
        cases.push(v1::Source {
            credential_ref: reference.into(),
            ..valid.clone()
        });
    }
    cases.push(v1::Source {
        endpoint: "user:pw@192.0.2.1:9339".into(),
        ..valid.clone()
    });
    cases.push(v1::Source {
        settings: [("Password".into(), "x".into())].into(),
        ..valid.clone()
    });
    for (n, case) in cases.iter().enumerate() {
        let got = upsert(case, &format!("bad{n}"));
        assert!(matches!(got, Err(StoreError::Invalid(_))), "case {n}");
    }
    Ok(())
}

#[test]
fn an_error_class_that_is_not_a_fixed_word_is_not_stored() -> TestResult {
    let f = Fixture::new()?;
    let degraded = |class: &str| SourcePhase::Degraded {
        error_class: class.into(),
    };
    let error = |f: &Fixture| -> TestResult<String> {
        Ok(f.store.source_status("src", &Cancel::default())?.last_error)
    };
    f.store.report(&f.source, degraded("tls"), 10);
    assert_eq!(error(&f)?, "tls");
    f.store
        .report(&f.source, degraded("connect 192.0.2.1 refused"), 20);
    assert_eq!(error(&f)?, "other");
    f.store.report(&f.source, SourcePhase::Live, 30);
    let status = f.store.source_status("src", &Cancel::default())?;
    assert_eq!(status.phase(), v1::source_status::Phase::Live);
    assert_eq!(
        (status.last_error.as_str(), status.last_success_ns),
        ("", 30)
    );
    Ok(())
}

#[test]
fn a_failed_commit_applies_nothing_and_can_be_retried() -> TestResult {
    let dir = tempfile::tempdir()?;
    let failing = Arc::new(AtomicBool::new(false));
    let flag = failing.clone();
    let options = StoreOptions {
        commit_hook: Some(Arc::new(move || {
            if flag.load(Ordering::Relaxed) {
                return Err(StoreError::Unavailable("injected".into()));
            }
            Ok(())
        })),
        ..StoreOptions::new(dir.path())
    };
    let store = Store::open(options, registry()?)?;
    let f = Fixture::with(dir, store)?;
    let position = f.store.position();
    let mut b = f.batch("b1", vec![node("sw1", 100, vec![])]);
    b.checkpoint = Some(vec![1]);

    failing.store(true, Ordering::Relaxed);
    let result = f.store.apply(b.clone());
    assert!(matches!(result, Err(SinkError::Unavailable { .. })));
    assert_eq!(f.store.position(), position);
    assert!(f.list(NODE)?.is_empty());
    assert_eq!(f.store.checkpoint(&f.source)?, None);

    failing.store(false, Ordering::Relaxed);
    assert!(!f.store.apply(b)?.duplicate);
    assert_eq!(f.store.checkpoint(&f.source)?, Some(vec![1]));
    Ok(())
}

#[test]
fn a_full_disk_is_unavailable_and_reads_go_on() -> TestResult {
    let dir = tempfile::tempdir()?;
    let options = StoreOptions {
        max_pages: Some(120),
        ..StoreOptions::new(dir.path())
    };
    let f = Fixture::with(dir, Store::open(options, registry()?)?)?;
    let mut applied = 0;
    let failure = loop {
        let nodes = (0..50)
            .map(|n| {
                node(
                    &format!("b{applied}-n{n}"),
                    100,
                    vec![uint("octets", 1, 100)],
                )
            })
            .collect();
        match f.store.apply(f.batch(&format!("b{applied}"), nodes)) {
            Ok(_) => applied += 1,
            Err(error) => break error,
        }
        assert!(applied < 1_000, "the size limit never took effect");
    };
    assert!(
        matches!(failure, SinkError::Unavailable { .. }),
        "{failure}"
    );
    assert!(applied > 0);
    let listed = f.store.status(&Cancel::default())?.resource_count;
    assert_eq!(listed, applied * 50);

    // With room again, the refused batch goes in.
    let f = f.reopen()?;
    let position = f.store.position();
    assert!(
        !f.apply(&format!("b{applied}"), vec![node("late", 100, vec![])])?
            .duplicate
    );
    assert_eq!(f.store.position(), position + 2);
    Ok(())
}

#[test]
fn a_cancelled_operation_stops() -> TestResult {
    let f = Fixture::new()?;
    let cancel = Cancel::default();
    cancel.cancel();
    let request = ReadRequest {
        access: everything(&f.root),
        ..Default::default()
    };
    let read = f.store.list_scopes(&request, "", &page(10), &cancel);
    assert_eq!(read.err(), Some(StoreError::Cancelled));
    let position = f.store.position();
    let write = f.store.create_scope(
        v1::CreateScopeRequest {
            idempotency_key: "k".into(),
            name: "never".into(),
            ..Default::default()
        },
        &cancel,
    );
    assert_eq!(write.err(), Some(StoreError::Cancelled));
    assert_eq!(f.store.position(), position);
    Ok(())
}

#[test]
fn a_store_that_cannot_be_interpreted_is_not_opened() -> TestResult {
    let f = Fixture::new()?;
    f.apply("b1", vec![node("sw1", 100, vec![])])?;
    let Fixture { dir, store, .. } = f;
    drop(store);
    let without_types = Arc::new(Registry::build(vec![])?);
    assert!(matches!(
        Store::open(StoreOptions::new(dir.path()), without_types),
        Err(StoreError::Precondition(_))
    ));

    let foreign = tempfile::tempdir()?;
    let file = foreign.path().join(kadupul_graph_store::STORE_FILE);
    rusqlite::Connection::open(&file)?.execute_batch("CREATE TABLE theirs(x)")?;
    assert!(matches!(
        Store::open(StoreOptions::new(foreign.path()), registry()?),
        Err(StoreError::Precondition(_))
    ));
    Ok(())
}

#[test]
fn a_resource_cannot_be_inside_one_of_another_scope() -> TestResult {
    let f = Fixture::new()?;
    let other = create_scope(&f.store, "", "other")?;
    let second = create_source(&f.store, "second", &other)?;
    f.apply("b1", vec![node("sw1", 100, vec![])])?;
    let position = f.store.position();
    let child = || port("sw1", "p1", 100, vec![]);
    assert!(rejected(f.store.apply(batch(&second, "b1", vec![child()]))));
    assert_eq!(f.store.position(), position);

    // With a container of its own, the same observation is filed beside it.
    let both = vec![node("sw1", 100, vec![]), child()];
    f.store.apply(batch(&second, "b2", both))?;
    let inside = f.only(PORT)?;
    let parents = f.list(NODE)?;
    let parent = parents.iter().find(|n| n.id == inside.parent_id);
    assert_eq!(parent.map(|n| &n.scope_id), Some(&other));
    assert_eq!(inside.scope_id, other);

    // The source can no longer take its resources to another scope.
    let moved = v1::UpsertSourceRequest {
        idempotency_key: "move".into(),
        source: Some(v1::Source {
            name: "second".into(),
            connector: "test".into(),
            scope_id: f.scope.clone(),
            enabled: true,
            ..Default::default()
        }),
        ..Default::default()
    };
    let refused = f.store.upsert_source(moved, &Cancel::default());
    assert!(matches!(refused, Err(StoreError::Precondition(_))));
    Ok(())
}

#[test]
fn a_hidden_ancestor_scope_is_given_by_its_identifier() -> TestResult {
    let dir = tempfile::tempdir()?;
    let store = open(dir.path())?;
    let cancel = Cancel::default();
    let root = store.status(&cancel)?.root_scope_id;
    let region = create_scope(&store, "", "hidden-region")?;
    let site = create_scope(&store, &region, "hidden-site")?;
    let lab = create_scope(&store, &site, "lab")?;
    let denied = create_scope(&store, &site, "denied")?;
    for (name, scope) in [("s1", &lab), ("s2", &denied)] {
        let source = create_source(&store, name, scope)?;
        store.apply(batch(&source, "b1", vec![node("sw1", 100, vec![])]))?;
    }
    let by_id = format!("{region}/{site}/lab");
    let by_name = "hidden-region/hidden-site/lab";
    let reader = |grants: &[(&str, Effect, bool)]| ReadRequest {
        access: access(grants),
        options: v1::ReadOptions {
            include_aliases: true,
            ..Default::default()
        },
    };
    // Every read that shows a path, with what it shows and the whole answers.
    let read = |request: &ReadRequest, scope_path: &str| -> TestResult<String> {
        let (filter, page) = (ResourceFilter::default(), page(10));
        let listed = store.list_resources(request, &filter, &page, &cancel)?;
        let resource = listed.items.iter().find(|r| r.scope_id == lab);
        let resource = resource.ok_or("not listed")?;
        let path = format!("{scope_path}:nodes/sw1");
        assert_eq!(resource.path, path);
        let got = store.get_resource(request, &resource.id, &cancel)?;
        assert_eq!(got.resource.as_ref(), Some(resource));
        let resolved = store.resolve_path(request, &path, &cancel)?;
        assert_eq!(resolved.resource.as_ref(), Some(resource));
        // An identifier is accepted for every scope, visible or not.
        let ids = format!("{region}/{site}/{lab}:nodes/sw1");
        let ids = store.resolve_path(request, &ids, &cancel)?;
        assert_eq!(ids.resource.as_ref(), Some(resource));
        let scope = store.get_scope(request, &lab, &cancel)?;
        assert_eq!(
            scope.scope.as_ref().map(|s| s.path.as_str()),
            Some(scope_path)
        );
        let top = store.list_scopes(request, "", &page, &cancel)?;
        let below = store.list_scopes(request, &site, &page, &cancel)?;
        Ok(format!(
            "{listed:?}{got:?}{resolved:?}{ids:?}{scope:?}{top:?}{below:?}"
        ))
    };

    for grants in [
        vec![(lab.as_str(), Effect::Allow, true)],
        // Hidden by a deny instead of by the lack of a grant.
        vec![
            (root.as_str(), Effect::Allow, true),
            (region.as_str(), Effect::Deny, false),
            (site.as_str(), Effect::Deny, false),
        ],
    ] {
        let answers = read(&reader(&grants), &by_id)?;
        assert!(!answers.contains("hidden-"), "{answers}");
    }
    read(&reader(&[(&root, Effect::Allow, true)]), by_name)?;
    // A deny on a sibling changes nothing here.
    let sibling = reader(&[(&root, Effect::Allow, true), (&denied, Effect::Deny, true)]);
    read(&sibling, by_name)?;

    // Where both are visible, one path may use a name and an identifier.
    let mixed = format!("{region}/hidden-site/lab:nodes/sw1");
    assert!(store.resolve_path(&sibling, &mixed, &cancel).is_ok());

    // Neither form of a path reaches what the caller cannot see.
    for request in [&sibling, &reader(&[(&lab, Effect::Allow, true)])] {
        for path in [
            "hidden-region/hidden-site/denied:nodes/sw1".to_owned(),
            format!("{region}/{site}/{denied}:nodes/sw1"),
            format!("{site}/{region}/lab:nodes/sw1"),
            "ks_00000000000000000000000000:nodes/sw1".to_owned(),
        ] {
            let got = store.resolve_path(request, &path, &cancel);
            assert_eq!(got.err(), Some(StoreError::NotFound), "{path}");
        }
    }
    Ok(())
}

#[test]
fn a_scope_name_cannot_look_like_an_identifier() -> TestResult {
    let f = Fixture::new()?;
    let body = "01mb861sc7e4rssq96bcj4zf8m";
    for name in [
        f.scope.clone(),
        format!("ks_{body}"),
        format!("KS_{}", body.to_uppercase()),
    ] {
        let create = v1::CreateScopeRequest {
            idempotency_key: format!("c-{name}"),
            name: name.clone(),
            ..Default::default()
        };
        let got = f.store.create_scope(create, &Cancel::default());
        assert!(matches!(got, Err(StoreError::Invalid(_))), "{name}");
        let rename = v1::RenameScopeRequest {
            idempotency_key: format!("r-{name}"),
            scope_id: f.scope.clone(),
            new_name: name.clone(),
            expected_revision: 1,
            ..Default::default()
        };
        let got = f.store.rename_scope(rename, &Cancel::default());
        assert!(matches!(got, Err(StoreError::Invalid(_))), "{name}");
    }
    for name in ["ks_lab", &format!("kr_{body}"), &format!("ks_{body}x")] {
        create_scope(&f.store, "", name)?;
    }
    Ok(())
}

#[test]
fn commits_are_flushed_unless_the_benchmark_asks_otherwise() -> TestResult {
    let dir = tempfile::tempdir()?;
    let real = open(dir.path())?.durability()?;
    assert_eq!(real.journal_mode, "wal");
    assert_eq!(real.synchronous, "FULL");
    assert!(real.fullfsync && real.checkpoint_fullfsync);

    let options = StoreOptions {
        unsafe_no_sync: true,
        ..StoreOptions::new(dir.path())
    };
    let control = Store::open(options, registry()?)?.durability()?;
    assert_eq!(control.synchronous, "OFF");
    Ok(())
}
