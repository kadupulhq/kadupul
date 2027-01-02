// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Values, facets and states as the store and the wire represent them.
//!
//! A value is stored as its encoded contract message. The contract never
//! renumbers a field, so a stored value stays readable, and an unsigned
//! 64-bit integer stays one from the connector to the client.

use kadupul_graph_core::observation::PropertyValue;
use kadupul_graph_core::value::{Facet, Value};
use kadupul_graph_proto::v1;
use prost::Message;

use crate::error::{Fault, Result, StoreError};

#[must_use]
pub fn value_to_proto(value: &Value) -> v1::Value {
    use v1::value::Kind;
    let kind = match value {
        Value::String(v) => Kind::StringValue(v.clone()),
        Value::Bool(v) => Kind::BoolValue(*v),
        Value::Int(v) => Kind::IntValue(*v),
        Value::Uint(v) => Kind::UintValue(*v),
        Value::Double(v) => Kind::DoubleValue(*v),
        Value::Decimal(v) => Kind::DecimalValue(v.clone()),
        Value::Bytes(v) => Kind::BytesValue(v.clone()),
        Value::Enum(v) => Kind::EnumValue(v.clone()),
        Value::Time(v) => Kind::TimeValue(*v),
        Value::List(v) => Kind::ListValue(v1::ValueList {
            values: v.iter().map(value_to_proto).collect(),
        }),
    };
    v1::Value { kind: Some(kind) }
}

pub(crate) fn facet_number(facet: Facet) -> i32 {
    let facet = match facet {
        Facet::DesiredConfig => v1::Facet::DesiredConfig,
        Facet::ReportedConfig => v1::Facet::ReportedConfig,
        Facet::ObservedState => v1::Facet::ObservedState,
        Facet::Derived => v1::Facet::Derived,
    };
    facet as i32
}

/// The state number and encoded value a property observation stores.
pub(crate) fn encode_property(value: &PropertyValue) -> (i32, Option<Vec<u8>>) {
    let (state, value) = match value {
        PropertyValue::Present(value) => (
            v1::PropertyState::Present,
            Some(value_to_proto(value).encode_to_vec()),
        ),
        PropertyValue::Unknown => (v1::PropertyState::Unknown, None),
        PropertyValue::Unsupported => (v1::PropertyState::Unsupported, None),
        PropertyValue::Deleted => (v1::PropertyState::Deleted, None),
        PropertyValue::Unmodeled => (v1::PropertyState::Unmodeled, None),
    };
    (state as i32, value)
}

pub(crate) fn decode<M: Message + Default>(bytes: &[u8]) -> Result<M> {
    M::decode(bytes).map_err(|_| StoreError::Storage {
        code: "a stored message is damaged".into(),
        fault: Some(Fault::Damaged),
    })
}
