// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Compiles the contract in `graphd/proto` with the protoc binary pinned by
//! Cargo.lock, so a build never depends on a protoc installed on the host.

use std::path::PathBuf;

const PROTOS: &[&str] = &[
    "kadupul/graph/v1/common.proto",
    "kadupul/graph/v1/resource.proto",
    "kadupul/graph/v1/access.proto",
    "kadupul/graph/v1/read.proto",
    "kadupul/graph/v1/admin.proto",
    "kadupul/graph/v1/registry.proto",
];

fn main() -> Result<(), Box<dyn std::error::Error>> {
    let root = PathBuf::from(std::env::var("CARGO_MANIFEST_DIR")?).join("../../proto");
    let files: Vec<PathBuf> = PROTOS.iter().map(|p| root.join(p)).collect();
    for file in &files {
        println!("cargo:rerun-if-changed={}", file.display());
    }

    let mut config = prost_build::Config::new();
    config.protoc_executable(protoc_bin_vendored::protoc_bin_path()?);
    // uint64 stays u64 and bytes stay Vec<u8>: exact counters are never
    // routed through a float or a signed integer on the Rust side.
    tonic_prost_build::configure()
        .build_client(true)
        .build_server(true)
        .compile_with_config(config, &files, &[root])?;
    Ok(())
}
