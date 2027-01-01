// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The control channel: one JSON command per line on a Unix socket, one JSON
//! reply per line.

use std::path::Path;
use std::sync::Arc;

use serde::Deserialize;
use serde_json::{Value, json};
use tokio::io::{AsyncBufReadExt as _, AsyncWriteExt as _, BufReader};
use tokio::net::{UnixListener, UnixStream};

use crate::path::parse;
use crate::scenario::Interface;
use crate::sim::{Sim, number};

#[derive(Debug, Deserialize)]
#[serde(tag = "cmd", rename_all = "snake_case", deny_unknown_fields)]
enum Command {
    Set {
        path: String,
        value: Value,
        timestamp_ns: Option<String>,
    },
    Delete {
        path: String,
        timestamp_ns: Option<String>,
    },
    AddInterface {
        interface: Interface,
        timestamp_ns: Option<String>,
    },
    RenameInterface {
        from: String,
        to: String,
        timestamp_ns: Option<String>,
    },
    AdvanceClock {
        ns: String,
    },
    DropStreams,
    Restart {
        boot_time_ns: String,
    },
    WithholdSync {
        #[serde(default)]
        entries: usize,
    },
    CloseAfter {
        notifications: u64,
    },
    RefuseSubscribe {
        refuse: bool,
    },
    AnnounceDelete {
        path: String,
        timestamp_ns: Option<String>,
    },
    Stats,
    Subscriptions,
}

/// Applies one command line and returns the reply.
#[must_use]
pub fn apply(sim: &Sim, line: &str) -> Value {
    match run(sim, line) {
        Ok(reply) => reply,
        Err(error) => json!({"ok": false, "error": error}),
    }
}

fn run(sim: &Sim, line: &str) -> Result<Value, String> {
    let command: Command = serde_json::from_str(line).map_err(|e| format!("bad command: {e}"))?;
    let time = |t: &Option<String>| t.as_deref().map(|t| number(t, "timestamp_ns")).transpose();
    let at = match command {
        Command::Set {
            path,
            value,
            timestamp_ns,
        } => sim.set(&parse(&path)?, value, time(&timestamp_ns)?)?,
        Command::Delete { path, timestamp_ns } => {
            sim.delete(&parse(&path)?, time(&timestamp_ns)?)?
        }
        Command::AddInterface {
            interface,
            timestamp_ns,
        } => sim.add_interface(&interface, time(&timestamp_ns)?)?,
        Command::RenameInterface {
            from,
            to,
            timestamp_ns,
        } => sim.rename_interface(&from, &to, time(&timestamp_ns)?)?,
        Command::AdvanceClock { ns } => sim.advance(number(&ns, "ns")?)?,
        Command::DropStreams => {
            sim.drop_streams();
            sim.lock().now_ns
        }
        Command::Restart { boot_time_ns } => sim.restart(number(&boot_time_ns, "boot_time_ns")?)?,
        Command::WithholdSync { entries } => {
            let mut state = sim.lock();
            state.next.withhold_sync_after_entries = Some(entries);
            state.now_ns
        }
        Command::CloseAfter { notifications } => {
            let mut state = sim.lock();
            state.next.close_after = Some(notifications);
            state.now_ns
        }
        Command::RefuseSubscribe { refuse } => {
            let mut state = sim.lock();
            state.refuse_subscribe = refuse;
            state.now_ns
        }
        Command::AnnounceDelete { path, timestamp_ns } => {
            sim.announce_delete(&parse(&path)?, time(&timestamp_ns)?)
        }
        Command::Subscriptions => {
            let state = sim.lock();
            return Ok(json!({
                "ok": true,
                "time_ns": state.now_ns.to_string(),
                "subscriptions": state.subscriptions,
            }));
        }
        Command::Stats => {
            let state = sim.lock();
            return Ok(json!({
                "ok": true,
                "time_ns": state.now_ns.to_string(),
                "stats": state.stats,
            }));
        }
    };
    Ok(json!({"ok": true, "time_ns": at.to_string()}))
}

/// Binds the control socket, replacing one left by an earlier run, with mode
/// `0600`.
///
/// # Errors
///
/// Returns an error when the socket cannot be bound.
pub fn bind(path: &Path) -> std::io::Result<UnixListener> {
    use std::os::unix::fs::{FileTypeExt as _, PermissionsExt as _};
    if std::fs::symlink_metadata(path).is_ok_and(|m| m.file_type().is_socket()) {
        std::fs::remove_file(path)?;
    }
    let listener = UnixListener::bind(path)?;
    std::fs::set_permissions(path, std::fs::Permissions::from_mode(0o600))?;
    Ok(listener)
}

pub async fn serve(listener: UnixListener, sim: Arc<Sim>) {
    while let Ok((stream, _)) = listener.accept().await {
        tokio::spawn(connection(stream, Arc::clone(&sim)));
    }
}

async fn connection(stream: UnixStream, sim: Arc<Sim>) {
    let (read, mut write) = stream.into_split();
    let mut lines = BufReader::new(read).lines();
    while let Ok(Some(line)) = lines.next_line().await {
        let mut reply = apply(&sim, &line).to_string();
        reply.push('\n');
        if write.write_all(reply.as_bytes()).await.is_err() {
            break;
        }
    }
}
