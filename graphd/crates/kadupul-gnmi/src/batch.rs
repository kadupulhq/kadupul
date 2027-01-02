// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Grouping observations into batches, their idempotency keys and the
//! checkpoint.

use std::fmt::Write as _;
use std::time::{SystemTime, UNIX_EPOCH};

use kadupul_graph_core::observation::{
    AliasKey, Authority, ObservationBatch, PropertyValue, ResourceChange, ResourceObservation,
    ScanMarker,
};
use kadupul_graph_core::value::Value;
use sha2::{Digest, Sha256};

use crate::project::{INTERFACE_TYPE, NODE_TYPE, node_alias};
use crate::{GnmiSourceConfig, SCHEMA_VERSION};

const CHECKPOINT_MAGIC: &[u8] = b"kgn1";

pub(crate) fn encode_checkpoint(generation: u64) -> Vec<u8> {
    [CHECKPOINT_MAGIC, &generation.to_be_bytes()].concat()
}

/// Zero for anything this connector did not write.
pub(crate) fn decode_checkpoint(bytes: &[u8]) -> u64 {
    bytes
        .strip_prefix(CHECKPOINT_MAGIC)
        .and_then(|rest| <[u8; 8]>::try_from(rest).ok())
        .map_or(0, u64::from_be_bytes)
}

pub(crate) fn now_ns() -> i64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .ok()
        .and_then(|d| i64::try_from(d.as_nanos()).ok())
        .unwrap_or(0)
}

pub(crate) struct Batcher {
    source_id: String,
    node: AliasKey,
    node_name: String,
    generation: u64,
    limit: usize,
    synced: bool,
    node_sent: bool,
    /// The node's label is Kadupul configuration, so it holds from when the
    /// session began, not from any time the device states.
    started_ns: i64,
    pending: Vec<ResourceObservation>,
    /// Over every part of the snapshot, so that the closing batch of two
    /// different snapshots never has the same key.
    snapshot: Sha256,
}

impl Batcher {
    pub(crate) fn new(config: &GnmiSourceConfig, generation: u64, limit: usize) -> Self {
        Self {
            started_ns: now_ns(),
            source_id: config.source_id.clone(),
            node: node_alias(config),
            node_name: config.node_name.clone(),
            generation,
            limit: limit.max(1),
            synced: false,
            node_sent: false,
            pending: Vec::new(),
            snapshot: Sha256::new(),
        }
    }

    fn add_node(&mut self) {
        if self.node_sent {
            return;
        }
        self.node_sent = true;
        self.pending.push(ResourceObservation {
            key: self.node.clone(),
            other_aliases: Vec::new(),
            schema_version: SCHEMA_VERSION.to_owned(),
            parent: None,
            observed_at_ns: self.started_ns,
            change: ResourceChange::Upsert {
                name: self.node_name.clone(),
                properties: Vec::new(),
            },
        });
    }

    /// Returns the batches that are ready. During the snapshot only full ones
    /// are; afterwards every notification is delivered at once.
    pub(crate) fn push(&mut self, observations: Vec<ResourceObservation>) -> Vec<ObservationBatch> {
        if observations.is_empty() {
            return Vec::new();
        }
        self.add_node();
        self.pending.extend(observations);
        let mut ready = Vec::new();
        while self.pending.len() >= self.limit || (self.synced && !self.pending.is_empty()) {
            let rest = self.pending.split_off(self.limit.min(self.pending.len()));
            let resources = std::mem::replace(&mut self.pending, rest);
            let marker = if self.synced {
                ScanMarker::Delta
            } else {
                ScanMarker::SnapshotPart {
                    generation: self.generation,
                }
            };
            ready.push(self.batch(marker, resources));
        }
        ready
    }

    /// Closes the snapshot. `complete` is false when some of it could not be
    /// decoded, and then nothing may be retired from it.
    pub(crate) fn sync(&mut self, complete: bool) -> ObservationBatch {
        self.add_node();
        let resources = std::mem::take(&mut self.pending);
        let marker = if complete {
            ScanMarker::SnapshotComplete {
                generation: self.generation,
                resource_types: vec![INTERFACE_TYPE.to_owned(), NODE_TYPE.to_owned()],
            }
        } else {
            ScanMarker::SnapshotPart {
                generation: self.generation,
            }
        };
        let batch = self.batch(marker, resources);
        self.synced = true;
        batch
    }

    fn batch(&mut self, scan: ScanMarker, resources: Vec<ResourceObservation>) -> ObservationBatch {
        // A key names one delivery. A snapshot batch includes its generation:
        // were a later enumeration of the same data dropped as a duplicate,
        // the engine would see nothing reported in it. The receive time is
        // left out, and a retry sends the batch unchanged.
        let mut hash = Sha256::new();
        text(&mut hash, &self.source_id);
        if let ScanMarker::SnapshotPart { generation }
        | ScanMarker::SnapshotComplete { generation, .. } = &scan
        {
            number(&mut hash, *generation);
        }
        for resource in &resources {
            observation(&mut hash, resource);
        }
        let mut digest = hash.finalize();
        match scan {
            ScanMarker::Delta => {}
            ScanMarker::SnapshotPart { .. } => self.snapshot.update(digest),
            ScanMarker::SnapshotComplete { .. } => {
                self.snapshot.update(digest);
                digest = self.snapshot.clone().finalize();
            }
        }
        let kind = match scan {
            ScanMarker::Delta => 'd',
            ScanMarker::SnapshotPart { .. } => 'p',
            ScanMarker::SnapshotComplete { .. } => 'c',
        };
        let mut idempotency_key = format!("gnmi1{kind}-");
        for byte in digest {
            // Writing to a String cannot fail.
            let _ = write!(idempotency_key, "{byte:02x}");
        }
        ObservationBatch {
            source_id: self.source_id.clone(),
            idempotency_key,
            received_at_ns: now_ns(),
            scan,
            resources,
            relationships: Vec::new(),
            checkpoint: Some(encode_checkpoint(self.generation)),
        }
    }
}

// Every field is length- or tag-prefixed, so two different batches cannot
// serialize to the same bytes.
fn number(hash: &mut Sha256, value: u64) {
    hash.update(value.to_be_bytes());
}

fn bytes(hash: &mut Sha256, value: &[u8]) {
    number(hash, value.len() as u64);
    hash.update(value);
}

fn text(hash: &mut Sha256, value: &str) {
    bytes(hash, value.as_bytes());
}

fn alias(hash: &mut Sha256, key: &AliasKey) {
    text(hash, &key.provider);
    match &key.authority {
        Authority::Source => number(hash, 0),
        Authority::Resource(parent) => {
            number(hash, 1);
            alias(hash, parent);
        }
    }
    text(hash, &key.resource_type);
    text(hash, &key.kind);
    text(hash, &key.value);
    text(hash, &key.incarnation);
}

fn observation(hash: &mut Sha256, resource: &ResourceObservation) {
    alias(hash, &resource.key);
    number(hash, resource.other_aliases.len() as u64);
    resource.other_aliases.iter().for_each(|a| alias(hash, a));
    text(hash, &resource.schema_version);
    match &resource.parent {
        None => number(hash, 0),
        Some(parent) => {
            number(hash, 1);
            alias(hash, parent);
        }
    }
    hash.update(resource.observed_at_ns.to_be_bytes());
    match &resource.change {
        ResourceChange::Delete => number(hash, 0),
        ResourceChange::Upsert { name, properties } => {
            number(hash, 1);
            text(hash, name);
            number(hash, properties.len() as u64);
            for property in properties {
                text(hash, &property.name);
                number(hash, property.facet as u64);
                text(hash, &property.schema_path);
                hash.update(property.source_time_ns.to_be_bytes());
                match &property.value {
                    PropertyValue::Present(v) => {
                        number(hash, 0);
                        value(hash, v);
                    }
                    PropertyValue::Unknown => number(hash, 1),
                    PropertyValue::Unsupported => number(hash, 2),
                    PropertyValue::Deleted => number(hash, 3),
                    PropertyValue::Unmodeled => number(hash, 4),
                }
            }
        }
    }
}

fn value(hash: &mut Sha256, v: &Value) {
    let (tag, data): (u64, Vec<u8>) = match v {
        Value::String(s) => (0, s.clone().into_bytes()),
        Value::Bool(b) => (1, vec![u8::from(*b)]),
        Value::Int(i) => (2, i.to_be_bytes().to_vec()),
        Value::Uint(u) => (3, u.to_be_bytes().to_vec()),
        Value::Double(d) => (4, d.to_bits().to_be_bytes().to_vec()),
        Value::Decimal(s) => (5, s.clone().into_bytes()),
        Value::Bytes(b) => (6, b.clone()),
        Value::Enum(s) => (7, s.clone().into_bytes()),
        Value::Time(t) => (8, t.to_be_bytes().to_vec()),
        Value::List(items) => {
            number(hash, 9);
            number(hash, items.len() as u64);
            items.iter().for_each(|i| value(hash, i));
            return;
        }
    };
    number(hash, tag);
    bytes(hash, &data);
}
