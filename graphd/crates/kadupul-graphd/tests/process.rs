// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The daemon as a process: SIGKILL, restart, SIGTERM, and its command line.

mod common;

use std::path::{Path, PathBuf};
use std::process::{Child, Command, Output, Stdio};

use common::*;
use kadupul_graph_proto::v1;
use kadupul_graph_proto::v1::graph_admin_client::GraphAdminClient;
use kadupul_graph_proto::v1::graph_read_client::GraphReadClient;
use tonic::transport::Channel;

/// Kills the process if a failing test leaves it behind.
struct Process(Child);

impl Drop for Process {
    fn drop(&mut self) {
        let _ = self.0.kill();
        let _ = self.0.wait();
    }
}

fn write_config(dir: &Path) -> TestResult<PathBuf> {
    let path = dir.join("graphd.toml");
    let quoted = |p: PathBuf| format!("{:?}", p.display().to_string());
    std::fs::write(
        &path,
        format!(
            "data_dir = {}\nruntime_dir = {}\ncredentials_dir = {}\nproviders_dir = {}\n",
            quoted(dir.join("data")),
            quoted(dir.join("run")),
            quoted(dir.join("credentials")),
            quoted(providers_dir()),
        ),
    )?;
    Ok(path)
}

fn command(args: &[&str], config: &Path) -> Command {
    let mut command = Command::new(env!("CARGO_BIN_EXE_kadupul-graphd"));
    command.args(args).arg("--config").arg(config);
    command
}

async fn start(dir: &Path, config: &Path) -> TestResult<(Process, Channel)> {
    let log = std::fs::File::options()
        .create(true)
        .append(true)
        .open(dir.join("log"))?;
    let process = Process(command(&[], config).stderr(Stdio::from(log)).spawn()?);
    let socket = dir.join("run").join(kadupul_graphd::ADMIN_SOCKET);
    for _ in 0..400 {
        // A socket file left behind refuses connections.
        if let Ok(channel) = channel(&socket).await {
            return Ok((process, channel));
        }
        tokio::time::sleep(std::time::Duration::from_millis(25)).await;
    }
    Err("the daemon did not start".into())
}

#[tokio::test]
async fn acknowledged_changes_survive_sigkill() -> TestResult {
    let dir = tempfile::tempdir()?;
    let config = write_config(dir.path())?;
    let mut scopes = Vec::new();
    let mut installation = None;
    for round in 0..3 {
        let (mut process, channel) = start(dir.path(), &config).await?;
        let mut admin = GraphAdminClient::new(channel.clone());
        let status = admin
            .get_status(v1::GetStatusRequest {})
            .await?
            .into_inner();
        assert!(status.ready);
        assert_eq!(
            *installation.get_or_insert_with(|| status.installation_id.clone()),
            status.installation_id
        );
        let mut read = GraphReadClient::new(channel);
        for known in &scopes {
            let known: &v1::Scope = known;
            let request = v1::GetScopeRequest {
                access: allow(&status.root_scope_id, 1),
                id: known.id.clone(),
                ..Default::default()
            };
            let found = read.get_scope(request).await?.into_inner().scope;
            assert_eq!(found.as_ref(), Some(known));
        }
        let change = admin
            .create_scope(scope_request("", &format!("site{round}")))
            .await?
            .into_inner();
        assert!(change.position > status.position);
        scopes.push(change.scope.ok_or("no scope")?);
        process.0.kill()?;
        process.0.wait()?;
        assert!(
            dir.path().join("run/graphd.sock").exists(),
            "a stale socket"
        );
    }

    // An idle client must not delay the stop.
    let (mut process, _channel) = start(dir.path(), &config).await?;
    let id = process.0.id().to_string();
    let stopped =
        tokio::task::spawn_blocking(move || Command::new("kill").args(["-TERM", &id]).status())
            .await??;
    assert!(stopped.success());
    let asked = std::time::Instant::now();
    let code = loop {
        if let Some(code) = process.0.try_wait()? {
            break code;
        }
        // Lets the client task answer the daemon's goodbye.
        tokio::time::sleep(std::time::Duration::from_millis(10)).await;
    };
    assert!(code.success());
    assert!(asked.elapsed() < std::time::Duration::from_secs(5));
    assert!(!dir.path().join("run/graphd.sock").exists());

    let log = std::fs::read_to_string(dir.path().join("log"))?;
    assert!(
        log.lines().all(|l| l.starts_with('{') && l.ends_with('}')),
        "{log}"
    );
    assert!(log.contains("\"method\":\"CreateScope\""));
    assert!(log.contains("\"message\":\"stopped\""));
    Ok(())
}

#[tokio::test]
async fn a_gnmi_source_has_only_its_three_settings() -> TestResult {
    let dir = tempfile::tempdir()?;
    let config = write_config(dir.path())?;
    let (_process, channel) = start(dir.path(), &config).await?;
    let mut admin = GraphAdminClient::new(channel);
    let scope = admin.create_scope(scope_request("", "lab")).await?;
    let scope = scope.into_inner().scope.ok_or("no scope")?.id;
    let mut define = async |key: &str, names: &[&str]| {
        let mut definition = source("src", "gnmi", &scope, false);
        definition.settings = names
            .iter()
            .map(|n| ((*n).to_owned(), "x".to_owned()))
            .collect();
        let change = admin.upsert_source(source_request(key, definition)).await;
        change.map(|_| ()).map_err(|s| s.code())
    };
    let all = ["target", "node_name", "origin"];
    assert_eq!(define("1", &all).await, Ok(()));
    let refused = define("2", &["target", "community"]).await;
    assert_eq!(refused, Err(tonic::Code::InvalidArgument));
    Ok(())
}

#[test]
fn a_configuration_can_be_checked_without_running() -> TestResult {
    let dir = tempfile::tempdir()?;
    let config = write_config(dir.path())?;
    let check = || -> TestResult<Output> { Ok(command(&["check-config"], &config).output()?) };
    let good = check()?;
    assert!(good.status.success());
    assert!(String::from_utf8(good.stdout)?.contains("2 providers"));
    assert!(!dir.path().join("data").exists());

    let text = std::fs::read_to_string(&config)?;
    std::fs::write(&config, format!("{text}read_uid = [1]\n"))?;
    let bad = check()?;
    assert_eq!(bad.status.code(), Some(1));
    assert!(String::from_utf8(bad.stderr)?.contains("read_uid"));

    let none = Command::new(env!("CARGO_BIN_EXE_kadupul-graphd")).output()?;
    assert_eq!(none.status.code(), Some(2));
    Ok(())
}
