// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The provider and schema registry.
//!
//! A provider manifest is the JSON rendering of the `Provider`,
//! `ResourceType` and `RelationshipType` messages in `registry.proto`, with
//! one addition: a property's `maximum`, which the messages do not carry yet.
//! The registry is complete before the engine accepts a fact, and a fact whose
//! type or property is not registered is refused.

use std::collections::{BTreeMap, BTreeSet};

use serde::Deserialize;

use crate::observation::{PropertyObservation, PropertyValue};
use crate::value::{Facet, Value};

/// One manifest file.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct Manifest {
    /// Lets an editor validate the file; the daemon ignores it.
    #[serde(rename = "$schema", default)]
    pub schema: Option<String>,
    pub provider: Provider,
    #[serde(default)]
    pub resource_types: Vec<ResourceType>,
    #[serde(default)]
    pub relationship_types: Vec<RelationshipType>,
}

#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct Provider {
    pub namespace: String,
    pub title: String,
    pub current_schema_version: String,
    pub supported_schema_versions: Vec<String>,
    #[serde(default)]
    pub upstream_reference: String,
    #[serde(default)]
    pub artifact_sha256: String,
    #[serde(default)]
    pub license: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct PropertyType {
    pub name: String,
    pub value_type: String,
    pub facets: Vec<String>,
    #[serde(default)]
    pub unit: String,
    #[serde(default)]
    pub enum_values: Vec<String>,
    /// The largest value of a `uint64` property whose upstream type is
    /// narrower. Not part of the wire message.
    #[serde(default)]
    pub maximum: Option<u64>,
    #[serde(default)]
    pub schema_path: String,
    pub binding: String,
    #[serde(default)]
    pub description: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct ResourceType {
    #[serde(rename = "type")]
    pub type_name: String,
    pub schema_version: String,
    pub collection: String,
    #[serde(default)]
    pub parent_type: String,
    #[serde(default)]
    pub properties: Vec<PropertyType>,
    pub alias_kinds: Vec<String>,
    #[serde(default)]
    pub description: String,
    #[serde(default)]
    pub deprecated: bool,
}

#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct RelationshipType {
    #[serde(rename = "type")]
    pub type_name: String,
    pub schema_version: String,
    #[serde(default)]
    pub source_types: Vec<String>,
    #[serde(default)]
    pub target_types: Vec<String>,
    pub source_cardinality: String,
    pub target_cardinality: String,
    pub layer: String,
    #[serde(default)]
    pub properties: Vec<PropertyType>,
    #[serde(default)]
    pub description: String,
    #[serde(default)]
    pub deprecated: bool,
}

/// Why an observed property cannot be recorded as it was reported. The text
/// names the rule, the type and the property and never the observed value.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum PropertyError {
    /// The registry does not have the property in this facet. No value could
    /// make the observation right.
    Structural(String),
    /// The property is registered and its schema cannot represent the value.
    Misfit(String),
}

impl std::fmt::Display for PropertyError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            Self::Structural(why) | Self::Misfit(why) => f.write_str(why),
        }
    }
}

impl std::error::Error for PropertyError {}

/// Why a manifest or an observation was refused. The text names types and
/// properties and never repeats an observed value.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct RegistryError(String);

impl std::fmt::Display for RegistryError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for RegistryError {}

fn refuse<T>(reason: impl Into<String>) -> Result<T, RegistryError> {
    Err(RegistryError(reason.into()))
}

const VALUE_TYPES: &[&str] = &[
    "string", "bool", "int", "uint64", "double", "decimal", "bytes", "enum", "time", "list",
];
const BINDINGS: &[&str] = &["exact", "partial", "derived", "unmapped"];
const CARDINALITIES: &[&str] = &["one", "many"];
const LAYERS: &[&str] = &[
    "physical",
    "logical",
    "declared",
    "observed",
    "administrative",
];

/// Parses a facet name, with or without the protobuf enum's `FACET_` prefix.
#[must_use]
pub fn parse_facet(name: &str) -> Option<Facet> {
    match name.strip_prefix("FACET_").unwrap_or(name) {
        "DESIRED_CONFIG" => Some(Facet::DesiredConfig),
        "REPORTED_CONFIG" => Some(Facet::ReportedConfig),
        "OBSERVED_STATE" => Some(Facet::ObservedState),
        "DERIVED" => Some(Facet::Derived),
        _ => None,
    }
}

/// Every registered provider and type.
#[derive(Debug, Clone, Default)]
pub struct Registry {
    providers: BTreeMap<String, Provider>,
    resource_types: BTreeMap<String, ResourceType>,
    relationship_types: BTreeMap<String, RelationshipType>,
}

impl Registry {
    /// Parses one manifest. Cross-references are checked by [`Self::build`],
    /// because a type may be contained by another provider's type.
    pub fn parse_manifest(json: &str) -> Result<Manifest, RegistryError> {
        serde_json::from_str(json).map_err(|error| RegistryError(error.to_string()))
    }

    /// Validates the manifests as one set.
    pub fn build(manifests: Vec<Manifest>) -> Result<Self, RegistryError> {
        let mut registry = Self::default();
        for manifest in manifests {
            registry.add(manifest)?;
        }
        registry.check_references()?;
        Ok(registry)
    }

    fn add(&mut self, manifest: Manifest) -> Result<(), RegistryError> {
        let provider = manifest.provider;
        let namespace = provider.namespace.clone();
        let label_ok = |label: &str| {
            label.starts_with(|c: char| c.is_ascii_lowercase())
                && label
                    .chars()
                    .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '-')
        };
        if !namespace.split('.').all(label_ok) {
            return refuse(format!("provider namespace {namespace:?} is malformed"));
        }
        if !provider
            .supported_schema_versions
            .contains(&provider.current_schema_version)
        {
            return refuse(format!(
                "provider {namespace} does not list its current schema version as supported"
            ));
        }
        for mut resource in manifest.resource_types {
            let name = resource.type_name.clone();
            check_type_name(&name, &namespace)?;
            check_version(&provider, &resource.schema_version, &name)?;
            if !is_collection(&resource.collection) {
                return refuse(format!("{name} has a malformed collection name"));
            }
            if resource.alias_kinds.is_empty() || resource.alias_kinds.iter().any(String::is_empty)
            {
                return refuse(format!("{name} must name at least one alias kind"));
            }
            check_properties(&name, &mut resource.properties)?;
            if self.resource_types.insert(name.clone(), resource).is_some() {
                return refuse(format!("resource type {name} is registered twice"));
            }
        }
        for mut relationship in manifest.relationship_types {
            let name = relationship.type_name.clone();
            check_type_name(&name, &namespace)?;
            check_version(&provider, &relationship.schema_version, &name)?;
            for cardinality in [
                &relationship.source_cardinality,
                &relationship.target_cardinality,
            ] {
                if !CARDINALITIES.contains(&cardinality.as_str()) {
                    return refuse(format!("{name} has an unknown cardinality"));
                }
            }
            if !LAYERS.contains(&relationship.layer.as_str()) {
                return refuse(format!("{name} has an unknown layer"));
            }
            check_properties(&name, &mut relationship.properties)?;
            if self
                .relationship_types
                .insert(name.clone(), relationship)
                .is_some()
            {
                return refuse(format!("relationship type {name} is registered twice"));
            }
        }
        if self.providers.insert(namespace.clone(), provider).is_some() {
            return refuse(format!("provider {namespace} is registered twice"));
        }
        Ok(())
    }

    fn check_references(&self) -> Result<(), RegistryError> {
        let mut collections = BTreeSet::new();
        for (name, resource) in &self.resource_types {
            if !resource.parent_type.is_empty()
                && !self.resource_types.contains_key(&resource.parent_type)
            {
                return refuse(format!(
                    "{name} names an unregistered parent type {}",
                    resource.parent_type
                ));
            }
            // A path segment must select one type.
            if !collections.insert((&resource.parent_type, &resource.collection)) {
                return refuse(format!(
                    "{name} reuses collection {} under the same parent type",
                    resource.collection
                ));
            }
            let mut ancestor = resource.parent_type.as_str();
            let mut depth = 0;
            while !ancestor.is_empty() {
                depth += 1;
                if depth > self.resource_types.len() {
                    return refuse(format!("{name} contains itself through its parent types"));
                }
                ancestor = self
                    .resource_types
                    .get(ancestor)
                    .map_or("", |parent| parent.parent_type.as_str());
            }
        }
        for (name, relationship) in &self.relationship_types {
            for endpoint in relationship
                .source_types
                .iter()
                .chain(&relationship.target_types)
            {
                if !self.resource_types.contains_key(endpoint) {
                    return refuse(format!("{name} names an unregistered type {endpoint}"));
                }
            }
        }
        Ok(())
    }

    pub fn providers(&self) -> impl Iterator<Item = &Provider> {
        self.providers.values()
    }

    /// Resource types, of one provider when `namespace` is not empty.
    pub fn resource_types(&self, namespace: &str) -> impl Iterator<Item = &ResourceType> {
        self.resource_types
            .values()
            .filter(move |t| in_namespace(&t.type_name, namespace))
    }

    pub fn relationship_types(&self, namespace: &str) -> impl Iterator<Item = &RelationshipType> {
        self.relationship_types
            .values()
            .filter(move |t| in_namespace(&t.type_name, namespace))
    }

    pub fn resource_type(&self, name: &str) -> Result<&ResourceType, RegistryError> {
        self.resource_types
            .get(name)
            .ok_or_else(|| RegistryError(format!("resource type {name:?} is not registered")))
    }

    pub fn relationship_type(&self, name: &str) -> Result<&RelationshipType, RegistryError> {
        self.relationship_types
            .get(name)
            .ok_or_else(|| RegistryError(format!("relationship type {name:?} is not registered")))
    }

    /// The type a path segment names beneath `parent_type`.
    #[must_use]
    pub fn type_in_collection(&self, parent_type: &str, collection: &str) -> Option<&ResourceType> {
        self.resource_types
            .values()
            .find(|t| t.parent_type == parent_type && t.collection == collection)
    }

    /// Whether facts recorded under this version can be interpreted.
    pub fn check_schema_version(
        &self,
        type_name: &str,
        version: &str,
    ) -> Result<(), RegistryError> {
        let namespace = type_name.split_once('/').map_or("", |(ns, _)| ns);
        match self.providers.get(namespace) {
            Some(provider) => check_version(provider, version, type_name),
            None => refuse(format!("provider of {type_name:?} is not registered")),
        }
    }
}

/// Checks one observed property against the properties its type registers.
pub fn check_property(
    type_name: &str,
    properties: &[PropertyType],
    observed: &PropertyObservation,
) -> Result<(), PropertyError> {
    let name = &observed.name;
    let Some(registered) = properties.iter().find(|p| {
        p.name == *name
            && p.facets
                .iter()
                .any(|f| parse_facet(f) == Some(observed.facet))
    }) else {
        return Err(PropertyError::Structural(format!(
            "{type_name} registers no property {name:?} in facet {:?}",
            observed.facet
        )));
    };
    let misfit = |why: &str| {
        Err(PropertyError::Misfit(format!(
            "{type_name} property {name:?} {why}"
        )))
    };
    let value = match &observed.value {
        PropertyValue::Present(value) => value,
        PropertyValue::Unmodeled => return misfit("could not be decoded"),
        PropertyValue::Unknown | PropertyValue::Unsupported | PropertyValue::Deleted => {
            return Ok(());
        }
    };
    let actual = value_type(value);
    if actual != registered.value_type {
        return misfit(&format!(
            "is registered as {} and was reported as {actual}",
            registered.value_type
        ));
    }
    if let (Value::Uint(number), Some(maximum)) = (value, registered.maximum)
        && *number > maximum
    {
        return misfit("was reported with a number above the registered maximum");
    }
    if let Value::Enum(member) = value
        && (member.is_empty()
            || !(registered.enum_values.is_empty() || registered.enum_values.contains(member)))
    {
        return misfit("was reported with a name its enumeration does not have");
    }
    Ok(())
}

fn value_type(value: &Value) -> &'static str {
    match value {
        Value::String(_) => "string",
        Value::Bool(_) => "bool",
        Value::Int(_) => "int",
        Value::Uint(_) => "uint64",
        Value::Double(_) => "double",
        Value::Decimal(_) => "decimal",
        Value::Bytes(_) => "bytes",
        Value::Enum(_) => "enum",
        Value::Time(_) => "time",
        Value::List(_) => "list",
    }
}

fn in_namespace(type_name: &str, namespace: &str) -> bool {
    namespace.is_empty()
        || type_name
            .split_once('/')
            .is_some_and(|(ns, _)| ns == namespace)
}

fn check_type_name(name: &str, namespace: &str) -> Result<(), RegistryError> {
    let local = name
        .strip_prefix(namespace)
        .and_then(|rest| rest.strip_prefix('/'));
    match local {
        Some(local)
            if local.starts_with(|c: char| c.is_ascii_alphabetic())
                && local
                    .chars()
                    .all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_') =>
        {
            Ok(())
        }
        _ => refuse(format!(
            "type {name:?} is not a name in provider namespace {namespace}"
        )),
    }
}

fn check_version(provider: &Provider, version: &str, name: &str) -> Result<(), RegistryError> {
    if provider
        .supported_schema_versions
        .iter()
        .any(|v| v == version)
    {
        return Ok(());
    }
    refuse(format!(
        "{name} uses schema version {version:?}, which provider {} does not support",
        provider.namespace
    ))
}

fn is_collection(name: &str) -> bool {
    name.starts_with(|c: char| c.is_ascii_lowercase())
        && name.chars().all(|c| c.is_ascii_alphanumeric() || c == '-')
}

fn check_properties(owner: &str, properties: &mut [PropertyType]) -> Result<(), RegistryError> {
    let mut seen = BTreeSet::new();
    for property in properties {
        let name = property.name.clone();
        if name.is_empty() {
            return refuse(format!("{owner} has a property without a name"));
        }
        if !VALUE_TYPES.contains(&property.value_type.as_str()) {
            return refuse(format!(
                "{owner} property {name:?} has an unknown value type"
            ));
        }
        if property.value_type != "enum" && !property.enum_values.is_empty() {
            return refuse(format!(
                "{owner} property {name:?} lists enum values and is not an enum"
            ));
        }
        if property.value_type != "uint64" && property.maximum.is_some() {
            return refuse(format!(
                "{owner} property {name:?} has a maximum and is not a uint64"
            ));
        }
        if !BINDINGS.contains(&property.binding.as_str()) {
            return refuse(format!("{owner} property {name:?} has an unknown binding"));
        }
        if property.binding != "exact" && property.description.is_empty() {
            return refuse(format!(
                "{owner} property {name:?} must explain its {} binding",
                property.binding
            ));
        }
        if property.facets.is_empty() {
            return refuse(format!("{owner} property {name:?} names no facet"));
        }
        for facet in &mut property.facets {
            let Some(known) = parse_facet(facet) else {
                return refuse(format!("{owner} property {name:?} names an unknown facet"));
            };
            // One entry per facet may share a name, so that a configured and
            // an observed leaf each keep their own schema path.
            if !seen.insert((name.clone(), known)) {
                return refuse(format!(
                    "{owner} registers property {name:?} twice in one facet"
                ));
            }
            // Served in one spelling, whichever the manifest used.
            if let Some(short) = facet.strip_prefix("FACET_") {
                *facet = short.to_owned();
            }
        }
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use serde_json::{Value as Json, json};

    use super::*;

    fn manifest() -> Json {
        json!({
            "provider": {
                "namespace": "test.net", "title": "Test",
                "currentSchemaVersion": "1", "supportedSchemaVersions": ["1"]
            },
            "resourceTypes": [
                {"type": "test.net/Node", "schemaVersion": "1", "collection": "nodes",
                 "aliasKinds": ["name"]},
                {"type": "test.net/Port", "schemaVersion": "1", "collection": "ports",
                 "parentType": "test.net/Node", "aliasKinds": ["key"],
                 "properties": [
                    {"name": "mtu", "valueType": "uint64", "facets": ["FACET_OBSERVED_STATE"],
                     "binding": "exact"},
                    {"name": "index", "valueType": "uint64", "facets": ["OBSERVED_STATE"],
                     "maximum": 255, "binding": "exact"},
                    {"name": "status", "valueType": "enum", "facets": ["OBSERVED_STATE"],
                     "enumValues": ["UP", "DOWN"], "binding": "exact"}
                 ]}
            ],
            "relationshipTypes": [
                {"type": "test.net/link", "schemaVersion": "1",
                 "sourceTypes": ["test.net/Port"], "targetTypes": ["test.net/Port"],
                 "sourceCardinality": "many", "targetCardinality": "many", "layer": "physical"}
            ]
        })
    }

    fn build(manifest: &Json) -> Result<Registry, RegistryError> {
        Registry::build(vec![Registry::parse_manifest(&manifest.to_string())?])
    }

    fn observe(name: &str, value: PropertyValue) -> PropertyObservation {
        PropertyObservation {
            name: name.into(),
            facet: Facet::ObservedState,
            value,
            schema_path: String::new(),
            source_time_ns: 0,
        }
    }

    #[test]
    fn a_valid_manifest_is_served_with_normalized_facets() -> Result<(), RegistryError> {
        let registry = build(&manifest())?;
        let port = registry.resource_type("test.net/Port")?;
        assert_eq!(port.properties[0].facets, ["OBSERVED_STATE"]);
        assert_eq!(registry.resource_types("test.net").count(), 2);
        assert_eq!(registry.resource_types("test").count(), 0);
        assert_eq!(
            registry
                .type_in_collection("test.net/Node", "ports")
                .map(|t| t.type_name.as_str()),
            Some("test.net/Port")
        );
        assert!(registry.type_in_collection("", "ports").is_none());
        Ok(())
    }

    #[test]
    fn invalid_manifests_are_refused() {
        let cases: &[(&str, Json)] = &[
            ("/provider/namespace", json!("Test Net")),
            ("/provider/currentSchemaVersion", json!("2")),
            ("/provider/unknownField", json!(1)),
            ("/resourceTypes/0/type", json!("other.net/Node")),
            ("/resourceTypes/0/schemaVersion", json!("9")),
            ("/resourceTypes/0/aliasKinds", json!([])),
            ("/resourceTypes/0/parentType", json!("test.net/Port")),
            ("/resourceTypes/1/parentType", json!("test.net/Missing")),
            ("/resourceTypes/1/type", json!("test.net/Node")),
            ("/resourceTypes/1/collection", json!("a/b")),
            ("/resourceTypes/1/properties/0/valueType", json!("uint32")),
            ("/resourceTypes/1/properties/0/facets", json!([])),
            ("/resourceTypes/1/properties/0/facets", json!(["STATE"])),
            ("/resourceTypes/1/properties/0/enumValues", json!(["X"])),
            ("/resourceTypes/1/properties/0/binding", json!("partial")),
            ("/resourceTypes/1/properties/1/name", json!("mtu")),
            ("/resourceTypes/1/properties/1/maximum", json!(-1)),
            ("/resourceTypes/1/properties/1/maximum", json!("255")),
            ("/resourceTypes/1/properties/1/valueType", json!("int")),
            ("/resourceTypes/1/properties/2/maximum", json!(1)),
            ("/relationshipTypes/0/layer", json!("social")),
            ("/relationshipTypes/0/sourceCardinality", json!("few")),
            ("/relationshipTypes/0/targetTypes", json!(["test.net/X"])),
        ];
        for (pointer, value) in cases {
            let mut changed = manifest();
            let (parent, key) = pointer.rsplit_once('/').unwrap_or_default();
            if let Some(Json::Object(object)) = changed.pointer_mut(parent) {
                object.insert(key.to_owned(), value.clone());
            }
            assert_ne!(changed, manifest(), "{pointer} was not changed");
            assert!(build(&changed).is_err(), "{pointer} = {value} was accepted");
        }
    }

    #[test]
    fn observed_properties_are_checked_by_name_facet_type_and_enum()
    -> Result<(), Box<dyn std::error::Error>> {
        let registry = build(&manifest())?;
        let port = registry.resource_type("test.net/Port")?;
        let check = |p: &PropertyObservation| check_property("test.net/Port", &port.properties, p);
        let present = PropertyValue::Present;

        check(&observe("mtu", present(Value::Uint(u64::MAX))))?;
        check(&observe("mtu", PropertyValue::Unknown))?;
        check(&observe("status", present(Value::Enum("UP".into()))))?;

        check(&observe("index", present(Value::Uint(255))))?;

        let misfits = [
            observe("mtu", present(Value::Int(1))),
            observe("index", present(Value::Uint(256))),
            observe("status", present(Value::Enum("SIDEWAYS".into()))),
            observe("status", present(Value::String("UP".into()))),
        ];
        for property in &misfits {
            let got = check(property);
            assert!(matches!(got, Err(PropertyError::Misfit(_))), "{property:?}");
        }
        let structural = [
            observe("speed", PropertyValue::Unknown),
            PropertyObservation {
                facet: Facet::ReportedConfig,
                ..observe("mtu", present(Value::Uint(1)))
            },
        ];
        for property in &structural {
            let got = check(property);
            assert!(
                matches!(got, Err(PropertyError::Structural(_))),
                "{property:?}"
            );
        }
        assert!(registry.resource_type("test.net/Nope").is_err());
        assert!(registry.check_schema_version("test.net/Port", "2").is_err());
        Ok(())
    }

    #[test]
    fn a_refusal_never_repeats_the_observed_value() -> Result<(), RegistryError> {
        let registry = build(&manifest())?;
        let port = registry.resource_type("test.net/Port")?;
        for (name, value, text) in [
            ("status", Value::Enum("hunter2".into()), "hunter2"),
            ("index", Value::Uint(70_707), "70707"),
        ] {
            let secret = observe(name, PropertyValue::Present(value));
            let message = check_property("test.net/Port", &port.properties, &secret)
                .err()
                .map(|e| e.to_string())
                .unwrap_or_default();
            assert!(message.contains("test.net/Port") && message.contains(name));
            assert!(!message.contains(text), "{message}");
        }
        Ok(())
    }
}
