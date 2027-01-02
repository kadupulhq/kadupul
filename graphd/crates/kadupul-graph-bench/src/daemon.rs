// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Drives the real daemon binary as a gRPC client over its Unix sockets.

use std::path::PathBuf;
use std::process::{Child, Command, Stdio};
use std::time::{Duration, Instant};

use hyper_util::rt::TokioIo;
use kadupul_graph_proto::v1;
use kadupul_graph_proto::v1::graph_admin_client::GraphAdminClient;
use kadupul_graph_proto::v1::graph_read_client::GraphReadClient;
use serde::Serialize;
use serde_json::{Value as Json, json};
use tokio::net::UnixStream;
use tonic::Code;
use tonic::transport::{Channel, Endpoint};

use crate::Result;
use crate::env::{Work, percentiles, providers_dir, rss_kib};
use crate::workload::{INTERFACE, Profile, Rng};

const PAGE: u32 = 50;
const START_LIMIT: Duration = Duration::from_secs(600);

#[derive(Debug, Clone, Copy)]
pub struct Reads {
    pub count: usize,
    pub restarts: usize,
}

/// A program that was built together with this one.
pub fn beside(name: &str) -> Result<PathBuf> {
    let path = std::env::current_exe()?.with_file_name(name);
    if !path.exists() {
        return Err(format!(
            "{} does not exist; build it with the same profile: cargo build -p {name}",
            path.display()
        )
        .into());
    }
    Ok(path)
}

/// A running daemon. Dropping it kills the process.
pub struct Daemon {
    process: Child,
    work: Work,
}

impl Drop for Daemon {
    fn drop(&mut self) {
        let _ = self.process.kill();
        let _ = self.process.wait();
    }
}

#[derive(Serialize)]
struct DaemonConfig {
    data_dir: PathBuf,
    runtime_dir: PathBuf,
    credentials_dir: PathBuf,
    providers_dir: PathBuf,
}

pub async fn channel(socket: PathBuf) -> Result<Channel> {
    // The address is unused: the connector always opens the socket.
    Ok(Endpoint::from_static("http://localhost")
        .connect_with_connector(tower::service_fn(move |_| {
            let socket = socket.clone();
            async move { UnixStream::connect(socket).await.map(TokioIo::new) }
        }))
        .await?)
}

impl Daemon {
    pub fn socket(&self, name: &str) -> PathBuf {
        self.work.0.join("run").join(name)
    }

    pub fn spawn(work: &Work) -> Result<Self> {
        let config = DaemonConfig {
            data_dir: work.data(),
            runtime_dir: work.0.join("run"),
            credentials_dir: work.0.join("credentials"),
            providers_dir: providers_dir(),
        };
        let file = work.0.join("graphd.toml");
        std::fs::write(&file, toml::to_string(&config)?)?;
        let log = std::fs::File::options()
            .create(true)
            .append(true)
            .open(work.0.join("graphd.log"))?;
        let process = Command::new(beside("kadupul-graphd")?)
            .arg("--config")
            .arg(file)
            .stderr(Stdio::from(log))
            .spawn()?;
        Ok(Self {
            process,
            work: work.clone(),
        })
    }

    /// Waits until `GetStatus` answers that the daemon is ready.
    pub async fn ready(&mut self) -> Result<v1::GetStatusResponse> {
        let started = Instant::now();
        loop {
            // A socket that a killed daemon left behind refuses connections.
            if let Ok(channel) = channel(self.socket("graphd-admin.sock")).await {
                let status = GraphAdminClient::new(channel)
                    .get_status(v1::GetStatusRequest {})
                    .await;
                if let Ok(status) = status
                    && status.get_ref().ready
                {
                    return Ok(status.into_inner());
                }
            }
            if let Some(code) = self.process.try_wait()? {
                return Err(format!("the daemon ended with {code}; see graphd.log").into());
            }
            if started.elapsed() > START_LIMIT {
                return Err("the daemon did not become ready".into());
            }
            tokio::time::sleep(Duration::from_millis(1)).await;
        }
    }

    pub fn pid(&self) -> u32 {
        self.process.id()
    }

    pub fn rss_kib(&self) -> Result<u64> {
        rss_kib(self.process.id())
    }
}

pub fn grant(scope_id: &str, effect: v1::Effect) -> v1::ScopeGrant {
    v1::ScopeGrant {
        scope_id: scope_id.into(),
        effect: effect.into(),
        inherit: true,
    }
}

pub fn access(grants: Vec<v1::ScopeGrant>) -> Option<v1::AccessContext> {
    Some(v1::AccessContext {
        principal: "bench".into(),
        grants,
        request_id: "bench".into(),
        policy_version: 1,
    })
}

struct Client {
    read: GraphReadClient<Channel>,
    allowed: Option<v1::AccessContext>,
    denied: Option<v1::AccessContext>,
}

impl Client {
    async fn get(&mut self, id: &str, denied: bool) -> Result<()> {
        let access = if denied { &self.denied } else { &self.allowed };
        let request = v1::GetResourceRequest {
            access: access.clone(),
            id: id.into(),
            ..Default::default()
        };
        match self.read.get_resource(request).await {
            Ok(got) if !denied && got.get_ref().resource.as_ref().is_some_and(|r| r.id == id) => {
                Ok(())
            }
            Err(status) if denied && status.code() == Code::NotFound => Ok(()),
            other => Err(format!("GetResource {id} answered {other:?}").into()),
        }
    }

    async fn resolve(&mut self, path: &str) -> Result<()> {
        let request = v1::ResolvePathRequest {
            access: self.allowed.clone(),
            path: path.into(),
            ..Default::default()
        };
        let got = self.read.resolve_path(request).await?.into_inner();
        if got.resource.is_none_or(|r| r.path != path) {
            return Err(format!("{path} resolved to something else").into());
        }
        Ok(())
    }

    /// Reads one page and returns the token of the next; the listing starts
    /// again after its end.
    async fn page(&mut self, page_token: String) -> Result<(String, usize)> {
        let request = v1::ListResourcesRequest {
            access: self.allowed.clone(),
            r#type: INTERFACE.into(),
            page: Some(v1::PageRequest {
                page_size: PAGE,
                page_token,
            }),
            ..Default::default()
        };
        let got = self.read.list_resources(request).await?.into_inner();
        Ok((got.next_page_token, got.resources.len()))
    }
}

/// Times `work` for each item, after a warm-up over the first eleventh.
macro_rules! timed {
    ($items:expr, $item:ident => $work:expr) => {{
        let items = $items;
        let (warm, measured) = items.split_at(items.len() / 11);
        for $item in warm {
            $work;
        }
        let mut nanos = Vec::with_capacity(measured.len());
        for $item in measured {
            let started = Instant::now();
            $work;
            nanos.push(u64::try_from(started.elapsed().as_nanos())?);
        }
        percentiles(nanos)
    }};
}

async fn reads(
    daemon: &Daemon,
    profile: &Profile,
    scope: &str,
    root: &str,
    count: usize,
) -> Result<Json> {
    let ids: Vec<String> = {
        let db = daemon.work.open_sql()?;
        let mut statement = db.prepare("SELECT id FROM resource WHERE type = ?1 ORDER BY id")?;
        statement
            .query_map([INTERFACE], |row| row.get(0))?
            .collect::<std::result::Result<_, _>>()?
    };
    let mut rng = Rng(profile.seed ^ 0x7265_6164);
    // Ten parts are measured after one that warms the caches.
    let drawn = count + count.div_ceil(10);
    let chosen: Vec<&String> = (0..drawn).map(|_| &ids[rng.below(ids.len())]).collect();
    let paths: Vec<String> = (0..drawn)
        .map(|_| profile.interface_path(rng.below(profile.interface_count())))
        .collect();
    let mut client = Client {
        read: GraphReadClient::new(channel(daemon.socket("graphd.sock")).await?),
        allowed: access(vec![grant(scope, v1::Effect::Allow)]),
        denied: access(vec![
            grant(root, v1::Effect::Allow),
            grant(scope, v1::Effect::Deny),
        ]),
    };

    let get = timed!(&chosen[..], id => client.get(id, false).await?);
    let denied = timed!(&chosen[..], id => client.get(id, true).await?);
    let absent = "kr_00000000000000000000000000".to_owned();
    let absent = timed!(&vec![&absent; drawn][..], id => client.get(id, true).await?);
    let resolve = timed!(&paths[..], path => client.resolve(path).await?);
    let (mut token, mut walked) = (String::new(), 0);
    let pages = vec![(); drawn.div_ceil(10)];
    let list = timed!(&pages[..], _page => {
        let (next, listed) = client.page(std::mem::take(&mut token)).await?;
        walked += listed;
        // Every full walk ends with all interfaces seen.
        if next.is_empty() && !std::mem::take(&mut walked).is_multiple_of(ids.len()) {
            return Err("a listing did not return every interface".into());
        }
        token = next;
    });
    Ok(json!({
        "get_resource": get,
        "get_resource_denied": denied,
        "get_resource_absent": absent,
        "resolve_path": resolve,
        "list_resources_page_50": list,
    }))
}

pub async fn measure(work: &Work, profile: &Profile, scope: &str, plan: Reads) -> Result<Json> {
    let expected = (profile.nodes + profile.interface_count()) as u64;
    let started = Instant::now();
    let mut daemon = Daemon::spawn(work)?;
    let status = daemon.ready().await?;
    let first_start = started.elapsed();
    if status.resource_count != expected {
        return Err(format!(
            "the daemon counts {} resources, {expected} expected",
            status.resource_count
        )
        .into());
    }
    let loaded_rss = daemon.rss_kib()?;
    let reads = reads(&daemon, profile, scope, &status.root_scope_id, plan.count).await?;
    let read_rss = daemon.rss_kib()?;

    let (mut restarts, mut logs) = (Vec::new(), Vec::new());
    for _ in 0..plan.restarts {
        logs.push(work.sizes()["wal_bytes"].clone());
        let killed = Instant::now();
        drop(daemon);
        daemon = Daemon::spawn(work)?;
        let again = daemon.ready().await?;
        restarts.push(killed.elapsed().as_secs_f64() * 1e3);
        if again.position != status.position || again.resource_count != expected {
            return Err("the daemon serves another state after a restart".into());
        }
    }
    restarts.sort_by(f64::total_cmp);
    Ok(json!({
        "daemon_version": status.daemon_version,
        "first_start_ms": first_start.as_secs_f64() * 1e3,
        "rss_loaded_kib": loaded_rss,
        "rss_after_reads_kib": read_rss,
        "reads": reads,
        "restart": {
            "count": restarts.len(),
            "min_ms": restarts.first(),
            "median_ms": restarts.get(restarts.len() / 2),
            "max_ms": restarts.last(),
            "wal_bytes_at_kill": logs,
        },
    }))
}
