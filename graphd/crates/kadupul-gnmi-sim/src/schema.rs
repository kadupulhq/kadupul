// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The part of the OpenConfig schema the simulator implements, taken from
//! `openconfig-interfaces.yang` (openconfig/public commit
//! 966c94ea195b33f7d597e438cd667bf1e98fe15c) and the boot time of
//! `openconfig-system`.

use crate::path::Elem;

/// What a leaf holds, which decides its typed value and its RFC 7951 form.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Kind {
    Text,
    Bool,
    /// `uint8` to `uint32`: a JSON number in RFC 7951.
    Uint,
    /// `uint64` and `counter64`: a JSON string in RFC 7951.
    Uint64,
}

const CONFIG: &[(&str, Kind)] = &[
    ("name", Kind::Text),
    ("type", Kind::Text),
    ("mtu", Kind::Uint),
    ("loopback-mode", Kind::Text),
    ("description", Kind::Text),
    ("enabled", Kind::Bool),
];

const STATE_ONLY: &[(&str, Kind)] = &[
    ("ifindex", Kind::Uint),
    ("admin-status", Kind::Text),
    ("oper-status", Kind::Text),
    ("last-change", Kind::Uint64),
    ("logical", Kind::Bool),
    ("management", Kind::Bool),
    ("cpu", Kind::Bool),
];

const COUNTERS: &[&str] = &[
    "in-octets",
    "in-pkts",
    "in-unicast-pkts",
    "in-broadcast-pkts",
    "in-multicast-pkts",
    "in-errors",
    "in-discards",
    "out-octets",
    "out-pkts",
    "out-unicast-pkts",
    "out-broadcast-pkts",
    "out-multicast-pkts",
    "out-discards",
    "out-errors",
    "in-unknown-protos",
    "in-fcs-errors",
    "carrier-transitions",
    "last-clear",
];

/// The kind of the leaf at a concrete path, or `None` when the path is not a
/// leaf of this schema.
#[must_use]
pub fn leaf_kind(path: &[Elem]) -> Option<Kind> {
    let names: Vec<&str> = path.iter().map(|e| e.name.as_str()).collect();
    match names.as_slice() {
        ["interfaces", "interface", "name"] => Some(Kind::Text),
        ["interfaces", "interface", "config", leaf] => find(CONFIG, leaf),
        ["interfaces", "interface", "state", leaf] => {
            find(CONFIG, leaf).or_else(|| find(STATE_ONLY, leaf))
        }
        ["interfaces", "interface", "state", "counters", leaf] => {
            COUNTERS.contains(leaf).then_some(Kind::Uint64)
        }
        ["system", "state", "boot-time"] => Some(Kind::Uint64),
        _ => None,
    }
}

fn find(table: &[(&str, Kind)], leaf: &str) -> Option<Kind> {
    table.iter().find(|(n, _)| *n == leaf).map(|(_, k)| *k)
}

/// Why a requested path cannot be served.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum PathError {
    /// Syntactically wrong: gNMI `INVALID_ARGUMENT`.
    Invalid(String),
    /// Well formed, but not implemented here: gNMI `UNIMPLEMENTED`.
    Unimplemented(String),
}

/// Checks that a pattern names a node of the schema.
///
/// # Errors
///
/// See [`PathError`].
pub fn check(pattern: &[Elem]) -> Result<(), PathError> {
    const NODES: &[&[&str]] = &[
        &["interfaces", "interface", "name"],
        &["interfaces", "interface", "config"],
        &["interfaces", "interface", "state"],
        &["interfaces", "interface", "state", "counters"],
        &["system", "state", "boot-time"],
    ];
    for elem in pattern {
        if elem.name.is_empty() {
            return Err(PathError::Invalid("empty path element name".into()));
        }
        let is_list = elem.name == "interface";
        if elem.keys.keys().any(|k| !is_list || k != "name") {
            return Err(PathError::Invalid(format!(
                "element {} has a key it does not define",
                elem.name
            )));
        }
    }
    let names: Vec<&str> = pattern.iter().map(|e| e.name.as_str()).collect();
    let known = NODES.iter().any(|node| node.starts_with(&names)) || leaf_kind(pattern).is_some();
    if known {
        Ok(())
    } else {
        Err(PathError::Unimplemented(format!(
            "path is not implemented: /{}",
            names.join("/")
        )))
    }
}
