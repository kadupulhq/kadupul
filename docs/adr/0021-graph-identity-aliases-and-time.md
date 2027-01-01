# 0021. Opaque identity, time-bounded aliases and two time dimensions

## Status

Accepted on 2026-12-31. Main only. Phase 1 implements assignment, aliases and
storage of both times; phase 2 implements reconciliation, corrections and
history reads.

## Context

Legacy identity is a hostname or address for a device and an SNMP index or
interface name for an interface. Indexes are reused after a reindex, names are
edited, line cards are replaced, and two sources describe one interface with
different keys. History attached to such a key follows whatever holds the key
next. Operators also need to separate "what was true then" from "what did we
believe then", for example when a late correction arrives after an incident
review.

## Decision

- The daemon assigns every resource, relationship, scope, source and
  observation an opaque identifier: a three-character prefix and a UUID
  version 7 in lowercase Crockford base32. Nothing is derived from a source
  key, and clients do not parse it.
- A source key is an alias: provider, authority, scope, resource type, kind,
  value and incarnation, valid for an interval. It resolves to at most one
  resource at one effective time. A reused value with another incarnation, or
  after the earlier alias ended, may name another resource and inherits no
  history.
- A reference from one resource to another is a relationship. A statement that
  two observations are the same resource is an identity decision with its own
  evidence. They are stored differently and never confused.
- Every fact version has an effective interval, from the source's time, and a
  recording interval, from the commit. A correction adds a version. Reads
  select both times.
- Identity decisions the engine cannot make safely stay visible as contested.
  Nothing is merged across administrative scopes automatically.

## Consequences

- History follows the thing, not the key.
- Every lookup by a source key is a time-qualified alias resolution, which
  costs an index and a rule per provider.
- Storage grows with change rate, not only with inventory size. Retention by
  data class bounds it (phase 2 and phase 5).
- UUID version 7 exposes creation time to anyone who decodes an identifier.
  That is accepted: creation time is already visible in a resource's history
  to anyone who may read it, and ordered identifiers keep indexes compact.

## Alternatives

- Natural keys with a rename table. Rejected: index reuse and replacement make
  the key ambiguous exactly when history matters.
- Content-derived identifiers. Rejected: any change to the hashed content
  changes identity.
- One time dimension. Rejected: it cannot answer both historical questions
  after a late correction.
