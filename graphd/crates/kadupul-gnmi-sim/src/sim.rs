// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The simulated target's data, clock, counters and change feed. Everything
//! behind one lock, so a subscription's snapshot and the changes after it
//! never overlap or miss each other.

use std::collections::BTreeMap;
use std::sync::{Arc, Mutex, MutexGuard, PoisonError};

use serde_json::Value;
use tokio::sync::broadcast;

use crate::path::{Elem, covers};
use crate::scenario::{Interface, Scenario};
use crate::schema::{Kind, leaf_kind};

#[derive(Debug, Clone, PartialEq)]
pub struct Leaf {
    /// The value in its RFC 7951 form.
    pub json: Value,
    pub kind: Kind,
    /// When the value last changed, on the simulated clock.
    pub time_ns: i64,
}

pub type Leaves = BTreeMap<Vec<Elem>, Leaf>;

/// What a mutation did.
#[derive(Debug, Clone)]
pub struct Change {
    pub time_ns: i64,
    pub sets: Vec<(Vec<Elem>, Leaf)>,
    /// Roots of deleted subtrees.
    pub deletes: Vec<Vec<Elem>>,
}

#[derive(Debug, Clone)]
pub enum Event {
    Change(Arc<Change>),
    /// End every open stream.
    Drop,
}

#[derive(Debug, Clone, Default, serde::Serialize)]
pub struct Stats {
    pub capabilities: u64,
    pub get: u64,
    pub set: u64,
    pub subscribe: u64,
    pub subscribe_once: u64,
    pub subscribe_poll: u64,
    pub subscribe_stream: u64,
    pub polls: u64,
    pub auth_failures: u64,
    pub active_streams: u64,
    pub notifications_sent: u64,
    /// `Subscribe` calls turned away while refusal was switched on.
    pub refused: u64,
}

/// One path of a subscription, as it arrived.
#[derive(Debug, Clone, PartialEq, Eq, serde::Serialize)]
pub struct SubscribedPath {
    pub origin: String,
    pub target: String,
    /// Path element names and keys, for example `interfaces/interface`.
    pub path: String,
    pub mode: String,
}

/// A `SubscriptionList` as it arrived, before it was checked.
#[derive(Debug, Clone, PartialEq, Eq, serde::Serialize)]
pub struct SubscribeRecord {
    pub mode: String,
    pub encoding: String,
    pub prefix_origin: String,
    pub prefix_target: String,
    pub prefix_path: String,
    pub subscriptions: Vec<SubscribedPath>,
}

/// How many subscription requests are remembered.
pub const REMEMBERED_SUBSCRIPTIONS: usize = 32;

/// Behaviour armed for the next subscription only.
#[derive(Debug, Clone, Copy, Default)]
pub struct NextSubscription {
    /// Send only this many list entries and never send `sync_response`.
    pub withhold_sync_after_entries: Option<usize>,
    /// End the stream with `UNAVAILABLE` after this many notifications.
    pub close_after: Option<u64>,
}

#[derive(Debug)]
pub struct State {
    pub leaves: Leaves,
    pub now_ns: i64,
    pub step_ns: i64,
    pub stats: Stats,
    pub next: NextSubscription,
    /// Every `Subscribe` fails with `UNAVAILABLE` until switched off.
    pub refuse_subscribe: bool,
    /// The latest subscription requests, oldest first.
    pub subscriptions: Vec<SubscribeRecord>,
}

#[derive(Debug)]
pub struct Sim {
    pub scenario: Scenario,
    state: Mutex<State>,
    events: broadcast::Sender<Event>,
}

const COUNTER_ROOT: &str = "counters";

impl Sim {
    /// # Errors
    ///
    /// Returns a message when the scenario holds a value the schema refuses.
    pub fn new(scenario: Scenario) -> Result<Arc<Self>, String> {
        let start = number(&scenario.start_time_ns, "start_time_ns")?;
        let step = number(&scenario.step_ns, "step_ns")?;
        let mut leaves = Leaves::new();
        for interface in &scenario.interfaces {
            add_entry(&mut leaves, interface, start)?;
        }
        for (name, value) in &scenario.system {
            let path = vec![Elem::new("system"), Elem::new("state"), Elem::new(name)];
            let leaf = leaf(&path, value.clone(), start)?;
            leaves.insert(path, leaf);
        }
        let (events, _) = broadcast::channel(1024);
        Ok(Arc::new(Self {
            scenario,
            state: Mutex::new(State {
                leaves,
                now_ns: start,
                step_ns: step,
                stats: Stats::default(),
                next: NextSubscription::default(),
                refuse_subscribe: false,
                subscriptions: Vec::new(),
            }),
            events,
        }))
    }

    /// The state lock. A panic elsewhere does not make the data unusable.
    pub fn lock(&self) -> MutexGuard<'_, State> {
        self.state.lock().unwrap_or_else(PoisonError::into_inner)
    }

    #[must_use]
    pub fn subscribe_events(&self) -> broadcast::Receiver<Event> {
        self.events.subscribe()
    }

    fn publish(&self, change: Change) {
        if !change.sets.is_empty() || !change.deletes.is_empty() {
            // No receiver simply means no open stream.
            let _ = self.events.send(Event::Change(Arc::new(change)));
        }
    }

    pub fn drop_streams(&self) {
        let _ = self.events.send(Event::Drop);
    }

    /// Sets one leaf. An unchanged value produces no change.
    ///
    /// # Errors
    ///
    /// Refuses a path that is not a schema leaf or a value of the wrong kind.
    pub fn set(&self, path: &[Elem], value: Value, time_ns: Option<i64>) -> Result<i64, String> {
        let mut state = self.lock();
        if path.first().is_some_and(|e| e.name == "interfaces")
            && !path
                .get(..2)
                .is_some_and(|entry| state.leaves.keys().any(|k| k.starts_with(entry)))
        {
            return Err("no such interface".into());
        }
        let time = tick(&mut state, time_ns);
        let new = leaf(path, value, time)?;
        if state
            .leaves
            .get(path)
            .is_some_and(|old| old.json == new.json)
        {
            return Ok(time);
        }
        state.leaves.insert(path.to_vec(), new.clone());
        self.publish(Change {
            time_ns: time,
            sets: vec![(path.to_vec(), new)],
            deletes: Vec::new(),
        });
        Ok(time)
    }

    /// Deletes a leaf, a container or a list entry.
    ///
    /// # Errors
    ///
    /// Returns a message when nothing is at the path.
    pub fn delete(&self, path: &[Elem], time_ns: Option<i64>) -> Result<i64, String> {
        let mut state = self.lock();
        if !state.leaves.keys().any(|k| covers(path, k)) {
            return Err("nothing to delete at that path".into());
        }
        let time = tick(&mut state, time_ns);
        state.leaves.retain(|k, _| !covers(path, k));
        self.publish(Change {
            time_ns: time,
            sets: Vec::new(),
            deletes: vec![path.to_vec()],
        });
        Ok(time)
    }

    /// Sends a delete for a path without looking at the data: a target may
    /// announce the removal of something this subscriber no longer has, or
    /// never had. The data does not change.
    pub fn announce_delete(&self, path: &[Elem], time_ns: Option<i64>) -> i64 {
        let mut state = self.lock();
        let time = tick(&mut state, time_ns);
        self.publish(Change {
            time_ns: time,
            sets: Vec::new(),
            deletes: vec![path.to_vec()],
        });
        time
    }

    /// # Errors
    ///
    /// Refuses a duplicate name or a value the schema refuses.
    pub fn add_interface(
        &self,
        interface: &Interface,
        time_ns: Option<i64>,
    ) -> Result<i64, String> {
        let mut state = self.lock();
        let root = entry(&interface.name);
        if state.leaves.keys().any(|k| k.starts_with(&root)) {
            return Err("interface already exists".into());
        }
        let time = tick(&mut state, time_ns);
        let mut added = Leaves::new();
        add_entry(&mut added, interface, time)?;
        state.leaves.extend(added.clone());
        self.publish(Change {
            time_ns: time,
            sets: added.into_iter().collect(),
            deletes: Vec::new(),
        });
        Ok(time)
    }

    /// A delete of the old list entry and an add of the new one, which is all
    /// a YANG keyed list can express.
    ///
    /// # Errors
    ///
    /// Refuses a missing source or an existing destination.
    pub fn rename_interface(
        &self,
        from: &str,
        to: &str,
        time_ns: Option<i64>,
    ) -> Result<i64, String> {
        let mut state = self.lock();
        let (old, new) = (entry(from), entry(to));
        if state.leaves.keys().any(|k| k.starts_with(&new)) {
            return Err("interface already exists".into());
        }
        let moved: Vec<(Vec<Elem>, Leaf)> = state
            .leaves
            .iter()
            .filter(|(k, _)| k.starts_with(&old))
            .map(|(k, v)| (k.clone(), v.clone()))
            .collect();
        if moved.is_empty() {
            return Err("no such interface".into());
        }
        let time = tick(&mut state, time_ns);
        state.leaves.retain(|k, _| !k.starts_with(&old));
        let mut sets = Vec::new();
        for (mut path, mut value) in moved {
            path.splice(..old.len(), new.iter().cloned());
            if path.last().is_some_and(|e| e.name == "name") {
                value.json = Value::String(to.to_owned());
            }
            value.time_ns = time;
            state.leaves.insert(path.clone(), value.clone());
            sets.push((path, value));
        }
        self.publish(Change {
            time_ns: time,
            sets: Vec::new(),
            deletes: vec![old],
        });
        self.publish(Change {
            time_ns: time,
            sets,
            deletes: Vec::new(),
        });
        Ok(time)
    }

    /// A reboot: streams drop, the boot time changes and counters restart.
    ///
    /// # Errors
    ///
    /// Refuses a boot time that is not a non-negative integer.
    pub fn restart(&self, boot_time_ns: i64) -> Result<i64, String> {
        if boot_time_ns < 0 {
            return Err("boot_time_ns is negative".into());
        }
        let mut state = self.lock();
        let time = tick(&mut state, Some(boot_time_ns));
        let boot = vec![
            Elem::new("system"),
            Elem::new("state"),
            Elem::new("boot-time"),
        ];
        let value = leaf(&boot, Value::String(boot_time_ns.to_string()), time)?;
        state.leaves.insert(boot, value);
        for (path, leaf) in &mut state.leaves {
            if path.iter().any(|e| e.name == COUNTER_ROOT) {
                leaf.json = Value::String("0".into());
                leaf.time_ns = time;
            }
        }
        self.drop_streams();
        Ok(time)
    }

    /// # Errors
    ///
    /// Refuses to move the clock backwards.
    pub fn advance(&self, ns: i64) -> Result<i64, String> {
        if ns < 0 {
            return Err("the clock does not go backwards".into());
        }
        let mut state = self.lock();
        state.now_ns = state.now_ns.saturating_add(ns);
        Ok(state.now_ns)
    }
}

fn tick(state: &mut State, time_ns: Option<i64>) -> i64 {
    let time = time_ns.unwrap_or_else(|| state.now_ns.saturating_add(state.step_ns));
    state.now_ns = state.now_ns.max(time);
    time
}

#[must_use]
pub fn entry(name: &str) -> Vec<Elem> {
    vec![
        Elem::new("interfaces"),
        Elem::keyed("interface", "name", name),
    ]
}

fn add_entry(leaves: &mut Leaves, interface: &Interface, time_ns: i64) -> Result<(), String> {
    let root = entry(&interface.name);
    let mut put = |rest: &[&str], value: Value| -> Result<(), String> {
        let mut path = root.clone();
        path.extend(rest.iter().map(|n| Elem::new(n)));
        let leaf = leaf(&path, value, time_ns)?;
        leaves.insert(path, leaf);
        Ok(())
    };
    put(&["name"], Value::String(interface.name.clone()))?;
    for (name, value) in &interface.config {
        put(&["config", name], value.clone())?;
    }
    for (name, value) in &interface.state {
        if name == COUNTER_ROOT {
            let counters = value.as_object().ok_or("counters must be an object")?;
            for (counter, value) in counters {
                put(&["state", COUNTER_ROOT, counter], value.clone())?;
            }
        } else {
            put(&["state", name], value.clone())?;
        }
    }
    Ok(())
}

fn leaf(path: &[Elem], json: Value, time_ns: i64) -> Result<Leaf, String> {
    let shown = || {
        path.iter()
            .map(|e| e.name.as_str())
            .collect::<Vec<_>>()
            .join("/")
    };
    let kind = leaf_kind(path).ok_or_else(|| format!("not a schema leaf: {}", shown()))?;
    let valid = match kind {
        Kind::Text => json.is_string(),
        Kind::Bool => json.is_boolean(),
        Kind::Uint => json.as_u64().is_some_and(|v| u32::try_from(v).is_ok()),
        Kind::Uint64 => json.as_str().is_some_and(|v| v.parse::<u64>().is_ok()),
    };
    if !valid {
        return Err(format!("wrong value for {}: {json}", shown()));
    }
    Ok(Leaf {
        json,
        kind,
        time_ns,
    })
}

/// A decimal string as a signed nanosecond count.
///
/// # Errors
///
/// Returns a message naming the field.
pub fn number(text: &str, what: &str) -> Result<i64, String> {
    text.parse()
        .map_err(|_| format!("{what} is not a decimal integer: {text}"))
}
