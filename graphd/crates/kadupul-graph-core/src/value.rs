// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! Typed property values and the states a property can be in.

/// A typed property value.
///
/// `Uint` is an exact unsigned 64-bit integer. It is never converted through
/// a float or a signed integer on its way to storage or to a client.
#[derive(Debug, Clone, PartialEq)]
pub enum Value {
    String(String),
    Bool(bool),
    Int(i64),
    Uint(u64),
    Double(f64),
    /// Canonical decimal text, for YANG `decimal64` and other exact decimals.
    Decimal(String),
    Bytes(Vec<u8>),
    /// An enumeration name or a module-qualified identity.
    Enum(String),
    /// Nanoseconds since the Unix epoch.
    Time(i64),
    List(Vec<Value>),
}

/// Which kind of statement a property makes. Stored separately, never merged.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, PartialOrd, Ord)]
pub enum Facet {
    DesiredConfig,
    ReportedConfig,
    ObservedState,
    Derived,
}

/// Why a property has, or does not have, a value. The variants are distinct
/// and are never collapsed into "absent" or into zero.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash)]
pub enum PropertyState {
    Present,
    Unknown,
    Stale,
    Unsupported,
    Deleted,
}

/// Lifecycle of a resource or relationship.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash)]
pub enum Lifecycle {
    Active,
    /// The owning source explicitly deleted it.
    Deleted,
    /// Missing from a complete authoritative scan of its scope and type.
    Retired,
    /// Evidence conflicts and an operator decision is pending.
    Contested,
}
