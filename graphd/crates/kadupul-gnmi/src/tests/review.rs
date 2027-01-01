// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Regression tests for the first phase 1 review, against a scripted engine.

use std::os::unix::fs::PermissionsExt;
use std::sync::atomic::Ordering;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use kadupul_gnmi_proto::gnmi;
use kadupul_graph_core::observation::{AdvertisedModel, ScanMarker, SinkError, SourcePhase};

use super::support::*;
use crate::credentials::Credentials;
use crate::error::ErrorClass;

const REASON: &str = "openconfig.interfaces/Interface: a scripted rule";

fn refusal() -> Option<SinkError> {
    Some(SinkError::Rejected {
        reason: REASON.to_owned(),
    })
}

fn snapshot() -> Vec<Step> {
    vec![send(update(100, vec![oper("eth0", "UP")])), sync()]
}

async fn run(connections: Vec<Vec<Step>>, sink: Sink) -> (Running, TestServer) {
    let ca = ca();
    let server = serve(Some(ca.leaf(false)), None, connections).await;
    let dir = directory(&ca.pem, "");
    let running = start(config(server.port, dir.path().to_owned()), limits(), sink);
    // The connector reads the credential at each connection.
    std::mem::forget(dir);
    (running, server)
}

fn calls(running: &Running) -> usize {
    running.sink.calls.lock().unwrap().len()
}

async fn settle() {
    tokio::time::sleep(Duration::from_millis(200)).await;
}

#[tokio::test(flavor = "multi_thread")]
async fn arch1_a_refusal_resynchronizes_and_only_a_complete_snapshot_is_live() {
    let mut first = snapshot();
    first.push(send(update(200, vec![oper("eth0", "DOWN")])));
    first.push(send(update(300, vec![oper("eth0", "UP")])));
    let sink = Sink::default();
    // The snapshot is accepted; the first later change is refused.
    *sink.errors.lock().unwrap() = [None, refusal()].into();
    let (running, _server) = run(vec![first, snapshot()], sink).await;

    until("second snapshot", || {
        running
            .status
            .all()
            .iter()
            .filter(|p| **p == SourcePhase::Live)
            .count()
            == 2
    })
    .await;
    assert_eq!(
        running.status.all(),
        [
            SourcePhase::Connecting,
            SourcePhase::Synchronizing,
            SourcePhase::Live,
            degraded("protocol"),
            SourcePhase::Connecting,
            SourcePhase::Synchronizing,
            SourcePhase::Live,
        ]
    );
    assert_eq!(*running.status.refusals.lock().unwrap(), [REASON]);
    // The change after the refused one was not delivered from that session.
    let batches = running.sink.calls.lock().unwrap().clone();
    assert_eq!(batches.len(), 3);
    assert!(matches!(
        batches[2].scan,
        ScanMarker::SnapshotComplete { generation: 2, .. }
    ));
}

#[tokio::test(flavor = "multi_thread")]
async fn arch1_a_partial_snapshot_after_a_refusal_is_not_live() {
    let partial = vec![
        send(update(100, vec![json(interface("eth0", &[]), "{not json")])),
        sync(),
        send(update(200, vec![oper("eth0", "UP")])),
    ];
    let sink = Sink::default();
    *sink.errors.lock().unwrap() = [refusal()].into();
    let (running, _server) = run(vec![snapshot(), partial], sink).await;
    until("the change after the partial snapshot", || {
        calls(&running) >= 3
    })
    .await;
    settle().await;
    assert!(!running.status.has(&SourcePhase::Live));
    assert_eq!(running.status.all().last(), Some(&degraded("protocol")));
}

#[tokio::test(flavor = "multi_thread")]
async fn arch5_the_node_takes_the_session_start_time() {
    let before = crate::batch::now_ns();
    let (running, _server) = run(vec![snapshot()], Sink::default()).await;
    until("live", || running.status.has(&SourcePhase::Live)).await;
    let batches = running.sink.calls.lock().unwrap().clone();
    let node = &batches[0].resources[0];
    assert_eq!(node.key.resource_type, "ietf.network/Node");
    assert!(node.observed_at_ns >= before && node.observed_at_ns <= batches[0].received_at_ns);
    assert_eq!(batches[0].resources[1].observed_at_ns, 100);
}

#[tokio::test(flavor = "multi_thread")]
async fn requirements2_advertised_models_are_reported_at_each_connection() {
    let model = |name: &str| gnmi::ModelData {
        name: name.to_owned(),
        organization: "org".to_owned(),
        version: "1.2.3".to_owned(),
    };
    let ca = ca();
    let mut first = snapshot();
    first.push(Step::End);
    let server = serve(Some(ca.leaf(false)), None, vec![first, snapshot()]).await;
    *server.script.models.lock().unwrap() =
        [vec![model("a"), model("b")], vec![model("a"), model("c")]].into();
    let dir = directory(&ca.pem, "");
    let running = start(
        config(server.port, dir.path().to_owned()),
        limits(),
        Sink::default(),
    );
    until("two lists", || {
        running.status.models.lock().unwrap().len() >= 2
    })
    .await;
    let lists = running.status.models.lock().unwrap().clone();
    let advertised = |name: &str| AdvertisedModel {
        name: name.to_owned(),
        organization: "org".to_owned(),
        version: "1.2.3".to_owned(),
    };
    assert_eq!(lists[0], [advertised("a"), advertised("b")]);
    assert_eq!(lists[1], [advertised("a"), advertised("c")]);
}

#[derive(Clone, Default)]
struct Log(Arc<Mutex<Vec<u8>>>);

impl std::io::Write for Log {
    fn write(&mut self, buf: &[u8]) -> std::io::Result<usize> {
        self.0.lock().unwrap().extend_from_slice(buf);
        Ok(buf.len())
    }

    fn flush(&mut self) -> std::io::Result<()> {
        Ok(())
    }
}

// One thread, so that the subscriber set here sees the connector.
#[tokio::test]
async fn impl3_an_unavailable_engine_is_logged_once_and_loses_nothing() {
    let log = Log::default();
    let writer = log.clone();
    let subscriber = tracing_subscriber::fmt()
        .with_writer(move || writer.clone())
        .with_ansi(false)
        .finish();
    let _guard = tracing::subscriber::set_default(subscriber);

    let sink = Sink::default();
    *sink.errors.lock().unwrap() = std::iter::repeat_n(
        Some(SinkError::Unavailable {
            reason: "disk".to_owned(),
        }),
        6,
    )
    .collect();
    let (running, _server) = run(vec![snapshot()], sink).await;
    until("live", || running.status.has(&SourcePhase::Live)).await;
    let text = String::from_utf8(log.0.lock().unwrap().clone()).unwrap();
    let warnings: Vec<_> = text
        .lines()
        .filter(|l| l.contains("WARN") && l.contains("unavailable"))
        .collect();
    assert_eq!(warnings.len(), 1, "{text}");
    let batches = running.sink.calls.lock().unwrap().clone();
    assert_eq!(batches.len(), 7);
    assert!(batches.iter().all(|b| *b == batches[0]));
}

#[tokio::test(flavor = "multi_thread")]
async fn impl3_a_panicking_apply_is_not_retried_for_ever() {
    let sink = Sink::default();
    sink.panics.store(1, Ordering::SeqCst);
    let (running, _server) = run(vec![snapshot(), snapshot()], sink).await;
    until("live", || running.status.has(&SourcePhase::Live)).await;
    let phases = running.status.all();
    assert_eq!(phases[2], degraded("internal"));
    assert_eq!(phases[3], SourcePhase::Connecting);
    let batches = running.sink.calls.lock().unwrap().clone();
    assert!(matches!(
        batches[0].scan,
        ScanMarker::SnapshotComplete { generation: 2, .. }
    ));
}

#[test]
fn security7_a_file_open_to_group_or_others_is_refused() {
    let ca = ca();
    let (cert, key) = ca.leaf(false);
    let extra = "client_cert = \"client.pem\"\nclient_key = \"client.key\"\n";
    let dir = directory(&ca.pem, extra);
    write_private(&dir.path().join("client.pem"), cert);
    write_private(&dir.path().join("client.key"), key);
    assert!(Credentials::load("file:device.toml", dir.path()).is_ok());

    for name in ["device.toml", "ca.pem", "client.pem", "client.key"] {
        for mode in [0o640, 0o604, 0o620, 0o602] {
            let path = dir.path().join(name);
            std::fs::set_permissions(&path, std::fs::Permissions::from_mode(mode)).unwrap();
            let error = Credentials::load("file:device.toml", dir.path()).unwrap_err();
            assert_eq!(error.class, ErrorClass::Credentials, "{name} {mode:o}");
            std::fs::set_permissions(&path, std::fs::Permissions::from_mode(0o400)).unwrap();
            assert!(Credentials::load("file:device.toml", dir.path()).is_ok());
        }
    }
}
