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
use crate::value::{decode, type_leaf};
use crate::{DEFAULT_ORIGIN, GnmiSourceConfig, SCHEMA_VERSION};

pub(crate) const NODE_TYPE: &str = "ietf.network/Node";
pub(crate) const INTERFACE_TYPE: &str = "openconfig.interfaces/Interface";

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
    /// Supported data that could not be decoded. A snapshot with any is not
    /// complete.
    pub invalid: u64,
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
            match update.val.as_ref().and_then(decode) {
                Some(json) => self.walk(position, &json, time, &mut changes),
                None => self.invalid += 1,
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
            Position::Entry(key) if !key.is_empty() => {
                changes.deleted.insert(key);
            }
            Position::Container(key, container) if !key.is_empty() => {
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
            Position::Leaf(key, container, leaf) if !key.is_empty() => {
                set(changes, &key, container, leaf, PropertyValue::Deleted, time);
            }
            _ => self.ignored += 1,
        }
    }

    fn walk(&mut self, position: Position, json: &Json, time: i64, changes: &mut Changes) {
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
                if key.is_empty() || !json.is_object() {
                    self.invalid += 1;
                    return;
                }
                changes.upserted.entry(key.clone()).or_default();
                self.members(&position, json, time, changes);
            }
            Position::Key(key) if !key.is_empty() => {
                changes.upserted.entry(key).or_default();
            }
            Position::Container(ref key, _) if !key.is_empty() => {
                self.members(&position, json, time, changes);
            }
            Position::Leaf(key, container, leaf) if !key.is_empty() => {
                match type_leaf(leaf, json) {
                    Some(value) => {
                        let value = PropertyValue::Present(value);
                        set(changes, &key, container, leaf, value, time);
                    }
                    None => self.invalid += 1,
                }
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
