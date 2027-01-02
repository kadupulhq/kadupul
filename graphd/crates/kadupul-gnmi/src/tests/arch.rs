// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The connector against the real store, from the phase 1 architecture
//! review's reproduction tests.
#![allow(clippy::print_stdout)]

use std::sync::Arc;

use kadupul_gnmi_proto::gnmi;
use kadupul_graph_core::access::{Access, Effect, Grant};
use kadupul_graph_core::observation::{ObservationSink, SourceStatusSink};
use kadupul_graph_core::registry::Registry;
use kadupul_graph_proto::v1;
use kadupul_graph_store::{Cancel, Page, ReadRequest, ResourceFilter, Store, StoreOptions};
use tokio_util::sync::CancellationToken;

use super::support::*;
use crate::connector::Source;

struct World {
    store: Store,
    root: String,
    source: String,
    _dir: tempfile::TempDir,
}

fn world() -> World {
    let dir = tempfile::tempdir().unwrap();
    let manifests = [
        include_str!("../../../../providers/ietf.network.json"),
        include_str!("../../../../providers/openconfig.interfaces.json"),
    ];
    let registry = Registry::build(
        manifests
            .iter()
            .map(|m| Registry::parse_manifest(m).unwrap())
            .collect(),
    )
    .unwrap();
    let store = Store::open(StoreOptions::new(dir.path()), Arc::new(registry)).unwrap();
    let root = store.status(&Cancel::default()).unwrap().root_scope_id;
    let source = store
        .upsert_source(
            v1::UpsertSourceRequest {
                idempotency_key: "s".into(),
                source: Some(v1::Source {
                    name: "sw".into(),
                    connector: "gnmi".into(),
                    scope_id: root.clone(),
                    enabled: true,
                    ..Default::default()
                }),
                ..Default::default()
            },
            &Cancel::default(),
        )
        .unwrap()
        .source
        .unwrap()
        .id;
    World {
        store,
        root,
        source,
        _dir: dir,
    }
}

impl World {
    fn all(&self) -> Vec<v1::Resource> {
        let access = Access::new([Grant {
            scope_id: self.root.clone(),
            effect: Effect::Allow,
            inherit: true,
        }]);
        self.store
            .list_resources(
                &ReadRequest {
                    access,
                    options: v1::ReadOptions::default(),
                },
                &ResourceFilter {
                    include_inactive: true,
                    ..Default::default()
                },
                &Page {
                    after: String::new(),
                    size: 100,
                    max_bytes: 1 << 22,
                },
                &Cancel::default(),
            )
            .unwrap()
            .items
    }
    fn named(&self, name: &str) -> Option<v1::Resource> {
        self.all().into_iter().find(|r| r.name == name)
    }
    fn prop(&self, name: &str, p: &str) -> String {
        self.named(name)
            .and_then(|r| r.properties.into_iter().find(|x| x.name == p))
            .map_or("absent".into(), |x| {
                x.value
                    .map_or(x.state.to_string(), |v| format!("{:?}", v.kind.unwrap()))
            })
    }
    fn phase(&self) -> (String, String) {
        let s = self
            .store
            .source_status(&self.source, &Cancel::default())
            .unwrap();
        (s.phase().as_str_name().to_owned(), s.last_error)
    }
    /// Runs the connector over scripted connections until `done`.
    async fn run(&self, node_name: &str, connections: Vec<Vec<Step>>, done: impl FnMut() -> bool) {
        let ca = ca();
        let server = serve(Some(ca.leaf(false)), None, connections).await;
        let dir = directory(&ca.pem, "");
        let mut config = config(server.port, dir.path().to_owned());
        config.source_id.clone_from(&self.source);
        config.node_name = node_name.to_owned();
        let shutdown = CancellationToken::new();
        let source = Source {
            config,
            sink: Arc::new(self.store.clone()) as Arc<dyn ObservationSink>,
            status: Arc::new(self.store.clone()) as Arc<dyn SourceStatusSink>,
            limits: limits(),
        };
        let token = shutdown.clone();
        let task = tokio::spawn(async move { source.run(token).await });
        until("the script to be applied", done).await;
        tokio::time::sleep(std::time::Duration::from_millis(300)).await;
        shutdown.cancel();
        task.await.unwrap();
    }
}

fn removal(at: i64, paths: Vec<gnmi::Path>) -> Step {
    send(gnmi::Notification {
        delete: paths,
        ..update(at, vec![])
    })
}

const ACTIVE: i32 = v1::Lifecycle::Active as i32;
const DELETED: i32 = v1::Lifecycle::Deleted as i32;

async fn delete_case(w: &World, tail: Vec<Step>) -> i32 {
    let mut steps = vec![
        send(update(100, vec![oper("eth0", "UP"), oper("eth1", "UP")])),
        sync(),
    ];
    steps.extend(tail);
    // A marker that shows everything before it was applied.
    steps.push(send(update(900, vec![oper("eth1", "DOWN")])));
    w.run("Leaf One", vec![steps], || {
        w.prop("eth1", "oper-status").contains("DOWN")
    })
    .await;
    w.named("eth0").unwrap().lifecycle
}

#[tokio::test(flavor = "multi_thread")]
async fn d0_control_entry_delete_is_a_tombstone() {
    let got = delete_case(&world(), vec![removal(200, vec![interface("eth0", &[])])]).await;
    println!("D0 lifecycle={got}");
    assert_eq!(got, DELETED);
}

#[tokio::test(flavor = "multi_thread")]
async fn d1_leaf_delete_after_entry_delete_keeps_the_tombstone() {
    let got = delete_case(
        &world(),
        vec![
            removal(200, vec![interface("eth0", &[])]),
            removal(200, vec![interface("eth0", &["state", "oper-status"])]),
        ],
    )
    .await;
    println!("D1 lifecycle={got} (ACTIVE={ACTIVE} DELETED={DELETED})");
    assert_eq!(got, DELETED);
}

#[tokio::test(flavor = "multi_thread")]
async fn d2_leaf_delete_of_something_never_seen_creates_nothing() {
    let w = world();
    let steps = vec![
        send(update(100, vec![oper("eth1", "UP")])),
        sync(),
        removal(200, vec![interface("ghost", &["state", "mtu"])]),
        send(update(900, vec![oper("eth1", "DOWN")])),
    ];
    w.run("Leaf One", vec![steps], || {
        w.prop("eth1", "oper-status").contains("DOWN")
    })
    .await;
    println!("D2 ghost={:?}", w.named("ghost").map(|r| r.lifecycle));
    assert!(w.named("ghost").is_none());
}

fn with_loopback(text: &str) -> Vec<Step> {
    vec![
        send(update(100, vec![oper("eth0", "UP")])),
        send(update(
            100,
            vec![json(
                interface("eth1", &["state"]),
                &format!("{{\"oper-status\":\"UP\",\"loopback-mode\":{text}}}"),
            )],
        )),
        sync(),
    ]
}

#[tokio::test(flavor = "multi_thread")]
async fn l0_control_enumerated_loopback() {
    let w = world();
    w.run("Leaf One", vec![with_loopback("\"NONE\"")], || {
        w.phase().0 != "PHASE_CONNECTING" && w.phase().0 != "PHASE_SYNCHRONIZING"
    })
    .await;
    println!("L0 phase={:?} resources={}", w.phase(), w.all().len());
    assert_eq!(w.all().len(), 3);
}

#[tokio::test(flavor = "multi_thread")]
async fn l1_boolean_loopback_of_openconfig_interfaces_before_3_0_1() {
    let w = world();
    w.run("Leaf One", vec![with_loopback("false")], || {
        w.phase().0 != "PHASE_CONNECTING" && w.phase().0 != "PHASE_SYNCHRONIZING"
    })
    .await;
    println!("L1 phase={:?} resources={}", w.phase(), w.all().len());
    assert_eq!(w.all().len(), 3, "the whole device is missing");
}

#[tokio::test(flavor = "multi_thread")]
async fn r1_a_refused_resync_is_not_reported_live() {
    let w = world();
    let first = vec![
        send(update(100, vec![oper("eth0", "UP"), oper("eth1", "UP")])),
        sync(),
        Step::End,
    ];
    // eth0 went down meanwhile; one value of eth1 is refused.
    let second = vec![
        send(update(300, vec![oper("eth0", "DOWN")])),
        send(update(300, vec![oper("eth1", "NOT_IN_THE_ENUMERATION")])),
        sync(),
        send(update(
            400,
            vec![value(
                interface("eth1", &["state", "mtu"]),
                gnmi::typed_value::Value::UintVal(1400),
            )],
        )),
    ];
    w.run("Leaf One", vec![first, second], || {
        w.prop("eth1", "mtu").contains("1400")
    })
    .await;
    let (phase, error) = w.phase();
    println!(
        "R1 phase={phase} error={error:?} eth0 oper-status={} (device says DOWN)",
        w.prop("eth0", "oper-status")
    );
    assert!(phase != "PHASE_LIVE" || w.prop("eth0", "oper-status").contains("DOWN"));
}

async fn rename(second: Vec<i64>) -> String {
    let w = world();
    let snapshot = |order: &[i64]| {
        let mut steps: Vec<Step> = order
            .iter()
            .map(|t| send(update(*t, vec![oper(&format!("eth{t}"), "UP")])))
            .collect();
        steps.push(sync());
        steps
    };
    w.run("Leaf One", vec![snapshot(&[100, 50])], || {
        w.phase().0 == "PHASE_LIVE"
    })
    .await;
    let p = w.phase();
    println!("   after first run {p:?}");
    let sync_time = || {
        w.store
            .source_status(&w.source, &Cancel::default())
            .unwrap()
            .last_full_sync_ns
    };
    let before = sync_time();
    w.run("Leaf Two", vec![snapshot(&second)], || sync_time() > before)
        .await;
    let node = w
        .all()
        .into_iter()
        .find(|r| r.r#type == "ietf.network/Node")
        .unwrap();
    println!(
        "   node {} effective_from={}",
        node.name, node.effective_from_ns
    );
    node.name
}

#[tokio::test(flavor = "multi_thread")]
async fn n0_control_node_rename_same_notification_order() {
    assert_eq!(rename(vec![100, 50]).await, "Leaf Two");
}

#[tokio::test(flavor = "multi_thread")]
async fn n1_node_rename_with_another_notification_order() {
    assert_eq!(rename(vec![50, 100]).await, "Leaf Two");
}

#[tokio::test(flavor = "multi_thread")]
async fn d3_container_delete_neither_creates_nor_revives() {
    let w = world();
    let got = delete_case(
        &w,
        vec![
            removal(200, vec![interface("eth0", &[])]),
            removal(300, vec![interface("eth0", &["state"])]),
            removal(300, vec![interface("ghost", &["config"])]),
        ],
    )
    .await;
    assert_eq!(got, DELETED);
    assert!(w.named("ghost").is_none());
}

#[tokio::test(flavor = "multi_thread")]
async fn d4_an_update_still_recreates_a_deleted_interface() {
    let got = delete_case(
        &world(),
        vec![
            removal(200, vec![interface("eth0", &[])]),
            send(update(300, vec![oper("eth0", "UP")])),
        ],
    )
    .await;
    assert_eq!(got, ACTIVE);
}

#[tokio::test(flavor = "multi_thread")]
async fn l2_one_unknown_enumeration_value_keeps_the_device() {
    let w = world();
    let steps = vec![
        send(update(100, vec![oper("eth0", "UP")])),
        send(update(100, vec![oper("eth1", "NOT_IN_THE_ENUMERATION")])),
        sync(),
    ];
    w.run("Leaf One", vec![steps], || w.phase().0 == "PHASE_LIVE")
        .await;
    assert_eq!(w.all().len(), 3);
}

fn state_of(w: &World, name: &str, property: &str) -> (i32, bool) {
    let resource = w.named(name).unwrap();
    let found = resource
        .properties
        .into_iter()
        .find(|p| p.name == property)
        .unwrap();
    (found.state, found.value.is_some())
}

async fn one_bad_value(property: &str, json_text: &str) {
    let w = world();
    let bad = format!("{{\"oper-status\":\"UP\",\"{property}\":{json_text}}}");
    let steps = vec![
        send(update(100, vec![oper("eth0", "UP")])),
        send(update(100, vec![json(interface("eth1", &["state"]), &bad)])),
        sync(),
    ];
    w.run("Leaf One", vec![steps], || w.phase().0 == "PHASE_LIVE")
        .await;
    assert_eq!(w.all().len(), 3);
    let unmodeled = v1::PropertyState::Unmodeled as i32;
    assert_eq!(state_of(&w, "eth1", property), (unmodeled, false));
}

#[tokio::test(flavor = "multi_thread")]
async fn a1_a_number_above_the_registered_maximum_is_unmodeled() {
    one_bad_value("mtu", "65536").await;
}

#[tokio::test(flavor = "multi_thread")]
async fn b1_a_value_over_the_size_limit_is_unmodeled() {
    one_bad_value("description", &format!("\"{}\"", "x".repeat(70_000))).await;
}

// contracts.md, "Collection: gNMI": "When the property is known and its value
// cannot be decoded, the connector reports the property as `UNMODELED`."
#[tokio::test(flavor = "multi_thread")]
async fn c1_an_undecodable_leaf_value_reads_unmodeled() {
    let w = world();
    let steps = vec![
        send(update(100, vec![oper("eth0", "UP")])),
        send(update(
            100,
            vec![json(interface("eth0", &["state", "mtu"]), "{not json")],
        )),
        sync(),
    ];
    w.run("Leaf One", vec![steps], || w.phase().0 == "PHASE_LIVE")
        .await;
    let unmodeled = v1::PropertyState::Unmodeled as i32;
    assert_eq!(state_of(&w, "eth0", "mtu"), (unmodeled, false));
}

// "The source can be `LIVE` with that refusal shown; the refusal stays until a
// complete snapshot has none."
#[tokio::test(flavor = "multi_thread")]
async fn c2_a_long_key_leaves_the_rest_streaming_and_the_refusal_shown() {
    let w = world();
    let long = "k".repeat(1_020);
    let steps = vec![
        send(update(100, vec![oper(&long, "UP"), oper("eth0", "UP")])),
        sync(),
        send(update(200, vec![oper("eth0", "DOWN")])),
    ];
    w.run("Leaf One", vec![steps], || {
        w.prop("eth0", "oper-status").contains("DOWN")
    })
    .await;
    assert!(w.store.flush_status());
    let status = w
        .store
        .source_status(&w.source, &Cancel::default())
        .unwrap();
    assert_eq!(status.phase().as_str_name(), "PHASE_LIVE");
    assert_eq!(status.last_refusal, crate::project::LONG_KEY);
    assert_eq!(w.all().len(), 2);
}
