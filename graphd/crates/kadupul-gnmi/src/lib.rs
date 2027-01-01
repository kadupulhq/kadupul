// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Read-only gNMI client and the OpenConfig interface connector.
//!
//! [`run_source`] keeps one gNMI target synchronized into an
//! [`ObservationSink`](kadupul_graph_core::observation::ObservationSink).
//! [`GnmiClient`] is the smaller layer under it. Neither has a way to change
//! a target: `Set` is not exposed.

mod batch;
mod client;
mod connector;
mod credentials;
mod error;
mod path;
mod project;
mod value;

#[cfg(test)]
mod tests;

use std::fmt;
use std::path::PathBuf;
use std::time::Duration;

pub use client::{Capabilities, GnmiClient, SubscribeStream};
pub use connector::run_source;
pub use credentials::{Credentials, Secret};
pub use error::{ClientError, ErrorClass};

/// The schema version stamped on every observation of this connector.
pub const SCHEMA_VERSION: &str = "phase1";

/// The origin gNMI defines for a path that names none.
pub(crate) const DEFAULT_ORIGIN: &str = "openconfig";

/// One gNMI source.
#[derive(Clone)]
pub struct GnmiSourceConfig {
    /// `kc_...`.
    pub source_id: String,
    /// `host:port`.
    pub endpoint: String,
    /// gNMI prefix target, and the node's alias value.
    pub target: String,
    /// Path origin. Empty means `openconfig`.
    pub origin: String,
    /// Label of the `ietf.network/Node` resource.
    pub node_name: String,
    /// `file:<relative path>`.
    pub credential_ref: String,
    pub credentials_dir: PathBuf,
    pub backoff: Backoff,
}

impl fmt::Debug for GnmiSourceConfig {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        // An operator can paste a password into either field by mistake, and
        // this value is printed before anything has validated it.
        let endpoint = if self.endpoint.contains('@') {
            "[redacted]"
        } else {
            &self.endpoint
        };
        let credential_ref = if self.credential_ref.starts_with("file:") {
            self.credential_ref.as_str()
        } else {
            "[redacted]"
        };
        f.debug_struct("GnmiSourceConfig")
            .field("source_id", &self.source_id)
            .field("endpoint", &endpoint)
            .field("target", &self.target)
            .field("origin", &self.origin)
            .field("node_name", &self.node_name)
            .field("credential_ref", &credential_ref)
            .field("credentials_dir", &self.credentials_dir)
            .field("backoff", &self.backoff)
            .finish()
    }
}

/// Bounded exponential backoff with jitter.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Backoff {
    /// Upper bound of the first delay.
    pub initial: Duration,
    /// No delay is longer than this.
    pub max: Duration,
}

impl Default for Backoff {
    fn default() -> Self {
        Self {
            initial: Duration::from_secs(1),
            max: Duration::from_secs(60),
        }
    }
}

impl Backoff {
    /// The delay before retry number `attempt`, counted from zero. Half of it
    /// is fixed and half random, so that sources which failed together do not
    /// reconnect together and none retries immediately.
    pub fn delay(&self, attempt: u32) -> Duration {
        let ceiling = self
            .initial
            .saturating_mul(1_u32.checked_shl(attempt).unwrap_or(u32::MAX))
            .min(self.max);
        let half = ceiling / 2;
        half + half.mul_f64(fastrand::f64())
    }
}
