// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! A daemon in a temporary directory, clients for its sockets, and builders
//! for requests.

// Each test binary uses its own part of this module.
#![allow(dead_code)]

use std::error::Error;
use std::future::Future;
use std::path::{Path, PathBuf};
use std::time::Duration;

use hyper_util::rt::TokioIo;
use kadupul_graph_core::observation::*;
use kadupul_graph_core::value::{Facet, Value};
use kadupul_graph_proto::v1;
use kadupul_graph_proto::v1::graph_admin_client::GraphAdminClient;
use kadupul_graph_proto::v1::graph_read_client::GraphReadClient;
use kadupul_graph_store::StoreOptions;
use kadupul_graphd::{ADMIN_SOCKET, Config, Connectors, Daemon, Limits, READ_SOCKET, start_with};
use tokio::net::UnixStream;
use tokio_util::sync::CancellationToken;
use tonic::transport::{Channel, Endpoint};
use tower::service_fn;

pub type TestResult<T = ()> = Result<T, Box<dyn Error + Send + Sync>>;

pub const NODE: &str = "ietf.network/Node";
pub const INTERFACE: &str = "openconfig.interfaces/Interface";

pub struct Fixture {
    // Kept for its lifetime: dropping it removes the files.
    pub dir: tempfile::TempDir,
    pub config: Config,
    pub connectors: Connectors,
    pub options: StoreOptions,
    pub shutdown: CancellationToken,
}

impl Fixture {
    pub fn new() -> TestResult<Self> {
        let dir = tempfile::tempdir()?;
        let config = Config {
            data_dir: dir.path().join("data"),
            runtime_dir: dir.path().join("run"),
            credentials_dir: dir.path().join("credentials"),
            providers_dir: providers_dir(),
            read_uids: Vec::new(),
            admin_uids: Vec::new(),
            limits: Limits::default(),
            log: kadupul_graphd::Log::default(),
        };
        Ok(Self {
            options: StoreOptions::new(&config.data_dir),
            dir,
            config,
            connectors: Connectors::default(),
            shutdown: CancellationToken::new(),
        })
    }

    /// Starts a daemon, again with the same files after an earlier one ended.
    pub async fn start(&mut self) -> TestResult<Daemon> {
        self.shutdown = CancellationToken::new();
        Ok(start_with(
            &self.config,
            self.connectors.clone(),
            self.options.clone(),
            self.shutdown.clone(),
        )
        .await?)
    }

    pub async fn stop(&self, daemon: Daemon) -> TestResult {
        self.shutdown.cancel();
        Ok(daemon.wait().await?)
    }

    pub fn read_socket(&self) -> PathBuf {
        self.config.runtime_dir.join(READ_SOCKET)
    }

    pub fn admin_socket(&self) -> PathBuf {
        self.config.runtime_dir.join(ADMIN_SOCKET)
    }

    pub async fn reader(&self) -> TestResult<GraphReadClient<Channel>> {
        Ok(GraphReadClient::new(channel(&self.read_socket()).await?))
    }

    pub async fn admin(&self) -> TestResult<GraphAdminClient<Channel>> {
        Ok(GraphAdminClient::new(channel(&self.admin_socket()).await?))
    }
}

pub fn providers_dir() -> PathBuf {
    Path::new(env!("CARGO_MANIFEST_DIR")).join("../../providers")
}

pub async fn channel(socket: &Path) -> TestResult<Channel> {
    let socket = socket.to_owned();
    // The address is unused: the connector always opens the socket.
    Ok(Endpoint::from_static("http://localhost")
        .connect_with_connector(service_fn(move |_| {
            let socket = socket.clone();
            async move { UnixStream::connect(socket).await.map(TokioIo::new) }
        }))
        .await?)
}

/// Repeats a check until it holds or ten seconds passed.
pub async fn eventually<F>(what: &str, mut check: impl FnMut() -> F) -> TestResult
where
    F: Future<Output = TestResult<bool>>,
{
    for _ in 0..400 {
        if check().await? {
            return Ok(());
        }
        tokio::time::sleep(Duration::from_millis(25)).await;
    }
    Err(format!("did not happen in time: {what}").into())
}

pub fn allow(scope: &str, policy_version: u64) -> Option<v1::AccessContext> {
    Some(v1::AccessContext {
        principal: "user:1".into(),
        grants: vec![v1::ScopeGrant {
            scope_id: scope.into(),
            effect: v1::Effect::Allow.into(),
            inherit: true,
        }],
        request_id: "r1".into(),
        policy_version,
    })
}

pub fn scope_request(parent: &str, name: &str) -> v1::CreateScopeRequest {
    v1::CreateScopeRequest {
        actor: Some(v1::Actor {
            principal: "user:1".into(),
            request_id: "r1".into(),
        }),
        idempotency_key: format!("scope-{parent}-{name}"),
        parent_id: parent.into(),
        name: name.into(),
        kind: "site".into(),
    }
}

pub fn source(name: &str, connector: &str, scope: &str, enabled: bool) -> v1::Source {
    v1::Source {
        name: name.into(),
        connector: connector.into(),
        scope_id: scope.into(),
        enabled,
        ..Default::default()
    }
}

pub fn source_request(key: &str, source: v1::Source) -> v1::UpsertSourceRequest {
    v1::UpsertSourceRequest {
        actor: None,
        idempotency_key: key.into(),
        source: Some(source),
    }
}

/// Creates a scope and a source in it, and returns both ids.
pub async fn seed(
    admin: &mut GraphAdminClient<Channel>,
    connector: &str,
) -> TestResult<(String, String)> {
    let scope = admin.create_scope(scope_request("", "lab")).await?;
    let scope = scope.into_inner().scope.ok_or("no scope")?.id;
    let request = source_request("source", source("src", connector, &scope, true));
    let source = admin.upsert_source(request).await?;
    let source = source.into_inner().source.ok_or("no source")?.id;
    Ok((scope, source))
}

fn key(resource_type: &str, value: &str, authority: Authority) -> AliasKey {
    AliasKey {
        provider: "openconfig".into(),
        authority,
        resource_type: resource_type.into(),
        kind: if resource_type == NODE {
            "target"
        } else {
            "yang-key"
        }
        .into(),
        value: value.into(),
        incarnation: String::new(),
    }
}

/// A node with one interface for each value, which becomes its `last-change`.
pub fn interfaces(source: &str, batch_key: &str, values: &[u64]) -> ObservationBatch {
    let node = key(NODE, "sw1", Authority::Source);
    let upsert = |key, parent, name: &str, properties| ResourceObservation {
        key,
        other_aliases: Vec::new(),
        schema_version: "phase1".into(),
        parent,
        observed_at_ns: 100,
        change: ResourceChange::Upsert {
            name: name.into(),
            properties,
        },
    };
    let mut resources = vec![upsert(node.clone(), None, "sw1", Vec::new())];
    resources.extend(values.iter().enumerate().map(|(i, value)| {
        let name = format!("Ethernet{i}");
        upsert(
            key(
                INTERFACE,
                &name,
                Authority::Resource(Box::new(node.clone())),
            ),
            Some(node.clone()),
            &name,
            vec![PropertyObservation {
                name: "last-change".into(),
                facet: Facet::ObservedState,
                value: PropertyValue::Present(Value::Uint(*value)),
                schema_path: "/interfaces/interface/state/last-change".into(),
                source_time_ns: 100,
            }],
        )
    }));
    ObservationBatch {
        source_id: source.into(),
        idempotency_key: batch_key.into(),
        received_at_ns: 1_000,
        scan: ScanMarker::Delta,
        resources,
        relationships: Vec::new(),
        checkpoint: None,
    }
}
