// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The daemon with its own gNMI connectors against the simulator: one source
//! for each node, as in production. Measures the daemon's memory and how long
//! reads take while sources connect, and how long one change at every source
//! takes to be stored.

use std::io::{BufRead, BufReader, Write};
use std::os::unix::fs::OpenOptionsExt;
use std::os::unix::net::UnixStream;
use std::path::{Path, PathBuf};
use std::process::{Child, Command, Stdio};
use std::sync::atomic::{AtomicBool, AtomicU32, AtomicU64, Ordering};
use std::sync::{Arc, Mutex, PoisonError};
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use kadupul_graph_proto::v1;
use kadupul_graph_proto::v1::graph_admin_client::GraphAdminClient;
use kadupul_graph_proto::v1::graph_read_client::GraphReadClient;
use rusqlite::Connection;
use serde_json::{Value as Json, json};
use tonic::transport::Channel;

use crate::Result;
use crate::daemon::{Daemon, access, beside, channel, grant};
use crate::env::{Work, count, percentiles, rss_kib};
use crate::workload::{INTERFACE, Profile};

/// Leaves the simulator's interfaces have and the schema registers.
const LEAVES: u64 = 16;
const PROBE_EVERY: Duration = Duration::from_millis(10);
const PROBE_DEADLINE: Duration = Duration::from_secs(5);
const LIMIT: Duration = Duration::from_secs(600);
const IDLE: Duration = Duration::from_secs(5);
const USER: &str = "collector";
const CURRENT: &str = "recorded_to = 9223372036854775807 AND effective_to = 9223372036854775807";

fn now_ns() -> Result<i64> {
    let now = SystemTime::now().duration_since(UNIX_EPOCH)?;
    Ok(i64::try_from(now.as_nanos())?)
}

fn private_file(path: &Path, text: &str) -> Result<()> {
    let mut file = std::fs::File::options()
        .create_new(true)
        .write(true)
        .mode(0o600)
        .open(path)?;
    Ok(file.write_all(text.as_bytes())?)
}

struct Simulator {
    process: Child,
    address: String,
    control: PathBuf,
}

impl Drop for Simulator {
    fn drop(&mut self) {
        let _ = self.process.kill();
        let _ = self.process.wait();
    }
}

fn scenario(interfaces: usize) -> Json {
    let interfaces: Vec<Json> = (0..interfaces)
        .map(|i| {
            let config = json!({
                "name": format!("Ethernet{i}"),
                "description": format!("port {i}"),
                "type": "iana-if-type:ethernetCsmacd",
                "mtu": 9_214,
                "loopback-mode": "NONE",
                "enabled": true,
            });
            let mut state = config.clone();
            state["ifindex"] = json!(1_000 + i);
            state["admin-status"] = json!("UP");
            state["oper-status"] = json!("UP");
            state["last-change"] = json!("9300000000000000000");
            json!({"name": format!("Ethernet{i}"), "config": config, "state": state})
        })
        .collect();
    json!({
        "start_time_ns": "1780315200000000000",
        "models": [{
            "name": "openconfig-interfaces",
            "organization": "OpenConfig working group",
            "version": "3.11.1",
        }],
        "interfaces": interfaces,
    })
}

impl Simulator {
    /// Starts the simulator and writes the credential the sources use.
    fn start(work: &Work, interfaces: usize) -> Result<Self> {
        let dir = work.0.join("sim");
        let credentials = work.0.join("credentials/gnmi");
        std::fs::create_dir_all(&dir)?;
        std::fs::create_dir_all(&credentials)?;
        // Lives as long as this run, and is known to both of its processes.
        let mut random = [0; 16];
        std::io::Read::read_exact(&mut std::fs::File::open("/dev/urandom")?, &mut random)?;
        let password: String = random.iter().map(|b| format!("{b:02x}")).collect();
        private_file(&dir.join("password"), &password)?;
        std::fs::write(
            dir.join("scenario.json"),
            serde_json::to_vec(&scenario(interfaces))?,
        )?;
        let mut process = Command::new(beside("kadupul-gnmi-sim")?)
            .arg("--scenario")
            .arg(dir.join("scenario.json"))
            .arg("--state-dir")
            .arg(&dir)
            .args(["--username", USER, "--password-file"])
            .arg(dir.join("password"))
            .stdout(Stdio::piped())
            .stderr(std::fs::File::create(dir.join("log"))?)
            .spawn()?;
        let mut line = String::new();
        let out = process.stdout.take().ok_or("the simulator has no output")?;
        let mut simulator = Self {
            process,
            address: String::new(),
            control: PathBuf::new(),
        };
        BufReader::new(out).read_line(&mut line)?;
        let ready: Json =
            serde_json::from_str(&line).map_err(|_| "the simulator did not start; see sim/log")?;
        simulator.address = ready["address"].as_str().ok_or("no address")?.into();
        simulator.control = ready["control"].as_str().ok_or("no control socket")?.into();
        // The connector refuses a CA file that group or others can read.
        private_file(
            &credentials.join("ca.pem"),
            &std::fs::read_to_string(dir.join("ca.pem"))?,
        )?;
        private_file(
            &credentials.join("sim.toml"),
            &format!(
                "username = \"{USER}\"\npassword = \"{password}\"\nca_file = \"gnmi/ca.pem\"\n"
            ),
        )?;
        Ok(simulator)
    }

    /// Changes one leaf, which every subscribed source reports.
    fn set(&self, value: &str, round: i64) -> Result<()> {
        let command = json!({
            "cmd": "set",
            "path": "/interfaces/interface[name=Ethernet0]/state/oper-status",
            "value": value,
            "timestamp_ns": (1_780_316_000_000_000_000 + round * 1_000_000_000).to_string(),
        });
        let mut control = UnixStream::connect(&self.control)?;
        writeln!(control, "{command}")?;
        let mut answer = String::new();
        BufReader::new(control).read_line(&mut answer)?;
        let answer: Json = serde_json::from_str(&answer)?;
        if answer["ok"] != true {
            return Err(format!("the simulator refused the change: {answer}").into());
        }
        Ok(())
    }
}

/// Samples the daemon's memory every 200 ms. A process that ends between two
/// samples is skipped.
struct Memory {
    pid: Arc<AtomicU32>,
    peak: Arc<AtomicU64>,
    stop: Arc<AtomicBool>,
}

impl Memory {
    fn watch() -> Self {
        let memory = Self {
            pid: Arc::new(AtomicU32::new(0)),
            peak: Arc::new(AtomicU64::new(0)),
            stop: Arc::new(AtomicBool::new(false)),
        };
        let (pid, peak, stop) = (memory.pid.clone(), memory.peak.clone(), memory.stop.clone());
        std::thread::spawn(move || {
            while !stop.load(Ordering::Relaxed) {
                let pid = pid.load(Ordering::Relaxed);
                if pid != 0
                    && let Ok(rss) = rss_kib(pid)
                {
                    peak.fetch_max(rss, Ordering::Relaxed);
                }
                std::thread::sleep(Duration::from_millis(200));
            }
        });
        memory
    }

    /// The highest since the last call.
    fn take_peak(&self) -> u64 {
        self.peak.swap(0, Ordering::Relaxed)
    }
}

impl Drop for Memory {
    fn drop(&mut self) {
        self.stop.store(true, Ordering::Relaxed);
    }
}

/// Reads one resource every 10 ms until it is stopped.
struct Probe {
    stop: Arc<AtomicBool>,
    seen: Arc<Mutex<(Vec<u64>, Vec<String>)>>,
    task: tokio::task::JoinHandle<()>,
}

impl Probe {
    fn start(read: GraphReadClient<Channel>, scope: &str, id: &str) -> Self {
        let stop = Arc::new(AtomicBool::new(false));
        let seen: Arc<Mutex<(Vec<u64>, Vec<String>)>> = Arc::default();
        let request = v1::GetResourceRequest {
            access: access(vec![grant(scope, v1::Effect::Allow)]),
            id: id.to_owned(),
            ..Default::default()
        };
        let task = tokio::spawn({
            let (stop, seen, mut read) = (stop.clone(), seen.clone(), read);
            async move {
                while !stop.load(Ordering::Relaxed) {
                    let mut request = tonic::Request::new(request.clone());
                    request.set_timeout(PROBE_DEADLINE);
                    let started = Instant::now();
                    let answer = read.get_resource(request).await;
                    let took = u64::try_from(started.elapsed().as_nanos()).unwrap_or(u64::MAX);
                    {
                        let mut seen = seen.lock().unwrap_or_else(PoisonError::into_inner);
                        seen.0.push(took);
                        if let Err(status) = answer {
                            seen.1.push(format!("{:?}", status.code()));
                        }
                    }
                    tokio::time::sleep(PROBE_EVERY).await;
                }
            }
        });
        Self { stop, seen, task }
    }

    async fn finish(self) -> Result<Json> {
        self.stop.store(true, Ordering::Relaxed);
        self.task.await?;
        let (nanos, failures) =
            std::mem::take(&mut *self.seen.lock().unwrap_or_else(PoisonError::into_inner));
        let deadline = u64::try_from(PROBE_DEADLINE.as_nanos())?;
        let late = nanos.iter().filter(|n| **n > deadline).count();
        let mut result = percentiles(nanos);
        result["failures"] = json!(failures.len());
        result["failure_codes"] = json!(failures.iter().collect::<std::collections::BTreeSet<_>>());
        result["over_deadline"] = json!(late);
        Ok(result)
    }
}

/// Waits until `sql` counts `expected`.
async fn counts(db: &Connection, sql: &str, expected: u64, what: &str) -> Result<()> {
    let started = Instant::now();
    loop {
        let seen = count(db, sql)?;
        if seen == expected {
            return Ok(());
        }
        if started.elapsed() > LIMIT {
            return Err(format!("{what}: {seen} of {expected}").into());
        }
        tokio::time::sleep(Duration::from_millis(100)).await;
    }
}

/// Sources that are live with a snapshot that is newer than `since`.
fn live_since(since: i64) -> String {
    format!("SELECT COUNT(*) FROM source_status WHERE phase = 4 AND last_full_sync >= {since}")
}

async fn reader(daemon: &Daemon) -> Result<GraphReadClient<Channel>> {
    Ok(GraphReadClient::new(
        channel(daemon.socket("graphd.sock")).await?,
    ))
}

fn actor() -> Option<v1::Actor> {
    Some(v1::Actor {
        principal: "bench".into(),
        request_id: "bench".into(),
    })
}

async fn add_source(
    admin: &mut GraphAdminClient<Channel>,
    scope: &str,
    address: &str,
    number: usize,
) -> Result<()> {
    let name = format!("n{number:04}");
    let source = v1::Source {
        name: name.clone(),
        connector: "gnmi".into(),
        scope_id: scope.into(),
        enabled: true,
        endpoint: address.into(),
        credential_ref: "file:gnmi/sim.toml".into(),
        settings: [("target".to_owned(), name.clone())].into(),
        ..Default::default()
    };
    admin
        .upsert_source(v1::UpsertSourceRequest {
            actor: actor(),
            idempotency_key: name,
            source: Some(source),
        })
        .await?;
    Ok(())
}

/// When each source's part of a change was stored, in ms after it was made,
/// and how long the writer stored nothing in between.
fn delays(db: &Connection, began: i64) -> Result<Json> {
    let mut statement =
        db.prepare("SELECT recorded_at FROM applied_batch WHERE recorded_at >= ?1 ORDER BY 1")?;
    let times: Vec<i64> = statement
        .query_map([began], |row| row.get(0))?
        .collect::<std::result::Result<_, _>>()?;
    let idle: i64 = times
        .windows(2)
        .map(|w| w[1] - w[0])
        .filter(|gap| *gap > 100_000_000)
        .sum();
    let mut result = percentiles(times.iter().map(|t| t.abs_diff(began)).collect());
    result["writer_idle_ms"] = json!(idle as f64 / 1e6);
    Ok(result)
}

pub async fn measure(work: &Work, profile: &Profile, restarts: usize) -> Result<Json> {
    let nodes = profile.nodes as u64;
    let resources = nodes * (profile.interfaces as u64 + 1);
    let properties = nodes * profile.interfaces as u64 * LEAVES;
    let simulator = Simulator::start(work, profile.interfaces)?;
    let memory = Memory::watch();

    let mut daemon = Daemon::spawn(work)?;
    daemon.ready().await?;
    memory.pid.store(daemon.pid(), Ordering::Relaxed);
    let empty_rss = daemon.rss_kib()?;
    let mut admin = GraphAdminClient::new(channel(daemon.socket("graphd-admin.sock")).await?);
    let scope = admin
        .create_scope(v1::CreateScopeRequest {
            actor: actor(),
            idempotency_key: "scope".into(),
            name: "bench".into(),
            ..Default::default()
        })
        .await?
        .into_inner()
        .scope
        .ok_or("no scope was created")?
        .id;

    let db = work.open_sql()?;
    let current = format!("SELECT COUNT(*) FROM fact WHERE {CURRENT}");
    let started = Instant::now();
    // The first one gives the probe something to read.
    add_source(&mut admin, &scope, &simulator.address, 0).await?;
    counts(&db, &live_since(0), 1, "live sources").await?;
    let id: String = db.query_row(
        "SELECT id FROM resource WHERE type = ?1 ORDER BY id LIMIT 1",
        [INTERFACE],
        |row| row.get(0),
    )?;
    let probe = Probe::start(reader(&daemon).await?, &scope, &id);
    for number in 1..profile.nodes {
        add_source(&mut admin, &scope, &simulator.address, number).await?;
    }
    counts(&db, &live_since(0), nodes, "live sources").await?;
    counts(&db, &current, properties, "current properties").await?;
    let ingest_s = started.elapsed().as_secs_f64();
    let during_ingest = probe.finish().await?;
    let stored = count(&db, "SELECT COUNT(*) FROM resource")?;
    if stored != resources {
        return Err(format!("{stored} resources are stored, {resources} expected").into());
    }
    let ingested_rss = daemon.rss_kib()?;
    let ingest_peak = memory.take_peak();

    let probe = Probe::start(reader(&daemon).await?, &scope, &id);
    tokio::time::sleep(IDLE).await;
    let idle = probe.finish().await?;

    let batches = "SELECT COUNT(*) FROM applied_batch";
    let mut changes = Vec::new();
    for (round, value) in (0_i64..).zip(["DOWN", "UP", "DOWN"]) {
        let before = count(&db, batches)?;
        let probe = Probe::start(reader(&daemon).await?, &scope, &id);
        let began = now_ns()?;
        simulator.set(value, round)?;
        counts(&db, batches, before + nodes, "sources with the change").await?;
        changes.push(json!({"stored": delays(&db, began)?, "reads": probe.finish().await?}));
    }
    let changed_peak = memory.take_peak();

    let position = {
        let status = admin.get_status(v1::GetStatusRequest {}).await?;
        status.into_inner().position
    };
    let mut cycles = Vec::new();
    for _ in 0..restarts {
        let since = now_ns()?;
        let killed = Instant::now();
        memory.pid.store(0, Ordering::Relaxed);
        drop(daemon);
        daemon = Daemon::spawn(work)?;
        daemon.ready().await?;
        let ready_ms = killed.elapsed().as_secs_f64() * 1e3;
        memory.pid.store(daemon.pid(), Ordering::Relaxed);
        let probe = Probe::start(reader(&daemon).await?, &scope, &id);
        counts(&db, &live_since(since), nodes, "live sources").await?;
        let live_s = killed.elapsed().as_secs_f64();
        let reads = probe.finish().await?;
        tokio::time::sleep(Duration::from_secs(1)).await;
        let status = GraphAdminClient::new(channel(daemon.socket("graphd-admin.sock")).await?)
            .get_status(v1::GetStatusRequest {})
            .await?
            .into_inner();
        // The same values again are no change.
        if (status.position, status.resource_count) != (position, resources)
            || count(&db, &current)? != properties
        {
            return Err("the daemon serves another state after a restart".into());
        }
        cycles.push(json!({
            "ready_ms": ready_ms,
            "all_live_s": live_s,
            "reads": reads,
            "rss_kib": daemon.rss_kib()?,
            "rss_peak_kib": memory.take_peak(),
        }));
    }
    let highest = |path: &str| {
        cycles
            .iter()
            .filter_map(|c| c.pointer(path).and_then(Json::as_f64))
            .max_by(f64::total_cmp)
    };
    Ok(json!({
        "sources": nodes,
        "interfaces_per_source": profile.interfaces,
        "resources": resources,
        "properties": properties,
        "ingest_s": ingest_s,
        "rss_empty_kib": empty_rss,
        "rss_after_ingest_kib": ingested_rss,
        "rss_peak_kib": ingest_peak.max(changed_peak),
        "reads_idle": idle,
        "reads_during_ingest": during_ingest,
        "changes": changes,
        "restarts": cycles,
        "restart_max_ready_ms": highest("/ready_ms"),
        "restart_max_rss_kib": highest("/rss_kib"),
        "restart_max_rss_peak_kib": highest("/rss_peak_kib"),
        "files": work.sizes(),
    }))
}
