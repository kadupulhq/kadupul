// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Generated types, client and server for gNMI, from the unmodified upstream
//! definitions pinned in `graphd/proto/third_party`.
//!
//! The collector uses the client. The local simulator uses the server. Both
//! compile the same definitions, so a disagreement between them is a bug in
//! one of them and not a difference in generated code.

/// Protobuf package `gnmi`.
#[allow(clippy::all, clippy::pedantic, missing_debug_implementations)]
pub mod gnmi {
    tonic::include_proto!("gnmi");
}

/// Protobuf package `gnmi_ext`.
#[allow(clippy::all, clippy::pedantic, missing_debug_implementations)]
pub mod gnmi_ext {
    tonic::include_proto!("gnmi_ext");
}

/// The upstream release the definitions were taken from.
pub const UPSTREAM_TAG: &str = "v0.14.1";
/// The upstream commit the definitions were taken from.
pub const UPSTREAM_COMMIT: &str = "8b7dd494c4f6ff517431965d662621d8884bad0f";
