// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Reads and their deadlines while the store hangs in a commit.

mod common;

use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Condvar, Mutex, PoisonError};
use std::time::{Duration, Instant};

use common::*;
use kadupul_graph_core::observation::{AdvertisedModel, SourcePhase};
use kadupul_graph_proto::v1;
use kadupul_graphd::{ConnectorContext, ConnectorFuture, Connectors};
use tokio::runtime::{Builder, Runtime};
use tonic::{Code, Request};

const WORKERS: usize = 2;
const SOURCES: usize = 8;

/// Holds every commit while it is closed.
#[derive(Clone, Default)]
struct Gate(Arc<(Mutex<bool>, Condvar)>);

impl Gate {
    fn close(&self, closed: bool) {
        *self.0.0.lock().unwrap_or_else(PoisonError::into_inner) = closed;
        self.0.1.notify_all();
    }

    fn pass(&self) {
        let closed = self.0.0.lock().unwrap_or_else(PoisonError::into_inner);
        let _open = self
            .0
            .1
            .wait_while(closed, |closed| *closed)
            .unwrap_or_else(PoisonError::into_inner);
    }
}

/// Opens the gate when a test ends early, which could not stop its daemon
/// otherwise.
struct OpenOnDrop(Gate);

impl Drop for OpenOnDrop {
    fn drop(&mut self) {
        self.0.close(false);
    }
}

/// A connector that never gets a session and says so from async code, as a
/// real one does.
fn reconnecting(reports: Arc<AtomicUsize>) -> impl Fn(ConnectorContext) -> ConnectorFuture {
    move |context| {
        let reports = reports.clone();
        Box::pin(async move {
            let id = &context.source.id;
            while !context.shutdown.is_cancelled() {
                context.status.report(id, SourcePhase::Connecting, 1);
                let model = AdvertisedModel {
                    name: "m".into(),
                    organization: "o".into(),
                    version: "1".into(),
                };
                context.status.advertised(id, vec![model], 1);
                context.status.refused(id, "a rule", 1);
                let error_class = "unreachable".into();
                let degraded = SourcePhase::Degraded { error_class };
                context.status.report(id, degraded, 1);
                reports.fetch_add(1, Ordering::Relaxed);
                tokio::time::sleep(Duration::from_millis(5)).await;
            }
        })
    }
}

fn client_runtime() -> TestResult<Runtime> {
    Ok(Builder::new_current_thread().enable_all().build()?)
}

/// A read that has an answer, and one that waits for a position that does not
/// come. Returns how each ended.
async fn read_twice(f: &Fixture, scope: &str) -> TestResult<(Option<Code>, Option<Code>)> {
    let mut read = f.reader().await?;
    let get = |min_position| {
        let mut request = Request::new(v1::GetScopeRequest {
            access: allow(scope, 1),
            id: scope.to_owned(),
            options: Some(v1::ReadOptions {
                min_position,
                ..Default::default()
            }),
        });
        request.set_timeout(Duration::from_millis(500));
        request
    };
    let answered = read.get_scope(get(0)).await.err().map(|s| s.code());
    let started = Instant::now();
    let waited = read.get_scope(get(1 << 40)).await.err().map(|s| s.code());
    // The daemon ends the call, not the client's own patience.
    assert!(started.elapsed() < Duration::from_millis(1_500));
    Ok((answered, waited))
}

#[test]
fn reads_go_on_while_more_sources_than_workers_report() -> TestResult {
    let gate = Gate::default();
    let reports = Arc::new(AtomicUsize::new(0));
    let mut f = Fixture::new()?;
    let hook = gate.clone();
    f.options.commit_hook = Some(Arc::new(move || {
        hook.pass();
        Ok(())
    }));
    f.connectors = Connectors::default().with("fake", reconnecting(reports.clone()));
    // The client has a runtime of its own, so that only the daemon's workers
    // can be held.
    let workers = Builder::new_multi_thread()
        .worker_threads(WORKERS)
        .enable_all()
        .build()?;
    let client = client_runtime()?;
    let daemon = workers.block_on(f.start())?;
    let _open = OpenOnDrop(gate.clone());
    let (scope, _) = client.block_on(async {
        let mut admin = f.admin().await?;
        let (scope, first) = seed(&mut admin, "fake").await?;
        for n in 1..SOURCES {
            let definition = source(&format!("s{n}"), "fake", &scope, true);
            let request = source_request(&n.to_string(), definition);
            admin.upsert_source(request).await?;
        }
        eventually("the reports", || async {
            Ok(reports.load(Ordering::Relaxed) > 2 * SOURCES)
        })
        .await?;
        TestResult::Ok((scope, first))
    })?;

    gate.close(true);
    std::thread::sleep(Duration::from_millis(200));
    let before = reports.load(Ordering::Relaxed);
    let outcome = client.block_on(async {
        tokio::time::timeout(Duration::from_secs(5), read_twice(&f, &scope)).await
    });
    let after = reports.load(Ordering::Relaxed);
    gate.close(false);
    // Ends its connections, which the daemon would wait for.
    drop(client);
    workers.block_on(f.stop(daemon))?;
    let codes = outcome.map_err(|_| "the reads did not end")??;
    assert_eq!(codes, (None, Some(Code::DeadlineExceeded)));
    assert!(after > before, "the connectors stood still");
    Ok(())
}

#[test]
fn changes_that_wait_for_a_commit_leave_room_for_reads() -> TestResult {
    let gate = Gate::default();
    let mut f = Fixture::new()?;
    let hook = gate.clone();
    f.options.commit_hook = Some(Arc::new(move || {
        hook.pass();
        Ok(())
    }));
    let workers = Builder::new_multi_thread()
        .worker_threads(WORKERS)
        .enable_all()
        .build()?;
    let client = client_runtime()?;
    let daemon = workers.block_on(f.start())?;
    let _open = OpenOnDrop(gate.clone());
    let outcome = client.block_on(async {
        let mut admin = f.admin().await?;
        let scope = admin.create_scope(scope_request("", "lab")).await?;
        let scope = scope.into_inner().scope.ok_or("no scope")?.id;
        gate.close(true);
        let changes: Vec<_> = (0..40)
            .map(|n| {
                let (mut admin, name) = (admin.clone(), format!("new{n}"));
                tokio::spawn(async move { admin.create_scope(scope_request("", &name)).await })
            })
            .collect();
        tokio::time::sleep(Duration::from_millis(300)).await;
        let reads = tokio::time::timeout(Duration::from_secs(5), read_twice(&f, &scope)).await;
        gate.close(false);
        for change in changes {
            change.await??;
        }
        TestResult::Ok(reads)
    });
    gate.close(false);
    // Ends its connections, which the daemon would wait for.
    drop(client);
    workers.block_on(f.stop(daemon))?;
    let codes = outcome?.map_err(|_| "the reads did not end")??;
    assert_eq!(codes, (None, Some(Code::DeadlineExceeded)));
    Ok(())
}
