// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Generated types and services for the Kadupul Graph contract.
//!
//! The contract is the `.proto` files in `graphd/proto`. This crate adds
//! nothing to them; behaviour belongs to the crates that use it.

/// Contract version 1, protobuf package `kadupul.graph.v1`.
#[allow(clippy::all, clippy::pedantic, missing_debug_implementations)]
pub mod v1 {
    tonic::include_proto!("kadupul.graph.v1");
}

/// The contract versions this build can serve.
pub const CONTRACT_VERSIONS: &[&str] = &["v1"];
