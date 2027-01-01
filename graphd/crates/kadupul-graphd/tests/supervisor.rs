// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Supervision of connectors, with fakes in place of real ones.

mod common;

use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex, PoisonError};
use std::time::Duration;

use common::*;
use kadupul_graph_core::observation::{SinkError, SourcePhase};
use kadupul_graph_proto::v1;
use kadupul_graph_proto::v1::graph_admin_client::GraphAdminClient;
use kadupul_graph_proto::v1::source_status::Phase;
use kadupul_graphd::{ConnectorContext, ConnectorFuture, Connectors};
use tonic::transport::Channel;

/// What the fake connector did, in order.
#[derive(Clone, Default)]
struct Events(Arc<Mutex<Vec<String>>>);

impl Events {
    fn push(&self, event: String) {
        self.0
            .lock()
            .unwrap_or_else(PoisonError::into_inner)
            .push(event);
    }

    fn all(&self) -> Vec<String> {
        self.0
            .lock()
            .unwrap_or_else(PoisonError::into_inner)
            .clone()
    }
}

async fn status(admin: &mut GraphAdminClient<Channel>) -> TestResult<v1::SourceStatus> {
    let request = v1::GetSourceStatusRequest {
        source: "src".into(),
    };
    Ok(admin.get_source_status(request).await?.into_inner())
}

async fn reaches(admin: &GraphAdminClient<Channel>, phase: Phase, error: &str) -> TestResult {
    eventually(&format!("{phase:?} {error}"), || {
        let mut admin = admin.clone();
        async move {
            let status = status(&mut admin).await?;
            Ok(status.phase() == phase && status.last_error == error)
        }
    })
    .await
}

fn live_connector(events: Events) -> impl Fn(ConnectorContext) -> ConnectorFuture + Send + Sync {
    move |context| {
        let events = events.clone();
        Box::pin(async move {
            let ConnectorContext {
                source,
                sink,
                status,
                credentials_dir,
                shutdown,
            } = context;
            events.push(format!(
                "start {} {}",
                source.endpoint,
                credentials_dir.ends_with("credentials")
            ));
            // Only this source's batches are accepted.
            let foreign = sink.apply(interfaces("kc_other", "b1", &[1]));
            events.push(format!(
                "foreign {}",
                matches!(foreign, Err(SinkError::Rejected { .. }))
            ));
            let own = sink.apply(interfaces(&source.id, "b1", &[1]));
            events.push(format!("own {}", own.is_ok()));
            status.report(&source.id, SourcePhase::Live, 5);
            shutdown.cancelled().await;
            events.push(format!("stop {}", source.endpoint));
        })
    }
}

#[tokio::test]
async fn a_connector_follows_its_source_definition() -> TestResult {
    let events = Events::default();
    let mut f = Fixture::new()?;
    f.connectors = Connectors::default().with("fake", live_connector(events.clone()));
    let daemon = f.start().await?;
    let mut admin = f.admin().await?;
    let scope = admin
        .create_scope(scope_request("", "lab"))
        .await?
        .into_inner();
    let scope = scope.scope.ok_or("no scope")?.id;
    let define = |key: &str, endpoint: &str, enabled| {
        let mut definition = source("src", "fake", &scope, enabled);
        definition.endpoint = endpoint.into();
        source_request(key, definition)
    };

    admin.upsert_source(define("1", "a:1", true)).await?;
    reaches(&admin, Phase::Live, "").await?;
    // An unrelated source does not disturb a running connector.
    admin
        .upsert_source(source_request(
            "other",
            source("other", "fake", &scope, false),
        ))
        .await?;
    admin.upsert_source(define("2", "b:1", true)).await?;
    eventually("the restart", || async { Ok(events.all().len() >= 7) }).await?;
    reaches(&admin, Phase::Live, "").await?;
    admin.upsert_source(define("3", "b:1", false)).await?;
    eventually("the stop", || async { Ok(events.all().len() >= 8) }).await?;
    reaches(&admin, Phase::Disabled, "").await?;
    let run = |endpoint: &str| {
        [
            format!("start {endpoint} true"),
            "foreign true".into(),
            "own true".into(),
            format!("stop {endpoint}"),
        ]
    };
    assert_eq!(events.all(), [run("a:1"), run("b:1")].concat());

    // Enabled sources start again with the daemon, and end with it.
    admin.upsert_source(define("4", "c:1", true)).await?;
    eventually("the start", || async { Ok(events.all().len() >= 11) }).await?;
    f.stop(daemon).await?;
    assert_eq!(events.all().len(), 12);
    let daemon = f.start().await?;
    eventually("the start", || async { Ok(events.all().len() >= 15) }).await?;
    f.stop(daemon).await?;
    assert_eq!(events.all()[12..], run("c:1"));
    Ok(())
}

#[tokio::test]
async fn a_source_without_a_factory_is_degraded() -> TestResult {
    let mut f = Fixture::new()?;
    let daemon = f.start().await?;
    let mut admin = f.admin().await?;
    seed(&mut admin, "unheard-of").await?;
    reaches(&admin, Phase::Degraded, "unsupported").await?;
    assert!(
        admin
            .get_status(v1::GetStatusRequest {})
            .await?
            .into_inner()
            .ready
    );
    f.stop(daemon).await
}

#[tokio::test]
#[allow(clippy::panic)]
async fn a_connector_that_ends_or_panics_is_started_again() -> TestResult {
    for (kind, error) in [("ends", "ended"), ("panics", "panic")] {
        let starts = Arc::new(AtomicUsize::new(0));
        let count = starts.clone();
        let mut f = Fixture::new()?;
        f.connectors = Connectors::default().with(kind, move |context: ConnectorContext| {
            let run = count.fetch_add(1, Ordering::Relaxed);
            Box::pin(async move {
                if run == 0 {
                    if context.source.connector == "panics" {
                        panic!("the fake connector panics");
                    }
                    return;
                }
                context
                    .status
                    .report(&context.source.id, SourcePhase::Live, 5);
                context.shutdown.cancelled().await;
            }) as ConnectorFuture
        });
        let daemon = f.start().await?;
        let mut admin = f.admin().await?;
        seed(&mut admin, kind).await?;
        reaches(&admin, Phase::Degraded, error).await?;
        reaches(&admin, Phase::Live, "").await?;
        assert_eq!(starts.load(Ordering::Relaxed), 2);
        f.stop(daemon).await?;
    }
    Ok(())
}

#[tokio::test]
async fn a_connector_that_ignores_shutdown_is_ended() -> TestResult {
    let mut f = Fixture::new()?;
    let running = Arc::new(());
    let held = running.clone();
    f.connectors = Connectors::default().with("deaf", move |_| {
        let held = held.clone();
        Box::pin(async move {
            std::future::pending::<()>().await;
            drop(held);
        }) as ConnectorFuture
    });
    let daemon = f.start().await?;
    seed(&mut f.admin().await?, "deaf").await?;
    eventually("the start", || async {
        Ok(Arc::strong_count(&running) == 3)
    })
    .await?;
    tokio::time::timeout(Duration::from_secs(20), f.stop(daemon)).await??;
    eventually("the end", || async { Ok(Arc::strong_count(&running) == 2) }).await
}
