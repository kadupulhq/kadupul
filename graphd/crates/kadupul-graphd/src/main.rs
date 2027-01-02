// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! `kadupul-graphd --config <file>` runs the daemon.
//! `kadupul-graphd check-config --config <file>` checks a configuration and
//! its provider manifests and changes nothing.

// The command line reports through the standard streams before, and instead
// of, logging.
#![allow(clippy::print_stdout, clippy::print_stderr)]

use std::path::{Path, PathBuf};
use std::process::ExitCode;

use kadupul_gnmi::{Backoff, GnmiSourceConfig, run_source};
use kadupul_graphd::{Config, ConnectorContext, ConnectorFuture, Connectors, SettingRules, start};
use tokio::signal::unix::{SignalKind, signal};
use tokio_util::sync::CancellationToken;
use tracing_subscriber::filter::{LevelFilter, Targets};
use tracing_subscriber::layer::SubscriberExt;
use tracing_subscriber::util::SubscriberInitExt;

const USAGE: &str = "usage: kadupul-graphd [check-config] --config <file>";

/// The connector kinds this build can run. A connector crate is added here.
fn connectors() -> Connectors {
    Connectors::default().with_settings("gnmi", GNMI_SETTINGS, gnmi)
}

/// Waiting batches (32), calls (20) and the files connectors read. The default
/// of 512 would all be used when many sources connect at once, each thread
/// with a database connection of its own.
const BLOCKING_THREADS: usize = 64;

const GNMI_SETTINGS: SettingRules<'static> = SettingRules {
    names: &["target", "node_name", "origin"],
    identifying: &["target"],
};

/// A `gnmi` source. Settings: `target` (the gNMI prefix target and the
/// node's alias), `origin` (empty means `openconfig`) and `node_name` (the
/// node's label; the source's name when unset).
fn gnmi(context: ConnectorContext) -> ConnectorFuture {
    let ConnectorContext {
        source,
        sink,
        status,
        credentials_dir,
        shutdown,
    } = context;
    let setting = |key: &str| source.settings.get(key).cloned().unwrap_or_default();
    let node_name = match setting("node_name") {
        name if name.is_empty() => source.name.clone(),
        name => name,
    };
    let config = GnmiSourceConfig {
        target: setting("target"),
        origin: setting("origin"),
        node_name,
        source_id: source.id,
        endpoint: source.endpoint,
        credential_ref: source.credential_ref,
        credentials_dir,
        backoff: Backoff::default(),
    };
    Box::pin(run_source(config, sink, status, shutdown))
}

fn main() -> ExitCode {
    let args: Vec<_> = std::env::args_os().skip(1).collect();
    let (check, rest) = match args.split_first() {
        Some((first, rest)) if first == "check-config" => (true, rest),
        _ => (false, args.as_slice()),
    };
    let path = match rest {
        [flag, path] if flag == "--config" => PathBuf::from(path),
        [flag] if !check && flag == "--version" => {
            println!("kadupul-graphd {}", env!("CARGO_PKG_VERSION"));
            return ExitCode::SUCCESS;
        }
        _ => {
            eprintln!("{USAGE}");
            return ExitCode::from(2);
        }
    };
    let outcome = if check {
        check_config(&path)
    } else {
        run(&path)
    };
    match outcome {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("kadupul-graphd: {error}");
            ExitCode::FAILURE
        }
    }
}

fn check_config(path: &Path) -> Result<(), Box<dyn std::error::Error>> {
    let config = Config::load(path)?;
    let registry = config.registry()?;
    println!(
        "{} is valid: {} providers, {} resource types",
        path.display(),
        registry.providers().count(),
        registry.resource_types("").count()
    );
    Ok(())
}

fn run(path: &Path) -> Result<(), Box<dyn std::error::Error>> {
    let config = Config::load(path)?;
    // Libraries log only warnings: their lower levels can describe requests.
    let level = LevelFilter::from_level(config.log.level.into());
    let filter = Targets::new()
        .with_default(level.min(LevelFilter::WARN))
        .with_target("kadupul", level);
    tracing_subscriber::registry()
        .with(
            tracing_subscriber::fmt::layer()
                .json()
                .flatten_event(true)
                .with_writer(std::io::stderr),
        )
        .with(filter)
        .init();
    // The message of a panic can quote the data that caused it, so only the
    // place is logged.
    std::panic::set_hook(Box::new(|panic| {
        let location = panic.location().map(ToString::to_string);
        tracing::error!(location, "panic");
    }));

    let runtime = tokio::runtime::Builder::new_multi_thread()
        .enable_all()
        .max_blocking_threads(BLOCKING_THREADS)
        .build()?;
    let outcome: Result<(), Box<dyn std::error::Error>> = runtime.block_on(async {
        // Installed before the sockets appear, so that a stop request right
        // after that is not lost.
        let mut terminate = signal(SignalKind::terminate())?;
        let mut interrupt = signal(SignalKind::interrupt())?;
        let shutdown = CancellationToken::new();
        let stop = shutdown.clone();
        tokio::spawn(async move {
            tokio::select! {
                _ = terminate.recv() => {}
                _ = interrupt.recv() => {}
            }
            stop.cancel();
        });
        let daemon = start(&config, connectors(), shutdown).await?;
        daemon.wait().await?;
        Ok(())
    });
    if let Err(error) = &outcome {
        tracing::error!(%error, "the daemon failed");
    }
    outcome
}
