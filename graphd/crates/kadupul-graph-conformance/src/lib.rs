// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Renders decoded contract messages as canonical proto3 JSON, field by field
//! through the typed structs, so they can be compared with the hand-written
//! fixtures. Every struct is destructured in full: a field added to the
//! contract stops this crate compiling until the fixtures cover it.

use std::path::PathBuf;

use base64::Engine as _;
use base64::engine::general_purpose::STANDARD;
use kadupul_graph_proto::v1::{
    AccessContext, Alias, Effect, Facet, Lifecycle, ListResourcesResponse, Property, PropertyState,
    Provenance, ReadMetadata, ReadWarning, Resource, ScopeGrant, Value, ValueList, read_warning,
    value::Kind,
};
use serde_json::{Map, Value as Json, json};

/// The directory of the shared fixtures.
#[must_use]
pub fn golden_dir() -> PathBuf {
    PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("../../fixtures/golden")
}

/// Fixture name and protobuf message name.
///
/// # Errors
///
/// Returns an error when the manifest cannot be read or parsed.
pub fn manifest() -> Result<Vec<(String, String)>, Box<dyn std::error::Error>> {
    let text = std::fs::read_to_string(golden_dir().join("manifest.json"))?;
    let map: Map<String, Json> = serde_json::from_str(&text)?;
    map.into_iter()
        .map(|(name, message)| {
            let message = message.as_str().ok_or("message name is not a string")?;
            Ok((name, message.to_owned()))
        })
        .collect()
}

/// An object that leaves out proto3 default values.
#[derive(Default)]
struct Object(Map<String, Json>);

impl Object {
    fn text(mut self, name: &str, value: &str) -> Self {
        if !value.is_empty() {
            self.0.insert(name.into(), json!(value));
        }
        self
    }

    /// 64-bit integers are decimal strings.
    fn wide(mut self, name: &str, value: impl Into<i128>) -> Self {
        let value: i128 = value.into();
        if value != 0 {
            self.0.insert(name.into(), json!(value.to_string()));
        }
        self
    }

    fn put(mut self, name: &str, value: Option<Json>) -> Self {
        if let Some(value) = value {
            self.0.insert(name.into(), value);
        }
        self
    }

    fn list(self, name: &str, items: Vec<Json>) -> Self {
        let value = (!items.is_empty()).then_some(Json::Array(items));
        self.put(name, value)
    }

    fn done(self) -> Json {
        Json::Object(self.0)
    }
}

fn enumeration(number: i32, name: Option<&'static str>) -> Option<Json> {
    match (number, name) {
        (0, _) => None,
        (_, Some(name)) => Some(json!(name)),
        (number, None) => Some(json!(number)),
    }
}

#[must_use]
pub fn value(message: &Value) -> Json {
    let Value { kind } = message;
    let (name, inner) = match kind {
        None => return json!({}),
        Some(Kind::StringValue(v)) => ("stringValue", json!(v)),
        Some(Kind::BoolValue(v)) => ("boolValue", json!(v)),
        Some(Kind::IntValue(v)) => ("intValue", json!(v.to_string())),
        Some(Kind::UintValue(v)) => ("uintValue", json!(v.to_string())),
        Some(Kind::DoubleValue(v)) => ("doubleValue", json!(v)),
        Some(Kind::DecimalValue(v)) => ("decimalValue", json!(v)),
        Some(Kind::BytesValue(v)) => ("bytesValue", json!(STANDARD.encode(v))),
        Some(Kind::EnumValue(v)) => ("enumValue", json!(v)),
        Some(Kind::TimeValue(v)) => ("timeValue", json!(v.to_string())),
        Some(Kind::ListValue(v)) => ("listValue", value_list(v)),
    };
    Object::default().put(name, Some(inner)).done()
}

#[must_use]
pub fn value_list(message: &ValueList) -> Json {
    let ValueList { values } = message;
    Object::default()
        .list("values", values.iter().map(value).collect())
        .done()
}

fn provenance(message: &Provenance) -> Json {
    let Provenance {
        source_id,
        observation_id,
        schema_path,
        source_time_ns,
    } = message;
    Object::default()
        .text("sourceId", source_id)
        .text("observationId", observation_id)
        .text("schemaPath", schema_path)
        .wide("sourceTimeNs", *source_time_ns)
        .done()
}

fn property(message: &Property) -> Json {
    let Property {
        name,
        facet,
        state,
        value: inner,
        provenance: origin,
        effective_from_ns,
        recorded_at_ns,
    } = message;
    Object::default()
        .text("name", name)
        .put(
            "facet",
            enumeration(
                *facet,
                Facet::try_from(*facet).ok().map(|f| f.as_str_name()),
            ),
        )
        .put(
            "state",
            enumeration(
                *state,
                PropertyState::try_from(*state)
                    .ok()
                    .map(|s| s.as_str_name()),
            ),
        )
        .put("value", inner.as_ref().map(value))
        .put("provenance", origin.as_ref().map(provenance))
        .wide("effectiveFromNs", *effective_from_ns)
        .wide("recordedAtNs", *recorded_at_ns)
        .done()
}

fn alias(message: &Alias) -> Json {
    let Alias {
        provider,
        authority,
        scope_id,
        resource_type,
        kind,
        value,
        incarnation,
        valid_from_ns,
        valid_to_ns,
        recorded_at_ns,
        resource_id,
    } = message;
    Object::default()
        .text("provider", provider)
        .text("authority", authority)
        .text("scopeId", scope_id)
        .text("resourceType", resource_type)
        .text("kind", kind)
        .text("value", value)
        .text("incarnation", incarnation)
        .wide("validFromNs", *valid_from_ns)
        .wide("validToNs", *valid_to_ns)
        .wide("recordedAtNs", *recorded_at_ns)
        .text("resourceId", resource_id)
        .done()
}

#[must_use]
pub fn resource(message: &Resource) -> Json {
    let Resource {
        id,
        r#type,
        schema_version,
        scope_id,
        lifecycle,
        revision,
        parent_id,
        name,
        properties,
        aliases,
        effective_from_ns,
        recorded_at_ns,
        path,
    } = message;
    Object::default()
        .text("id", id)
        .text("type", r#type)
        .text("schemaVersion", schema_version)
        .text("scopeId", scope_id)
        .put(
            "lifecycle",
            enumeration(
                *lifecycle,
                Lifecycle::try_from(*lifecycle)
                    .ok()
                    .map(|l| l.as_str_name()),
            ),
        )
        .wide("revision", *revision)
        .text("parentId", parent_id)
        .text("name", name)
        .list("properties", properties.iter().map(property).collect())
        .list("aliases", aliases.iter().map(alias).collect())
        .wide("effectiveFromNs", *effective_from_ns)
        .wide("recordedAtNs", *recorded_at_ns)
        .text("path", path)
        .done()
}

fn grant(message: &ScopeGrant) -> Json {
    let ScopeGrant {
        scope_id,
        effect,
        inherit,
    } = message;
    Object::default()
        .text("scopeId", scope_id)
        .put(
            "effect",
            enumeration(
                *effect,
                Effect::try_from(*effect).ok().map(|e| e.as_str_name()),
            ),
        )
        .put("inherit", inherit.then(|| json!(true)))
        .done()
}

#[must_use]
pub fn access_context(message: &AccessContext) -> Json {
    let AccessContext {
        principal,
        grants,
        request_id,
        policy_version,
    } = message;
    Object::default()
        .text("principal", principal)
        .list("grants", grants.iter().map(grant).collect())
        .text("requestId", request_id)
        .wide("policyVersion", *policy_version)
        .done()
}

fn warning(message: &ReadWarning) -> Json {
    let ReadWarning {
        code,
        message: text,
    } = message;
    Object::default()
        .put(
            "code",
            enumeration(
                *code,
                read_warning::Code::try_from(*code)
                    .ok()
                    .map(|c| c.as_str_name()),
            ),
        )
        .text("message", text)
        .done()
}

fn metadata(message: &ReadMetadata) -> Json {
    let ReadMetadata {
        position,
        effective_time_ns,
        known_at_ns,
        warnings,
    } = message;
    Object::default()
        .wide("position", *position)
        .wide("effectiveTimeNs", *effective_time_ns)
        .wide("knownAtNs", *known_at_ns)
        .list("warnings", warnings.iter().map(warning).collect())
        .done()
}

#[must_use]
pub fn list_resources_response(message: &ListResourcesResponse) -> Json {
    let ListResourcesResponse {
        resources,
        next_page_token,
        metadata: read,
    } = message;
    Object::default()
        .list("resources", resources.iter().map(resource).collect())
        .text("nextPageToken", next_page_token)
        .put("metadata", read.as_ref().map(metadata))
        .done()
}
