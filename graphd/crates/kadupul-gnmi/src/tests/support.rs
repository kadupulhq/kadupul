// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use std::collections::VecDeque;
use std::os::unix::fs::PermissionsExt;
use std::path::{Path, PathBuf};
use std::pin::Pin;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use kadupul_gnmi_proto::gnmi;
use kadupul_gnmi_proto::gnmi::g_nmi_server::{GNmi, GNmiServer};
use kadupul_graph_core::observation::{
    AdvertisedModel, Applied, ObservationBatch, ObservationSink, ResourceChange,
    ResourceObservation, SinkError, SourcePhase, SourceStatusSink,
};
use rcgen::{BasicConstraints, CertificateParams, IsCa, Issuer, KeyPair};
use tokio_stream::Stream;
use tokio_stream::wrappers::{ReceiverStream, TcpListenerStream};
use tokio_util::sync::CancellationToken;
use tonic::transport::{Certificate, Identity, Server, ServerTlsConfig};
use tonic::{Request, Response, Status, Streaming};

use crate::client::Timeouts;
use crate::connector::{Limits, Source};
use crate::{Backoff, GnmiSourceConfig};

pub const USER: &str = "collector-user-7f3a";
pub const PASSWORD: &str = "s3cret-passw0rd-91bc";

pub struct Ca {
    pub pem: String,
    issuer: Issuer<'static, KeyPair>,
}

pub fn ca() -> Ca {
    let key = KeyPair::generate().unwrap();
    let mut params = CertificateParams::new(Vec::new()).unwrap();
    params.is_ca = IsCa::Ca(BasicConstraints::Unconstrained);
    let pem = params.self_signed(&key).unwrap().pem();
    Ca {
        pem,
        issuer: Issuer::new(params, key),
    }
}

impl Ca {
    /// Certificate and key PEM.
    pub fn leaf(&self, expired: bool) -> (String, String) {
        let key = KeyPair::generate().unwrap();
        let names = vec!["localhost".to_owned(), "127.0.0.1".to_owned()];
        let mut params = CertificateParams::new(names).unwrap();
        if expired {
            params.not_before = rcgen::date_time_ymd(2000, 1, 1);
            params.not_after = rcgen::date_time_ymd(2001, 1, 1);
        }
        let cert = params.signed_by(&key, &self.issuer).unwrap();
        (cert.pem(), key.serialize_pem())
    }
}

#[derive(Clone)]
pub enum Step {
    Send(gnmi::SubscribeResponse),
    End,
    Fail(tonic::Code),
}

#[derive(Default)]
pub struct Script {
    pub connections: Mutex<VecDeque<Vec<Step>>>,
    pub subscriptions: Mutex<Vec<gnmi::SubscriptionList>>,
    pub encodings: Mutex<Option<Vec<i32>>>,
    /// One list per Capabilities call; empty means the usual single model.
    pub models: Mutex<VecDeque<Vec<gnmi::ModelData>>>,
}

struct Fake(Arc<Script>);

fn authorize<T>(request: &Request<T>) -> Result<(), Status> {
    let header = |name| request.metadata().get(name).and_then(|v| v.to_str().ok());
    if header("username") == Some(USER) && header("password") == Some(PASSWORD) {
        Ok(())
    } else {
        Err(Status::unauthenticated("no"))
    }
}

#[tonic::async_trait]
impl GNmi for Fake {
    async fn capabilities(
        &self,
        request: Request<gnmi::CapabilityRequest>,
    ) -> Result<Response<gnmi::CapabilityResponse>, Status> {
        authorize(&request)?;
        let encodings = self.0.encodings.lock().unwrap().clone();
        Ok(Response::new(gnmi::CapabilityResponse {
            supported_models: self
                .0
                .models
                .lock()
                .unwrap()
                .pop_front()
                .unwrap_or_else(|| {
                    vec![gnmi::ModelData {
                        name: "openconfig-interfaces".to_owned(),
                        ..Default::default()
                    }]
                }),
            supported_encodings: encodings.unwrap_or_else(|| vec![gnmi::Encoding::Json.into(), 4]),
            g_nmi_version: "0.10.0".to_owned(),
            ..Default::default()
        }))
    }

    async fn get(
        &self,
        request: Request<gnmi::GetRequest>,
    ) -> Result<Response<gnmi::GetResponse>, Status> {
        authorize(&request)?;
        Ok(Response::new(gnmi::GetResponse {
            notification: vec![update(7, vec![])],
            ..Default::default()
        }))
    }

    async fn set(
        &self,
        _: Request<gnmi::SetRequest>,
    ) -> Result<Response<gnmi::SetResponse>, Status> {
        Err(Status::unimplemented("read only"))
    }

    type SubscribeStream =
        Pin<Box<dyn Stream<Item = Result<gnmi::SubscribeResponse, Status>> + Send>>;

    async fn subscribe(
        &self,
        request: Request<Streaming<gnmi::SubscribeRequest>>,
    ) -> Result<Response<Self::SubscribeStream>, Status> {
        authorize(&request)?;
        let mut requests = request.into_inner();
        let first = requests.message().await?;
        if let Some(gnmi::SubscribeRequest {
            request: Some(gnmi::subscribe_request::Request::Subscribe(list)),
            ..
        }) = first
        {
            self.0.subscriptions.lock().unwrap().push(list);
        }
        let steps = self.0.connections.lock().unwrap().pop_front();
        let (tx, rx) = tokio::sync::mpsc::channel(8);
        tokio::spawn(async move {
            // Held so that the client's request stream is not reset.
            let _requests = requests;
            for step in steps.unwrap_or_default() {
                let item = match step {
                    Step::Send(response) => Ok(response),
                    Step::Fail(code) => Err(Status::new(code, "scripted")),
                    Step::End => return,
                };
                if tx.send(item).await.is_err() {
                    return;
                }
            }
            tx.closed().await;
        });
        Ok(Response::new(Box::pin(ReceiverStream::new(rx))))
    }
}

pub struct TestServer {
    pub port: u16,
    pub script: Arc<Script>,
    task: tokio::task::JoinHandle<()>,
}

impl Drop for TestServer {
    fn drop(&mut self) {
        self.task.abort();
    }
}

/// `tls` is certificate and key; `client_ca` demands mutual TLS.
pub async fn serve(
    tls: Option<(String, String)>,
    client_ca: Option<String>,
    connections: Vec<Vec<Step>>,
) -> TestServer {
    let script = Arc::new(Script::default());
    *script.connections.lock().unwrap() = connections.into();
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = listener.local_addr().unwrap().port();
    let mut server = Server::builder();
    if let Some((cert, key)) = tls {
        let mut config = ServerTlsConfig::new().identity(Identity::from_pem(cert, key));
        if let Some(ca) = client_ca {
            config = config.client_ca_root(Certificate::from_pem(ca));
        }
        server = server.tls_config(config).unwrap();
    }
    let router = server.add_service(GNmiServer::new(Fake(Arc::clone(&script))));
    let task = tokio::spawn(async move {
        let _ = router
            .serve_with_incoming(TcpListenerStream::new(listener))
            .await;
    });
    TestServer { port, script, task }
}

/// Writes a file only the test's user can read, as a credential must be.
pub fn write_private(path: &Path, contents: impl AsRef<[u8]>) {
    std::fs::write(path, contents).unwrap();
    std::fs::set_permissions(path, std::fs::Permissions::from_mode(0o600)).unwrap();
}

pub fn directory(ca_pem: &str, extra: &str) -> tempfile::TempDir {
    let dir = tempfile::tempdir().unwrap();
    write_private(&dir.path().join("ca.pem"), ca_pem);
    let toml =
        format!("username = \"{USER}\"\npassword = \"{PASSWORD}\"\nca_file = \"ca.pem\"\n{extra}");
    write_private(&dir.path().join("device.toml"), toml);
    dir
}

pub fn config(port: u16, credentials: PathBuf) -> GnmiSourceConfig {
    GnmiSourceConfig {
        source_id: "kc_test".to_owned(),
        endpoint: format!("127.0.0.1:{port}"),
        target: "leaf1".to_owned(),
        origin: "openconfig".to_owned(),
        node_name: "Leaf One".to_owned(),
        credential_ref: "file:device.toml".to_owned(),
        credentials_dir: credentials,
        backoff: Backoff {
            initial: Duration::from_millis(10),
            max: Duration::from_millis(20),
        },
    }
}

#[derive(Default)]
pub struct Sink {
    /// Every call, accepted or not.
    pub calls: Mutex<Vec<ObservationBatch>>,
    pub errors: Mutex<VecDeque<Option<SinkError>>>,
    pub stored: Mutex<Option<Vec<u8>>>,
    /// How many of the first calls panic.
    pub panics: AtomicUsize,
}

impl ObservationSink for Sink {
    fn apply(&self, batch: ObservationBatch) -> Result<Applied, SinkError> {
        let panics = self
            .panics
            .fetch_update(Ordering::SeqCst, Ordering::SeqCst, |n| n.checked_sub(1));
        assert!(panics.is_err(), "scripted panic");
        let error = self.errors.lock().unwrap().pop_front().flatten();
        let mut calls = self.calls.lock().unwrap();
        if error.is_none() {
            self.stored.lock().unwrap().clone_from(&batch.checkpoint);
        }
        calls.push(batch);
        match error {
            Some(error) => Err(error),
            None => Ok(Applied {
                position: calls.len() as u64,
                duplicate: false,
                unmodeled: 0,
            }),
        }
    }

    fn checkpoint(&self, _: &str) -> Result<Option<Vec<u8>>, SinkError> {
        Ok(self.stored.lock().unwrap().clone())
    }
}

#[derive(Default)]
pub struct Statuses {
    pub phases: Mutex<Vec<SourcePhase>>,
    pub refusals: Mutex<Vec<String>>,
    pub models: Mutex<Vec<Vec<AdvertisedModel>>>,
}

impl SourceStatusSink for Statuses {
    fn report(&self, _: &str, phase: SourcePhase, _: i64) {
        self.phases.lock().unwrap().push(phase);
    }

    fn refused(&self, _: &str, reason: &str, _: i64) {
        self.refusals.lock().unwrap().push(reason.to_owned());
    }

    fn advertised(&self, _: &str, models: Vec<AdvertisedModel>, _: i64) {
        self.models.lock().unwrap().push(models);
    }
}

impl Statuses {
    pub fn all(&self) -> Vec<SourcePhase> {
        self.phases.lock().unwrap().clone()
    }

    pub fn has(&self, phase: &SourcePhase) -> bool {
        self.phases.lock().unwrap().contains(phase)
    }
}

pub fn degraded(class: &str) -> SourcePhase {
    SourcePhase::Degraded {
        error_class: class.to_owned(),
    }
}

pub fn limits() -> Limits {
    Limits {
        timeouts: Timeouts {
            connect: Duration::from_secs(5),
            rpc: Duration::from_secs(5),
            ..Timeouts::default()
        },
        sync_idle: Duration::from_secs(5),
        ..Limits::default()
    }
}

pub struct Running {
    pub sink: Arc<Sink>,
    pub status: Arc<Statuses>,
    pub shutdown: CancellationToken,
    pub task: tokio::task::JoinHandle<()>,
}

impl Drop for Running {
    fn drop(&mut self) {
        self.shutdown.cancel();
        self.task.abort();
    }
}

pub fn start(config: GnmiSourceConfig, limits: Limits, sink: Sink) -> Running {
    let sink = Arc::new(sink);
    let status = Arc::new(Statuses::default());
    let shutdown = CancellationToken::new();
    let source = Source {
        config,
        sink: Arc::<Sink>::clone(&sink),
        status: Arc::<Statuses>::clone(&status),
        limits,
    };
    let token = shutdown.clone();
    let task = tokio::spawn(async move { source.run(token).await });
    Running {
        sink,
        status,
        shutdown,
        task,
    }
}

pub async fn until(what: &str, mut done: impl FnMut() -> bool) {
    let waited = tokio::time::timeout(Duration::from_secs(20), async {
        while !done() {
            tokio::time::sleep(Duration::from_millis(5)).await;
        }
    })
    .await;
    assert!(waited.is_ok(), "timed out waiting for {what}");
}

pub fn elem(name: &str) -> gnmi::PathElem {
    gnmi::PathElem {
        name: name.to_owned(),
        ..Default::default()
    }
}

pub fn entry(key: &str) -> gnmi::PathElem {
    gnmi::PathElem {
        name: "interface".to_owned(),
        key: [("name".to_owned(), key.to_owned())].into(),
    }
}

pub fn path(elem: Vec<gnmi::PathElem>) -> gnmi::Path {
    gnmi::Path {
        elem,
        ..Default::default()
    }
}

/// `/interfaces/interface[name=key]/rest...`.
pub fn interface(key: &str, rest: &[&str]) -> gnmi::Path {
    let mut elems = vec![elem("interfaces"), entry(key)];
    elems.extend(rest.iter().map(|n| elem(n)));
    path(elems)
}

pub fn value(path: gnmi::Path, value: gnmi::typed_value::Value) -> gnmi::Update {
    gnmi::Update {
        path: Some(path),
        val: Some(gnmi::TypedValue { value: Some(value) }),
        ..Default::default()
    }
}

pub fn json(path: gnmi::Path, json: &str) -> gnmi::Update {
    value(
        path,
        gnmi::typed_value::Value::JsonIetfVal(json.as_bytes().to_vec()),
    )
}

pub fn oper(key: &str, status: &str) -> gnmi::Update {
    value(
        interface(key, &["state", "oper-status"]),
        gnmi::typed_value::Value::StringVal(status.to_owned()),
    )
}

pub fn update(timestamp: i64, updates: Vec<gnmi::Update>) -> gnmi::Notification {
    gnmi::Notification {
        timestamp,
        prefix: Some(gnmi::Path {
            target: "leaf1".to_owned(),
            ..Default::default()
        }),
        update: updates,
        ..Default::default()
    }
}

pub fn send(notification: gnmi::Notification) -> Step {
    Step::Send(gnmi::SubscribeResponse {
        response: Some(gnmi::subscribe_response::Response::Update(notification)),
        ..Default::default()
    })
}

pub fn sync() -> Step {
    Step::Send(gnmi::SubscribeResponse {
        response: Some(gnmi::subscribe_response::Response::SyncResponse(true)),
        ..Default::default()
    })
}

pub fn deletes(resources: &[ResourceObservation]) -> usize {
    resources
        .iter()
        .filter(|r| r.change == ResourceChange::Delete)
        .count()
}
