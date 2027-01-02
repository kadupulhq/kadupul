// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! The connector-to-engine contract.
//!
//! A connector reports observations: what one source said, keyed by the
//! source's own identifiers. It never sees or assigns a Kadupul identifier,
//! never decides that two observations are the same resource, and never
//! writes a fact. The engine resolves aliases, assigns identifiers, records
//! facts and commits the batch atomically with the connector's checkpoint.
//!
//! Rules a connector follows:
//!
//! - Report only what the source said. A property the source did not return
//!   is omitted; it is not reported as zero, empty or `Unknown` unless the
//!   source was asked for it and did not answer.
//! - Report a deletion only when the source explicitly deleted the thing. A
//!   dropped connection, a timeout, a permission error, throttling or a
//!   partial page is not a deletion and produces no observation.
//! - Mark a scan `SnapshotComplete` only after the source confirmed the end
//!   of a full enumeration of the stated resource types. The engine retires
//!   nothing on any other marker.
//! - Give every batch an idempotency key that is the same when the same
//!   source data is sent again. The engine applies a repeated key once.

use crate::value::{Facet, Value};

/// A source-native identifier, before the engine has resolved it.
#[derive(Debug, Clone, PartialEq, Eq, Hash)]
pub struct AliasKey {
    /// Provider namespace that defines the identifier, for example
    /// `openconfig`.
    pub provider: String,
    pub authority: Authority,
    /// `<provider namespace>/<TypeName>` of the resource it names.
    pub resource_type: String,
    /// What sort of identifier, as the provider registers it: `yang-key`,
    /// `ifIndex`, `target` and so on.
    pub kind: String,
    pub value: String,
    /// Distinguishes reuse of a value: a boot epoch, a serial number, a
    /// provider generation. Empty when the source offers none.
    pub incarnation: String,
}

/// Who assigned an identifier, and therefore where it is unique.
#[derive(Debug, Clone, PartialEq, Eq, Hash)]
pub enum Authority {
    /// Unique within the reporting source.
    Source,
    /// Unique within another resource, named by its own alias: an interface
    /// name is unique within one network node.
    Resource(Box<AliasKey>),
}

/// What the source said about one property.
#[derive(Debug, Clone, PartialEq)]
pub enum PropertyValue {
    Present(Value),
    /// The source was asked and did not answer for this property.
    Unknown,
    /// The source states that it does not implement this property.
    Unsupported,
    /// The source explicitly deleted the value.
    Deleted,
    /// The source reported a value for this property and the connector
    /// could not decode it. The engine records the property as `UNMODELED`
    /// without a value, counts it, and applies the rest of the batch.
    Unmodeled,
}

#[derive(Debug, Clone, PartialEq)]
pub struct PropertyObservation {
    /// The name the registered schema gives the property.
    pub name: String,
    pub facet: Facet,
    pub value: PropertyValue,
    /// Schema path in the provider's model.
    pub schema_path: String,
    /// The timestamp the source attached to this value, in nanoseconds since
    /// the Unix epoch. Zero when the source attached none.
    pub source_time_ns: i64,
}

#[derive(Debug, Clone, PartialEq)]
pub enum ResourceChange {
    /// The resource exists and these properties were reported. Properties
    /// not listed are unchanged.
    Upsert {
        /// The label unique among siblings of one type.
        name: String,
        properties: Vec<PropertyObservation>,
    },
    /// The source explicitly deleted the resource.
    Delete,
}

#[derive(Debug, Clone, PartialEq)]
pub struct ResourceObservation {
    /// The identifier that names the resource for this source.
    pub key: AliasKey,
    /// Further identifiers the source reported for the same resource.
    pub other_aliases: Vec<AliasKey>,
    /// The provider schema version that interprets the properties.
    pub schema_version: String,
    /// The containing resource, when the type is contained by another.
    pub parent: Option<AliasKey>,
    /// When the statement became true according to the source, in
    /// nanoseconds since the Unix epoch. Zero when the source gave no time;
    /// the engine then uses the batch's receive time.
    pub observed_at_ns: i64,
    pub change: ResourceChange,
}

/// Names one relationship for a source. `discriminator` separates parallel
/// relationships of one type between the same two resources.
#[derive(Debug, Clone, PartialEq, Eq, Hash)]
pub struct RelationshipKey {
    /// `<provider namespace>/<name>`.
    pub relationship_type: String,
    pub source: AliasKey,
    pub target: AliasKey,
    pub discriminator: String,
}

#[derive(Debug, Clone, PartialEq)]
pub enum RelationshipChange {
    Upsert {
        properties: Vec<PropertyObservation>,
    },
    Delete,
}

#[derive(Debug, Clone, PartialEq)]
pub struct RelationshipObservation {
    pub key: RelationshipKey,
    pub schema_version: String,
    pub observed_at_ns: i64,
    pub change: RelationshipChange,
}

/// Where a batch sits in a source's synchronization.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum ScanMarker {
    /// An incremental change outside any full enumeration.
    Delta,
    /// Part of full enumeration `generation`; more follows.
    SnapshotPart { generation: u64 },
    /// The last part of full enumeration `generation`. The source confirmed
    /// that every resource of `resource_types` in its scope was reported.
    SnapshotComplete {
        generation: u64,
        resource_types: Vec<String>,
    },
}

/// One atomic unit of observations from one source.
#[derive(Debug, Clone, PartialEq)]
pub struct ObservationBatch {
    /// The source (connector instance) id, `kc_...`.
    pub source_id: String,
    /// Identifies one delivery: a batch sent again after a failure or a lost
    /// acknowledgement carries the same key and is applied once. A snapshot
    /// batch's key includes its generation, so a later enumeration of the
    /// same data is applied again; the engine writes no new version for an
    /// observation that changes nothing. The engine records the generation
    /// of the source's last complete snapshot; which resources each
    /// generation reported is recorded from phase 2, when retirement needs
    /// it.
    pub idempotency_key: String,
    /// When the connector received the data, in nanoseconds since the Unix
    /// epoch.
    pub received_at_ns: i64,
    pub scan: ScanMarker,
    /// Applied in order. A later observation of a resource in the same batch
    /// is applied after an earlier one.
    pub resources: Vec<ResourceObservation>,
    pub relationships: Vec<RelationshipObservation>,
    /// Opaque connector state stored in the same commit as the batch, and
    /// handed back when the connector resumes.
    pub checkpoint: Option<Vec<u8>>,
}

/// The result of applying a batch.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Applied {
    /// The durable change position after the batch. When `duplicate` is
    /// true, the position of the first application.
    pub position: u64,
    /// The idempotency key had already been applied; nothing changed.
    pub duplicate: bool,
    /// How many property values in the batch the registered schema could not
    /// represent. Each was recorded as `UNMODELED` without its value; the
    /// rest of the batch was applied.
    pub unmodeled: u64,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum SinkError {
    /// The batch is invalid and will never be accepted as sent: an
    /// unregistered type or property, an alias outside the source's scope, a
    /// name a sibling from another source holds. Retrying is pointless. A
    /// value that does not fit its registered property is not a reason to
    /// reject: the engine records that property as `UNMODELED` and applies
    /// the rest.
    ///
    /// `reason` names the rule, and the resource type and property when
    /// there is one. It never contains a value, a key, an address or a
    /// credential, so a connector may log it and report it.
    Rejected { reason: String },
    /// The engine could not commit now. Nothing was applied. Retry with the
    /// same idempotency key after a delay.
    Unavailable { reason: String },
    /// The engine is applying as fast as it can. Nothing was applied. Slow
    /// down and retry with the same idempotency key.
    Backpressure,
}

impl std::fmt::Display for SinkError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            Self::Rejected { reason } => write!(f, "batch rejected: {reason}"),
            Self::Unavailable { reason } => write!(f, "engine unavailable: {reason}"),
            Self::Backpressure => f.write_str("engine is applying backpressure"),
        }
    }
}

impl std::error::Error for SinkError {}

/// Where a connector delivers observations. `apply` returns only after the
/// batch is durable or has failed as a whole; a batch is never half applied.
///
/// The call blocks while the engine commits. An async connector calls it
/// from a blocking context.
pub trait ObservationSink: Send + Sync {
    fn apply(&self, batch: ObservationBatch) -> Result<Applied, SinkError>;

    /// The checkpoint stored with the source's last applied batch.
    fn checkpoint(&self, source_id: &str) -> Result<Option<Vec<u8>>, SinkError>;
}

/// What a connector knows about its own connection.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum SourcePhase {
    Connecting,
    /// Receiving a full enumeration; nothing is retired in this phase.
    Synchronizing,
    /// The end of the enumeration was seen; incremental changes follow.
    Live,
    /// Disconnected or failing. `error_class` is a short fixed word such as
    /// `tls`, `auth`, `unreachable`, `protocol` or `timeout`; it never
    /// contains an address, a credential or payload data.
    Degraded {
        error_class: String,
    },
}

/// One entry of a target's own statement of what it supports.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct AdvertisedModel {
    pub name: String,
    pub organization: String,
    pub version: String,
}

/// Where a connector reports its connection state. Reporting never fails the
/// connector; an implementation records what it can.
///
/// Every method returns at once. A connector calls them from async code, so
/// an implementation hands the write to its own thread and never waits for a
/// lock or a commit. When reports arrive faster than they can be written,
/// the latest state of a source replaces an unwritten older one.
pub trait SourceStatusSink: Send + Sync {
    fn report(&self, source_id: &str, phase: SourcePhase, at_ns: i64);

    /// Why the engine refused a batch from this source: the `reason` of
    /// `SinkError::Rejected`, unchanged. The refusal stays on the source's
    /// status until a complete snapshot is accepted without one.
    fn refused(&self, _source_id: &str, _reason: &str, _at_ns: i64) {}

    /// What the target advertised when this connection was established. It
    /// replaces the previous list. Advertised is not verified.
    fn advertised(&self, _source_id: &str, _models: Vec<AdvertisedModel>, _at_ns: i64) {}
}
