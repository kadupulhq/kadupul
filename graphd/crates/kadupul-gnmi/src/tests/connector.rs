// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use std::time::Duration;

use kadupul_graph_core::observation::{
    ObservationBatch, ResourceChange, ScanMarker, SinkError, SourcePhase,
};

use super::support::*;
use crate::batch::{decode_checkpoint, encode_checkpoint};
use crate::client::GnmiClient;
use crate::credentials::Credentials;
use crate::error::ErrorClass;
use crate::{Backoff, GnmiSourceConfig};

struct Fixture {
    server: TestServer,
    dir: tempfile::TempDir,
}

impl Fixture {
    async fn new(connections: Vec<Vec<Step>>) -> Self {
        let ca = ca();
        let server = serve(Some(ca.leaf(false)), None, connections).await;
        let dir = directory(&ca.pem, "");
        Self { server, dir }
    }

    fn config(&self) -> GnmiSourceConfig {
        config(self.server.port, self.dir.path().to_owned())
    }
}

fn calls(running: &Running) -> Vec<ObservationBatch> {
    running.sink.calls.lock().unwrap().clone()
}

async fn batches(running: &Running, count: usize) -> Vec<ObservationBatch> {
    until("batches", || calls(running).len() >= count).await;
    calls(running)
}

fn three_interfaces() -> Vec<Step> {
    vec![
        send(update(100, vec![oper("eth0", "UP")])),
        send(update(101, vec![oper("eth1", "UP")])),
        send(update(102, vec![oper("eth2", "DOWN")])),
        sync(),
    ]
}

#[tokio::test(flavor = "multi_thread")]
async fn snapshot_parts_complete_and_delta_with_status() {
    let mut steps = three_interfaces();
    steps.push(send(update(200, vec![oper("eth2", "UP")])));
    let fixture = Fixture::new(vec![steps]).await;
    let mut limits = limits();
    limits.batch = 2;
    let running = start(fixture.config(), limits, Sink::default());
    let batches = batches(&running, 3).await;

    assert_eq!(batches[0].scan, ScanMarker::SnapshotPart { generation: 1 });
    assert_eq!(batches[1].scan, ScanMarker::SnapshotPart { generation: 1 });
    let mut all: Vec<_> = batches.iter().flat_map(|b| &b.resources).collect();
    assert_eq!(all[0].key.provider, "kadupul.gnmi");
    assert_eq!(all[0].key.value, "leaf1");
    assert_eq!(all[0].observed_at_ns, 100);
    assert!(matches!(
        &all[0].change,
        ResourceChange::Upsert { name, .. } if name == "Leaf One"
    ));

    let batches = self::batches(&running, 4).await;
    let ScanMarker::SnapshotComplete {
        generation,
        resource_types,
    } = &batches[2].scan
    else {
        panic!("third batch is {:?}", batches[2].scan);
    };
    assert_eq!(*generation, 1);
    assert_eq!(
        resource_types,
        &["openconfig.interfaces/Interface", "ietf.network/Node"]
    );
    assert_eq!(batches[3].scan, ScanMarker::Delta);
    assert!(batches.iter().all(|b| b.resources.len() <= 2));
    assert!(batches.iter().all(|b| b.source_id == "kc_test"));
    assert!(
        batches
            .iter()
            .all(|b| decode_checkpoint(b.checkpoint.as_ref().unwrap()) == 1)
    );
    all = batches.iter().flat_map(|b| &b.resources).collect();
    assert_eq!(all.len(), 5);

    until("live", || running.status.has(&SourcePhase::Live)).await;
    assert_eq!(
        running.status.all(),
        [
            SourcePhase::Connecting,
            SourcePhase::Synchronizing,
            SourcePhase::Live
        ]
    );

    let subscriptions = fixture.server.script.subscriptions.lock().unwrap().clone();
    let list = &subscriptions[0];
    assert_eq!(list.prefix.as_ref().unwrap().target, "leaf1");
    assert_eq!(list.prefix.as_ref().unwrap().origin, "openconfig");
    assert_eq!(list.mode, 0, "STREAM");
    assert_eq!(list.encoding, 4, "JSON_IETF");
    let subscription = &list.subscription[0];
    assert_eq!(subscription.mode, 1, "ON_CHANGE");
    let path = subscription.path.as_ref().unwrap();
    assert_eq!(path.origin, "", "gNMI 2.7: never in both");
    let names: Vec<_> = path.elem.iter().map(|e| e.name.as_str()).collect();
    assert_eq!(names, ["interfaces", "interface"]);
}

#[tokio::test(flavor = "multi_thread")]
async fn interrupted_snapshot_deletes_nothing_and_resynchronizes() {
    for end in [Step::End, Step::Fail(tonic::Code::Internal)] {
        let partial = vec![send(update(100, vec![oper("eth0", "UP")])), end];
        let fixture = Fixture::new(vec![partial, three_interfaces()]).await;
        let mut limits = limits();
        limits.batch = 2;
        let running = start(fixture.config(), limits, Sink::default());
        until("live", || running.status.has(&SourcePhase::Live)).await;
        let batches = calls(&running);

        let first: Vec<_> = batches
            .iter()
            .filter(|b| decode_checkpoint(b.checkpoint.as_ref().unwrap()) == 1)
            .collect();
        assert!(
            first
                .iter()
                .all(|b| matches!(b.scan, ScanMarker::SnapshotPart { generation: 1 }))
        );
        assert!(batches.iter().all(|b| deletes(&b.resources) == 0));
        assert!(matches!(
            batches.last().unwrap().scan,
            ScanMarker::SnapshotComplete { generation: 2, .. }
        ));
        let phases = running.status.all();
        assert_eq!(phases[2], degraded("protocol"));
        assert_eq!(phases[3], SourcePhase::Connecting);
    }
}

#[tokio::test(flavor = "multi_thread")]
async fn a_key_names_one_delivery() {
    let mut first = three_interfaces();
    first.push(Step::End);
    // Then the same data again, followed by one update sent twice.
    let mut second = three_interfaces();
    second.push(send(update(200, vec![oper("eth2", "UP")])));
    second.push(send(update(200, vec![oper("eth2", "UP")])));
    let fixture = Fixture::new(vec![first, second]).await;
    let mut limits = limits();
    limits.batch = 2;
    let sink = Sink::default();
    *sink.errors.lock().unwrap() = [Some(SinkError::Backpressure)].into();
    let running = start(fixture.config(), limits, sink);
    let batches = batches(&running, 9).await;

    assert_eq!(batches[0], batches[1], "a retry keeps its key");
    let (earlier, later) = (&batches[1..4], &batches[4..7]);
    for (a, b) in earlier.iter().zip(later) {
        assert_ne!(a.idempotency_key, b.idempotency_key);
        assert_eq!(a.resources, b.resources);
    }
    assert!(matches!(
        later[2].scan,
        ScanMarker::SnapshotComplete { generation: 2, .. }
    ));
    // A delta's key comes from its content alone, so the engine may drop a
    // true repeat.
    assert_eq!(batches[7].scan, ScanMarker::Delta);
    assert_eq!(batches[7].idempotency_key, batches[8].idempotency_key);
}

#[tokio::test(flavor = "multi_thread")]
async fn generation_continues_from_the_checkpoint() {
    let fixture = Fixture::new(vec![three_interfaces()]).await;
    let sink = Sink::default();
    *sink.stored.lock().unwrap() = Some(encode_checkpoint(41));
    let running = start(fixture.config(), limits(), sink);
    let batches = batches(&running, 1).await;
    assert!(matches!(
        batches[0].scan,
        ScanMarker::SnapshotComplete { generation: 42, .. }
    ));
}

#[tokio::test(flavor = "multi_thread")]
async fn a_busy_engine_gets_the_same_batch_again() {
    let fixture = Fixture::new(vec![three_interfaces()]).await;
    let sink = Sink::default();
    *sink.errors.lock().unwrap() = [
        Some(SinkError::Backpressure),
        Some(SinkError::Unavailable {
            reason: "restarting".to_owned(),
        }),
    ]
    .into();
    let running = start(fixture.config(), limits(), sink);
    until("live", || running.status.has(&SourcePhase::Live)).await;
    let batches = calls(&running);
    assert_eq!(batches.len(), 3);
    assert_eq!(batches[0], batches[1]);
    assert_eq!(batches[0], batches[2]);
}

#[tokio::test(flavor = "multi_thread")]
async fn a_rejected_batch_is_not_resent_and_the_snapshot_is_not_complete() {
    let mut steps = three_interfaces();
    steps.push(send(update(200, vec![oper("eth2", "UP")])));
    let fixture = Fixture::new(vec![steps]).await;
    let mut limits = limits();
    limits.batch = 2;
    let sink = Sink::default();
    *sink.errors.lock().unwrap() = [Some(SinkError::Rejected {
        reason: "bad".to_owned(),
    })]
    .into();
    let running = start(fixture.config(), limits, sink);
    let batches = batches(&running, 4).await;
    assert!(
        batches[1..]
            .iter()
            .all(|b| b.idempotency_key != batches[0].idempotency_key)
    );
    assert!(
        batches[..3]
            .iter()
            .all(|b| matches!(b.scan, ScanMarker::SnapshotPart { .. }))
    );
    assert_eq!(batches[3].scan, ScanMarker::Delta);
    assert!(running.status.has(&degraded("protocol")));
    until("live", || running.status.has(&SourcePhase::Live)).await;
}

#[tokio::test(flavor = "multi_thread")]
async fn undecodable_data_prevents_snapshot_complete() {
    let steps = vec![
        send(update(1, vec![json(interface("eth0", &[]), "{not json")])),
        sync(),
    ];
    let fixture = Fixture::new(vec![steps]).await;
    let running = start(fixture.config(), limits(), Sink::default());
    let batches = batches(&running, 1).await;
    assert_eq!(batches[0].scan, ScanMarker::SnapshotPart { generation: 1 });
}

#[tokio::test(flavor = "multi_thread")]
async fn a_stalled_snapshot_times_out() {
    let stalled = vec![send(update(1, vec![oper("eth0", "UP")]))];
    let fixture = Fixture::new(vec![stalled]).await;
    let mut limits = limits();
    limits.sync_idle = Duration::from_millis(200);
    let running = start(fixture.config(), limits, Sink::default());
    until("timeout", || running.status.has(&degraded("timeout"))).await;
    assert!(
        calls(&running)
            .iter()
            .all(|b| !matches!(b.scan, ScanMarker::SnapshotComplete { .. }))
    );
}

#[tokio::test(flavor = "multi_thread")]
async fn an_oversized_message_is_refused() {
    let big = "x".repeat(100_000);
    let path = interface("eth0", &["state", "description"]);
    let steps = vec![send(update(1, vec![json(path, &format!("\"{big}\""))]))];
    let fixture = Fixture::new(vec![steps]).await;
    let mut limits = limits();
    limits.timeouts.max_message_bytes = 64 * 1024;
    let running = start(fixture.config(), limits, Sink::default());
    until("refusal", || running.status.has(&degraded("protocol"))).await;
    assert!(calls(&running).is_empty());
}

#[tokio::test(flavor = "multi_thread")]
async fn a_target_without_json_ietf_is_not_subscribed() {
    let fixture = Fixture::new(vec![]).await;
    *fixture.server.script.encodings.lock().unwrap() = Some(vec![0, 2]);
    let running = start(fixture.config(), limits(), Sink::default());
    until("protocol", || running.status.has(&degraded("protocol"))).await;
    assert!(
        fixture
            .server
            .script
            .subscriptions
            .lock()
            .unwrap()
            .is_empty()
    );
    assert!(!running.status.has(&SourcePhase::Synchronizing));
}

#[tokio::test(flavor = "multi_thread")]
async fn the_client_works_on_its_own() {
    let fixture = Fixture::new(vec![]).await;
    let credentials = Credentials::load("file:device.toml", fixture.dir.path()).unwrap();
    let endpoint = format!("localhost:{}", fixture.server.port);
    let mut client = GnmiClient::connect(&endpoint, &credentials).await.unwrap();
    let capabilities = client.capabilities().await.unwrap();
    assert_eq!(capabilities.gnmi_version, "0.10.0");
    assert_eq!(capabilities.models[0].name, "openconfig-interfaces");
    assert_eq!(capabilities.encodings.len(), 2);
    let response = client.get(Default::default()).await.unwrap();
    assert_eq!(response.notification[0].timestamp, 7);
}

#[tokio::test(flavor = "multi_thread")]
async fn a_refused_password_is_an_auth_failure() {
    let fixture = Fixture::new(vec![]).await;
    let file = fixture.dir.path().join("device.toml");
    let text = std::fs::read_to_string(&file).unwrap();
    std::fs::write(&file, text.replace(PASSWORD, "wrong")).unwrap();
    let running = start(fixture.config(), limits(), Sink::default());
    until("auth", || running.status.has(&degraded("auth"))).await;
}

#[tokio::test(flavor = "multi_thread")]
async fn a_closed_port_is_unreachable() {
    let ca = ca();
    let dir = directory(&ca.pem, "");
    let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
    let port = listener.local_addr().unwrap().port();
    drop(listener);
    let running = start(
        config(port, dir.path().to_owned()),
        limits(),
        Sink::default(),
    );
    until("unreachable", || {
        running.status.has(&degraded("unreachable"))
    })
    .await;
    let credentials = Credentials::load("file:device.toml", dir.path()).unwrap();
    let error = GnmiClient::connect("no-port", &credentials)
        .await
        .unwrap_err();
    assert_eq!(error.class, ErrorClass::Unreachable);
}

async fn stops(mut running: Running) {
    running.shutdown.cancel();
    let done = tokio::time::timeout(Duration::from_secs(2), &mut running.task).await;
    assert!(done.is_ok(), "did not stop");
}

#[tokio::test(flavor = "multi_thread")]
async fn cancellation_stops_a_live_source() {
    let fixture = Fixture::new(vec![three_interfaces()]).await;
    let running = start(fixture.config(), limits(), Sink::default());
    until("live", || running.status.has(&SourcePhase::Live)).await;
    stops(running).await;
}

#[tokio::test(flavor = "multi_thread")]
async fn cancellation_stops_a_backoff_and_a_blocked_engine() {
    let fixture = Fixture::new(vec![]).await;
    let mut waiting = fixture.config();
    waiting.credential_ref = "file:missing.toml".to_owned();
    waiting.backoff = Backoff {
        initial: Duration::from_secs(3600),
        max: Duration::from_secs(3600),
    };
    let running = start(waiting, limits(), Sink::default());
    until("credentials", || {
        running.status.has(&degraded("credentials"))
    })
    .await;
    stops(running).await;

    let fixture = Fixture::new(vec![three_interfaces()]).await;
    let sink = Sink::default();
    *sink.errors.lock().unwrap() =
        std::iter::repeat_n(Some(SinkError::Backpressure), 10_000).collect();
    let running = start(fixture.config(), limits(), sink);
    until("retries", || calls(&running).len() > 2).await;
    stops(running).await;
}

#[test]
fn backoff_is_bounded_and_grows() {
    let backoff = Backoff::default();
    for attempt in [0, 1, 5, 31, 32, u32::MAX] {
        let delay = backoff.delay(attempt);
        assert!(delay <= backoff.max);
        assert!(delay >= backoff.initial / 2);
    }
    assert!(backoff.delay(20) >= backoff.max / 2);
}
