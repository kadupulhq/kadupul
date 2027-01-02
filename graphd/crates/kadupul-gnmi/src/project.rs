// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! One gNMI notification into resource observations.

use std::collections::{BTreeMap, BTreeSet};

use kadupul_gnmi_proto::gnmi::{Notification, Path};
use kadupul_graph_core::observation::{
    AliasKey, Authority, PropertyObservation, PropertyValue, ResourceChange, ResourceObservation,
};
use kadupul_graph_core::value::Facet;
use serde_json::Value as Json;

use crate::error::{ClientError, ErrorClass};
use crate::path::{Container, Leaf, Position};
use crate::value::{document, from_json, leaf_value};
use crate::{DEFAULT_ORIGIN, GnmiSourceConfig, SCHEMA_VERSION};

pub(crate) const NODE_TYPE: &str = "ietf.network/Node";
pub(crate) const INTERFACE_TYPE: &str = "openconfig.interfaces/Interface";

/// An alias is at most 1024 bytes, and an interface's is `name=<key>`.
const MAX_KEY_BYTES: usize = 1_024 - "name=".len();

/// Why an interface was left out. Fixed text: the key is not repeated.
pub(crate) const LONG_KEY_REASON: &str =
    "openconfig.interfaces/Interface: a list key is longer than an alias may be";

fn usable(key: &str) -> bool {
    !key.is_empty() && key.len() <= MAX_KEY_BYTES
}

/// Bounds the memory a target can make the connector hold.
const MAX_INTERFACES: usize = 100_000;

pub(crate) fn node_alias(config: &GnmiSourceConfig) -> AliasKey {
    AliasKey {
        provider: "kadupul.gnmi".to_owned(),
        authority: Authority::Source,
        resource_type: NODE_TYPE.to_owned(),
        kind: "target".to_owned(),
        value: config.target.clone(),
        incarnation: String::new(),
    }
}

type Properties = BTreeMap<(Facet, &'static str), PropertyObservation>;

#[derive(Default)]
struct Changes {
    deleted: BTreeSet<String>,
    upserted: BTreeMap<String, Properties>,
}

pub(crate) struct Projection {
    node: AliasKey,
    target: String,
    origin: String,
    /// Entries reported on this connection, so that a delete of the whole list
    /// can name them.
    known: BTreeSet<String>,
    /// Paths and members outside the supported profile.
    pub ignored: u64,
    /// Supported data that could not be used. A snapshot with any is not
    /// complete.
    pub invalid: u64,
    /// Interfaces left out because their key cannot be stored.
    pub long_keys: u64,
}

impl Projection {
    pub(crate) fn new(config: &GnmiSourceConfig) -> Self {
        let origin = if config.origin.is_empty() {
            DEFAULT_ORIGIN
        } else {
            &config.origin
        };
        Self {
            node: node_alias(config),
            target: config.target.clone(),
            origin: origin.to_owned(),
            known: BTreeSet::new(),
            ignored: 0,
            invalid: 0,
            long_keys: 0,
        }
    }

    /// Deletes come first, then upserts, each ordered by key.
    pub(crate) fn apply(
        &mut self,
        notification: &Notification,
    ) -> Result<Vec<ResourceObservation>, ClientError> {
        let prefix = notification.prefix.as_ref();
        // Data for another target must not be attributed to this node.
        if prefix.is_some_and(|p| !p.target.is_empty() && p.target != self.target) {
            return Err(ClientError::new(
                ErrorClass::Protocol,
                "notification for a different target",
            ));
        }
        let time = notification.timestamp;
        let mut changes = Changes::default();

        for path in &notification.delete {
            let position = self.position(prefix, Some(path));
            self.delete(position, time, &mut changes);
        }
        for update in &notification.update {
            let position = self.position(prefix, update.path.as_ref());
            if position == Position::Outside {
                self.ignored += 1;
                continue;
            }
            if self.too_long(&position) {
                continue;
            }
            let Some(value) = update.val.as_ref() else {
                self.invalid += 1;
                continue;
            };
            match position {
                Position::Leaf(key, container, leaf) if usable(&key) => {
                    match leaf_value(leaf, value) {
                        Some(value) => {
                            let value = PropertyValue::Present(value);
                            set(&mut changes, &key, container, leaf, value, time);
                        }
                        None => self.invalid += 1,
                    }
                }
                // The key leaf says only that the entry exists.
                Position::Key(key) if usable(&key) => {
                    changes.upserted.entry(key).or_default();
                }
                position => match document(value) {
                    Some(json) => self.walk(position, &json, time, &mut changes),
                    None => self.invalid += 1,
                },
            }
        }

        let mut observations = Vec::new();
        for key in &changes.deleted {
            self.known.remove(key);
            observations.push(self.observation(key, time, ResourceChange::Delete));
        }
        for (key, properties) in changes.upserted {
            // A leaf delete under an entry that is deleted as a whole must not
            // bring the entry back.
            if changes.deleted.contains(&key)
                && properties
                    .values()
                    .all(|p| p.value == PropertyValue::Deleted)
                && !properties.is_empty()
            {
                continue;
            }
            self.known.insert(key.clone());
            let change = ResourceChange::Upsert {
                name: key.clone(),
                properties: properties.into_values().collect(),
            };
            observations.push(self.observation(&key, time, change));
        }
        if self.known.len() > MAX_INTERFACES {
            return Err(ClientError::new(
                ErrorClass::Protocol,
                "target reports too many interfaces",
            ));
        }
        Ok(observations)
    }

    fn position(&self, prefix: Option<&Path>, path: Option<&Path>) -> Position {
        let parts = [prefix, path];
        let mut origin = "";
        for part in parts.into_iter().flatten() {
            // The pre-PathElem encoding would otherwise read as the root, and
            // a delete of the root deletes everything.
            #[allow(deprecated)]
            if part.elem.is_empty() && !part.element.is_empty() {
                return Position::Outside;
            }
            if !part.origin.is_empty() {
                origin = &part.origin;
            }
        }
        // An unspecified origin means openconfig.
        let origin = if origin.is_empty() {
            DEFAULT_ORIGIN
        } else {
            origin
        };
        if origin != self.origin {
            return Position::Outside;
        }
        Position::resolve(parts.into_iter().flatten().flat_map(|p| &p.elem))
    }

    fn observation(&self, key: &str, time: i64, change: ResourceChange) -> ResourceObservation {
        ResourceObservation {
            key: AliasKey {
                provider: "openconfig".to_owned(),
                authority: Authority::Resource(Box::new(self.node.clone())),
                resource_type: INTERFACE_TYPE.to_owned(),
                kind: "yang-key".to_owned(),
                value: format!("name={key}"),
                incarnation: String::new(),
            },
            other_aliases: Vec::new(),
            schema_version: SCHEMA_VERSION.to_owned(),
            parent: Some(self.node.clone()),
            observed_at_ns: time,
            change,
        }
    }

    fn delete(&mut self, position: Position, time: i64, changes: &mut Changes) {
        match position {
            Position::Root | Position::Interfaces | Position::List => {
                changes.deleted.extend(self.known.iter().cloned());
            }
            Position::Entry(key) if usable(&key) => {
                changes.deleted.insert(key);
            }
            // A leaf or container delete changes an entry that exists. It
            // never creates one and never brings a deleted one back.
            Position::Container(key, container) if self.exists(&key, changes) => {
                for leaf in container.leaves() {
                    set(
                        changes,
                        &key,
                        container,
                        *leaf,
                        PropertyValue::Deleted,
                        time,
                    );
                }
            }
            Position::Leaf(key, container, leaf) if self.exists(&key, changes) => {
                set(changes, &key, container, leaf, PropertyValue::Deleted, time);
            }
            _ => self.ignored += 1,
        }
    }

    /// Reported on this connection and not deleted since.
    fn exists(&self, key: &str, changes: &Changes) -> bool {
        self.known.contains(key) && !changes.deleted.contains(key)
    }

    /// Counts a position whose interface has to be left out.
    fn too_long(&mut self, position: &Position) -> bool {
        let long = position.key().is_some_and(|k| k.len() > MAX_KEY_BYTES);
        if long {
            self.long_keys += 1;
            self.invalid += 1;
        }
        long
    }

    fn walk(&mut self, position: Position, json: &Json, time: i64, changes: &mut Changes) {
        if self.too_long(&position) {
            return;
        }
        match position {
            Position::Root | Position::Interfaces => self.members(&position, json, time, changes),
            Position::List => {
                let Some(entries) = json.as_array() else {
                    self.invalid += 1;
                    return;
                };
                for entry in entries {
                    let key = entry
                        .get("name")
                        .or_else(|| entry.get("openconfig-interfaces:name"))
                        .and_then(Json::as_str);
                    match key {
                        Some(key) => {
                            self.walk(Position::Entry(key.to_owned()), entry, time, changes);
                        }
                        None => self.invalid += 1,
                    }
                }
            }
            Position::Entry(ref key) => {
                if !usable(key) || !json.is_object() {
                    self.invalid += 1;
                    return;
                }
                changes.upserted.entry(key.clone()).or_default();
                self.members(&position, json, time, changes);
            }
            Position::Key(key) if usable(&key) => {
                changes.upserted.entry(key).or_default();
            }
            Position::Container(ref key, _) if usable(key) => {
                self.members(&position, json, time, changes);
            }
            Position::Leaf(key, container, leaf) if usable(&key) => {
                let value = PropertyValue::Present(from_json(leaf, json));
                set(changes, &key, container, leaf, value, time);
            }
            Position::Outside => self.ignored += 1,
            Position::Key(_) | Position::Container(..) | Position::Leaf(..) => self.invalid += 1,
        }
    }

    fn members(&mut self, position: &Position, json: &Json, time: i64, changes: &mut Changes) {
        let Some(object) = json.as_object() else {
            self.invalid += 1;
            return;
        };
        for (name, value) in object {
            self.walk(position.child(name, None), value, time, changes);
        }
    }
}

fn set(
    changes: &mut Changes,
    key: &str,
    container: Container,
    leaf: Leaf,
    value: PropertyValue,
    time: i64,
) {
    let property = PropertyObservation {
        name: leaf.name().to_owned(),
        facet: container.facet(),
        value,
        schema_path: format!("/interfaces/interface/{}/{}", container.name(), leaf.name()),
        source_time_ns: time,
    };
    changes
        .upserted
        .entry(key.to_owned())
        .or_default()
        .insert((container.facet(), leaf.name()), property);
}
