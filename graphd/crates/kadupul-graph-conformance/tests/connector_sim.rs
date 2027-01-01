// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The gNMI connector against the simulator, over TLS.
//!
//! Expectations come from the scenario, `docs/graph/contracts.md`
//! ("Collection: gNMI"), the documentation of `observation.rs` and the leaf
//! types of `openconfig-interfaces`, never from the connector's code.

// Test code: a failed setup step should panic with its message.
#![allow(clippy::unwrap_used, clippy::expect_used, clippy::panic)]

use std::collections::{BTreeMap, BTreeSet};
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use kadupul_gnmi::{Backoff, GnmiSourceConfig, run_source};
use kadupul_gnmi_sim::{Options, Running, scenario::Scenario, service, start};
use kadupul_graph_core::observation::{
    AliasKey, Applied, Authority, ObservationBatch, ObservationSink, PropertyValue, ResourceChange,
    ResourceObservation, ScanMarker, SinkError, SourcePhase, SourceStatusSink,
};
use kadupul_graph_core::value::{Facet, Value};
use serde_json::{Value as Json, json};
use tokio::io::{AsyncBufReadExt as _, AsyncWriteExt as _, BufReader};
use tokio::net::UnixStream;
use tokio_util::sync::CancellationToken;

const PHASE1: &str = include_str!("../../../../tests/graph/scenarios/phase1.json");
const SOURCE: &str = "kc_06bq2v9d5xj0r8t1m4c7a9w3ke";
const TARGET: &str = "sw1-target";
const NODE_NAME: &str = "sw1";
const NODE_TYPE: &str = "ietf.network/Node";
const INTERFACE_TYPE: &str = "openconfig.interfaces/Interface";
/// Above 2^63, so that a signed integer anywhere on the way would show.
const LAST_CHANGE: u64 = 18_000_000_000_000_000_001;

// ---------------------------------------------------------------- recording

#[derive(Default)]
struct Recorded {
    batches: Vec<ObservationBatch>,
    keys: BTreeMap<String, u64>,
    checkpoint: Option<Vec<u8>>,
    phases: Vec<SourcePhase>,
}

#[derive(Default)]
struct Recorder(Mutex<Recorded>);

impl ObservationSink for Recorder {
    fn apply(&self, batch: ObservationBatch) -> Result<Applied, SinkError> {
        let mut recorded = self.0.lock().expect("recorder lock");
        let next = recorded.keys.len() as u64 + 1;
        let duplicate = recorded.keys.contains_key(&batch.idempotency_key);
        let position = *recorded
            .keys
            .entry(batch.idempotency_key.clone())
            .or_insert(next);
        if !duplicate && batch.checkpoint.is_some() {
            recorded.checkpoint.clone_from(&batch.checkpoint);
        }
        recorded.batches.push(batch);
        Ok(Applied {
            position,
            duplicate,
            unmodeled: 0,
        })
    }

    fn checkpoint(&self, _source_id: &str) -> Result<Option<Vec<u8>>, SinkError> {
        Ok(self.0.lock().expect("recorder lock").checkpoint.clone())
    }
}

impl SourceStatusSink for Recorder {
    fn report(&self, source_id: &str, phase: SourcePhase, _at_ns: i64) {
        assert_eq!(source_id, SOURCE);
        self.0.lock().expect("recorder lock").phases.push(phase);
    }
}

impl Recorder {
    fn batches(&self) -> Vec<ObservationBatch> {
        self.0.lock().expect("recorder lock").batches.clone()
    }

    fn phases(&self) -> Vec<SourcePhase> {
        self.0.lock().expect("recorder lock").phases.clone()
    }

    /// (generation, index of the batch) of every completed snapshot.
    fn completed(&self) -> Vec<(u64, usize)> {
        self.batches()
            .iter()
            .enumerate()
            .filter_map(|(index, batch)| match batch.scan {
                ScanMarker::SnapshotComplete { generation, .. } => Some((generation, index)),
                _ => None,
            })
            .collect()
    }

    fn deletes(&self) -> Vec<AliasKey> {
        self.batches()
            .iter()
            .flat_map(|b| &b.resources)
            .filter(|r| r.change == ResourceChange::Delete)
            .map(|r| r.key.clone())
            .collect()
    }
}

// ------------------------------------------------------------------ harness

async fn wait_for<T>(what: &str, mut probe: impl FnMut() -> Option<T>) -> T {
    let deadline = tokio::time::Instant::now() + Duration::from_secs(20);
    loop {
        if let Some(found) = probe() {
            return found;
        }
        assert!(
            tokio::time::Instant::now() < deadline,
            "timed out waiting for {what}"
        );
        tokio::time::sleep(Duration::from_millis(10)).await;
    }
}

#[derive(Clone, Copy, PartialEq)]
enum Trust {
    Server,
    /// A CA that signed nothing the server presents.
    Other,
}

struct Rig {
    sim: Running,
    scenario: Json,
    recorder: Arc<Recorder>,
    shutdown: CancellationToken,
    source: tokio::task::JoinHandle<()>,
    // Last, so that it outlives the users of the files in it.
    _directory: tempfile::TempDir,
}

/// The phase 1 scenario, with a uint64 leaf above 2^63 on the first interface.
fn scenario(emission: &str) -> Json {
    let mut scenario: Json = serde_json::from_str(PHASE1).expect("scenario JSON");
    scenario["emission"] = json!(emission);
    scenario["interfaces"][0]["state"]["last-change"] = json!(LAST_CHANGE.to_string());
    scenario
}

fn secret_file(path: &Path, text: &str) {
    use std::os::unix::fs::OpenOptionsExt as _;
    let mut file = std::fs::OpenOptions::new()
        .write(true)
        .create_new(true)
        .mode(0o600)
        .open(path)
        .expect("create secret file");
    std::io::Write::write_all(&mut file, text.as_bytes()).expect("write secret file");
}

impl Rig {
    async fn start(scenario: Json, trust: Trust) -> Self {
        use std::os::unix::fs::DirBuilderExt as _;
        // Under /tmp: Unix socket paths are limited to about 100 bytes.
        let directory = tempfile::Builder::new()
            .prefix("kg-conn-")
            .tempdir_in("/tmp")
            .expect("temporary directory");
        let state_dir = directory.path().join("sim");
        let credentials_dir: PathBuf = directory.path().join("credentials");
        // The connector refuses files that group or others can access.
        std::fs::DirBuilder::new()
            .mode(0o700)
            .create(&credentials_dir)
            .expect("credentials directory");
        // Not a fixed value, so that no secret is written into the source.
        let password = format!(
            "pw-{}-{}",
            std::process::id(),
            directory.path().display().to_string().len()
        );
        let sim = start(Options {
            scenario: Scenario::parse(&scenario.to_string()).expect("scenario"),
            state_dir: state_dir.clone(),
            credentials: service::Credentials {
                username: "collector".to_owned(),
                password: password.clone(),
            },
            listen: "127.0.0.1:0".parse().expect("address"),
            control: directory.path().join("control.sock"),
            extra_sans: Vec::new(),
        })
        .await
        .expect("simulator starts");

        let ca = match trust {
            Trust::Server => "ca.pem",
            Trust::Other => "other-ca.pem",
        };
        secret_file(
            &credentials_dir.join("ca.pem"),
            &std::fs::read_to_string(state_dir.join(ca)).expect("read CA"),
        );
        secret_file(
            &credentials_dir.join("sw1.toml"),
            &format!("username = \"collector\"\npassword = \"{password}\"\nca_file = \"ca.pem\"\n"),
        );

        let config = GnmiSourceConfig {
            source_id: SOURCE.to_owned(),
            endpoint: sim.address.to_string(),
            target: TARGET.to_owned(),
            origin: String::new(),
            node_name: NODE_NAME.to_owned(),
            credential_ref: "file:sw1.toml".to_owned(),
            credentials_dir,
            backoff: Backoff {
                initial: Duration::from_millis(50),
                max: Duration::from_millis(200),
            },
        };
        let recorder = Arc::new(Recorder::default());
        let shutdown = CancellationToken::new();
        let source = tokio::spawn(run_source(
            config,
            Arc::clone(&recorder) as Arc<dyn ObservationSink>,
            Arc::clone(&recorder) as Arc<dyn SourceStatusSink>,
            shutdown.clone(),
        ));
        Self {
            sim,
            scenario,
            recorder,
            shutdown,
            source,
            _directory: directory,
        }
    }

    async fn synchronized(scenario: Json) -> Self {
        let rig = Self::start(scenario, Trust::Server).await;
        rig.snapshots(1).await;
        rig.live().await;
        rig
    }

    async fn snapshots(&self, count: usize) {
        wait_for("a completed snapshot", || {
            (self.recorder.completed().len() >= count).then_some(())
        })
        .await;
    }

    async fn live(&self) {
        wait_for("the source to be live", || {
            (self.recorder.phases().last() == Some(&SourcePhase::Live)).then_some(())
        })
        .await;
    }

    /// One command on the control socket. Returns the simulator's clock.
    async fn control(&self, command: Json) -> i64 {
        let stream = UnixStream::connect(&self.sim.control)
            .await
            .expect("control socket");
        let (read, mut write) = stream.into_split();
        write
            .write_all(format!("{command}\n").as_bytes())
            .await
            .expect("send command");
        let line = BufReader::new(read)
            .lines()
            .next_line()
            .await
            .expect("read reply")
            .expect("a reply");
        let reply: Json = serde_json::from_str(&line).expect("JSON reply");
        assert_eq!(reply["ok"], json!(true), "command refused: {reply}");
        reply["time_ns"]
            .as_str()
            .and_then(|t| t.parse().ok())
            .expect("time_ns")
    }

    async fn stop(self) {
        self.shutdown.cancel();
        tokio::time::timeout(Duration::from_secs(10), self.source)
            .await
            .expect("the source stops when cancelled")
            .expect("the source task does not panic");
        self.sim.stop();
    }
}

// ------------------------------------------------------------- expectations

/// (resource name, property, facet, value).
type Fact = (String, String, Facet, String);

/// The value a scenario leaf must arrive as, by its YANG type.
fn typed(leaf: &str, value: &Json) -> Value {
    let text = || value.as_str().expect("string leaf").to_owned();
    match leaf {
        "name" | "description" => Value::String(text()),
        "type" | "admin-status" | "oper-status" => Value::Enum(text()),
        "enabled" => Value::Bool(value.as_bool().expect("boolean leaf")),
        "mtu" | "ifindex" => Value::Uint(value.as_u64().expect("unsigned leaf")),
        "last-change" => Value::Uint(text().parse().expect("uint64 leaf")),
        other => panic!("the scenario has a leaf this test does not type: {other}"),
    }
}

/// Every non-counter leaf of the scenario, and nothing else.
fn expected_facts(scenario: &Json) -> BTreeSet<Fact> {
    let mut facts = BTreeSet::new();
    for interface in scenario["interfaces"].as_array().expect("interfaces") {
        let name = interface["name"].as_str().expect("name");
        for (container, facet) in [
            ("config", Facet::ReportedConfig),
            ("state", Facet::ObservedState),
        ] {
            for (leaf, value) in interface[container].as_object().expect("container") {
                if leaf != "counters" {
                    facts.insert((
                        name.to_owned(),
                        leaf.clone(),
                        facet,
                        format!("{:?}", typed(leaf, value)),
                    ));
                }
            }
        }
    }
    facts
}

fn interface_names(scenario: &Json) -> BTreeSet<String> {
    expected_facts(scenario).into_iter().map(|f| f.0).collect()
}

fn upserted(resource: &ResourceObservation) -> Option<&str> {
    match &resource.change {
        ResourceChange::Upsert { name, .. } => Some(name),
        ResourceChange::Delete => None,
    }
}

fn facts(batches: &[ObservationBatch]) -> BTreeSet<Fact> {
    let mut facts = BTreeSet::new();
    for resource in batches.iter().flat_map(|b| &b.resources) {
        if let ResourceChange::Upsert { name, properties } = &resource.change {
            for property in properties {
                let value = match &property.value {
                    PropertyValue::Present(value) => format!("{value:?}"),
                    other => format!("{other:?}"),
                };
                facts.insert((name.clone(), property.name.clone(), property.facet, value));
            }
        }
    }
    facts
}

/// The alias of each upserted interface, by name.
fn interface_keys(batches: &[ObservationBatch]) -> BTreeMap<String, AliasKey> {
    batches
        .iter()
        .flat_map(|b| &b.resources)
        .filter(|r| r.key.resource_type == INTERFACE_TYPE)
        .filter_map(|r| Some((upserted(r)?.to_owned(), r.key.clone())))
        .collect()
}

/// The first property of this name and facet on this interface, with the
/// marker of its batch.
fn find_property(
    batches: &[ObservationBatch],
    key: &AliasKey,
    name: &str,
    facet: Facet,
) -> Option<(ScanMarker, PropertyValue, i64)> {
    batches.iter().find_map(|batch| {
        batch
            .resources
            .iter()
            .filter(|r| &r.key == key)
            .find_map(|r| match &r.change {
                ResourceChange::Upsert { properties, .. } => properties
                    .iter()
                    .find(|p| p.name == name && p.facet == facet)
                    .map(|p| (batch.scan.clone(), p.value.clone(), p.source_time_ns)),
                ResourceChange::Delete => None,
            })
    })
}

// -------------------------------------------------------------------- tests

#[tokio::test(flavor = "multi_thread")]
async fn initial_sync_reports_the_node_and_every_interface() {
    let rig = Rig::synchronized(scenario("leaf")).await;
    let batches = rig.recorder.batches();
    let start: i64 = rig.scenario["start_time_ns"]
        .as_str()
        .and_then(|t| t.parse().ok())
        .expect("start time");

    // One closing batch, last, naming both types; only parts before it.
    let (last, parts) = batches.split_last().expect("batches");
    let ScanMarker::SnapshotComplete {
        generation,
        resource_types,
    } = &last.scan
    else {
        panic!("the last batch is {:?}", last.scan);
    };
    assert_eq!(
        resource_types
            .iter()
            .map(String::as_str)
            .collect::<BTreeSet<_>>(),
        BTreeSet::from([NODE_TYPE, INTERFACE_TYPE])
    );
    for part in parts {
        assert_eq!(
            part.scan,
            ScanMarker::SnapshotPart {
                generation: *generation
            }
        );
    }
    for batch in &batches {
        assert_eq!(batch.source_id, SOURCE);
        assert!(!batch.idempotency_key.is_empty());
    }

    let nodes: BTreeSet<(String, String)> = batches
        .iter()
        .flat_map(|b| &b.resources)
        .filter(|r| r.key.resource_type == NODE_TYPE)
        .map(|r| (r.key.value.clone(), upserted(r).unwrap_or("").to_owned()))
        .collect();
    assert_eq!(
        nodes,
        BTreeSet::from([(TARGET.to_owned(), NODE_NAME.to_owned())])
    );
    let node = batches
        .iter()
        .flat_map(|b| &b.resources)
        .find(|r| r.key.resource_type == NODE_TYPE)
        .map(|r| r.key.clone())
        .expect("the node");

    let keys = interface_keys(&batches);
    assert_eq!(
        keys.keys().cloned().collect::<BTreeSet<_>>(),
        interface_names(&rig.scenario)
    );
    let distinct: std::collections::HashSet<&AliasKey> = batches
        .iter()
        .flat_map(|b| &b.resources)
        .map(|r| &r.key)
        .collect();
    assert_eq!(distinct.len(), keys.len() + 1, "one alias per resource");
    for resource in batches.iter().flat_map(|b| &b.resources) {
        if resource.key.resource_type == INTERFACE_TYPE {
            assert_eq!(resource.parent.as_ref(), Some(&node));
            assert_eq!(
                resource.key.authority,
                Authority::Resource(Box::new(node.clone()))
            );
            assert_eq!(resource.observed_at_ns, start);
            if let ResourceChange::Upsert { properties, .. } = &resource.change {
                for property in properties {
                    assert_eq!(property.source_time_ns, start, "{}", property.name);
                }
            }
        }
    }

    assert_eq!(facts(&batches), expected_facts(&rig.scenario));
    let (_, last_change, _) = find_property(
        &batches,
        &keys["Ethernet1"],
        "last-change",
        Facet::ObservedState,
    )
    .expect("last-change");
    assert_eq!(
        last_change,
        PropertyValue::Present(Value::Uint(LAST_CHANGE))
    );

    let mut phases = rig.recorder.phases();
    phases.dedup();
    assert_eq!(
        phases,
        vec![
            SourcePhase::Connecting,
            SourcePhase::Synchronizing,
            SourcePhase::Live
        ]
    );
    rig.stop().await;
}

#[tokio::test(flavor = "multi_thread")]
async fn a_change_after_sync_arrives_as_a_delta_with_the_source_time() {
    let rig = Rig::synchronized(scenario("leaf")).await;
    let key = interface_keys(&rig.recorder.batches())["Ethernet1"].clone();
    let seen = rig.recorder.batches().len();

    let time = rig
        .control(json!({
            "cmd": "set",
            "path": "/interfaces/interface[name=Ethernet1]/state/oper-status",
            "value": "DOWN",
        }))
        .await;

    let found = wait_for("the change", || {
        find_property(
            &rig.recorder.batches()[seen..],
            &key,
            "oper-status",
            Facet::ObservedState,
        )
    })
    .await;
    assert_eq!(
        found,
        (
            ScanMarker::Delta,
            PropertyValue::Present(Value::Enum("DOWN".to_owned())),
            time
        )
    );
    assert!(rig.recorder.deletes().is_empty());
    rig.stop().await;
}

#[tokio::test(flavor = "multi_thread")]
async fn explicit_deletes_name_only_what_was_deleted() {
    let rig = Rig::synchronized(scenario("leaf")).await;
    let keys = interface_keys(&rig.recorder.batches());
    let seen = rig.recorder.batches().len();

    let time = rig
        .control(json!({
            "cmd": "delete",
            "path": "/interfaces/interface[name=Ethernet1]/config/description",
        }))
        .await;
    let found = wait_for("the deleted leaf", || {
        find_property(
            &rig.recorder.batches()[seen..],
            &keys["Ethernet1"],
            "description",
            Facet::ReportedConfig,
        )
    })
    .await;
    assert_eq!(found, (ScanMarker::Delta, PropertyValue::Deleted, time));
    assert!(rig.recorder.deletes().is_empty(), "a leaf is not the entry");

    let time = rig
        .control(json!({"cmd": "delete", "path": "/interfaces/interface[name=Ethernet1/2]"}))
        .await;
    wait_for("the deleted interface", || {
        (!rig.recorder.deletes().is_empty()).then_some(())
    })
    .await;
    // A later change proves that nothing further follows the delete.
    rig.control(json!({
        "cmd": "set",
        "path": "/interfaces/interface[name=Ethernet1]/state/oper-status",
        "value": "DOWN",
    }))
    .await;
    wait_for("the later change", || {
        find_property(
            &rig.recorder.batches()[seen..],
            &keys["Ethernet1"],
            "oper-status",
            Facet::ObservedState,
        )
    })
    .await;

    assert_eq!(rig.recorder.deletes(), vec![keys["Ethernet1/2"].clone()]);
    let batches = rig.recorder.batches();
    let (batch, delete) = batches
        .iter()
        .find_map(|b| {
            b.resources
                .iter()
                .find(|r| r.change == ResourceChange::Delete)
                .map(|r| (b, r))
        })
        .expect("the delete");
    assert_eq!(batch.scan, ScanMarker::Delta);
    assert_eq!(delete.observed_at_ns, time);
    rig.stop().await;
}

#[tokio::test(flavor = "multi_thread")]
async fn a_dropped_stream_deletes_nothing_and_resynchronizes() {
    let rig = Rig::synchronized(scenario("leaf")).await;
    let first = rig.recorder.batches();
    let generation = rig.recorder.completed()[0].0;
    let phases = rig.recorder.phases().len();

    rig.control(json!({"cmd": "drop_streams"})).await;
    rig.snapshots(2).await;
    rig.live().await;

    assert!(rig.recorder.deletes().is_empty());
    let completed = rig.recorder.completed();
    assert_eq!(completed.len(), 2);
    assert!(completed[1].0 > generation, "{completed:?}");
    let again = &rig.recorder.batches()[first.len()..];
    let old: BTreeSet<&str> = first.iter().map(|b| b.idempotency_key.as_str()).collect();
    for batch in again {
        assert!(
            !old.contains(batch.idempotency_key.as_str()),
            "a later generation must not be dropped as a duplicate"
        );
        assert!(matches!(
            batch.scan,
            ScanMarker::SnapshotPart { generation: g }
            | ScanMarker::SnapshotComplete { generation: g, .. } if g == completed[1].0
        ));
    }
    assert_eq!(facts(again), expected_facts(&rig.scenario));
    assert_eq!(interface_keys(again), interface_keys(&first));

    let after = rig.recorder.phases()[phases..].to_vec();
    assert!(
        matches!(
            after.first(),
            Some(SourcePhase::Degraded { .. } | SourcePhase::Connecting)
        ),
        "{after:?}"
    );
    assert_eq!(after.last(), Some(&SourcePhase::Live), "{after:?}");
    rig.stop().await;
}

#[tokio::test(flavor = "multi_thread")]
async fn an_interrupted_snapshot_completes_nothing_and_deletes_nothing() {
    let rig = Rig::synchronized(scenario("leaf")).await;
    let generation = rig.recorder.completed()[0].0;
    let (streams, sent) = {
        let state = rig.sim.sim.lock();
        (state.stats.subscribe_stream, state.stats.notifications_sent)
    };
    let phases = rig.recorder.phases().len();

    rig.control(json!({"cmd": "withhold_sync", "entries": 1}))
        .await;
    rig.control(json!({"cmd": "drop_streams"})).await;
    wait_for("the partial snapshot", || {
        let state = rig.sim.sim.lock();
        (state.stats.subscribe_stream == streams + 1 && state.stats.notifications_sent > sent)
            .then_some(())
    })
    .await;
    // Long enough for a wrong completion to show; there is nothing to await.
    tokio::time::sleep(Duration::from_millis(300)).await;
    assert_eq!(rig.recorder.completed().len(), 1);
    assert!(!rig.recorder.phases()[phases..].contains(&SourcePhase::Live));

    rig.control(json!({"cmd": "drop_streams"})).await;
    rig.snapshots(2).await;
    rig.live().await;
    assert!(rig.recorder.deletes().is_empty());
    let completed = rig.recorder.completed();
    assert_eq!(completed.len(), 2, "{completed:?}");
    assert!(completed[1].0 > generation);
    assert_eq!(rig.sim.sim.lock().stats.subscribe_stream, streams + 2);
    rig.stop().await;
}

#[tokio::test(flavor = "multi_thread")]
async fn leaf_and_container_emission_report_the_same_facts() {
    let mut seen = Vec::new();
    for emission in ["leaf", "container"] {
        let rig = Rig::synchronized(scenario(emission)).await;
        let initial = facts(&rig.recorder.batches());
        assert_eq!(initial, expected_facts(&rig.scenario), "{emission}");

        // A change afterwards, which a container target sends as a container.
        let count = rig.recorder.batches().len();
        rig.control(json!({
            "cmd": "set",
            "path": "/interfaces/interface[name=Ethernet1]/state/mtu",
            "value": 1400,
        }))
        .await;
        let key = interface_keys(&rig.recorder.batches())["Ethernet1"].clone();
        let (_, mtu, _) = wait_for("the change", || {
            find_property(
                &rig.recorder.batches()[count..],
                &key,
                "mtu",
                Facet::ObservedState,
            )
        })
        .await;
        assert_eq!(mtu, PropertyValue::Present(Value::Uint(1400)), "{emission}");
        assert!(rig.recorder.deletes().is_empty());
        seen.push(initial);
        rig.stop().await;
    }
    assert_eq!(seen[0], seen[1]);
}

#[tokio::test(flavor = "multi_thread")]
async fn an_untrusted_certificate_delivers_nothing_and_reports_tls() {
    let rig = Rig::start(scenario("leaf"), Trust::Other).await;
    let tls = SourcePhase::Degraded {
        error_class: "tls".to_owned(),
    };
    wait_for("two refused connections", || {
        (rig.recorder.phases().iter().filter(|p| **p == tls).count() >= 2).then_some(())
    })
    .await;
    assert!(rig.recorder.batches().is_empty());
    for phase in rig.recorder.phases() {
        assert!(
            phase == SourcePhase::Connecting || phase == tls,
            "{phase:?}"
        );
    }
    {
        let state = rig.sim.sim.lock();
        assert_eq!(
            (state.stats.capabilities, state.stats.subscribe),
            (0, 0),
            "no RPC, so no credential, reached the target"
        );
    }
    rig.stop().await;
}

#[tokio::test(flavor = "multi_thread")]
async fn the_target_receives_the_subscription_the_contract_describes() {
    let rig = Rig::synchronized(scenario("leaf")).await;
    let seen = rig.sim.sim.lock().subscriptions.clone();
    assert_eq!(seen.len(), 1);
    let request = &seen[0];
    assert_eq!(request.mode, "STREAM");
    assert_eq!(request.encoding, "JSON_IETF");
    assert_eq!(request.prefix_target, TARGET);
    assert!(!request.subscriptions.is_empty());
    for subscription in &request.subscriptions {
        assert_eq!(subscription.mode, "ON_CHANGE");
        assert_eq!(subscription.target, "", "target belongs in the prefix only");
        let full: Vec<&str> = [request.prefix_path.as_str(), &subscription.path]
            .into_iter()
            .filter(|p| !p.is_empty())
            .collect();
        assert_eq!(full.join("/"), "interfaces/interface");
        // gNMI 2.7: "In the case that a prefix is specified, it MUST specify
        // any required origin. A single request MUST NOT specify origin in
        // both prefix and path fields."
        assert_eq!(
            (request.prefix_origin.as_str(), subscription.origin.as_str()),
            ("openconfig", "")
        );
    }
    let state = rig.sim.sim.lock().stats.clone();
    assert_eq!((state.subscribe_stream, state.get, state.set), (1, 0, 0));
    assert!(state.capabilities >= 1);
    rig.stop().await;
}
