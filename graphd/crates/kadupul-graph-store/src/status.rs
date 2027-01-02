// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! What connectors say about their sources, and whether the store commits.
//!
//! A connector reports from async code, so a report only replaces an entry in
//! memory. One thread writes the entries. While it waits for the writer or
//! for a store that does not commit, newer reports replace older ones, so the
//! memory in use is bounded by the number of sources.

use std::collections::BTreeMap;
use std::sync::{Arc, Condvar, Mutex, PoisonError};
use std::thread::JoinHandle;
use std::time::{Duration, Instant};

use kadupul_graph_core::observation::{AdvertisedModel, SourcePhase, SourceStatusSink};
use kadupul_graph_proto::v1;
use prost::Message;
use rusqlite::params;

use crate::error::{Fault, Result, StoreError};
use crate::{Cancel, Cause, Commit, Inner, Store, lock};

const FIRST_RETRY: Duration = Duration::from_millis(250);
const MAX_RETRY: Duration = Duration::from_secs(30);
/// How often an unchanged fault is logged again.
const LOG_EVERY: Duration = Duration::from_secs(60);
const MAX_MODELS: usize = 4_096;
const MAX_CHARS: usize = 1_024;

/// The latest state of one source that is not written yet.
#[derive(Debug, Default)]
struct Pending {
    phase: Option<Phase>,
    refused: Option<(String, i64)>,
    advertised: Option<(Vec<AdvertisedModel>, i64)>,
}

#[derive(Debug)]
struct Phase {
    phase: v1::source_status::Phase,
    /// `None` leaves the stored class as it is.
    error: Option<String>,
    /// The last time the source was live; zero for never.
    live_at: i64,
}

impl Pending {
    /// Puts `newer` over this state.
    fn replace(&mut self, newer: Self) {
        if let Some(mut phase) = newer.phase {
            if let Some(older) = self.phase.take() {
                // What writing both would have left.
                phase.error = phase.error.or(older.error);
                phase.live_at = phase.live_at.max(older.live_at);
            }
            self.phase = Some(phase);
        }
        self.refused = newer.refused.or(self.refused.take());
        self.advertised = newer.advertised.or(self.advertised.take());
    }
}

#[derive(Debug, Default)]
struct Queue {
    pending: BTreeMap<String, Pending>,
    /// The thread has taken entries and not finished with them.
    writing: bool,
    /// Attempts that did not commit.
    failures: u64,
    /// Somebody waits for the entries: retry without delay.
    hurry: bool,
    stop: bool,
}

#[derive(Debug, Default)]
pub(crate) struct Reports {
    /// Held only to move entries, never during a write.
    queue: Mutex<Queue>,
    changed: Condvar,
}

impl Reports {
    fn add(&self, source_id: &str, newer: Pending) {
        let mut queue = lock(&self.queue);
        match queue.pending.get_mut(source_id) {
            Some(pending) => pending.replace(newer),
            None => {
                queue.pending.insert(source_id.to_owned(), newer);
            }
        }
        drop(queue);
        self.changed.notify_all();
    }

    pub fn stop(&self) {
        lock(&self.queue).stop = true;
        self.changed.notify_all();
    }

    /// Waits until everything reported so far is written, or until an attempt
    /// to write it failed. Returns whether it was written.
    fn flush(&self) -> bool {
        let mut queue = lock(&self.queue);
        let failures = queue.failures;
        queue.hurry = true;
        self.changed.notify_all();
        loop {
            if queue.pending.is_empty() && !queue.writing {
                return true;
            }
            if queue.failures != failures || queue.stop {
                return false;
            }
            queue = self
                .changed
                .wait(queue)
                .unwrap_or_else(PoisonError::into_inner);
        }
    }
}

/// Starts the thread that writes the reports. It ends after
/// [`Reports::stop`], with one last attempt to write what is left.
pub(crate) fn start(inner: Arc<Inner>) -> Result<JoinHandle<()>> {
    std::thread::Builder::new()
        .name("graph-status".into())
        .spawn(move || run(&inner))
        .map_err(|_| StoreError::Unavailable("cannot start the status thread".into()))
}

fn run(inner: &Inner) {
    let reports = &inner.reports;
    let mut delay = FIRST_RETRY;
    loop {
        let mut queue = lock(&reports.queue);
        while queue.pending.is_empty() && !queue.stop {
            queue = reports
                .changed
                .wait(queue)
                .unwrap_or_else(PoisonError::into_inner);
        }
        if queue.pending.is_empty() {
            return;
        }
        let last = queue.stop;
        queue.writing = true;
        queue.hurry = false;
        drop(queue);

        // The entries are taken when the writer is free, so that whatever was
        // reported while this thread waited for it is written too.
        let mut taken = BTreeMap::new();
        let outcome = inner.write(Cause::default(), &Cancel::default(), |commit| {
            taken = std::mem::take(&mut lock(&reports.queue).pending);
            taken
                .iter()
                .try_for_each(|(source_id, pending)| record(commit, source_id, pending))
        });

        let mut queue = lock(&reports.queue);
        queue.writing = false;
        if outcome.is_err() {
            queue.failures += 1;
            for (source_id, mut older) in taken {
                if let Some(newer) = queue.pending.remove(&source_id) {
                    older.replace(newer);
                }
                queue.pending.insert(source_id, older);
            }
        }
        reports.changed.notify_all();
        let Err(error) = outcome else {
            delay = FIRST_RETRY;
            continue;
        };
        if last {
            tracing::warn!(%error, "the last source states were not recorded");
            return;
        }
        tracing::debug!(%error, "source states wait for the store");
        let until = Instant::now() + delay;
        while !queue.stop && !queue.hurry {
            let Some(left) = until.checked_duration_since(Instant::now()) else {
                break;
            };
            queue = reports
                .changed
                .wait_timeout(queue, left)
                .unwrap_or_else(PoisonError::into_inner)
                .0;
        }
        delay = (delay * 2).min(MAX_RETRY);
    }
}

/// Writes one source's state. A source that does not exist has no row to
/// write to, and its report goes nowhere.
fn record(commit: &Commit<'_>, source_id: &str, pending: &Pending) -> Result<()> {
    commit
        .db
        .prepare_cached(
            "INSERT OR IGNORE INTO source_status(source_id, phase)
             SELECT id, ?2 FROM source WHERE id = ?1",
        )?
        .execute(params![
            source_id,
            v1::source_status::Phase::Connecting as i32
        ])?;
    if let Some(phase) = &pending.phase {
        commit
            .db
            .prepare_cached(
                "UPDATE source_status SET phase = ?2, last_success = MAX(last_success, ?3),
                     last_error = COALESCE(?4, last_error) WHERE source_id = ?1",
            )?
            .execute(params![
                source_id,
                phase.phase as i32,
                phase.live_at,
                phase.error
            ])?;
    }
    if let Some((reason, at)) = &pending.refused {
        // A complete scan that began after the refusal has already settled
        // it, and a newer refusal says more.
        commit
            .db
            .prepare_cached(
                "UPDATE source_status SET last_refusal = ?2, refused_at = ?3
                 WHERE source_id = ?1 AND ?3 >= clean_since AND ?3 >= refused_at",
            )?
            .execute(params![source_id, reason, at])?;
    }
    if let Some((models, at)) = &pending.advertised {
        commit
            .db
            .prepare_cached(
                "UPDATE source_status SET advertised = ?2, advertised_at = ?3
                 WHERE source_id = ?1",
            )?
            .execute(params![source_id, encode_models(models), at])?;
    }
    Ok(())
}

/// Stored as a status message that holds nothing else.
fn encode_models(models: &[AdvertisedModel]) -> Vec<u8> {
    v1::SourceStatus {
        advertised_models: models
            .iter()
            .map(|m| v1::AdvertisedModel {
                name: m.name.clone(),
                organization: m.organization.clone(),
                version: m.version.clone(),
            })
            .collect(),
        ..Default::default()
    }
    .encode_to_vec()
}

/// Text from outside, bounded and without control characters.
fn plain(text: &str) -> String {
    text.chars()
        .filter(|c| !c.is_control())
        .take(MAX_CHARS)
        .collect()
}

/// An error class is a fixed word. Anything else might carry an address or a
/// credential, so it is not stored.
fn safe_error_class(class: String) -> String {
    let fixed_word = (1..=32).contains(&class.len())
        && class
            .bytes()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'-' || b == b'_');
    if fixed_word { class } else { "other".into() }
}

impl SourceStatusSink for Store {
    fn report(&self, source_id: &str, phase: SourcePhase, at_ns: i64) {
        use v1::source_status::Phase as Number;
        if phase == SourcePhase::Connecting {
            self.0.scan_opened(source_id);
        }
        let (phase, error, live_at) = match phase {
            SourcePhase::Connecting => (Number::Connecting, None, 0),
            SourcePhase::Synchronizing => (Number::Synchronizing, None, 0),
            SourcePhase::Live => (Number::Live, Some(String::new()), at_ns),
            SourcePhase::Degraded { error_class } => {
                (Number::Degraded, Some(safe_error_class(error_class)), 0)
            }
        };
        let phase = Some(Phase {
            phase,
            error,
            live_at,
        });
        self.0.reports.add(
            source_id,
            Pending {
                phase,
                ..Pending::default()
            },
        );
    }

    fn refused(&self, source_id: &str, reason: &str, _at_ns: i64) {
        let at = self.0.stamp();
        self.0.reports.add(
            source_id,
            Pending {
                refused: Some((plain(reason), at)),
                ..Pending::default()
            },
        );
    }

    fn advertised(&self, source_id: &str, mut models: Vec<AdvertisedModel>, at_ns: i64) {
        if models.len() > MAX_MODELS {
            tracing::warn!(
                source_id,
                advertised = models.len(),
                kept = MAX_MODELS,
                "the target advertises too many models"
            );
            models.truncate(MAX_MODELS);
        }
        for model in &mut models {
            for text in [&mut model.name, &mut model.organization, &mut model.version] {
                *text = plain(text);
            }
        }
        self.0.reports.add(
            source_id,
            Pending {
                advertised: Some((models, at_ns)),
                ..Pending::default()
            },
        );
    }
}

impl Store {
    /// Waits until every source state reported so far is written. Returns
    /// false when the store did not take them; they are then tried again
    /// later. This blocks, so async code must not call it.
    pub fn flush_status(&self) -> bool {
        self.0.reports.flush()
    }
}

/// Whether the last attempt to commit worked.
#[derive(Debug, Default)]
pub(crate) struct Health {
    fault: Option<Fault>,
    logged: Option<(Fault, Instant)>,
    /// Failures since the last log line.
    unlogged: u64,
}

impl Health {
    /// Takes the outcome of an attempt. An error that says nothing about the
    /// store, such as a refused change, leaves the state as it is.
    pub fn attempt(&mut self, error: Option<&StoreError>) {
        let Some(error) = error else {
            if let Some(fault) = self.fault.take() {
                tracing::info!(class = fault.class(), "the store commits again");
                self.logged = None;
                self.unlogged = 0;
            }
            return;
        };
        let Some(fault) = error.fault() else {
            return;
        };
        self.fault = Some(fault);
        let now = Instant::now();
        let recent = self
            .logged
            .is_some_and(|(logged, at)| logged == fault && now.duration_since(at) < LOG_EVERY);
        if recent {
            self.unlogged += 1;
        } else {
            tracing::error!(
                class = fault.class(),
                failures_not_logged = self.unlogged,
                "the store cannot commit"
            );
            self.logged = Some((fault, now));
            self.unlogged = 0;
        }
    }

    pub fn fault(&self) -> Option<Fault> {
        self.fault
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn phase(phase: v1::source_status::Phase, error: Option<&str>, live_at: i64) -> Pending {
        Pending {
            phase: Some(Phase {
                phase,
                error: error.map(Into::into),
                live_at,
            }),
            ..Pending::default()
        }
    }

    #[test]
    fn a_newer_state_keeps_what_writing_both_would_have_left() {
        use v1::source_status::Phase as Number;
        let mut pending = phase(Number::Live, Some(""), 7);
        pending.refused = Some(("first".into(), 1));
        pending.replace(phase(Number::Degraded, Some("tls"), 0));
        pending.replace(phase(Number::Connecting, None, 0));
        pending.replace(Pending {
            refused: Some(("second".into(), 2)),
            ..Pending::default()
        });
        let merged = pending.phase.as_ref();
        assert_eq!(
            merged.map(|p| (p.phase, p.error.as_deref(), p.live_at)),
            Some((Number::Connecting, Some("tls"), 7))
        );
        assert_eq!(pending.refused, Some(("second".into(), 2)));
    }

    #[test]
    fn only_a_fault_of_the_store_changes_its_health() {
        let mut health = Health::default();
        health.attempt(Some(&StoreError::Invalid("refused".into())));
        health.attempt(Some(&StoreError::Cancelled));
        assert_eq!(health.fault(), None);
        let full = StoreError::Storage {
            code: "DiskFull".into(),
            fault: Some(Fault::Full),
        };
        for _ in 0..3 {
            health.attempt(Some(&full));
        }
        // One line for three failures; the other two are counted.
        assert_eq!((health.fault(), health.unlogged), (Some(Fault::Full), 2));
        health.attempt(Some(&StoreError::Conflict("stale".into())));
        assert_eq!(health.fault(), Some(Fault::Full));
        health.attempt(None);
        assert_eq!(health.fault(), None);
    }
}
