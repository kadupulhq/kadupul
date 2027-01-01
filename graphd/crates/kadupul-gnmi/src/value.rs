// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Decoding `TypedValue` and typing the supported leaves.
//!
//! Scalars and JSON_IETF are brought to one JSON representation so that both
//! are typed by the same rules. Integers stay integers: `serde_json` holds
//! every `u64` exactly, and nothing here reads a number as a float unless the
//! target sent a float.

use kadupul_gnmi_proto::gnmi::TypedValue;
use kadupul_gnmi_proto::gnmi::typed_value::Value as Wire;
use kadupul_graph_core::value::Value;
use serde_json::Value as Json;

use crate::path::Leaf;

/// Scalar arrays cannot nest by the specification.
#[allow(deprecated)] // float_val and decimal_val are still sent by targets.
pub(crate) fn decode(value: &TypedValue) -> Option<Json> {
    match value.value.as_ref()? {
        Wire::StringVal(s) | Wire::AsciiVal(s) => Some(Json::from(s.as_str())),
        Wire::IntVal(i) => Some(Json::from(*i)),
        Wire::UintVal(u) => Some(Json::from(*u)),
        Wire::BoolVal(b) => Some(Json::from(*b)),
        Wire::FloatVal(f) => serde_json::Number::from_f64(f64::from(*f)).map(Json::Number),
        Wire::DoubleVal(d) => serde_json::Number::from_f64(*d).map(Json::Number),
        Wire::DecimalVal(d) => Some(Json::from(decimal_text(d.digits, d.precision)?)),
        Wire::LeaflistVal(list) => list
            .element
            .iter()
            .map(|e| match e.value {
                Some(Wire::LeaflistVal(_)) => None,
                _ => decode(e),
            })
            .collect::<Option<Vec<_>>>()
            .map(Json::Array),
        Wire::JsonVal(bytes) | Wire::JsonIetfVal(bytes) => serde_json::from_slice(bytes).ok(),
        Wire::BytesVal(_) | Wire::AnyVal(_) | Wire::ProtoBytes(_) => None,
    }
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

/// RFC 7951 sends 64-bit integers as strings.
fn uint(json: &Json) -> Option<u64> {
    match json {
        Json::Number(n) => n.as_u64(),
        Json::String(s) if s.bytes().all(|b| b.is_ascii_digit()) => s.parse().ok(),
        _ => None,
    }
}

/// An unsigned integer no larger than the model's type allows.
fn bounded(json: &Json, max: u64) -> Option<Value> {
    uint(json).filter(|v| *v <= max).map(Value::Uint)
}

/// `None` when the value does not have the leaf's type.
pub(crate) fn type_leaf(leaf: Leaf, json: &Json) -> Option<Value> {
    let text = || json.as_str().map(str::to_owned);
    match leaf {
        Leaf::Name | Leaf::Description => text().map(Value::String),
        Leaf::Type | Leaf::AdminStatus | Leaf::OperStatus | Leaf::LoopbackMode => match json {
            // Older model releases define loopback-mode as a boolean.
            Json::Bool(b) if leaf == Leaf::LoopbackMode => Some(Value::Bool(*b)),
            _ => text().map(Value::Enum),
        },
        Leaf::Mtu => bounded(json, u64::from(u16::MAX)),
        Leaf::Ifindex => bounded(json, u64::from(u32::MAX)),
        Leaf::LastChange => bounded(json, u64::MAX),
        Leaf::Enabled => json.as_bool().map(Value::Bool),
    }
}
