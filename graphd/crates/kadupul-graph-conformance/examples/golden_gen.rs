// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Writes `graphd/fixtures/golden/<name>.binpb` from `<name>.json`.

// A development tool reports what it wrote.
#![allow(clippy::print_stdout)]

use std::path::PathBuf;
use std::process::Command;

use prost::Message as _;
use prost_reflect::{DescriptorPool, DynamicMessage};

fn main() -> Result<(), Box<dyn std::error::Error>> {
    let crate_dir = PathBuf::from(env!("CARGO_MANIFEST_DIR"));
    let protos = crate_dir.join("../../proto");
    let golden = crate_dir.join("../../fixtures/golden");
    let set = std::env::temp_dir().join(format!("kadupul-golden-{}.pb", std::process::id()));

    let status = Command::new(protoc_bin_vendored::protoc_bin_path()?)
        .arg("-I")
        .arg(&protos)
        .arg("--include_imports")
        .arg("--descriptor_set_out")
        .arg(&set)
        .args([
            "kadupul/graph/v1/access.proto",
            "kadupul/graph/v1/common.proto",
            "kadupul/graph/v1/resource.proto",
            "kadupul/graph/v1/read.proto",
        ])
        .status()?;
    if !status.success() {
        return Err("protoc failed".into());
    }
    let pool = DescriptorPool::decode(std::fs::read(&set)?.as_slice())?;
    std::fs::remove_file(&set)?;

    for (name, message) in kadupul_graph_conformance::manifest()? {
        let descriptor = pool
            .get_message_by_name(&message)
            .ok_or_else(|| format!("unknown message {message}"))?;
        let text = std::fs::read_to_string(golden.join(format!("{name}.json")))?;
        let mut json = serde_json::Deserializer::from_str(&text);
        let decoded = DynamicMessage::deserialize(descriptor, &mut json)?;
        json.end()?;
        std::fs::write(
            golden.join(format!("{name}.binpb")),
            decoded.encode_to_vec(),
        )?;
        println!("wrote {name}.binpb");
    }
    Ok(())
}
