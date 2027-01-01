// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! A local gNMI target for tests: TLS only, metadata authentication, a
//! scripted OpenConfig data tree and a deterministic clock.

pub mod control;
pub mod path;
pub mod render;
pub mod scenario;
pub mod schema;
pub mod service;
pub mod sim;
pub mod tls;

use std::net::SocketAddr;
use std::path::PathBuf;

use kadupul_gnmi_proto::gnmi::g_nmi_server::GNmiServer;
use tokio::net::TcpListener;
use tokio_stream::wrappers::TcpListenerStream;
use tonic::transport::{Identity, Server, ServerTlsConfig};

/// Everything needed to start a target.
#[derive(Debug)]
pub struct Options {
    pub scenario: scenario::Scenario,
    pub state_dir: PathBuf,
    pub credentials: service::Credentials,
    pub listen: SocketAddr,
    pub control: PathBuf,
    pub extra_sans: Vec<String>,
}

/// A running target. Dropping it does not stop it; call [`Running::stop`].
#[derive(Debug)]
pub struct Running {
    pub address: SocketAddr,
    pub control: PathBuf,
    pub sim: std::sync::Arc<sim::Sim>,
    tasks: Vec<tokio::task::JoinHandle<()>>,
}

impl Running {
    pub fn stop(self) {
        for task in self.tasks {
            task.abort();
        }
    }
}

/// Starts the gNMI server and the control channel.
///
/// # Errors
///
/// Returns an error for a bad scenario or an address that cannot be bound.
pub async fn start(options: Options) -> Result<Running, Box<dyn std::error::Error + Send + Sync>> {
    let identity = tls::load_or_create(&options.state_dir, &options.extra_sans)?;
    let sim = sim::Sim::new(options.scenario)?;
    let control_listener = control::bind(&options.control)?;
    let listener = TcpListener::bind(options.listen).await?;
    let address = listener.local_addr()?;
    let service = GNmiServer::new(service::Target {
        sim: std::sync::Arc::clone(&sim),
        credentials: options.credentials,
    });
    let router = Server::builder()
        .tls_config(
            ServerTlsConfig::new().identity(Identity::from_pem(identity.certificate, identity.key)),
        )?
        .add_service(service);
    let server = tokio::spawn(async move {
        // The listener lives as long as the task; a serve error ends it.
        let _ = router
            .serve_with_incoming(TcpListenerStream::new(listener))
            .await;
    });
    let control = tokio::spawn(control::serve(
        control_listener,
        std::sync::Arc::clone(&sim),
    ));
    Ok(Running {
        address,
        control: options.control,
        sim,
        tasks: vec![server, control],
    })
}
