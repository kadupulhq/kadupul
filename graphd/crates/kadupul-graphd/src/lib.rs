// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The Kadupul Graph daemon as a library.
//!
//! [`start`] opens the store, starts the connectors and serves the contract on
//! two Unix sockets. The binary is a thin wrapper around it; the tests run it
//! in process. A connector kind is added by passing it in [`Connectors`].

mod config;
mod service;
mod socket;
mod supervisor;
mod token;

use std::sync::Arc;
use std::time::Duration;

use kadupul_graph_proto::v1::graph_admin_server::GraphAdminServer;
use kadupul_graph_proto::v1::graph_read_server::GraphReadServer;
use kadupul_graph_proto::v1::schema_registry_server::SchemaRegistryServer;
use kadupul_graph_store::{Store, StoreOptions};
use tokio::sync::Notify;
use tokio::task::JoinHandle;
use tokio_util::sync::CancellationToken;
use tonic::transport::Server;
use tonic_web::GrpcWebLayer;

pub use config::{Config, Level, Limits, Log};
pub use kadupul_graph_store::SettingRules;
pub use supervisor::{ConnectorContext, ConnectorFactory, ConnectorFuture, Connectors};

use service::GraphService;
use socket::{DirLock, Published, accept, check_mode, create_dir, own_uid, prepare};
use supervisor::Supervisor;

pub const READ_SOCKET: &str = "graphd.sock";
pub const ADMIN_SOCKET: &str = "graphd-admin.sock";

/// Calls one connection may have in progress.
const MAX_CALLS_PER_CONNECTION: u32 = 64;
/// How long calls in progress may take to finish after a stop request.
const DRAIN_GRACE: Duration = Duration::from_secs(10);

/// Why the daemon did not start or stopped. The text is for the operator.
#[derive(Debug)]
pub struct Error(String);

impl Error {
    pub(crate) fn new(text: impl Into<String>) -> Self {
        Self(text.into())
    }
}

impl std::fmt::Display for Error {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for Error {}

/// A running daemon. Its sockets accept connections.
#[derive(Debug)]
pub struct Daemon {
    store: Store,
    shutdown: CancellationToken,
    servers: Vec<JoinHandle<Result<(), Error>>>,
    supervisor: JoinHandle<()>,
    // Dropped after everything above has ended.
    _sockets: Vec<Published>,
    _locks: Vec<DirLock>,
}

/// Starts the daemon. When this returns, the store is recovered and both
/// sockets are reachable.
pub async fn start(
    config: &Config,
    connectors: Connectors,
    shutdown: CancellationToken,
) -> Result<Daemon, Error> {
    start_with(
        config,
        connectors,
        StoreOptions::new(&config.data_dir),
        shutdown,
    )
    .await
}

/// [`start`] with store options a configuration file does not offer.
pub async fn start_with(
    config: &Config,
    connectors: Connectors,
    options: StoreOptions,
    shutdown: CancellationToken,
) -> Result<Daemon, Error> {
    let registry = Arc::new(config.registry()?);
    create_dir(&config.data_dir, 0o700)?;
    create_dir(&config.runtime_dir, 0o750)?;
    // Before anything in them is read or written. The store holds the whole
    // graph and the key of the page tokens; the runtime directory decides who
    // can reach, or replace, a socket.
    check_mode(&config.data_dir, "data_dir", 0o077)?;
    check_mode(&config.runtime_dir, "runtime_dir", 0o007)?;
    let mut locks = vec![DirLock::take(&config.data_dir)?];
    if config.runtime_dir != config.data_dir {
        locks.push(DirLock::take(&config.runtime_dir)?);
    }
    let own_uid = own_uid()?;
    let admit = |uids: &[u32]| {
        if uids.is_empty() {
            vec![own_uid]
        } else {
            uids.to_vec()
        }
    };

    let store = tokio::task::spawn_blocking(move || Store::open(options, registry))
        .await
        .map_err(|_| Error::new("opening the store did not finish"))?
        .map_err(|e| Error::new(format!("cannot open the store: {e}")))?;
    tracing::info!(position = store.position(), "store recovered");

    let sources_changed = Arc::new(Notify::new());
    let service = GraphService::new(
        store.clone(),
        config.limits,
        connectors.clone(),
        sources_changed.clone(),
    );
    let read = prepare(&config.runtime_dir, READ_SOCKET)?;
    let admin = prepare(&config.runtime_dir, ADMIN_SOCKET)?;
    let (read, read_file) = read.publish()?;
    let (admin, admin_file) = admin.publish()?;

    let servers = vec![
        serve(
            config,
            service.clone(),
            false,
            read,
            admit(&config.read_uids),
            &shutdown,
        ),
        serve(
            config,
            service,
            true,
            admin,
            admit(&config.admin_uids),
            &shutdown,
        ),
    ];
    let supervisor = Supervisor {
        store: store.clone(),
        connectors,
        credentials_dir: config.credentials_dir.clone(),
        changed: sources_changed,
    };
    let supervisor = tokio::spawn(supervisor.run(shutdown.clone()));
    tracing::info!("serving");
    Ok(Daemon {
        store,
        shutdown,
        servers,
        supervisor,
        _sockets: vec![read_file, admin_file],
        _locks: locks,
    })
}

fn serve(
    config: &Config,
    service: GraphService,
    admin: bool,
    listener: tokio::net::UnixListener,
    allowed: Vec<u32>,
    shutdown: &CancellationToken,
) -> JoinHandle<Result<(), Error>> {
    let limit = config.limits.max_message_bytes;
    let name = if admin { "admin" } else { "read" };
    let incoming = accept(
        listener,
        name,
        allowed,
        config.limits.max_connections,
        shutdown.clone(),
    );
    let mut router = Server::builder()
        // gRPC-Web arrives over HTTP/1.1; native gRPC uses HTTP/2.
        .accept_http1(true)
        .max_concurrent_streams(MAX_CALLS_PER_CONNECTION)
        // Covers receiving the request too. A call answers by itself before
        // this, so it ends only a client that never finishes sending.
        .timeout(config.limits.max_deadline() + Duration::from_secs(1))
        .layer(GrpcWebLayer::new())
        .add_service(
            GraphReadServer::new(service.clone())
                .max_decoding_message_size(limit)
                .max_encoding_message_size(limit),
        )
        .add_service(
            SchemaRegistryServer::new(service.clone())
                .max_decoding_message_size(limit)
                .max_encoding_message_size(limit),
        );
    if admin {
        router = router.add_service(
            GraphAdminServer::new(service)
                .max_decoding_message_size(limit)
                .max_encoding_message_size(limit),
        );
    }
    let shutdown = shutdown.clone();
    tokio::spawn(async move {
        let stopped = shutdown.clone().cancelled_owned();
        // One socket without the other is not a working daemon, so the end of
        // this task, even by a panic, stops everything.
        let _stop = shutdown.drop_guard();
        router
            .serve_with_incoming_shutdown(incoming, stopped)
            .await
            .map_err(|e| Error::new(format!("the {name} socket failed: {e}")))
    })
}

impl Daemon {
    /// The store the daemon serves.
    #[must_use]
    pub fn store(&self) -> &Store {
        &self.store
    }

    /// Runs until the shutdown token is cancelled or a server fails, then
    /// lets calls in progress finish and stops the connectors.
    pub async fn wait(self) -> Result<(), Error> {
        let Self {
            store,
            shutdown,
            mut servers,
            supervisor,
            ..
        } = self;
        let mut outcome = Ok(());
        shutdown.cancelled().await;
        tracing::info!("stopping");
        let deadline = tokio::time::Instant::now() + DRAIN_GRACE;
        for server in &mut servers {
            match tokio::time::timeout_at(deadline, &mut *server).await {
                Ok(Ok(result)) => outcome = outcome.and(result),
                Ok(Err(_)) => outcome = Err(Error::new("a server task failed")),
                Err(_) => {
                    tracing::warn!("calls in progress were ended");
                    server.abort();
                }
            }
        }
        if supervisor.await.is_err() {
            outcome = Err(Error::new("the connector supervisor failed"));
        }
        // Writes the last source states and closes the file, which waits for
        // the disk.
        if tokio::task::spawn_blocking(move || drop(store))
            .await
            .is_err()
        {
            outcome = Err(Error::new("the store did not close"));
        }
        tracing::info!("stopped");
        outcome
    }
}
