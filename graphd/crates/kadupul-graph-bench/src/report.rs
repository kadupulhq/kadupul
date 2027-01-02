// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Budgets, verdicts and the printed table.

use std::fmt::Write as _;

use serde_json::{Value as Json, json};

use crate::workload::Profile;

/// The budgets in `docs/graph/ledger.md`, recorded before the measurements.
const UPDATES_PER_SECOND: f64 = 10_000.0;
const READ_P95_US: f64 = 5_000.0;
const RSS_KIB: f64 = 256.0 * 1_024.0;
const RESTART_MS: f64 = 5_000.0;

/// Why this run says nothing about the budgets, or nothing when it does.
fn not_comparable(profile: &Profile) -> Option<&'static str> {
    if profile.unsafe_no_sync {
        return Some("INVALID FOR BUDGETS: commits were not flushed (--unsafe-no-sync)");
    }
    if env!("BENCH_PROFILE") != "release" || env!("BENCH_OPT_LEVEL") != "3" {
        return Some("not judged: this is not a release build; use cargo build --release");
    }
    if (profile.nodes, profile.interfaces, profile.batch) != (1_000, 10, 1_000) {
        return Some(
            "not judged: the budgets are for 1,000 nodes, 10 interfaces, batches of 1,000",
        );
    }
    None
}

fn number(report: &Json, path: &str) -> f64 {
    report
        .pointer(path)
        .and_then(Json::as_f64)
        .unwrap_or(f64::NAN)
}

/// A budget holds only if every measure it covers is within it. A missing
/// number is not within anything.
fn verdict(
    reason: Option<&str>,
    report: &Json,
    measures: &[(&str, &str)],
    limit: f64,
    at_least: bool,
) -> Json {
    let values: Vec<Json> = measures
        .iter()
        .map(|(name, path)| json!({"measure": name, "value": number(report, path)}))
        .collect();
    let within = measures.iter().all(|(_, path)| {
        let value = number(report, path);
        if at_least {
            value >= limit
        } else {
            value < limit
        }
    });
    let verdict = match (reason, within) {
        (Some(_), _) => "not judged",
        (None, true) => "pass",
        (None, false) => "fail",
    };
    json!({"limit": limit, "values": values, "verdict": verdict})
}

pub fn judge(profile: &Profile, report: &Json) -> Json {
    let reason = not_comparable(profile);
    let verdict = |measures: &[(&str, &str)], limit, at_least| {
        verdict(reason, report, measures, limit, at_least)
    };
    json!({
        "comparable": reason.is_none(),
        "note": reason,
        "durable_ingest_updates_per_second": verdict(
            &[
                ("load", "/ingest/load/updates_per_second"),
                ("change", "/ingest/change/updates_per_second"),
                ("replay", "/ingest/replay/updates_per_second"),
            ],
            UPDATES_PER_SECOND,
            true,
        ),
        "get_resource_p95_us": verdict(
            &[("get_resource", "/daemon/reads/get_resource/p95_us")],
            READ_P95_US,
            false,
        ),
        // The daemon did not run this ingest itself: `sources` measures one
        // that does. The process that did runs the same store code and is
        // held to the same limit.
        "rss_kib": verdict(
            &[
                ("daemon on loaded data", "/daemon/rss_loaded_kib"),
                ("daemon after reads", "/daemon/rss_after_reads_kib"),
                ("ingesting process", "/ingest/process_rss_kib"),
            ],
            RSS_KIB,
            false,
        ),
        "restart_max_ms": verdict(
            &[("restart", "/daemon/restart/max_ms")],
            RESTART_MS,
            false,
        ),
    })
}

/// The memory and restart budgets, for a daemon that ingested the profile
/// through its own connectors.
pub fn judge_sources(profile: &Profile, report: &Json) -> Json {
    let reason = not_comparable(profile);
    json!({
        "comparable": reason.is_none(),
        "note": reason,
        "rss_kib": verdict(
            reason,
            report,
            &[
                ("after ingest", "/sources/rss_after_ingest_kib"),
                ("peak", "/sources/rss_peak_kib"),
                ("after a restart", "/sources/restart_max_rss_kib"),
                ("peak after a restart", "/sources/restart_max_rss_peak_kib"),
            ],
            RSS_KIB,
            false,
        ),
        "restart_max_ms": verdict(
            reason,
            report,
            &[("restart", "/sources/restart_max_ready_ms")],
            RESTART_MS,
            false,
        ),
    })
}

pub fn sources_table(report: &Json) -> String {
    let mut out = String::new();
    let mut line = |text: String| {
        let _ = writeln!(out, "{text}");
    };
    if let Some(note) = report["budgets"]["note"].as_str() {
        line(format!("*** {note} ***\n"));
    }
    line(format!("environment  {}", report["environment"]));
    line(format!(
        "load average {} -> {}",
        report["load_average"]["start"], report["load_average"]["end"]
    ));
    let sources = &report["sources"];
    line(format!(
        "sources      {} with {} interfaces each; all live and stored after {:.1} s\n",
        sources["sources"],
        sources["interfaces_per_source"],
        number(sources, "/ingest_s")
    ));
    line(format!(
        "{:<24}{:>9}{:>10}{:>10}{:>10}{:>10}{:>7}{:>7}",
        "GetResource while", "samples", "p50 ms", "p95 ms", "p99 ms", "max ms", "failed", "late"
    ));
    let mut reads = |name: String, reads: &Json| {
        let p = |path: &str| number(reads, path);
        line(format!(
            "{name:<24}{:>9}{:>10.2}{:>10.2}{:>10.2}{:>10.2}{:>7}{:>7}",
            p("/samples"),
            p("/p50_us") / 1e3,
            p("/p95_us") / 1e3,
            p("/p99_us") / 1e3,
            p("/max_us") / 1e3,
            p("/failures"),
            p("/over_deadline")
        ));
    };
    let list = |name: &str| sources[name].as_array().cloned().unwrap_or_default();
    reads("idle".into(), &sources["reads_idle"]);
    reads("sources are added".into(), &sources["reads_during_ingest"]);
    for (n, change) in list("changes").iter().enumerate() {
        reads(format!("change {} arrives", n + 1), &change["reads"]);
    }
    for (n, restart) in list("restarts").iter().enumerate() {
        reads(format!("restart {} reconnects", n + 1), &restart["reads"]);
    }
    line(format!(
        "\n{:<24}{:>10}{:>10}{:>10}{:>10}{:>16}",
        "change at every source", "p50 ms", "p95 ms", "p99 ms", "max ms", "writer idle ms"
    ));
    for (n, change) in list("changes").iter().enumerate() {
        let p = |path: &str| number(change, &format!("/stored/{path}"));
        line(format!(
            "{:<24}{:>10.0}{:>10.0}{:>10.0}{:>10.0}{:>16.0}",
            n + 1,
            p("p50_us") / 1e3,
            p("p95_us") / 1e3,
            p("p99_us") / 1e3,
            p("max_us") / 1e3,
            p("writer_idle_ms")
        ));
    }
    let mib = |value: &Json, path: &str| number(value, path) / 1_024.0;
    line(format!(
        "\nresident memory MiB     empty {:.1}, after ingest {:.1}, peak {:.1}",
        mib(sources, "/rss_empty_kib"),
        mib(sources, "/rss_after_ingest_kib"),
        mib(sources, "/rss_peak_kib")
    ));
    for (n, restart) in list("restarts").iter().enumerate() {
        line(format!(
            "restart {:<16}ready {:.0} ms, all live {:.1} s, memory {:.1} MiB, peak {:.1} MiB",
            n + 1,
            number(restart, "/ready_ms"),
            number(restart, "/all_live_s"),
            mib(restart, "/rss_kib"),
            mib(restart, "/rss_peak_kib")
        ));
    }
    for name in ["rss_kib", "restart_max_ms"] {
        let budget = &report["budgets"][name];
        line(format!(
            "budget {name:<36}limit {:<8}{}",
            budget["limit"].as_f64().unwrap_or(f64::NAN),
            budget["verdict"].as_str().unwrap_or("missing")
        ));
    }
    out
}

pub fn table(report: &Json) -> String {
    let mut out = String::new();
    // Writing to a String cannot fail.
    let mut line = |text: String| {
        let _ = writeln!(out, "{text}");
    };
    if let Some(note) = report["budgets"]["note"].as_str() {
        line(format!("*** {note} ***\n"));
    }
    line(format!("profile      {}", report["profile"]));
    line(format!("environment  {}", report["environment"]));
    line(format!(
        "load average {} -> {}",
        report["load_average"]["start"], report["load_average"]["end"]
    ));
    line(format!("durability   {}", report["ingest"]["durability"]));
    line(format!("files        {}\n", report["ingest"]["files"]));
    line(format!(
        "{:<24}{:>10}{:>12}{:>12}{:>11}{:>11}{:>11}",
        "ingest", "updates", "updates/s", "resources/s", "p50 ms", "p95 ms", "p99 ms"
    ));
    for phase in ["load", "change", "replay"] {
        let p = |path: &str| number(report, &format!("/ingest/{phase}/{path}"));
        line(format!(
            "{phase:<24}{:>10}{:>12.0}{:>12.0}{:>11.2}{:>11.2}{:>11.2}",
            p("updates"),
            p("updates_per_second"),
            p("resource_observations_per_second"),
            p("commit/p50_us") / 1e3,
            p("commit/p95_us") / 1e3,
            p("commit/p99_us") / 1e3
        ));
    }
    line(format!(
        "\n{:<24}{:>10}{:>12}{:>12}{:>11}",
        "reads at the daemon", "samples", "p50 us", "p95 us", "p99 us"
    ));
    for read in [
        "get_resource",
        "get_resource_denied",
        "get_resource_absent",
        "resolve_path",
        "list_resources_page_50",
    ] {
        let p = |path: &str| number(report, &format!("/daemon/reads/{read}/{path}"));
        line(format!(
            "{read:<24}{:>10}{:>12.0}{:>12.0}{:>11.0}",
            p("samples"),
            p("p50_us"),
            p("p95_us"),
            p("p99_us")
        ));
    }
    let mib = |path: &str| number(report, path) / 1_024.0;
    line(format!(
        "\nresident memory MiB     daemon loaded {:.1}, after reads {:.1}; ingesting process {:.1}",
        mib("/daemon/rss_loaded_kib"),
        mib("/daemon/rss_after_reads_kib"),
        mib("/ingest/process_rss_kib")
    ));
    line(format!(
        "restart ms              min {:.0}, median {:.0}, max {:.0} (first start {:.0})",
        number(report, "/daemon/restart/min_ms"),
        number(report, "/daemon/restart/median_ms"),
        number(report, "/daemon/restart/max_ms"),
        number(report, "/daemon/first_start_ms")
    ));
    line(format!("correctness             {}\n", report["verified"]));
    for name in [
        "durable_ingest_updates_per_second",
        "get_resource_p95_us",
        "rss_kib",
        "restart_max_ms",
    ] {
        let budget = &report["budgets"][name];
        line(format!(
            "budget {name:<36}limit {:<8}{}",
            budget["limit"].as_f64().unwrap_or(f64::NAN),
            budget["verdict"].as_str().unwrap_or("missing")
        ));
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    fn profile(unsafe_no_sync: bool) -> Profile {
        Profile {
            seed: 1,
            nodes: 1_000,
            interfaces: 10,
            batch: 1_000,
            change_rounds: 1,
            change_fraction: 0.1,
            unsafe_no_sync,
        }
    }

    #[test]
    fn a_debug_build_or_an_unflushed_run_is_never_judged() {
        let empty = json!({});
        let verdicts = judge(&profile(true), &empty);
        assert_eq!(verdicts["rss_kib"]["verdict"], "not judged");
        assert!(
            verdicts["note"]
                .as_str()
                .is_some_and(|n| n.starts_with("INVALID FOR BUDGETS"))
        );
        let verdicts = judge(&profile(false), &empty);
        let expected = if env!("BENCH_PROFILE") == "release" {
            // Nothing was measured, and nothing passes.
            "fail"
        } else {
            "not judged"
        };
        assert_eq!(verdicts["restart_max_ms"]["verdict"], expected);
    }
}
