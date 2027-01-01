// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Repository tasks for the Kadupul Graph workspace.
//!
//! `cargo run -p xtask -- gen-php` regenerates the PHP message classes in
//! `graphd/gen/php` from `graphd/proto`. `cargo run -p xtask -- gen-php
//! --check` regenerates into a temporary directory and fails when the
//! committed files differ, which is the contract drift check CI runs.
//!
//! Both use the protoc binary pinned by Cargo.lock, so the output does not
//! depend on what the host has installed.

// A command-line tool reports through its standard streams.
#![allow(clippy::print_stdout, clippy::print_stderr)]

use std::collections::BTreeMap;
use std::error::Error;
use std::fs;
use std::path::{Path, PathBuf};
use std::process::{Command, ExitCode};

type Result<T> = std::result::Result<T, Box<dyn Error>>;

fn main() -> ExitCode {
    let args: Vec<String> = std::env::args().skip(1).collect();
    let outcome = match args
        .iter()
        .map(String::as_str)
        .collect::<Vec<_>>()
        .as_slice()
    {
        ["gen-php"] => gen_php(false),
        ["gen-php", "--check"] => gen_php(true),
        _ => {
            eprintln!("usage: cargo run -p xtask -- gen-php [--check]");
            return ExitCode::from(2);
        }
    };
    match outcome {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("xtask: {error}");
            ExitCode::FAILURE
        }
    }
}

/// The workspace root, `graphd/`.
fn workspace_root() -> Result<PathBuf> {
    let manifest = PathBuf::from(env!("CARGO_MANIFEST_DIR"));
    let root = manifest
        .parent()
        .and_then(Path::parent)
        .ok_or("xtask is not inside the workspace")?;
    Ok(root.to_path_buf())
}

fn proto_files(dir: &Path, found: &mut Vec<PathBuf>) -> Result<()> {
    for entry in fs::read_dir(dir)? {
        let path = entry?.path();
        if path.is_dir() {
            proto_files(&path, found)?;
        } else if path.extension().is_some_and(|ext| ext == "proto") {
            found.push(path);
        }
    }
    Ok(())
}

/// Every file under `dir`, keyed by its path relative to `dir`.
fn tree(dir: &Path) -> Result<BTreeMap<PathBuf, Vec<u8>>> {
    fn walk(base: &Path, dir: &Path, out: &mut BTreeMap<PathBuf, Vec<u8>>) -> Result<()> {
        for entry in fs::read_dir(dir)? {
            let path = entry?.path();
            if path.is_dir() {
                walk(base, &path, out)?;
            } else {
                out.insert(path.strip_prefix(base)?.to_path_buf(), fs::read(&path)?);
            }
        }
        Ok(())
    }
    let mut out = BTreeMap::new();
    if dir.is_dir() {
        walk(dir, dir, &mut out)?;
    }
    Ok(out)
}

fn gen_php(check: bool) -> Result<()> {
    let root = workspace_root()?;
    let proto_root = root.join("proto");
    let committed = root.join("gen/php");
    // Only the first-party contract is generated for PHP. Third-party
    // protocol definitions under proto/third_party are used by Rust alone.
    let mut protos = Vec::new();
    proto_files(&proto_root.join("kadupul"), &mut protos)?;
    protos.sort();
    if protos.is_empty() {
        return Err("no .proto files found under graphd/proto/kadupul".into());
    }

    let scratch = root.join("target/xtask/gen-php");
    if scratch.exists() {
        fs::remove_dir_all(&scratch)?;
    }
    fs::create_dir_all(&scratch)?;

    let status = Command::new(protoc_bin_vendored::protoc_bin_path()?)
        .arg(format!("--proto_path={}", proto_root.display()))
        .arg(format!("--php_out={}", scratch.display()))
        .args(&protos)
        .status()?;
    if !status.success() {
        return Err(format!("protoc failed with {status}").into());
    }

    let generated = tree(&scratch)?;
    if generated.is_empty() {
        return Err("protoc produced no PHP files".into());
    }

    if check {
        let existing = tree(&committed)?;
        if existing == generated {
            println!(
                "graphd/gen/php matches graphd/proto ({} files)",
                generated.len()
            );
            return Ok(());
        }
        for path in generated
            .keys()
            .filter(|p| existing.get(*p) != generated.get(*p))
        {
            eprintln!("differs or missing: graphd/gen/php/{}", path.display());
        }
        for path in existing.keys().filter(|p| !generated.contains_key(*p)) {
            eprintln!("no longer generated: graphd/gen/php/{}", path.display());
        }
        return Err("graphd/gen/php is out of date; run `cargo run -p xtask -- gen-php`".into());
    }

    if committed.exists() {
        fs::remove_dir_all(&committed)?;
    }
    for (path, bytes) in &generated {
        let target = committed.join(path);
        if let Some(parent) = target.parent() {
            fs::create_dir_all(parent)?;
        }
        fs::write(target, bytes)?;
    }
    println!("wrote {} files to graphd/gen/php", generated.len());
    Ok(())
}
