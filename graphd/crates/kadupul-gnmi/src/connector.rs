// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Keeps one source synchronized: connect, subscribe, deliver, and on any
//! failure back off and start again. A failure never produces a deletion.

use std::convert::Infallible;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant};

use kadupul_gnmi_proto::gnmi;
use kadupul_gnmi_proto::gnmi::subscribe_response::Response;
use kadupul_graph_core::observation::{
    AdvertisedModel, ObservationBatch, ObservationSink, SinkError, SourcePhase, SourceStatusSink,
};
use tokio::sync::mpsc;
use tokio_util::sync::CancellationToken;

use crate::batch::{Batcher, decode_checkpoint, now_ns};
use crate::client::{GnmiClient, Timeouts};
use crate::credentials::Credentials;
use crate::error::{ClientError, ErrorClass};
use crate::project::{LONG_KEY_REASON, Projection};
use crate::{Backoff, DEFAULT_ORIGIN, GnmiSourceConfig};

#[derive(Debug, Clone, Copy)]
pub(crate) struct Limits {
    pub timeouts: Timeouts,
    /// Longest silence tolerated before `sync_response`. Afterwards an
    /// ON_CHANGE stream is rightly silent, and HTTP/2 pings find a dead peer.
    pub sync_idle: Duration,
    pub batch: usize,
    /// Batches read ahead of the sink. A full queue stops reading the stream.
    pub queue: usize,
}

impl Default for Limits {
    fn default() -> Self {
        Self {
            timeouts: Timeouts::default(),
            sync_idle: Duration::from_secs(120),
            batch: 500,
            queue: 4,
        }
    }
}

/// Synchronizes the source until `shutdown` is cancelled.
pub async fn run_source(
    config: GnmiSourceConfig,
    sink: Arc<dyn ObservationSink>,
    status: Arc<dyn SourceStatusSink>,
    shutdown: CancellationToken,
) {
    let source = Source {
        config,
        sink,
        status,
        limits: Limits::default(),
    };
    source.run(shutdown).await;
}

/// How often a source that cannot reach its engine says so.
const WARN_EVERY: Duration = Duration::from_secs(60);
/// Bounds what a target's own statement about itself can make us keep.
/// Delay while the engine is busy with other batches. It is short and apart
/// from the reconnect and outage backoffs: the engine is healthy and a turn
/// comes soon.
pub(crate) const BACKPRESSURE: Backoff = Backoff {
    initial: Duration::from_millis(20),
    max: Duration::from_millis(200),
};
/// Part of what the target sent could not be used.
const INCOMPLETE: ClientError = ClientError::new(
    ErrorClass::Protocol,
    "data from the target could not be used",
);
const MAX_MODELS: usize = 4_096;
const MAX_MODEL_TEXT: usize = 256;

fn clipped(mut text: String) -> String {
    let mut end = MAX_MODEL_TEXT.min(text.len());
    while !text.is_char_boundary(end) {
        end -= 1;
    }
    text.truncate(end);
    text
}

/// At most one warning in `WARN_EVERY`.
#[derive(Default)]
struct Warnings(Option<Instant>);

impl Warnings {
    fn due(&mut self) -> bool {
        let due = self.0.is_none_or(|at| at.elapsed() >= WARN_EVERY);
        if due {
            self.0 = Some(Instant::now());
        }
        due
    }
}

enum Delivery {
    Applied,
    /// The engine will never take this batch.
    Refused(String),
    /// The engine panicked on it.
    Failed,
}

struct Job {
    batch: ObservationBatch,
    /// A complete snapshot: the source is live once this one is applied.
    closes_snapshot: bool,
}

pub(crate) struct Source {
    pub config: GnmiSourceConfig,
    pub sink: Arc<dyn ObservationSink>,
    pub status: Arc<dyn SourceStatusSink>,
    pub limits: Limits,
}

impl Source {
    pub(crate) async fn run(&self, shutdown: CancellationToken) {
        tokio::select! {
            () = shutdown.cancelled() => {}
            () = self.synchronize() => {}
        }
    }

    async fn synchronize(&self) {
        let mut generation = self.stored_generation().await;
        let mut attempt = 0;
        loop {
            generation = generation.saturating_add(1);
            self.report(SourcePhase::Connecting);
            if self.session(generation).await {
                attempt = 0;
            }
            tokio::time::sleep(self.config.backoff.delay(attempt)).await;
            attempt = attempt.saturating_add(1);
        }
    }

    async fn stored_generation(&self) -> u64 {
        let mut attempt = 0;
        let mut warnings = Warnings::default();
        loop {
            let sink = Arc::clone(&self.sink);
            let source_id = self.config.source_id.clone();
            match tokio::task::spawn_blocking(move || sink.checkpoint(&source_id)).await {
                Ok(Ok(checkpoint)) => return checkpoint.map_or(0, |c| decode_checkpoint(&c)),
                _ => {
                    if warnings.due() {
                        tracing::warn!(
                            source_id = %self.config.source_id,
                            class = "unavailable",
                            "engine cannot return the checkpoint; retrying"
                        );
                    }
                    self.report(SourcePhase::Connecting);
                    tokio::time::sleep(self.config.backoff.delay(attempt)).await;
                    attempt = attempt.saturating_add(1);
                }
            }
        }
    }

    fn report(&self, phase: SourcePhase) {
        self.status.report(&self.config.source_id, phase, now_ns());
    }

    fn degraded(&self, class: ErrorClass) {
        self.report(SourcePhase::Degraded {
            error_class: class.as_str().to_owned(),
        });
    }

    /// One connection. Returns whether the backoff may start again: it may
    /// when the source was live and nothing was discarded.
    async fn session(&self, generation: u64) -> bool {
        let (queue, jobs) = mpsc::channel(self.limits.queue);
        let failed = AtomicBool::new(false);
        let discarded = AtomicBool::new(false);
        let read = async {
            let Err(error) = self.read(generation, queue).await;
            failed.store(true, Ordering::SeqCst);
            discarded.store(error == INCOMPLETE, Ordering::SeqCst);
            tracing::warn!(
                source_id = %self.config.source_id,
                error = %error,
                "gNMI session ended"
            );
            self.degraded(error.class);
        };
        let write = self.write(jobs, &failed);
        tokio::pin!(write);
        let live = tokio::select! {
            // The writer ends first only when it gave up, and dropping the
            // reader then cancels the subscription.
            healthy = &mut write => healthy,
            // Data already received is still delivered after the stream fails.
            () = read => write.await,
        };
        live && !discarded.load(Ordering::SeqCst)
    }

    async fn read(
        &self,
        generation: u64,
        queue: mpsc::Sender<Job>,
    ) -> Result<Infallible, ClientError> {
        const ENDED: ClientError = ClientError::new(ErrorClass::Protocol, "the subscription ended");
        const STOPPED: ClientError =
            ClientError::new(ErrorClass::Protocol, "the batch writer stopped");

        let reference = self.config.credential_ref.clone();
        let directory = self.config.credentials_dir.clone();
        let credentials =
            tokio::task::spawn_blocking(move || Credentials::load(&reference, &directory))
                .await
                .map_err(|_| {
                    ClientError::new(ErrorClass::Credentials, "credential loading failed")
                })??;
        let mut client =
            GnmiClient::connect_with(&self.config.endpoint, &credentials, self.limits.timeouts)
                .await?;
        let capabilities = client.capabilities().await?;
        let models = capabilities
            .models
            .iter()
            .take(MAX_MODELS)
            .map(|model| AdvertisedModel {
                name: clipped(model.name.clone()),
                organization: clipped(model.organization.clone()),
                version: clipped(model.version.clone()),
            })
            .collect();
        self.status
            .advertised(&self.config.source_id, models, now_ns());
        tracing::info!(
            source_id = %self.config.source_id,
            models = capabilities.models.len(),
            encodings = capabilities.encodings.len(),
            "gNMI capabilities received"
        );
        if !capabilities.encodings.contains(&gnmi::Encoding::JsonIetf) {
            return Err(ClientError::new(
                ErrorClass::Protocol,
                "target does not offer JSON_IETF",
            ));
        }
        self.report(SourcePhase::Synchronizing);
        let mut stream = client.subscribe(subscriptions(&self.config)).await?;

        let mut projection = Projection::new(&self.config);
        let mut batcher = Batcher::new(&self.config, generation, self.limits.batch);
        let mut synced = false;
        let mut reported_long_key = false;
        loop {
            let message = if synced {
                stream.message().await
            } else {
                tokio::time::timeout(self.limits.sync_idle, stream.message())
                    .await
                    .map_err(|_| {
                        ClientError::new(ErrorClass::Timeout, "initial synchronization stalled")
                    })?
            };
            let message = message
                .map_err(|status| ClientError::from_status(&status))?
                .ok_or(ENDED)?;
            match message.response {
                Some(Response::Update(notification)) => {
                    let observations = projection.apply(&notification)?;
                    if projection.long_keys > 0 && !reported_long_key {
                        reported_long_key = true;
                        self.status
                            .refused(&self.config.source_id, LONG_KEY_REASON, now_ns());
                    }
                    for batch in batcher.push(observations) {
                        let job = Job {
                            batch,
                            closes_snapshot: false,
                        };
                        queue.send(job).await.map_err(|_| STOPPED)?;
                    }
                    // A change that was lost is only recovered by reading
                    // everything again. During the snapshot this waits for
                    // its end, so that the rest of it is delivered.
                    if synced && projection.invalid > 0 {
                        return Err(INCOMPLETE);
                    }
                }
                Some(Response::SyncResponse(true)) if !synced => {
                    synced = true;
                    tracing::info!(
                        source_id = %self.config.source_id,
                        ignored = projection.ignored,
                        invalid = projection.invalid,
                        "gNMI initial synchronization received"
                    );
                    let complete = projection.invalid == 0;
                    let job = Job {
                        batch: batcher.sync(complete),
                        closes_snapshot: complete,
                    };
                    queue.send(job).await.map_err(|_| STOPPED)?;
                    // A partial snapshot: degraded, reconnect and resync.
                    if !complete {
                        return Err(INCOMPLETE);
                    }
                }
                #[allow(deprecated)]
                Some(Response::Error(_)) => {
                    return Err(ClientError::new(
                        ErrorClass::Protocol,
                        "target reported a subscription error",
                    ));
                }
                Some(Response::SyncResponse(_)) | None => {}
            }
        }
    }

    /// Delivers until the reader is done, or until data has to be discarded.
    /// Only an accepted complete snapshot makes the source live.
    async fn write(&self, mut jobs: mpsc::Receiver<Job>, failed: &AtomicBool) -> bool {
        let mut live = false;
        let mut warnings = Warnings::default();
        while let Some(job) = jobs.recv().await {
            match self.deliver(job.batch, &mut warnings).await {
                Delivery::Applied => {}
                Delivery::Refused(reason) => {
                    self.status
                        .refused(&self.config.source_id, &reason, now_ns());
                    self.degraded(ErrorClass::Protocol);
                    return false;
                }
                Delivery::Failed => {
                    self.degraded(ErrorClass::Internal);
                    return false;
                }
            }
            if job.closes_snapshot && !failed.load(Ordering::SeqCst) {
                live = true;
                self.report(SourcePhase::Live);
            }
        }
        live
    }

    /// Applies one batch, keeping it and retrying it unchanged for as long as
    /// the engine cannot commit.
    async fn deliver(&self, batch: ObservationBatch, warnings: &mut Warnings) -> Delivery {
        let (mut outages, mut pushbacks) = (0, 0);
        loop {
            let sink = Arc::clone(&self.sink);
            let next = batch.clone();
            let (class, delay) = match tokio::task::spawn_blocking(move || sink.apply(next)).await {
                Ok(Ok(_)) => return Delivery::Applied,
                Ok(Err(SinkError::Rejected { reason })) => {
                    // The contract keeps values, keys and addresses out of
                    // the reason.
                    tracing::error!(
                        source_id = %self.config.source_id,
                        reason = %reason,
                        "engine refused a batch; resynchronizing"
                    );
                    return Delivery::Refused(reason);
                }
                Err(_) => {
                    tracing::error!(
                        source_id = %self.config.source_id,
                        class = "internal",
                        "applying a batch panicked; resynchronizing"
                    );
                    return Delivery::Failed;
                }
                Ok(Err(SinkError::Unavailable { .. })) => {
                    let delay = self.config.backoff.delay(outages);
                    outages = u32::saturating_add(outages, 1);
                    ("unavailable", delay)
                }
                Ok(Err(SinkError::Backpressure)) => {
                    let delay = BACKPRESSURE.delay(pushbacks);
                    pushbacks = u32::saturating_add(pushbacks, 1);
                    ("backpressure", delay)
                }
            };
            if warnings.due() {
                tracing::warn!(
                    source_id = %self.config.source_id,
                    class,
                    "engine cannot commit; keeping the batch and retrying"
                );
            }
            tokio::time::sleep(delay).await;
        }
    }
}

fn subscriptions(config: &GnmiSourceConfig) -> gnmi::SubscriptionList {
    let elem = |name: &str| gnmi::PathElem {
        name: name.to_owned(),
        ..Default::default()
    };
    let origin = if config.origin.is_empty() {
        DEFAULT_ORIGIN
    } else {
        &config.origin
    };
    // gNMI 2.7: a prefix, when sent, carries the origin, and a request never
    // names an origin in both the prefix and a path.
    gnmi::SubscriptionList {
        prefix: Some(gnmi::Path {
            origin: origin.to_owned(),
            target: config.target.clone(),
            ..Default::default()
        }),
        subscription: vec![gnmi::Subscription {
            path: Some(gnmi::Path {
                elem: vec![elem("interfaces"), elem("interface")],
                ..Default::default()
            }),
            mode: gnmi::SubscriptionMode::OnChange.into(),
            ..Default::default()
        }],
        mode: gnmi::subscription_list::Mode::Stream.into(),
        encoding: gnmi::Encoding::JsonIetf.into(),
        ..Default::default()
    }
}
