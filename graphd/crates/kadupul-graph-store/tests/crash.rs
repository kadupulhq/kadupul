// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! SIGKILL in the middle of ingestion.
//!
//! The test binary starts itself as the writer. The writer prints a line
//! after each acknowledged batch; the parent kills it without warning and
//! checks what a new process finds.

mod common;

use std::io::{BufRead, BufReader, Write};
use std::path::Path;
use std::process::{Command, Stdio};

use common::*;
use kadupul_graph_core::observation::{ObservationBatch, ObservationSink};

const DIR: &str = "KADUPUL_GRAPH_CRASH_DIR";
const SOURCE: &str = "KADUPUL_GRAPH_CRASH_SOURCE";
const NODES: usize = 40;
/// One resource and one alias per node, and one relationship.
const CHANGES: u64 = 2 * NODES as u64 + 1;

fn numbered(source: &str, n: usize) -> ObservationBatch {
    let name = |i: usize| format!("b{n}-n{i}");
    let mut b = batch(
        source,
        &format!("batch-{n}"),
        (0..NODES)
            .map(|i| node(&name(i), 100, vec![uint("octets", u64::MAX, 100)]))
            .collect(),
    );
    b.relationships = vec![link(node_key(&name(0)), node_key(&name(1)), "", 100)];
    b.checkpoint = Some(n.to_string().into_bytes());
    b
}

#[test]
#[ignore = "the writer process that the crash test starts"]
fn writer() -> TestResult {
    let (Ok(dir), Ok(source)) = (std::env::var(DIR), std::env::var(SOURCE)) else {
        return Ok(());
    };
    let store = open(Path::new(&dir))?;
    let mut out = std::io::stdout();
    for n in 0.. {
        let applied = store.apply(numbered(&source, n))?;
        writeln!(out, "ack {n} {}", applied.position)?;
        out.flush()?;
    }
    Ok(())
}

#[test]
fn an_acknowledged_batch_survives_sigkill_and_a_partial_one_is_never_seen() -> TestResult {
    for round in 0..4usize {
        let f = Fixture::new()?;
        let base = f.store.position();
        let Fixture {
            dir, store, source, ..
        } = f;
        drop(store);

        let mut child = Command::new(std::env::current_exe()?)
            .args(["--exact", "writer", "--ignored", "--nocapture"])
            .env(DIR, dir.path())
            .env(SOURCE, &source)
            .stdout(Stdio::piped())
            .spawn()?;
        let mut acknowledged = Vec::new();
        let lines = BufReader::new(child.stdout.take().ok_or("no stdout")?).lines();
        let mut killed = false;
        // After the kill, read on: a line already in the pipe is an
        // acknowledgement too.
        for line in lines {
            let line = line?;
            let Some(ack) = line.split_once("ack ").map(|(_, ack)| ack) else {
                continue;
            };
            // A line cut by the kill is not an acknowledgement.
            if let Some((n, position)) = ack.split_once(' ')
                && let (Ok(n), Ok(position)) = (n.parse::<usize>(), position.parse::<u64>())
                && (n + 1) as u64 * CHANGES + base == position
            {
                acknowledged.push(n);
            }
            if !killed && acknowledged.len() > 3 + round * 2 {
                // Different rounds stop at different points of a commit.
                std::thread::sleep(std::time::Duration::from_micros(700 * round as u64));
                child.kill()?;
                killed = true;
            }
        }
        child.wait()?;
        assert!(killed, "the writer ended by itself");
        let acked = acknowledged.len();
        assert_eq!(acknowledged, (0..acked).collect::<Vec<_>>());

        let store = open(dir.path())?;
        let f = Fixture {
            root: store
                .status(&kadupul_graph_store::Cancel::default())?
                .root_scope_id,
            scope: String::new(),
            source: source.clone(),
            store,
            dir,
        };
        // Whole batches only, and every acknowledged one.
        let written = f.store.position() - base;
        assert_eq!(written % CHANGES, 0, "a partial batch is visible");
        let durable = usize::try_from(written / CHANGES)?;
        assert!(durable >= acked, "{durable} durable, {acked} acknowledged");
        let status = f.store.status(&kadupul_graph_store::Cancel::default())?;
        assert_eq!(status.resource_count, (durable * NODES) as u64);
        assert_eq!(status.relationship_count, durable as u64);
        assert_eq!(
            f.store.checkpoint(&source)?,
            Some((durable - 1).to_string().into_bytes())
        );

        let mut expected = 1;
        loop {
            let changes = f.store.changes_after(expected - 1, 1_000)?;
            if changes.is_empty() {
                break;
            }
            for change in changes {
                assert_eq!(change.position, expected, "positions have a gap");
                expected += 1;
            }
        }
        assert_eq!(expected - 1, f.store.position());

        // The connector does not know whether the last batch arrived, and
        // sends it again together with the one it had not sent.
        for n in acked.saturating_sub(1)..=durable {
            let applied = f.store.apply(numbered(&source, n))?;
            assert_eq!(applied.duplicate, n < durable, "batch {n}");
            assert!(f.store.apply(numbered(&source, n))?.duplicate);
        }
        let status = f.store.status(&kadupul_graph_store::Cancel::default())?;
        assert_eq!(status.resource_count, ((durable + 1) * NODES) as u64);
    }
    Ok(())
}
