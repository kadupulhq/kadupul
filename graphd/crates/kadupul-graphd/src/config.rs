// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The configuration file and the provider manifests it points to.

use std::path::{Path, PathBuf};
use std::time::Duration;

use kadupul_graph_core::registry::Registry;
use serde::Deserialize;

use crate::Error;

/// The contract's cap. A configuration may lower it and not raise it.
const CONTRACT_MAX_PAGE_SIZE: u32 = 500;

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Config {
    pub data_dir: PathBuf,
    pub runtime_dir: PathBuf,
    pub credentials_dir: PathBuf,
    pub providers_dir: PathBuf,
    /// User ids that may connect to the read socket. Empty admits only the
    /// daemon's own.
    #[serde(default)]
    pub read_uids: Vec<u32>,
    /// User ids that may connect to the administrative socket. Empty admits
    /// only the daemon's own.
    #[serde(default)]
    pub admin_uids: Vec<u32>,
    #[serde(default)]
    pub limits: Limits,
    #[serde(default)]
    pub log: Log,
}

#[derive(Debug, Clone, Copy, Deserialize)]
#[serde(default, deny_unknown_fields)]
pub struct Limits {
    pub max_message_bytes: usize,
    pub default_page_size: u32,
    pub max_page_size: u32,
    pub max_deadline_ms: u64,
    /// Open connections on each socket.
    pub max_connections: usize,
}

impl Default for Limits {
    fn default() -> Self {
        Self {
            max_message_bytes: 4 << 20,
            default_page_size: 50,
            max_page_size: CONTRACT_MAX_PAGE_SIZE,
            max_deadline_ms: 30_000,
            max_connections: 256,
        }
    }
}

impl Limits {
    #[must_use]
    pub fn max_deadline(&self) -> Duration {
        Duration::from_millis(self.max_deadline_ms)
    }

    /// Zero asks for the default, and a larger page is cut to the maximum.
    pub(crate) fn page_size(&self, requested: u32) -> usize {
        let size = match requested {
            0 => self.default_page_size,
            size => size.min(self.max_page_size),
        };
        size as usize
    }
}

#[derive(Debug, Clone, Deserialize)]
#[serde(default, deny_unknown_fields)]
pub struct Log {
    pub level: Level,
}

impl Default for Log {
    fn default() -> Self {
        Self { level: Level::Info }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Level {
    Error,
    Warn,
    Info,
    Debug,
}

impl From<Level> for tracing::Level {
    fn from(level: Level) -> Self {
        match level {
            Level::Error => Self::ERROR,
            Level::Warn => Self::WARN,
            Level::Info => Self::INFO,
            Level::Debug => Self::DEBUG,
        }
    }
}

impl Config {
    pub fn load(path: &Path) -> Result<Self, Error> {
        let text = std::fs::read_to_string(path)
            .map_err(|e| Error::new(format!("cannot read {}: {e}", path.display())))?;
        let config: Self = toml::from_str(&text)
            .map_err(|e| Error::new(format!("{} is invalid: {e}", path.display())))?;
        config.check()?;
        Ok(config)
    }

    fn check(&self) -> Result<(), Error> {
        for (key, path) in [
            ("data_dir", &self.data_dir),
            ("runtime_dir", &self.runtime_dir),
            ("credentials_dir", &self.credentials_dir),
            ("providers_dir", &self.providers_dir),
        ] {
            if !path.is_absolute() {
                return Err(Error::new(format!("{key} must be an absolute path")));
            }
        }
        let limits = &self.limits;
        if !(64 << 10..=64 << 20).contains(&limits.max_message_bytes) {
            return Err(Error::new(
                "limits.max_message_bytes must be between 65536 and 67108864",
            ));
        }
        if !(1..=CONTRACT_MAX_PAGE_SIZE).contains(&limits.max_page_size) {
            return Err(Error::new(format!(
                "limits.max_page_size must be between 1 and {CONTRACT_MAX_PAGE_SIZE}"
            )));
        }
        if !(1..=limits.max_page_size).contains(&limits.default_page_size) {
            return Err(Error::new(
                "limits.default_page_size must be between 1 and limits.max_page_size",
            ));
        }
        if !(1..=3_600_000).contains(&limits.max_deadline_ms) {
            return Err(Error::new(
                "limits.max_deadline_ms must be between 1 and 3600000",
            ));
        }
        if !(1..=65_536).contains(&limits.max_connections) {
            return Err(Error::new(
                "limits.max_connections must be between 1 and 65536",
            ));
        }
        Ok(())
    }

    /// Loads every `*.json` manifest in `providers_dir` as one registry.
    pub fn registry(&self) -> Result<Registry, Error> {
        let dir = &self.providers_dir;
        let unreadable = |e| Error::new(format!("cannot read {}: {e}", dir.display()));
        let mut files = Vec::new();
        for entry in std::fs::read_dir(dir).map_err(unreadable)? {
            let path = entry.map_err(unreadable)?.path();
            if path.extension().is_some_and(|e| e == "json") {
                files.push(path);
            }
        }
        if files.is_empty() {
            return Err(Error::new(format!(
                "{} has no provider manifest",
                dir.display()
            )));
        }
        files.sort();
        let mut manifests = Vec::new();
        for file in files {
            let text = std::fs::read_to_string(&file)
                .map_err(|e| Error::new(format!("cannot read {}: {e}", file.display())))?;
            manifests.push(
                Registry::parse_manifest(&text)
                    .map_err(|e| Error::new(format!("{} is invalid: {e}", file.display())))?,
            );
        }
        Registry::build(manifests)
            .map_err(|e| Error::new(format!("{} is invalid: {e}", dir.display())))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const DIRS: &str = "data_dir = '/d'\nruntime_dir = '/r'\n\
                        credentials_dir = '/c'\nproviders_dir = '/p'\n";

    fn parse(extra: &str) -> Result<Config, String> {
        let config: Config =
            toml::from_str(&format!("{DIRS}{extra}")).map_err(|e| e.to_string())?;
        config.check().map_err(|e| e.to_string())?;
        Ok(config)
    }

    #[test]
    fn defaults_match_the_contract() -> Result<(), String> {
        let config = parse("")?;
        assert_eq!(config.limits.max_message_bytes, 4_194_304);
        let sizes = [0, 7, 500, 501, u32::MAX].map(|n| config.limits.page_size(n));
        assert_eq!(sizes, [50, 7, 500, 500, 500]);
        assert!(config.read_uids.is_empty() && config.admin_uids.is_empty());
        Ok(())
    }

    #[test]
    fn mistakes_are_refused() {
        for bad in [
            "read_uid = [1]",
            "read_uids = [-1]",
            "[limits]\nmax_page_size = 501",
            "[limits]\nmax_page_size = 10",
            "[limits]\ndefault_page_size = 0",
            "[limits]\nmax_message_bytes = 1",
            "[limits]\nmax_deadline_ms = 0",
            "[limits]\nmax_connections = 0",
            "[log]\nlevel = 'loud'",
        ] {
            assert!(parse(bad).is_err(), "{bad}");
        }
        assert!(toml::from_str::<Config>("data_dir = '/d'").is_err());
    }
}
