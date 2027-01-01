// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! A small registry, a store in a temporary directory, and builders for
//! batches.

// Each test binary uses its own part of this module.
#![allow(dead_code)]

use std::error::Error;
use std::path::Path;
use std::sync::{Arc, Condvar, Mutex, PoisonError};

use kadupul_graph_core::access::{Access, Effect, Grant};
use kadupul_graph_core::observation::*;
use kadupul_graph_core::registry::Registry;
use kadupul_graph_core::value::{Facet, Value};
use kadupul_graph_proto::v1;
use kadupul_graph_store::{
    Cancel, CommitHook, Page, ReadRequest, ResourceFilter, Store, StoreOptions,
};

pub type TestResult<T = ()> = Result<T, Box<dyn Error>>;

pub const NODE: &str = "test.net/Node";
pub const PORT: &str = "test.net/Port";
pub const LINK: &str = "test.net/link";

const MANIFEST: &str = r#"{
  "provider": {"namespace": "test.net", "title": "Test", "currentSchemaVersion": "1",
               "supportedSchemaVersions": ["1"]},
  "resourceTypes": [
    {"type": "test.net/Node", "schemaVersion": "1", "collection": "nodes",
     "aliasKinds": ["name", "serial"],
     "properties": [
       {"name": "octets", "valueType": "uint64", "facets": ["OBSERVED_STATE"], "binding": "exact"}]},
    {"type": "test.net/Port", "schemaVersion": "1", "collection": "ports",
     "parentType": "test.net/Node", "aliasKinds": ["key"],
     "properties": [
       {"name": "mtu", "valueType": "uint64", "facets": ["OBSERVED_STATE", "REPORTED_CONFIG"],
        "binding": "exact"},
       {"name": "status", "valueType": "enum", "facets": ["OBSERVED_STATE"],
        "enumValues": ["UP", "DOWN"], "binding": "exact"},
       {"name": "index", "valueType": "uint64", "facets": ["OBSERVED_STATE"], "maximum": 255,
        "binding": "exact"},
       {"name": "label", "valueType": "string", "facets": ["OBSERVED_STATE"],
        "binding": "exact"}]}],
  "relationshipTypes": [
    {"type": "test.net/link", "schemaVersion": "1", "sourceCardinality": "many",
     "targetCardinality": "many", "layer": "physical",
     "properties": [
       {"name": "octets", "valueType": "uint64", "facets": ["OBSERVED_STATE"], "binding": "exact"}]}]
}"#;

pub fn registry() -> TestResult<Arc<Registry>> {
    Ok(Arc::new(Registry::build(vec![Registry::parse_manifest(
        MANIFEST,
    )?])?))
}

pub fn open(dir: &Path) -> TestResult<Store> {
    Ok(Store::open(StoreOptions::new(dir), registry()?)?)
}

pub struct Fixture {
    pub dir: tempfile::TempDir,
    pub store: Store,
    pub root: String,
    pub scope: String,
    pub source: String,
}

impl Fixture {
    pub fn new() -> TestResult<Self> {
        let dir = tempfile::tempdir()?;
        let store = open(dir.path())?;
        Self::with(dir, store)
    }

    pub fn with(dir: tempfile::TempDir, store: Store) -> TestResult<Self> {
        let root = store.status(&Cancel::default())?.root_scope_id;
        let scope = create_scope(&store, "", "lab")?;
        let source = create_source(&store, "src", &scope)?;
        Ok(Self {
            dir,
            store,
            root,
            scope,
            source,
        })
    }

    /// Closes the store and opens the same files again.
    pub fn reopen(self) -> TestResult<Self> {
        let Self {
            dir,
            store,
            root,
            scope,
            source,
        } = self;
        drop(store);
        let store = open(dir.path())?;
        Ok(Self {
            dir,
            store,
            root,
            scope,
            source,
        })
    }

    pub fn apply(&self, key: &str, resources: Vec<ResourceObservation>) -> TestResult<Applied> {
        Ok(self.store.apply(self.batch(key, resources))?)
    }

    pub fn batch(&self, key: &str, resources: Vec<ResourceObservation>) -> ObservationBatch {
        batch(&self.source, key, resources)
    }

    pub fn list(&self, type_name: &str) -> TestResult<Vec<v1::Resource>> {
        self.list_when(type_name, v1::ReadOptions::default())
    }

    pub fn list_when(
        &self,
        type_name: &str,
        options: v1::ReadOptions,
    ) -> TestResult<Vec<v1::Resource>> {
        let request = ReadRequest {
            access: everything(&self.root),
            options,
        };
        let filter = ResourceFilter {
            type_name: type_name.into(),
            include_inactive: true,
            ..ResourceFilter::default()
        };
        Ok(self
            .store
            .list_resources(&request, &filter, &page(500), &Cancel::default())?
            .items)
    }

    /// The only resource of a type.
    pub fn only(&self, type_name: &str) -> TestResult<v1::Resource> {
        self.only_when(type_name, v1::ReadOptions::default())
    }

    pub fn only_when(&self, type_name: &str, options: v1::ReadOptions) -> TestResult<v1::Resource> {
        let mut found = self.list_when(type_name, options)?;
        match (found.pop(), found.len()) {
            (Some(resource), 0) => Ok(resource),
            (_, n) => Err(format!("expected one {type_name}, found {}", n + 1).into()),
        }
    }
}

pub fn page(size: usize) -> Page {
    Page {
        after: String::new(),
        size,
        max_bytes: 4 << 20,
    }
}

pub fn everything(root: &str) -> Access {
    access(&[(root, Effect::Allow, true)])
}

pub fn access(grants: &[(&str, Effect, bool)]) -> Access {
    Access::new(grants.iter().map(|&(scope, effect, inherit)| Grant {
        scope_id: scope.into(),
        effect,
        inherit,
    }))
}

pub fn create_scope(store: &Store, parent: &str, name: &str) -> TestResult<String> {
    let request = v1::CreateScopeRequest {
        idempotency_key: format!("scope-{parent}-{name}"),
        parent_id: parent.into(),
        name: name.into(),
        kind: "site".into(),
        ..Default::default()
    };
    let change = store.create_scope(request, &Cancel::default())?;
    Ok(change.scope.ok_or("no scope")?.id)
}

pub fn create_source(store: &Store, name: &str, scope: &str) -> TestResult<String> {
    let request = v1::UpsertSourceRequest {
        idempotency_key: format!("source-{name}"),
        source: Some(v1::Source {
            name: name.into(),
            connector: "test".into(),
            scope_id: scope.into(),
            enabled: true,
            ..Default::default()
        }),
        ..Default::default()
    };
    let change = store.upsert_source(request, &Cancel::default())?;
    Ok(change.source.ok_or("no source")?.id)
}

pub fn batch(source: &str, key: &str, resources: Vec<ResourceObservation>) -> ObservationBatch {
    ObservationBatch {
        source_id: source.into(),
        idempotency_key: key.into(),
        received_at_ns: 1_000,
        scan: ScanMarker::Delta,
        resources,
        relationships: Vec::new(),
        checkpoint: None,
    }
}

pub fn node_key(name: &str) -> AliasKey {
    AliasKey {
        provider: "test".into(),
        authority: Authority::Source,
        resource_type: NODE.into(),
        kind: "name".into(),
        value: name.into(),
        incarnation: String::new(),
    }
}

pub fn port_key(node: &str, name: &str) -> AliasKey {
    AliasKey {
        provider: "test".into(),
        authority: Authority::Resource(Box::new(node_key(node))),
        resource_type: PORT.into(),
        kind: "key".into(),
        value: name.into(),
        incarnation: String::new(),
    }
}

pub fn node(name: &str, at: i64, properties: Vec<PropertyObservation>) -> ResourceObservation {
    ResourceObservation {
        key: node_key(name),
        other_aliases: Vec::new(),
        schema_version: "1".into(),
        parent: None,
        observed_at_ns: at,
        change: ResourceChange::Upsert {
            name: name.into(),
            properties,
        },
    }
}

pub fn port(
    parent: &str,
    name: &str,
    at: i64,
    properties: Vec<PropertyObservation>,
) -> ResourceObservation {
    ResourceObservation {
        key: port_key(parent, name),
        other_aliases: Vec::new(),
        schema_version: "1".into(),
        parent: Some(node_key(parent)),
        observed_at_ns: at,
        change: ResourceChange::Upsert {
            name: name.into(),
            properties,
        },
    }
}

pub fn delete(mut observation: ResourceObservation) -> ResourceObservation {
    observation.change = ResourceChange::Delete;
    observation
}

pub fn property(name: &str, value: PropertyValue, at: i64) -> PropertyObservation {
    PropertyObservation {
        name: name.into(),
        facet: Facet::ObservedState,
        value,
        schema_path: format!("/{name}"),
        source_time_ns: at,
    }
}

pub fn uint(name: &str, value: u64, at: i64) -> PropertyObservation {
    property(name, PropertyValue::Present(Value::Uint(value)), at)
}

pub fn status(value: &str, at: i64) -> PropertyObservation {
    property(
        "status",
        PropertyValue::Present(Value::Enum(value.into())),
        at,
    )
}

pub fn link(from: AliasKey, to: AliasKey, which: &str, at: i64) -> RelationshipObservation {
    RelationshipObservation {
        key: RelationshipKey {
            relationship_type: LINK.into(),
            source: from,
            target: to,
            discriminator: which.into(),
        },
        schema_version: "1".into(),
        observed_at_ns: at,
        change: RelationshipChange::Upsert {
            properties: Vec::new(),
        },
    }
}

/// The text form of a property's value, or its state when it has none.
pub fn value_of(resource: &v1::Resource, name: &str) -> String {
    use v1::value::Kind;
    let Some(property) = resource.properties.iter().find(|p| p.name == name) else {
        return "absent".into();
    };
    match property.value.as_ref().and_then(|v| v.kind.as_ref()) {
        Some(Kind::UintValue(v)) => v.to_string(),
        Some(Kind::EnumValue(v)) => v.clone(),
        Some(_) => "other".into(),
        None => property.state().as_str_name().to_owned(),
    }
}

/// Lets a test hold every commit, as a device that hangs would.
#[derive(Clone, Default)]
pub struct Gate(Arc<(Mutex<bool>, Condvar)>);

impl Gate {
    pub fn close(&self, closed: bool) {
        *self.0.0.lock().unwrap_or_else(PoisonError::into_inner) = closed;
        self.0.1.notify_all();
    }

    pub fn hook(&self) -> CommitHook {
        let gate = self.0.clone();
        Arc::new(move || {
            let closed = gate.0.lock().unwrap_or_else(PoisonError::into_inner);
            let _open = gate
                .1
                .wait_while(closed, |closed| *closed)
                .unwrap_or_else(PoisonError::into_inner);
            Ok(())
        })
    }
}
