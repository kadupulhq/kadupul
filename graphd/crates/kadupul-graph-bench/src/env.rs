// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Files of one run, and facts about the machine and the build.

use std::os::unix::fs::DirBuilderExt;
use std::path::{Path, PathBuf};
use std::process::Command;
use std::sync::Arc;

use kadupul_graph_core::registry::Registry;
use kadupul_graph_store::{STORE_FILE, Store, StoreOptions};
use rusqlite::{Connection, OpenFlags};
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Value as Json, json};

use crate::Result;
use crate::workload::Profile;

/// The directory one run works in. The processes of a run find each other's
/// results through it.
#[derive(Debug, Clone)]
pub struct Work(pub PathBuf);

impl Work {
    pub fn data(&self) -> PathBuf {
        self.0.join("data")
    }

    pub fn store_file(&self) -> PathBuf {
        self.data().join(STORE_FILE)
    }

    pub fn acks(&self) -> PathBuf {
        self.0.join("acks")
    }

    pub fn create(&self, profile: &Profile) -> Result<()> {
        // The daemon refuses a data directory that others can enter.
        std::fs::DirBuilder::new()
            .recursive(true)
            .mode(0o700)
            .create(self.data())?;
        if std::fs::read_dir(self.data())?.next().is_some() {
            return Err(format!("{} is not empty", self.data().display()).into());
        }
        self.write("profile.json", profile)
    }

    pub fn write(&self, name: &str, value: &impl Serialize) -> Result<()> {
        Ok(std::fs::write(
            self.0.join(name),
            serde_json::to_vec_pretty(value)?,
        )?)
    }

    pub fn read<T: DeserializeOwned>(&self, name: &str) -> Result<T> {
        let path = self.0.join(name);
        let bytes =
            std::fs::read(&path).map_err(|e| format!("cannot read {}: {e}", path.display()))?;
        Ok(serde_json::from_slice(&bytes)?)
    }

    pub fn open_store(&self, unsafe_no_sync: bool) -> Result<Store> {
        let mut manifests = Vec::new();
        for file in std::fs::read_dir(providers_dir())? {
            let path = file?.path();
            if path.extension().is_some_and(|e| e == "json") {
                manifests.push(Registry::parse_manifest(&std::fs::read_to_string(path)?)?);
            }
        }
        let options = StoreOptions {
            unsafe_no_sync,
            ..StoreOptions::new(self.data())
        };
        Ok(Store::open(options, Arc::new(Registry::build(manifests)?))?)
    }

    /// A connection of its own, which cannot write.
    pub fn open_sql(&self) -> Result<Connection> {
        Ok(Connection::open_with_flags(
            self.store_file(),
            OpenFlags::SQLITE_OPEN_READ_ONLY | OpenFlags::SQLITE_OPEN_NO_MUTEX,
        )?)
    }

    /// Sizes of the store file and its write-ahead log.
    pub fn sizes(&self) -> Json {
        let size = |suffix: &str| {
            let mut path = self.store_file().into_os_string();
            path.push(suffix);
            std::fs::metadata(path).map_or(0, |m| m.len())
        };
        json!({"store_bytes": size(""), "wal_bytes": size("-wal")})
    }
}

pub fn providers_dir() -> PathBuf {
    Path::new(env!("CARGO_MANIFEST_DIR")).join("../../providers")
}

pub fn count(db: &Connection, sql: &str) -> Result<u64> {
    let count: i64 = db.query_row(sql, [], |row| row.get(0))?;
    Ok(count.unsigned_abs())
}

/// Resident set size of a process in KiB.
pub fn rss_kib(pid: u32) -> Result<u64> {
    let text = output("ps", &["-o", "rss=", "-p", &pid.to_string()]);
    text.parse()
        .map_err(|_| format!("ps reported no memory for process {pid}").into())
}

/// The trimmed output of a command, and empty when it cannot run: these
/// values describe the run and do not decide it.
fn output(program: &str, args: &[&str]) -> String {
    Command::new(program)
        .args(args)
        .output()
        .ok()
        .filter(|o| o.status.success())
        .and_then(|o| String::from_utf8(o.stdout).ok())
        .unwrap_or_default()
        .trim()
        .to_owned()
}

pub fn load_average() -> String {
    let linux = std::fs::read_to_string("/proc/loadavg").unwrap_or_default();
    if linux.is_empty() {
        output("sysctl", &["-n", "vm.loadavg"])
            .trim_matches(['{', '}', ' '])
            .to_owned()
    } else {
        linux.trim().to_owned()
    }
}

pub fn environment() -> Json {
    let (cpu, memory) = if cfg!(target_os = "macos") {
        let bytes: u64 = output("sysctl", &["-n", "hw.memsize"]).parse().unwrap_or(0);
        (
            output("sysctl", &["-n", "machdep.cpu.brand_string"]),
            format!("{} GiB", bytes >> 30),
        )
    } else {
        let field = |file: &str, name: &str| {
            std::fs::read_to_string(file)
                .unwrap_or_default()
                .lines()
                .find(|l| l.starts_with(name))
                .and_then(|l| l.split_once(':'))
                .map(|(_, value)| value.trim().to_owned())
                .unwrap_or_default()
        };
        (
            field("/proc/cpuinfo", "model name"),
            field("/proc/meminfo", "MemTotal"),
        )
    };
    let os = match output("sw_vers", &["-productVersion"]) {
        version if version.is_empty() => output("uname", &["-sr"]),
        version => format!("macOS {version}"),
    };
    json!({
        "os": os,
        "cpu": cpu,
        "cores": std::thread::available_parallelism().map_or(0, usize::from),
        "memory": memory,
        "target": env!("BENCH_TARGET"),
        "toolchain": env!("BENCH_RUSTC"),
        "build_profile": env!("BENCH_PROFILE"),
        "opt_level": env!("BENCH_OPT_LEVEL"),
        "revision": output("git", &["-C", env!("CARGO_MANIFEST_DIR"), "describe", "--always", "--dirty"]),
        "sqlite": rusqlite::version(),
    })
}

/// Nearest-rank percentiles of durations in nanoseconds, in microseconds.
pub fn percentiles(mut samples: Vec<u64>) -> Json {
    samples.sort_unstable();
    let at = |percent: usize| {
        let rank = (samples.len() * percent).div_ceil(100).max(1);
        samples.get(rank - 1).map(|ns| *ns as f64 / 1_000.0)
    };
    json!({
        "samples": samples.len(),
        "p50_us": at(50),
        "p95_us": at(95),
        "p99_us": at(99),
        "max_us": at(100),
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn percentiles_are_nearest_rank() {
        let got = percentiles((1..=200).rev().map(|n| n * 1_000).collect());
        let values = ["p50_us", "p95_us", "p99_us", "max_us"].map(|k| got[k].as_f64());
        assert_eq!(values, [Some(100.0), Some(190.0), Some(198.0), Some(200.0)]);
        assert_eq!(percentiles(vec![5_000])["p50_us"], 5.0);
        assert!(percentiles(Vec::new())["p50_us"].is_null());
    }
}
