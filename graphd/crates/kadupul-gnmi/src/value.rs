// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Decoding `TypedValue` into property values.
//!
//! A value that fits the leaf takes the leaf's type; any other that has a
//! representation is forwarded in the type the target sent, and the engine
//! judges it. One that cannot be decoded at all is `Unmodeled`. Integers stay
//! integers: nothing here reads a number as a float unless the target sent
//! one.

use kadupul_gnmi_proto::gnmi::TypedValue;
use kadupul_gnmi_proto::gnmi::typed_value::Value as Wire;
use kadupul_graph_core::observation::PropertyValue;
use kadupul_graph_core::value::Value;
use serde_json::Value as Json;

use crate::path::Leaf;

fn observed(value: Option<Value>) -> PropertyValue {
    value.map_or(PropertyValue::Unmodeled, PropertyValue::Present)
}

/// The document of a JSON or JSON_IETF value.
pub(crate) fn document(value: &TypedValue) -> Option<Json> {
    match value.value.as_ref()? {
        Wire::JsonVal(bytes) | Wire::JsonIetfVal(bytes) => serde_json::from_slice(bytes).ok(),
        _ => None,
    }
}

/// The value of a leaf sent as a `TypedValue`.
#[allow(deprecated)] // float_val and decimal_val are still sent by targets.
pub(crate) fn leaf_value(leaf: Leaf, value: &TypedValue) -> PropertyValue {
    let json = |json: Json| from_json(leaf, &json);
    match value.value.as_ref() {
        Some(Wire::StringVal(s) | Wire::AsciiVal(s)) => json(Json::from(s.as_str())),
        Some(Wire::IntVal(i)) => json(Json::from(*i)),
        Some(Wire::UintVal(u)) => json(Json::from(*u)),
        Some(Wire::BoolVal(b)) => json(Json::from(*b)),
        Some(Wire::JsonVal(_) | Wire::JsonIetfVal(_)) => {
            document(value).map_or(PropertyValue::Unmodeled, json)
        }
        _ => observed(as_sent_scalar(value)),
    }
}

/// The types no supported leaf has, and arrays of them.
#[allow(deprecated)]
fn as_sent_scalar(value: &TypedValue) -> Option<Value> {
    Some(match value.value.as_ref()? {
        Wire::StringVal(s) | Wire::AsciiVal(s) => Value::String(s.clone()),
        Wire::IntVal(i) => Value::Int(*i),
        Wire::UintVal(u) => Value::Uint(*u),
        Wire::BoolVal(b) => Value::Bool(*b),
        Wire::FloatVal(f) => Value::Double(f64::from(*f)),
        Wire::DoubleVal(d) => Value::Double(*d),
        Wire::DecimalVal(d) => Value::Decimal(decimal_text(d.digits, d.precision)?),
        // Scalar arrays cannot nest by the specification.
        Wire::LeaflistVal(list) => Value::List(
            list.element
                .iter()
                .map(|e| match e.value {
                    Some(Wire::LeaflistVal(_)) => None,
                    _ => as_sent_scalar(e),
                })
                .collect::<Option<_>>()?,
        ),
        Wire::BytesVal(b) => Value::Bytes(b.clone()),
        _ => return None,
    })
}

fn decimal_text(digits: i64, precision: u32) -> Option<String> {
    // decimal64 has at most 18 fraction digits.
    let precision = usize::try_from(precision).ok().filter(|p| *p <= 18)?;
    if precision == 0 {
        return Some(digits.to_string());
    }
    let sign = if digits < 0 { "-" } else { "" };
    let text = format!("{:0>width$}", digits.unsigned_abs(), width = precision + 1);
    let (whole, fraction) = text.split_at(text.len() - precision);
    Some(format!("{sign}{whole}.{fraction}"))
}

/// The value of a leaf found in JSON.
pub(crate) fn from_json(leaf: Leaf, json: &Json) -> PropertyValue {
    observed(match (leaf, json) {
        (Leaf::Name | Leaf::Description, Json::String(s)) => Some(Value::String(s.clone())),
        (
            Leaf::Type | Leaf::AdminStatus | Leaf::OperStatus | Leaf::LoopbackMode,
            Json::String(s),
        ) => Some(Value::Enum(s.clone())),
        // openconfig-interfaces before 3.0.1 made loopback-mode a boolean.
        // The revision statement that changed it reads, in full, "change
        // loopback-mode to align with available modes" (revision 2022-10-25).
        // It defines no mapping, so a boolean is forwarded as one.
        //
        // RFC 7951 sends 64-bit integers as strings.
        (Leaf::LastChange, Json::String(s)) if s.bytes().all(|b| b.is_ascii_digit()) => Some(
            s.parse()
                .map_or_else(|_| Value::String(s.clone()), Value::Uint),
        ),
        // A number stays a number whatever its size: the engine holds each
        // property's registered type and maximum.
        _ => as_sent(json),
    })
}

fn as_sent(json: &Json) -> Option<Value> {
    Some(match json {
        Json::Bool(b) => Value::Bool(*b),
        Json::Number(n) => n
            .as_u64()
            .map(Value::Uint)
            .or_else(|| n.as_i64().map(Value::Int))
            .or_else(|| n.as_f64().map(Value::Double))?,
        Json::String(s) => Value::String(s.clone()),
        Json::Array(items) => Value::List(items.iter().map(as_sent).collect::<Option<_>>()?),
        Json::Null | Json::Object(_) => return None,
    })
}
