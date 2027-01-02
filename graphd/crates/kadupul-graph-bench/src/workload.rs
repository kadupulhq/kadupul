// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The seeded workload: which batches are sent, and what the store must hold
//! after any number of them.

use kadupul_graph_core::observation::{
    AliasKey, Authority, ObservationBatch, PropertyObservation, PropertyValue, ResourceChange,
    ResourceObservation, ScanMarker,
};
use kadupul_graph_core::path::{ScopedPath, encode_segment};
use kadupul_graph_core::value::{Facet, Value};
use serde::{Deserialize, Serialize};

pub const NODE: &str = "ietf.network/Node";
pub const INTERFACE: &str = "openconfig.interfaces/Interface";
pub const SCOPE: &str = "bench";
const SCHEMA_VERSION: &str = "phase1";
/// Device time of the initial load: 2026-06-01T12:00:00Z.
const START_NS: i64 = 1_780_315_200_000_000_000;
const ROUND_NS: i64 = 60_000_000_000;

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq)]
pub struct Profile {
    pub seed: u64,
    pub nodes: usize,
    pub interfaces: usize,
    /// Updates in a batch.
    pub batch: usize,
    pub change_rounds: u8,
    /// The share of changeable properties that one round changes.
    pub change_fraction: f64,
    pub unsafe_no_sync: bool,
}

/// SplitMix64: its sequence is fixed by the seed on every platform and
/// release, which a library generator does not promise.
#[derive(Debug)]
pub struct Rng(pub u64);

impl Rng {
    pub fn next(&mut self) -> u64 {
        self.0 = self.0.wrapping_add(0x9e37_79b9_7f4a_7c15);
        let mut z = self.0;
        z = (z ^ (z >> 30)).wrapping_mul(0xbf58_476d_1ce4_e5b9);
        z = (z ^ (z >> 27)).wrapping_mul(0x94d0_49bb_1331_11eb);
        z ^ (z >> 31)
    }

    pub fn below(&mut self, bound: usize) -> usize {
        usize::try_from(self.next() % bound.max(1) as u64).unwrap_or(0)
    }
}

const LOOPBACK: &[&str] = &[
    "NONE",
    "FACILITY",
    "TERMINAL",
    "ASIC_PHY_LOCAL",
    "ASIC_PHY_REMOTE",
    "ASIC_MAC_LOCAL",
    "ASIC_MAC_REMOTE",
];
const ADMIN: &[&str] = &["UP", "DOWN", "TESTING"];
const OPER: &[&str] = &["UP", "DOWN", "TESTING", "UNKNOWN", "DORMANT"];

/// One registered leaf of an interface.
struct Leaf {
    facet: Facet,
    name: &'static str,
    changes: bool,
}

const fn leaf(facet: Facet, name: &'static str, changes: bool) -> Leaf {
    Leaf {
        facet,
        name,
        changes,
    }
}

const LEAVES: [Leaf; 16] = [
    leaf(Facet::ReportedConfig, "name", false),
    leaf(Facet::ReportedConfig, "type", false),
    leaf(Facet::ReportedConfig, "mtu", true),
    leaf(Facet::ReportedConfig, "loopback-mode", true),
    leaf(Facet::ReportedConfig, "description", true),
    leaf(Facet::ReportedConfig, "enabled", true),
    leaf(Facet::ObservedState, "name", false),
    leaf(Facet::ObservedState, "type", false),
    leaf(Facet::ObservedState, "mtu", true),
    leaf(Facet::ObservedState, "loopback-mode", true),
    leaf(Facet::ObservedState, "description", true),
    leaf(Facet::ObservedState, "enabled", true),
    leaf(Facet::ObservedState, "ifindex", false),
    leaf(Facet::ObservedState, "admin-status", true),
    leaf(Facet::ObservedState, "oper-status", true),
    leaf(Facet::ObservedState, "last-change", true),
];
pub const PROPERTIES: usize = LEAVES.len();

/// The position of a property among the leaves.
pub fn leaf_index(facet: Facet, name: &str) -> Option<usize> {
    LEAVES
        .iter()
        .position(|l| l.facet == facet && l.name == name)
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Phase {
    Load,
    Change(u8),
    Replay,
}

/// One batch in short form.
#[derive(Debug, Clone)]
pub struct Planned {
    pub phase: Phase,
    pub key: String,
    /// The phase has no further batch.
    last: bool,
    /// Nodes reported for the first time or again in this batch.
    pub nodes: Vec<usize>,
    /// `(interface, leaf, version of its value)`, ordered.
    pub updates: Vec<(usize, usize, u8)>,
}

/// Yields every batch of a run, in order.
#[derive(Debug)]
pub struct Plan<'p> {
    profile: &'p Profile,
    /// The version each property value has, and 255 before the first.
    versions: Vec<u8>,
    phase: Option<Phase>,
    cursor: usize,
    sent: usize,
}

const ABSENT: u8 = u8::MAX;

impl Profile {
    pub fn check(&self) -> Result<(), String> {
        if self.nodes == 0 || self.interfaces == 0 || self.batch == 0 {
            return Err("nodes, interfaces and batch must be positive".into());
        }
        if self.change_rounds > 200 || !(0.0..=1.0).contains(&self.change_fraction) {
            return Err("there are at most 200 change rounds and the fraction is 0 to 1".into());
        }
        Ok(())
    }

    pub fn interface_count(&self) -> usize {
        self.nodes * self.interfaces
    }

    pub fn plan(&self) -> Plan<'_> {
        Plan {
            profile: self,
            versions: vec![ABSENT; self.interface_count() * PROPERTIES],
            phase: Some(Phase::Load),
            cursor: 0,
            sent: 0,
        }
    }

    fn hash(&self, parts: [usize; 3]) -> u64 {
        let mut hash = self.seed;
        for part in parts {
            hash = Rng(hash ^ part as u64).next();
        }
        hash
    }

    /// The value a property has in one version. Two versions that follow each
    /// other always differ.
    pub fn value(&self, interface: usize, leaf: usize, version: u8) -> Value {
        // The configured and the observed value start from the same hash only
        // by chance, so a mix-up of the two facets shows.
        let hash = self.hash([interface, leaf, 0]);
        let step = hash.wrapping_add(u64::from(version));
        let pick = |from: &[&str]| {
            let index = usize::try_from(step % from.len() as u64).unwrap_or(0);
            Value::Enum(from[index].to_owned())
        };
        match LEAVES[leaf].name {
            "name" => Value::String(self.interface_name(interface)),
            "type" => Value::Enum("iana-if-type:ethernetCsmacd".into()),
            "mtu" => Value::Uint(1_500 + hash % 4 * 1_000 + u64::from(version)),
            "loopback-mode" => pick(LOOPBACK),
            "description" => Value::String(format!(
                "Uplink {:08x} to rack {}, change {version}",
                hash >> 32,
                hash % 400
            )),
            "enabled" => Value::Bool(step.is_multiple_of(2)),
            "ifindex" => Value::Uint(interface as u64 + 1),
            "admin-status" => pick(ADMIN),
            "oper-status" => pick(OPER),
            // Above 2^63, so that a signed integer on the way would show.
            _ => Value::Uint((1 << 63) + (hash >> 8) + u64::from(version)),
        }
    }

    fn node_name(node: usize) -> String {
        format!("node-{node:07}")
    }

    fn interface_name(&self, interface: usize) -> String {
        let port = interface % self.interfaces;
        format!("Ethernet{}/{}", port / 48 + 1, port % 48 + 1)
    }

    pub fn interface_path(&self, interface: usize) -> String {
        format!(
            "{SCOPE}:nodes/{}/interfaces/{}",
            Self::node_name(interface / self.interfaces),
            encode_segment(&self.interface_name(interface))
        )
    }

    /// The node, and for an interface its number, that a path names.
    pub fn locate(&self, path: &str) -> Option<(usize, Option<usize>)> {
        let parsed = ScopedPath::parse(path).ok()?;
        let mut names = parsed.resources.iter().map(|(_, name)| name.as_str());
        let node: usize = names.next()?.strip_prefix("node-")?.parse().ok()?;
        let Some(name) = names.next() else {
            return Some((node, None));
        };
        let (slot, port) = name.strip_prefix("Ethernet")?.split_once('/')?;
        let port = (slot.parse::<usize>().ok()? - 1) * 48 + port.parse::<usize>().ok()? - 1;
        Some((node, Some(node * self.interfaces + port)))
    }

    /// The batch a connector would hand to the engine.
    pub fn batch(&self, source_id: &str, planned: &Planned) -> ObservationBatch {
        let round = match planned.phase {
            Phase::Load => 0,
            Phase::Change(round) => i64::from(round),
            Phase::Replay => i64::from(self.change_rounds) + 1,
        };
        let time = START_NS + round * ROUND_NS;
        let upsert = |key: AliasKey, parent, name: String, properties| ResourceObservation {
            key,
            other_aliases: Vec::new(),
            schema_version: SCHEMA_VERSION.into(),
            parent,
            observed_at_ns: time,
            change: ResourceChange::Upsert { name, properties },
        };
        let mut resources: Vec<ResourceObservation> = planned
            .nodes
            .iter()
            .map(|n| upsert(node_key(*n), None, Self::node_name(*n), Vec::new()))
            .collect();
        for group in planned.updates.chunk_by(|a, b| a.0 == b.0) {
            let interface = group[0].0;
            let node = node_key(interface / self.interfaces);
            let name = self.interface_name(interface);
            let key = AliasKey {
                provider: "openconfig".into(),
                authority: Authority::Resource(Box::new(node.clone())),
                resource_type: INTERFACE.into(),
                kind: "yang-key".into(),
                value: format!("name={name}"),
                incarnation: String::new(),
            };
            let properties = group
                .iter()
                .map(|&(_, leaf, version)| self.property(interface, leaf, version, time))
                .collect();
            resources.push(upsert(key, Some(node), name, properties));
        }
        let snapshot = |generation| {
            if planned.last {
                ScanMarker::SnapshotComplete {
                    generation,
                    resource_types: vec![NODE.into(), INTERFACE.into()],
                }
            } else {
                ScanMarker::SnapshotPart { generation }
            }
        };
        ObservationBatch {
            source_id: source_id.into(),
            idempotency_key: planned.key.clone(),
            received_at_ns: time,
            scan: match planned.phase {
                Phase::Load => snapshot(1),
                Phase::Change(_) => ScanMarker::Delta,
                Phase::Replay => snapshot(2),
            },
            resources,
            relationships: Vec::new(),
            checkpoint: Some(planned.key.clone().into_bytes()),
        }
    }

    fn property(
        &self,
        interface: usize,
        leaf: usize,
        version: u8,
        time: i64,
    ) -> PropertyObservation {
        let Leaf { facet, name, .. } = LEAVES[leaf];
        let container = if facet == Facet::ReportedConfig {
            "config"
        } else {
            "state"
        };
        PropertyObservation {
            name: name.into(),
            facet,
            value: PropertyValue::Present(self.value(interface, leaf, version)),
            schema_path: format!("/interfaces/interface/{container}/{name}"),
            source_time_ns: time,
        }
    }
}

fn node_key(node: usize) -> AliasKey {
    AliasKey {
        provider: "kadupul.gnmi".into(),
        authority: Authority::Source,
        resource_type: NODE.into(),
        kind: "target".into(),
        value: Profile::node_name(node),
        incarnation: String::new(),
    }
}

impl Plan<'_> {
    fn following(&self, phase: Phase) -> Option<Phase> {
        match phase {
            Phase::Load if self.profile.change_rounds > 0 => Some(Phase::Change(1)),
            Phase::Change(round) if round < self.profile.change_rounds => {
                Some(Phase::Change(round + 1))
            }
            Phase::Load | Phase::Change(_) => Some(Phase::Replay),
            Phase::Replay => None,
        }
    }

    /// The version this phase reports for a property, if it reports it.
    fn reported(&self, phase: Phase, at: usize) -> Option<u8> {
        let (interface, leaf) = (at / PROPERTIES, at % PROPERTIES);
        match phase {
            Phase::Load => Some(0),
            Phase::Replay => Some(self.versions[at]),
            Phase::Change(round) => {
                let hash = self.profile.hash([interface, leaf, usize::from(round)]);
                // 53 bits are what a double holds exactly.
                let share = (hash >> 11) as f64 / (1_u64 << 53) as f64;
                (LEAVES[leaf].changes && share < self.profile.change_fraction)
                    .then(|| self.versions[at] + 1)
            }
        }
    }
}

impl Iterator for Plan<'_> {
    type Item = Planned;

    fn next(&mut self) -> Option<Planned> {
        loop {
            let phase = self.phase?;
            let mut planned = Planned {
                phase,
                key: String::new(),
                last: false,
                nodes: Vec::new(),
                updates: Vec::new(),
            };
            let mut at = self.cursor;
            while at < self.versions.len() {
                let Some(version) = self.reported(phase, at) else {
                    at += 1;
                    continue;
                };
                // One update too many shows that another batch follows.
                if planned.updates.len() == self.profile.batch {
                    break;
                }
                let interface = at / PROPERTIES;
                let first = at.is_multiple_of(PROPERTIES * self.profile.interfaces);
                if first && !matches!(phase, Phase::Change(_)) {
                    planned.nodes.push(interface / self.profile.interfaces);
                }
                planned.updates.push((interface, at % PROPERTIES, version));
                at += 1;
            }
            for &(interface, leaf, version) in &planned.updates {
                self.versions[interface * PROPERTIES + leaf] = version;
            }
            self.cursor = at;
            self.sent += 1;
            planned.key = match phase {
                Phase::Load => format!("load-{:07}", self.sent),
                Phase::Change(round) => format!("change-{round}-{:07}", self.sent),
                Phase::Replay => format!("replay-{:07}", self.sent),
            };
            if at == self.versions.len() {
                planned.last = true;
                self.phase = self.following(phase);
                self.cursor = 0;
                self.sent = 0;
            }
            if !planned.updates.is_empty() {
                return Some(planned);
            }
        }
    }
}

/// What the store must hold after some number of batches.
#[derive(Debug)]
pub struct Model {
    versions: Vec<u8>,
    pub nodes: usize,
    /// Rows the store keeps for what it now believes: one for each property
    /// and one more for each change, which ended an earlier value.
    pub believed: u64,
}

impl Model {
    pub fn new(profile: &Profile) -> Self {
        Self {
            versions: vec![ABSENT; profile.interface_count() * PROPERTIES],
            nodes: 0,
            believed: 0,
        }
    }

    pub fn apply(&mut self, planned: &Planned) {
        if planned.phase == Phase::Load {
            self.nodes += planned.nodes.len();
        }
        for &(interface, leaf, version) in &planned.updates {
            let held = &mut self.versions[interface * PROPERTIES + leaf];
            if *held != version {
                self.believed += 1;
                *held = version;
            }
        }
    }

    pub fn version(&self, interface: usize, leaf: usize) -> Option<u8> {
        let version = *self.versions.get(interface * PROPERTIES + leaf)?;
        (version != ABSENT).then_some(version)
    }

    /// Properties present, and interfaces with at least one.
    pub fn counts(&self) -> (usize, usize) {
        self.versions
            .chunks(PROPERTIES)
            .map(|p| p.iter().filter(|v| **v != ABSENT).count())
            .fold((0, 0), |(all, some), n| {
                (all + n, some + usize::from(n > 0))
            })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn profile() -> Profile {
        Profile {
            seed: 7,
            nodes: 5,
            interfaces: 50,
            batch: 100,
            change_rounds: 3,
            change_fraction: 0.3,
            unsafe_no_sync: false,
        }
    }

    #[test]
    fn batches_are_full_deterministic_and_cover_everything() {
        let profile = profile();
        let batches: Vec<Planned> = profile.plan().collect();
        let again: Vec<Planned> = profile.plan().collect();
        assert_eq!(format!("{batches:?}"), format!("{again:?}"));
        let mut keys: Vec<&String> = batches.iter().map(|b| &b.key).collect();
        keys.sort();
        keys.dedup();
        assert_eq!(keys.len(), batches.len());
        for batch in &batches {
            assert!(batch.last || batch.updates.len() == 100, "{}", batch.key);
            let sent = profile.batch("kc", batch);
            let updates: usize = sent
                .resources
                .iter()
                .map(|r| match &r.change {
                    ResourceChange::Upsert { properties, .. } => properties.len(),
                    ResourceChange::Delete => 0,
                })
                .sum();
            assert_eq!(updates, batch.updates.len());
        }
        let mut model = Model::new(&profile);
        for batch in batches.iter().filter(|b| b.phase == Phase::Load) {
            model.apply(batch);
        }
        assert_eq!(model.counts(), (4_000, 250));
        assert_eq!((model.nodes, model.believed), (5, 4_000));
        let before = model.believed;
        for batch in batches.iter().filter(|b| b.phase == Phase::Replay) {
            model.apply(batch);
        }
        assert!(batches.iter().filter(|b| b.phase == Phase::Replay).count() == 40);
        // Without the change rounds the replay would report nothing new; here
        // it reports exactly what they changed.
        assert!(model.believed > before);
    }

    #[test]
    fn every_change_is_a_change() {
        let profile = profile();
        for leaf in (0..PROPERTIES).filter(|l| LEAVES[*l].changes) {
            for version in 0..4 {
                let (now, next) = (
                    profile.value(9, leaf, version),
                    profile.value(9, leaf, version + 1),
                );
                assert_ne!(now, next, "{}", LEAVES[leaf].name);
            }
        }
        let last_change = PROPERTIES - 1;
        assert!(matches!(profile.value(3, last_change, 0), Value::Uint(v) if v > 1 << 63));
    }

    #[test]
    fn a_path_leads_back_to_its_interface() {
        let profile = profile();
        for interface in [0, 47, 48, 49, 50, 249] {
            let path = profile.interface_path(interface);
            let node = interface / 50;
            assert_eq!(
                profile.locate(&path),
                Some((node, Some(interface))),
                "{path}"
            );
        }
        assert_eq!(profile.locate("bench:nodes/node-0000004"), Some((4, None)));
    }
}
