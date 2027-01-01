// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Keeps one source synchronized: connect, subscribe, deliver, and on any
//! failure back off and start again. A failure never produces a deletion.

use std::convert::Infallible;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use kadupul_gnmi_proto::gnmi;
use kadupul_gnmi_proto::gnmi::subscribe_response::Response;
use kadupul_graph_core::observation::{
    ObservationBatch, ObservationSink, ScanMarker, SinkError, SourcePhase, SourceStatusSink,
};
use tokio::sync::mpsc;
use tokio_util::sync::CancellationToken;

use crate::batch::{Batcher, decode_checkpoint, now_ns};
use crate::client::{GnmiClient, Timeouts};
use crate::credentials::Credentials;
use crate::error::{ClientError, ErrorClass};
use crate::project::Projection;
use crate::{DEFAULT_ORIGIN, GnmiSourceConfig};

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

struct Job {
    batch: ObservationBatch,
    /// The source is live once this one is applied.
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
        loop {
            let sink = Arc::clone(&self.sink);
            let source_id = self.config.source_id.clone();
            match tokio::task::spawn_blocking(move || sink.checkpoint(&source_id)).await {
                Ok(Ok(checkpoint)) => return checkpoint.map_or(0, |c| decode_checkpoint(&c)),
                _ => {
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

    /// One connection. Returns whether it reached `Live`.
    async fn session(&self, generation: u64) -> bool {
        let (queue, jobs) = mpsc::channel(self.limits.queue);
        let failed = AtomicBool::new(false);
        let read = async {
            let Err(error) = self.read(generation, queue).await;
            failed.store(true, Ordering::SeqCst);
            tracing::warn!(
                source_id = %self.config.source_id,
                error = %error,
                "gNMI session ended"
            );
            self.degraded(error.class);
        };
        // Data already received is still delivered after the stream fails.
        let (_, live) = tokio::join!(read, self.write(jobs, &failed));
        live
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
                    for batch in batcher.push(observations, notification.timestamp) {
                        let job = Job {
                            batch,
                            closes_snapshot: false,
                        };
                        queue.send(job).await.map_err(|_| STOPPED)?;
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
                    let job = Job {
                        batch: batcher.sync(projection.invalid == 0),
                        closes_snapshot: true,
                    };
                    queue.send(job).await.map_err(|_| STOPPED)?;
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

    async fn write(&self, mut jobs: mpsc::Receiver<Job>, failed: &AtomicBool) -> bool {
        let mut live = false;
        let mut rejected_in_snapshot = false;
        let mut report_recovery = false;
        while let Some(mut job) = jobs.recv().await {
            // A snapshot with a rejected part must not be declared complete:
            // the engine would retire what it never stored.
            if rejected_in_snapshot
                && let ScanMarker::SnapshotComplete { generation, .. } = job.batch.scan
            {
                job.batch.scan = ScanMarker::SnapshotPart { generation };
                job.batch.idempotency_key.push_str("-partial");
            }
            if self.deliver(job.batch).await {
                live |= job.closes_snapshot;
                if (job.closes_snapshot || (live && report_recovery))
                    && !failed.load(Ordering::SeqCst)
                {
                    self.report(SourcePhase::Live);
                    report_recovery = false;
                }
            } else {
                rejected_in_snapshot |= !live;
                live |= job.closes_snapshot;
                report_recovery = true;
                self.degraded(ErrorClass::Protocol);
            }
        }
        live
    }

    /// Applies one batch, retrying it unchanged until the engine accepts or
    /// rejects it. False means rejected.
    async fn deliver(&self, batch: ObservationBatch) -> bool {
        let mut attempt = 0;
        loop {
            let sink = Arc::clone(&self.sink);
            let next = batch.clone();
            match tokio::task::spawn_blocking(move || sink.apply(next)).await {
                Ok(Ok(_)) => return true,
                Ok(Err(SinkError::Rejected { .. })) => {
                    tracing::error!(
                        source_id = %self.config.source_id,
                        idempotency_key = %batch.idempotency_key,
                        "engine rejected a batch"
                    );
                    return false;
                }
                Ok(Err(SinkError::Unavailable { .. } | SinkError::Backpressure)) | Err(_) => {
                    tokio::time::sleep(self.config.backoff.delay(attempt)).await;
                    attempt = attempt.saturating_add(1);
                }
            }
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
