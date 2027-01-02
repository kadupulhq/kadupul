// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Compiles the vendored gNMI definitions after checking that they are the
//! pinned upstream bytes recorded in `graphd/proto/third_party/README.md`.

use std::fmt::Write as _;
use std::path::PathBuf;

use sha2::{Digest, Sha256};

const PINNED: &[(&str, &str)] = &[
    (
        "github.com/openconfig/gnmi/proto/gnmi/gnmi.proto",
        "45abf90bfee289544e2430c8ce1b5b10e4f851736a508ddba54d3cf12e82f7b7",
    ),
    (
        "github.com/openconfig/gnmi/proto/gnmi_ext/gnmi_ext.proto",
        "b0e96bd0c540cf249512783ee5abeb3f0d05805115f18c7d714ac90316981e2e",
    ),
];

fn main() -> Result<(), Box<dyn std::error::Error>> {
    let root = PathBuf::from(std::env::var("CARGO_MANIFEST_DIR")?).join("../../proto/third_party");
    let mut files = Vec::new();
    for (relative, expected) in PINNED {
        let path = root.join(relative);
        println!("cargo:rerun-if-changed={}", path.display());
        let digest = Sha256::digest(std::fs::read(&path)?);
        let mut actual = String::new();
        for byte in digest {
            write!(actual, "{byte:02x}")?;
        }
        if actual != *expected {
            return Err(format!(
                "{relative} does not match its pinned checksum (expected {expected}, found {actual})"
            )
            .into());
        }
        files.push(path);
    }

    let mut config = prost_build::Config::new();
    config.protoc_executable(protoc_bin_vendored::protoc_bin_path()?);
    tonic_prost_build::configure()
        .build_client(true)
        .build_server(true)
        .compile_with_config(
            config,
            &files,
            &[root, protoc_bin_vendored::include_path()?],
        )?;
    Ok(())
}
