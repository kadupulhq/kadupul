# 0017. Kadupul Graph is the platform contract

## Status

Accepted on 2026-12-31. Main only. Builds on
[0001](0001-model-driven-monitoring.md) and [0004](0004-common-telemetry-contracts.md).

## Context

Each module identifies things its own way. Inventory has `host.id`, interfaces
exist only as data-query cache rows keyed by an SNMP index, AssetManagement
keeps its own register and dependency edges in JSON, Monitoring keys bindings
by device id and interface name, and alert rules point at a data source.
Nothing records topology, and no module can ask another "what is this, what is
it connected to and what was it last week" without reading that module's
tables. The model-driven modules from 0001 are wired but have no production
caller, so there is nothing in use to preserve.

Kadupul is pre-release. It has no installed base whose schema or URLs must
survive.

## Decision

One logical graph, Kadupul Graph, is how every part of Kadupul and every
external application identifies and navigates resources. Its contract is
[docs/graph/contracts.md](../graph/contracts.md) and the protobuf package
`kadupul.graph.v1`.

- A resource has an opaque identifier assigned once. Hostnames, addresses,
  indexes, YANG keys and paths are aliases or labels with a validity interval.
- Facts carry effective time and recording time.
- A provider registers what a type means. A connector instance reports
  observations. The engine alone decides identity and records facts.
- OpenConfig is the authority for the meaning of network concepts however they
  are discovered. Non-network resources register their own namespaces.
- Modules integrate with the graph or are consolidated into it, phase by
  phase, as [docs/graph/baseline.md](../graph/baseline.md) lists. A module's
  private identity registry or dependency graph is removed once the graph
  replacement is verified.

## Consequences

- A new application needs only the published contract.
- Identity survives renames, reindexing and hardware replacement, which the
  legacy keys do not.
- Every module that identifies a device or interface changes, over several
  phases. Until a module is migrated it keeps its own key and the matrix says
  so.
- The graph becomes a dependency of monitoring. Its failure behaviour is part
  of each integration: a graph outage must not lose samples or create a second
  writer.

## Alternatives

- Extend AssetManagement into the shared register. Rejected: it stores records
  and edges as JSON in the application database with pilot limits of 500
  assets and 2,000 edges, has no time model and no connector boundary.
- Keep per-module keys and add a mapping table. Rejected: it preserves the
  ambiguity, and the mapping has no owner.
- Adopt an external graph database or CMDB as the system of record. Rejected
  for this release: it adds a service to every installation and does not
  supply the identity, temporal or permission rules, which are the hard part.
