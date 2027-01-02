// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Runs one connector for each enabled source.
//!
//! A connector kind is registered as a [`ConnectorFactory`] under the name a
//! `Source.connector` uses. The supervisor starts it with everything it may
//! use, restarts it when the source definition changes or when it ends by
//! itself, and stops it when the source is disabled.

use std::collections::HashMap;
use std::future::Future;
use std::path::PathBuf;
use std::pin::Pin;
use std::sync::Arc;
use std::time::{Duration, SystemTime, UNIX_EPOCH};

use kadupul_graph_core::observation::{
    Applied, ObservationBatch, ObservationSink, SinkError, SourcePhase, SourceStatusSink,
};
use kadupul_graph_proto::v1::Source;
use kadupul_graph_store::{Cancel, SettingRules, Store, StoreError};
use tokio::sync::Notify;
use tokio::task::JoinHandle;
use tokio_util::sync::CancellationToken;

const FIRST_RESTART_DELAY: Duration = Duration::from_secs(1);
const MAX_RESTART_DELAY: Duration = Duration::from_secs(60);
/// A connector that ran this long had recovered, so its next failure starts
/// with the shortest delay again.
const HEALTHY_AFTER: Duration = Duration::from_secs(300);
/// Between the starts of connectors that start together. After a restart of the
/// daemon every source connects, and the handshakes and snapshots of a
/// thousand at the same moment take memory and time from everything else.
const START_INTERVAL: Duration = Duration::from_millis(3);
/// How long a connector may take to end after it was told to.
const STOP_GRACE: Duration = Duration::from_secs(10);

/// What a connector receives.
pub struct ConnectorContext {
    pub source: Source,
    /// Accepts batches from this source only.
    pub sink: Arc<dyn ObservationSink>,
    pub status: Arc<dyn SourceStatusSink>,
    /// `Source.credential_ref` is resolved under this directory.
    pub credentials_dir: PathBuf,
    /// Cancelled when the connector has to end.
    pub shutdown: CancellationToken,
}

impl std::fmt::Debug for ConnectorContext {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("ConnectorContext")
            .field("source_id", &self.source.id)
            .finish_non_exhaustive()
    }
}

pub type ConnectorFuture = Pin<Box<dyn Future<Output = ()> + Send>>;

/// Starts connectors of one kind.
///
/// The future runs until `shutdown` is cancelled. It reports its own
/// connection state and handles its own reconnects. It runs on the daemon's
/// async workers, so it calls the sink, which waits for the disk, on a
/// blocking thread; the status sink returns at once. If it returns or panics
/// before that, the supervisor records the source as degraded and starts it
/// again after a delay.
pub trait ConnectorFactory: Send + Sync {
    fn start(&self, context: ConnectorContext) -> ConnectorFuture;
}

impl<F> ConnectorFactory for F
where
    F: Fn(ConnectorContext) -> ConnectorFuture + Send + Sync,
{
    fn start(&self, context: ConnectorContext) -> ConnectorFuture {
        self(context)
    }
}

#[derive(Clone)]
struct Kind {
    factory: Arc<dyn ConnectorFactory>,
    settings: SettingRules<'static>,
}

/// The connector kinds this daemon can run.
#[derive(Clone, Default)]
pub struct Connectors(HashMap<String, Kind>);

impl std::fmt::Debug for Connectors {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_set().entries(self.0.keys()).finish()
    }
}

impl Connectors {
    /// Registers a kind that has no settings under the name
    /// `Source.connector` uses for it.
    #[must_use]
    pub fn with(self, kind: &str, factory: impl ConnectorFactory + 'static) -> Self {
        self.with_settings(kind, SettingRules::default(), factory)
    }

    /// Registers a kind and the settings a source of that kind may have.
    #[must_use]
    pub fn with_settings(
        mut self,
        kind: &str,
        settings: SettingRules<'static>,
        factory: impl ConnectorFactory + 'static,
    ) -> Self {
        let factory = Arc::new(factory);
        self.0.insert(kind.to_owned(), Kind { factory, settings });
        self
    }

    /// The settings of a kind. One that is not registered has none.
    pub(crate) fn settings(&self, kind: &str) -> SettingRules<'static> {
        self.0.get(kind).map(|k| k.settings).unwrap_or_default()
    }
}

/// Keeps a connector to its own source.
struct SourceSink {
    source_id: String,
    store: Store,
}

impl ObservationSink for SourceSink {
    fn apply(&self, batch: ObservationBatch) -> Result<Applied, SinkError> {
        if batch.source_id != self.source_id {
            return Err(SinkError::Rejected {
                reason: "the batch names another source".into(),
            });
        }
        self.store.apply(batch)
    }

    fn checkpoint(&self, source_id: &str) -> Result<Option<Vec<u8>>, SinkError> {
        if source_id != self.source_id {
            return Err(SinkError::Rejected {
                reason: "the checkpoint belongs to another source".into(),
            });
        }
        self.store.checkpoint(source_id)
    }
}

struct Running {
    revision: u64,
    stop: CancellationToken,
    task: JoinHandle<()>,
}

pub(crate) struct Supervisor {
    pub store: Store,
    pub connectors: Connectors,
    pub credentials_dir: PathBuf,
    /// Signalled after a source definition changed.
    pub changed: Arc<Notify>,
}

impl Supervisor {
    /// Runs until `shutdown`, then stops every connector.
    pub async fn run(self, shutdown: CancellationToken) {
        let mut running: HashMap<String, Running> = HashMap::new();
        loop {
            let retry = match self.sources().await {
                Ok(sources) => {
                    self.reconcile(&mut running, sources).await;
                    None
                }
                Err(error) => {
                    tracing::error!(%error, "source definitions could not be read");
                    Some(FIRST_RESTART_DELAY)
                }
            };
            let pause = async {
                match retry {
                    Some(delay) => tokio::time::sleep(delay).await,
                    None => std::future::pending().await,
                }
            };
            tokio::select! {
                () = shutdown.cancelled() => break,
                () = self.changed.notified() => {}
                () = pause => {}
            }
        }
        stop_all(running.into_values().collect()).await;
    }

    async fn sources(&self) -> Result<Vec<Source>, StoreError> {
        let store = self.store.clone();
        tokio::task::spawn_blocking(move || store.sources(&Cancel::default()))
            .await
            .unwrap_or_else(|_| Err(StoreError::Unavailable("a read did not finish".into())))
    }

    async fn reconcile(&self, running: &mut HashMap<String, Running>, sources: Vec<Source>) {
        let wanted: HashMap<&str, &Source> = sources
            .iter()
            .filter(|s| s.enabled)
            .map(|s| (s.id.as_str(), s))
            .collect();
        // Every old instance has ended before a new one starts, so one source
        // never has two connectors.
        let outdated: Vec<String> = running
            .iter()
            .filter(|(id, r)| {
                wanted
                    .get(id.as_str())
                    .is_none_or(|s| s.revision != r.revision)
            })
            .map(|(id, _)| id.clone())
            .collect();
        stop_all(
            outdated
                .iter()
                .filter_map(|id| running.remove(id))
                .collect(),
        )
        .await;

        let mut wait = Duration::ZERO;
        for (id, source) in wanted {
            if running.contains_key(id) {
                continue;
            }
            let stop = CancellationToken::new();
            let task = tokio::spawn(keep_running(
                self.connectors
                    .0
                    .get(&source.connector)
                    .map(|k| k.factory.clone()),
                source.clone(),
                self.store.clone(),
                self.credentials_dir.clone(),
                stop.clone(),
                wait,
            ));
            wait += START_INTERVAL;
            running.insert(
                id.to_owned(),
                Running {
                    revision: source.revision,
                    stop,
                    task,
                },
            );
        }
    }
}

async fn stop_all(instances: Vec<Running>) {
    for instance in &instances {
        instance.stop.cancel();
    }
    let deadline = tokio::time::Instant::now() + STOP_GRACE;
    for mut instance in instances {
        if tokio::time::timeout_at(deadline, &mut instance.task)
            .await
            .is_err()
        {
            tracing::warn!("a connector did not stop in time and was ended");
            instance.task.abort();
            let _ = instance.task.await;
        }
    }
}

fn report(store: &Store, source_id: &str, phase: SourcePhase) {
    let at = SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .ok()
        .and_then(|d| i64::try_from(d.as_nanos()).ok())
        .unwrap_or(0);
    store.report(source_id, phase, at);
}

fn degraded(error_class: &str) -> SourcePhase {
    SourcePhase::Degraded {
        error_class: error_class.into(),
    }
}

/// Ends the connector's task when the supervisor ends this one.
struct AbortOnDrop(tokio::task::AbortHandle);

impl Drop for AbortOnDrop {
    fn drop(&mut self) {
        self.0.abort();
    }
}

async fn keep_running(
    factory: Option<Arc<dyn ConnectorFactory>>,
    source: Source,
    store: Store,
    credentials_dir: PathBuf,
    stop: CancellationToken,
    wait: Duration,
) {
    let (source_id, connector) = (source.id.clone(), source.connector.clone());
    let Some(factory) = factory else {
        tracing::warn!(source_id, connector, "no connector of this kind exists");
        report(&store, &source_id, degraded("unsupported"));
        return;
    };
    // The last run may have ended as live; that is no longer true.
    report(&store, &source_id, SourcePhase::Connecting);
    tokio::select! {
        () = stop.cancelled() => return,
        () = tokio::time::sleep(wait) => {}
    }
    let mut delay = FIRST_RESTART_DELAY;
    while !stop.is_cancelled() {
        report(&store, &source_id, SourcePhase::Connecting);
        tracing::info!(source_id, connector, "connector starting");
        let started = tokio::time::Instant::now();
        let context = ConnectorContext {
            source: source.clone(),
            sink: Arc::new(SourceSink {
                source_id: source_id.clone(),
                store: store.clone(),
            }),
            status: Arc::new(store.clone()),
            credentials_dir: credentials_dir.clone(),
            shutdown: stop.clone(),
        };
        // A task of its own, so that a panic ends the connector and not the
        // supervision of it. `start` runs inside it for the same reason.
        let factory = factory.clone();
        let task = tokio::spawn(async move { factory.start(context).await });
        let _guard = AbortOnDrop(task.abort_handle());
        let outcome = task.await;
        if stop.is_cancelled() {
            break;
        }
        let error_class = if outcome.is_ok() { "ended" } else { "panic" };
        tracing::error!(
            source_id,
            connector,
            error_class,
            "connector ended by itself"
        );
        report(&store, &source_id, degraded(error_class));
        if started.elapsed() >= HEALTHY_AFTER {
            delay = FIRST_RESTART_DELAY;
        }
        tokio::select! {
            () = stop.cancelled() => break,
            () = tokio::time::sleep(delay) => {}
        }
        delay = (delay * 2).min(MAX_RESTART_DELAY);
    }
    tracing::info!(source_id, connector, "connector stopped");
}
