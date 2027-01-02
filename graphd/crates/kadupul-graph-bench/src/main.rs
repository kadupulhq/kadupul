// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Measures the graph store and the daemon, and proves that an acknowledged
//! batch survives SIGKILL. `docs/graph/performance.md` defines every number.

// A command-line tool reports through its standard streams.
#![allow(clippy::print_stdout, clippy::print_stderr)]

mod daemon;
mod env;
mod ingest;
mod report;
mod sources;
mod verify;
mod workload;

use std::path::PathBuf;
use std::process::{Command, ExitCode, Stdio};
use std::time::{Duration, Instant};

use serde_json::{Value as Json, json};

use daemon::Reads;
use env::Work;
use workload::{Profile, Rng};

type Result<T> = std::result::Result<T, Box<dyn std::error::Error>>;

const USAGE: &str = "\
usage: kadupul-graph-bench run   [options]   ingest, reads, memory and restart
       kadupul-graph-bench sources [options] the daemon with one gNMI source a node
       kadupul-graph-bench crash [options]   kill the writer, then verify
       kadupul-graph-bench verify --work-dir DIR   verify a kept directory again

  --nodes N            nodes (1000)
  --interfaces N       interfaces of each node (10)
  --batch N            updates in a batch (1000)
  --change-rounds N    rounds of real changes (4)
  --change-fraction F  share of changeable properties a round changes (0.25)
  --seed N             (1262568527)
  --reads N            measured calls of each read; a tenth for pages (20000)
  --restarts N         SIGKILL and restart cycles (5)
  --rounds N           crash: writers to kill (5)
  --unsafe-no-sync     run: do not flush commits. INVALID FOR BUDGETS
  --json FILE          write every number to FILE
  --work-dir DIR       keep the data there instead of a temporary directory";

struct Options {
    profile: Profile,
    reads: Reads,
    rounds: usize,
    json: Option<PathBuf>,
    work_dir: Option<PathBuf>,
    acks: bool,
}

fn parse(args: &[String]) -> Result<Options> {
    let mut options = Options {
        profile: Profile {
            seed: 0x4b41_444f,
            nodes: 1_000,
            interfaces: 10,
            batch: 1_000,
            change_rounds: 4,
            change_fraction: 0.25,
            unsafe_no_sync: false,
        },
        reads: Reads {
            count: 20_000,
            restarts: 5,
        },
        rounds: 5,
        json: None,
        work_dir: None,
        acks: false,
    };
    let mut args = args.iter();
    while let Some(flag) = args.next() {
        match flag.as_str() {
            "--unsafe-no-sync" => {
                options.profile.unsafe_no_sync = true;
                continue;
            }
            "--acks" => {
                options.acks = true;
                continue;
            }
            _ => {}
        }
        let value = args.next().ok_or_else(|| format!("{flag}: no value"))?;
        let bad = |e: &dyn std::fmt::Display| format!("{flag} {value}: {e}");
        let size = || value.parse::<usize>().map_err(|e| bad(&e));
        match flag.as_str() {
            "--nodes" => options.profile.nodes = size()?,
            "--interfaces" => options.profile.interfaces = size()?,
            "--batch" => options.profile.batch = size()?,
            "--change-rounds" => {
                options.profile.change_rounds = value.parse().map_err(|e| bad(&e))?;
            }
            "--change-fraction" => {
                options.profile.change_fraction = value.parse().map_err(|e| bad(&e))?;
            }
            "--seed" => options.profile.seed = value.parse().map_err(|e| bad(&e))?,
            "--reads" => options.reads.count = size()?.max(1),
            "--restarts" => options.reads.restarts = size()?,
            "--rounds" => options.rounds = size()?,
            "--json" => options.json = Some(value.into()),
            "--work-dir" => options.work_dir = Some(std::path::absolute(value)?),
            _ => return Err(format!("unknown option {flag}").into()),
        }
    }
    options.profile.check()?;
    Ok(options)
}

fn main() -> ExitCode {
    let args: Vec<String> = std::env::args().skip(1).collect();
    let outcome = match args.split_first() {
        Some((command, rest)) => parse(rest).and_then(|options| dispatch(command, &options)),
        None => Err(USAGE.into()),
    };
    match outcome {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("kadupul-graph-bench: {error}");
            ExitCode::FAILURE
        }
    }
}

fn dispatch(command: &str, options: &Options) -> Result<()> {
    let kept = || {
        options
            .work_dir
            .clone()
            .map(Work)
            .ok_or("--work-dir is required")
    };
    match command {
        "run" => run(options),
        "crash" => crash(options),
        "sources" => sources(options),
        "verify" => {
            println!("{}", verify::verify(&kept()?)?);
            Ok(())
        }
        // The writer, which `run` and `crash` start as another process.
        "ingest" => ingest::ingest(&kept()?, options.acks),
        _ => Err(USAGE.into()),
    }
}

/// Runs `work` in the chosen directory, or in one that is removed afterwards.
fn in_directory<T>(
    options: &Options,
    name: &str,
    work: impl FnOnce(Work) -> Result<T>,
) -> Result<T> {
    if let Some(dir) = &options.work_dir {
        let dir = dir.join(name);
        std::fs::create_dir_all(&dir)?;
        return work(Work(dir));
    }
    let dir = tempfile::tempdir()?;
    work(Work(dir.path().to_owned()))
}

fn this_program(command: &str, work: &Work) -> Result<Command> {
    let mut program = Command::new(std::env::current_exe()?);
    program.arg(command).arg("--work-dir").arg(&work.0);
    Ok(program)
}

fn verify_in_new_process(work: &Work) -> Result<Json> {
    let output = this_program("verify", work)?
        .stderr(Stdio::inherit())
        .output()?;
    if !output.status.success() {
        return Err("the store does not hold what was acknowledged".into());
    }
    Ok(serde_json::from_slice(&output.stdout)?)
}

fn run(options: &Options) -> Result<()> {
    let start_load = env::load_average();
    let report = in_directory(options, "run", |work| {
        work.create(&options.profile)?;
        if !this_program("ingest", &work)?.status()?.success() {
            return Err("the ingest failed".into());
        }
        let ingest: Json = work.read("ingest.json")?;
        let scope = ingest["scope_id"].as_str().ok_or("no scope was created")?;
        let daemon = tokio::runtime::Builder::new_current_thread()
            .enable_all()
            .build()?
            .block_on(daemon::measure(
                &work,
                &options.profile,
                scope,
                options.reads,
            ))?;
        // Last, because opening and closing the store here would leave the
        // daemon nothing to recover.
        let verified = verify_in_new_process(&work)?;
        Ok(json!({
            "profile": options.profile,
            "environment": env::environment(),
            "load_average": {"start": start_load, "end": env::load_average()},
            "ingest": ingest,
            "daemon": daemon,
            "verified": verified,
        }))
    })?;
    let mut report = report;
    report["budgets"] = report::judge(&options.profile, &report);
    print!("{}", report::table(&report));
    write_json(options, &report)
}

fn sources(options: &Options) -> Result<()> {
    if options.profile.unsafe_no_sync {
        return Err("--unsafe-no-sync: no daemon setting leads to that mode".into());
    }
    let start_load = env::load_average();
    let measured = in_directory(options, "sources", |work| {
        work.create(&options.profile)?;
        tokio::runtime::Builder::new_multi_thread()
            .worker_threads(2)
            .enable_all()
            .build()?
            .block_on(sources::measure(
                &work,
                &options.profile,
                options.reads.restarts,
            ))
    })?;
    let mut report = json!({
        "environment": env::environment(),
        "load_average": {"start": start_load, "end": env::load_average()},
        "sources": measured,
    });
    report["budgets"] = report::judge_sources(&options.profile, &report);
    print!("{}", report::sources_table(&report));
    write_json(options, &report)
}

fn write_json(options: &Options, report: &Json) -> Result<()> {
    if let Some(path) = &options.json {
        std::fs::write(path, serde_json::to_vec_pretty(report)?)?;
    }
    Ok(())
}

fn crash(options: &Options) -> Result<()> {
    if options.profile.unsafe_no_sync {
        return Err(
            "--unsafe-no-sync proves nothing here: the system keeps what a killed process wrote, \
             flushed or not"
                .into(),
        );
    }
    let batches = options.profile.plan().count();
    if batches < 8 {
        return Err("the profile has fewer than 8 batches, too few to kill inside".into());
    }
    let mut rng = Rng(options.profile.seed ^ 0x6b69_6c6c);
    let mut rounds = Vec::new();
    for round in 0..options.rounds {
        // Early enough that the writer cannot finish before the signal.
        let after = 1 + rng.below(batches * 3 / 4);
        let share = rng.below(1_000) as f64 / 1_000.0;
        let result = in_directory(options, &format!("crash-{round}"), |work| {
            work.create(&options.profile)?;
            kill_writer(&work, after, share)?;
            verify_in_new_process(&work)
        })?;
        println!("round {round}: killed after {after} acknowledgements: {result}");
        rounds.push(json!({"kill_after": after, "delay_share": share, "verified": result}));
    }
    println!(
        "{} writers killed; every acknowledged batch is whole, no partial one is visible",
        rounds.len()
    );
    write_json(
        options,
        &json!({
            "profile": options.profile,
            "environment": env::environment(),
            "crash_rounds": rounds,
        }),
    )
}

/// Starts a writer and kills it after `after` acknowledgements and a further
/// `share` of the time a batch takes, which lands at any point of a commit.
fn kill_writer(work: &Work, after: usize, share: f64) -> Result<()> {
    struct Writer(std::process::Child);
    impl Drop for Writer {
        fn drop(&mut self) {
            let _ = self.0.kill();
            let _ = self.0.wait();
        }
    }
    let mut writer = Writer(this_program("ingest", work)?.arg("--acks").spawn()?);
    let acknowledged =
        || std::fs::read(work.acks()).map_or(0, |b| b.iter().filter(|c| **c == b'\n').count());
    let mut first = None;
    loop {
        let count = acknowledged();
        if count > 0 {
            first.get_or_insert_with(|| (Instant::now(), count));
        }
        if count >= after {
            break;
        }
        if let Some(code) = writer.0.try_wait()? {
            return Err(format!("the writer ended with {code} before it was killed").into());
        }
        std::thread::sleep(Duration::from_micros(200));
    }
    let batch_time = match first {
        Some((at, seen)) if after > seen => {
            at.elapsed() / u32::try_from(after - seen).unwrap_or(u32::MAX)
        }
        _ => Duration::from_millis(5),
    };
    std::thread::sleep(batch_time.mul_f64(share));
    if let Some(code) = writer.0.try_wait()? {
        return Err(format!("the writer ended with {code} before it was killed").into());
    }
    writer.0.kill()?;
    writer.0.wait()?;
    Ok(())
}
