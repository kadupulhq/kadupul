// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Command line front end of the gNMI simulator.

// A command line tool reports on standard output and error.
#![allow(clippy::print_stdout, clippy::print_stderr)]

use std::path::PathBuf;
use std::process::ExitCode;

use kadupul_gnmi_sim::{Options, scenario::Scenario, service::Credentials, start};

const USAGE: &str = "usage: kadupul-gnmi-sim --scenario FILE --state-dir DIR \
--username NAME --password-file FILE [--listen ADDR:PORT] [--control SOCKET] [--san NAME]...";

fn options(mut args: impl Iterator<Item = String>) -> Result<Options, String> {
    let (mut scenario, mut state_dir, mut username, mut password_file) = (None, None, None, None);
    let mut listen = String::from("127.0.0.1:0");
    let mut control = None;
    let mut extra_sans = Vec::new();
    while let Some(flag) = args.next() {
        let value = args.next().ok_or_else(|| format!("{flag} needs a value"))?;
        match flag.as_str() {
            "--scenario" => scenario = Some(PathBuf::from(value)),
            "--state-dir" => state_dir = Some(PathBuf::from(value)),
            "--username" => username = Some(value),
            "--password-file" => password_file = Some(PathBuf::from(value)),
            "--listen" => listen = value,
            "--control" => control = Some(PathBuf::from(value)),
            "--san" => extra_sans.push(value),
            _ => return Err(format!("unknown option {flag}")),
        }
    }
    let scenario = scenario.ok_or("--scenario is required")?;
    let state_dir = state_dir.ok_or("--state-dir is required")?;
    let password_file = password_file.ok_or("--password-file is required")?;
    let text = std::fs::read_to_string(&scenario)
        .map_err(|e| format!("cannot read {}: {e}", scenario.display()))?;
    let password = std::fs::read_to_string(&password_file)
        .map_err(|e| format!("cannot read {}: {e}", password_file.display()))?
        .trim_end_matches(['\r', '\n'])
        .to_owned();
    if password.is_empty() {
        return Err("the password file is empty".into());
    }
    Ok(Options {
        scenario: Scenario::parse(&text)?,
        credentials: Credentials {
            username: username.ok_or("--username is required")?,
            password,
        },
        listen: listen.parse().map_err(|e| format!("--listen: {e}"))?,
        control: control.unwrap_or_else(|| state_dir.join("control.sock")),
        state_dir,
        extra_sans,
    })
}

#[tokio::main]
async fn main() -> ExitCode {
    let options = match options(std::env::args().skip(1)) {
        Ok(options) => options,
        Err(error) => {
            eprintln!("{error}\n{USAGE}");
            return ExitCode::from(2);
        }
    };
    let ready = options.state_dir.join("ready.json");
    let running = match start(options).await {
        Ok(running) => running,
        Err(error) => {
            eprintln!("cannot start: {error}");
            return ExitCode::FAILURE;
        }
    };
    let line = serde_json::json!({
        "address": running.address.to_string(),
        "control": running.control,
    })
    .to_string();
    if let Err(error) = tokio::fs::write(&ready, &line).await {
        eprintln!("cannot write {}: {error}", ready.display());
        return ExitCode::FAILURE;
    }
    println!("{line}");
    let mut terminate =
        match tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate()) {
            Ok(signal) => signal,
            Err(error) => {
                eprintln!("cannot watch signals: {error}");
                return ExitCode::FAILURE;
            }
        };
    tokio::select! {
        _ = terminate.recv() => {}
        _ = tokio::signal::ctrl_c() => {}
    }
    running.stop();
    ExitCode::SUCCESS
}
