// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Scenario files: the data a simulated target starts with and how it sends
//! it. The format is documented in `docs/graph/testing.md`.

use std::collections::BTreeMap;

use serde::Deserialize;
use serde_json::{Map, Value};

/// How the target encodes updates.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Emission {
    /// One update per leaf.
    #[default]
    Leaf,
    /// One update per container, as a JSON object. `PROTO` streams always use
    /// leaves.
    Container,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Model {
    pub name: String,
    pub organization: String,
    pub version: String,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Interface {
    pub name: String,
    #[serde(default)]
    pub config: Map<String, Value>,
    /// May hold a nested `counters` object.
    #[serde(default)]
    pub state: Map<String, Value>,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Scenario {
    #[serde(default)]
    pub description: String,
    /// The simulated clock at start, nanoseconds since the Unix epoch, as a
    /// decimal string.
    pub start_time_ns: String,
    /// How far a command without an explicit time advances the clock.
    #[serde(default = "default_step")]
    pub step_ns: String,
    #[serde(default = "default_encodings")]
    pub encodings: Vec<String>,
    #[serde(default)]
    pub emission: Emission,
    /// Send each list entry as an atomic notification.
    #[serde(default)]
    pub atomic: bool,
    pub models: Vec<Model>,
    /// `system/state` leaves, for example `boot-time`.
    #[serde(default)]
    pub system: BTreeMap<String, Value>,
    pub interfaces: Vec<Interface>,
}

fn default_step() -> String {
    "1000000000".into()
}

fn default_encodings() -> Vec<String> {
    vec!["JSON".into(), "JSON_IETF".into(), "PROTO".into()]
}

impl Scenario {
    /// # Errors
    ///
    /// Returns a message when the text is not a scenario.
    pub fn parse(text: &str) -> Result<Self, String> {
        serde_json::from_str(text).map_err(|e| format!("scenario: {e}"))
    }
}
