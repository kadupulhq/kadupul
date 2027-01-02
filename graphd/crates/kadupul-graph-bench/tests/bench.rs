// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The benchmark at a tiny profile: that it runs, and that it fails when it
//! should.

use std::path::Path;
use std::process::{Command, Output};

use serde_json::Value as Json;

type TestResult<T = ()> = Result<T, Box<dyn std::error::Error>>;

const BENCH: &str = env!("CARGO_BIN_EXE_kadupul-graph-bench");
const TINY: [&str; 6] = ["--nodes", "8", "--interfaces", "5", "--batch", "40"];

fn bench(command: &str, args: &[&str]) -> TestResult<Output> {
    Ok(Command::new(BENCH)
        .arg(command)
        .args(args)
        .args(if command == "verify" {
            &[][..]
        } else {
            &TINY[..]
        })
        .output()?)
}

fn succeeded(output: &Output) -> TestResult<String> {
    if !output.status.success() {
        return Err(String::from_utf8_lossy(&output.stderr).into_owned().into());
    }
    Ok(String::from_utf8(output.stdout.clone())?)
}

/// Builds the daemon and the simulator, which cargo does not do for a test of
/// another package.
fn build_programs() -> TestResult {
    let profile = if cfg!(debug_assertions) {
        "dev"
    } else {
        "release"
    };
    let built = Command::new(env!("CARGO"))
        .args(["build", "--locked", "-p", "kadupul-graphd"])
        .args(["-p", "kadupul-gnmi-sim"])
        .args(["--profile", profile])
        .status()?;
    assert!(built.success());
    assert!(Path::new(BENCH).with_file_name("kadupul-graphd").exists());
    Ok(())
}

#[test]
fn a_run_measures_everything_and_judges_nothing_here() -> TestResult {
    build_programs()?;
    let dir = tempfile::tempdir()?;
    for unsafe_no_sync in [false, true] {
        let file = dir.path().join("report.json");
        let path = file.to_str().ok_or("a path that is not text")?;
        let mut args = vec!["--reads", "50", "--restarts", "2", "--json", path];
        if unsafe_no_sync {
            args.push("--unsafe-no-sync");
        }
        let table = succeeded(&bench("run", &args)?)?;
        let report: Json = serde_json::from_slice(&std::fs::read(&file)?)?;
        // 8 nodes, 40 interfaces, 16 properties each.
        assert_eq!(report["ingest"]["load"]["updates"], 640);
        assert_eq!(report["ingest"]["load"]["batches"], 16);
        assert_eq!(report["ingest"]["replay"]["updates"], 640);
        assert!(report["ingest"]["change"]["updates"].as_u64() > Some(0));
        assert_eq!(report["verified"]["resources"], 48);
        assert_eq!(report["verified"]["properties_compared"], 640);
        assert_eq!(report["daemon"]["restart"]["count"], 2);
        assert_eq!(report["daemon"]["reads"]["get_resource"]["samples"], 50);
        assert!(report["daemon"]["rss_loaded_kib"].as_u64() > Some(0));
        assert_eq!(report["budgets"]["comparable"], false);
        assert_eq!(report["budgets"]["rss_kib"]["verdict"], "not judged");
        let synchronous = &report["ingest"]["durability"]["synchronous"];
        assert_eq!(*synchronous, if unsafe_no_sync { "OFF" } else { "FULL" });
        assert_eq!(table.contains("INVALID FOR BUDGETS"), unsafe_no_sync);
    }
    Ok(())
}

#[test]
fn sources_are_ingested_through_the_daemon() -> TestResult {
    build_programs()?;
    let dir = tempfile::tempdir()?;
    let file = dir.path().join("report.json");
    let path = file.to_str().ok_or("a path that is not text")?;
    succeeded(&bench("sources", &["--restarts", "1", "--json", path])?)?;
    let report: Json = serde_json::from_slice(&std::fs::read(&file)?)?;
    let sources = &report["sources"];
    assert_eq!(
        (&sources["resources"], &sources["properties"]),
        (&48.into(), &640.into())
    );
    for reads in [&sources["reads_idle"], &sources["restarts"][0]["reads"]] {
        assert!(reads["samples"].as_u64() > Some(0));
        assert_eq!(reads["failures"], 0);
    }
    for change in sources["changes"].as_array().ok_or("no changes")? {
        assert_eq!(change["stored"]["samples"], 8);
    }
    assert!(sources["restart_max_rss_peak_kib"].as_f64() > Some(0.0));
    assert_eq!(report["budgets"]["rss_kib"]["verdict"], "not judged");
    Ok(())
}

#[test]
fn killed_writers_lose_nothing_acknowledged() -> TestResult {
    let text = succeeded(&bench("crash", &["--rounds", "3"])?)?;
    assert!(text.contains("3 writers killed"), "{text}");
    Ok(())
}

/// The proof is worth something only if a loss would be noticed.
#[test]
fn verification_notices_a_lost_batch_and_a_partial_one() -> TestResult {
    let dir = tempfile::tempdir()?;
    let root = dir.path().to_str().ok_or("a path that is not text")?;
    succeeded(&bench("crash", &["--rounds", "1", "--work-dir", root])?)?;
    let work = dir.path().join("crash-0");
    let verify = || -> TestResult<Output> {
        bench(
            "verify",
            &[
                "--work-dir",
                work.to_str().ok_or("a path that is not text")?,
            ],
        )
    };
    let refused = |why: &str| -> TestResult {
        let output = verify()?;
        let error = String::from_utf8_lossy(&output.stderr).into_owned();
        assert!(!output.status.success() && error.contains(why), "{error}");
        Ok(())
    };
    let first: Json = serde_json::from_str(&succeeded(&verify()?)?)?;
    assert!(first["batches_acknowledged"].as_u64() > Some(0));

    let store = rusqlite::Connection::open(work.join("data/graph.sqlite3"))?;
    store.execute_batch("CREATE TEMP TABLE kept AS SELECT * FROM fact")?;
    // One property of one batch.
    let one = "DELETE FROM fact WHERE (subject, facet, name) =
        (SELECT subject, facet, name FROM fact LIMIT 1)";
    assert!(store.execute(one, [])? > 0);
    refused("is missing")?;
    store.execute_batch("INSERT OR IGNORE INTO fact SELECT * FROM kept")?;
    succeeded(&verify()?)?;

    // A value that another batch could have written.
    store.execute(
        "UPDATE fact SET value = NULL WHERE name = 'last-change'",
        [],
    )?;
    refused("last-change")?;
    store.execute_batch("INSERT OR REPLACE INTO fact SELECT * FROM kept")?;
    succeeded(&verify()?)?;

    // The record of the last acknowledged batch.
    let last = "DELETE FROM applied_batch WHERE recorded_at = (SELECT MAX(recorded_at) FROM applied_batch)";
    let in_doubt = first["batches_durable"] != first["batches_acknowledged"];
    for _ in 0..1 + usize::from(in_doubt) {
        assert_eq!(store.execute(last, [])?, 1);
    }
    refused("was acknowledged and is not in the store")?;
    Ok(())
}
