# Architecture decision records

An architecture decision record (ADR) states one decision, why it was taken and
what it costs. Records are short and are not edited after acceptance except to
change their status; a reversed decision gets a new record that supersedes the
old one.

No ADRs existed before this directory. Earlier decisions are described in
[the architecture document](../architecture.md) and the
[Symfony migration notes](../symfony-migration.md) and are not back-filled here.
Numbering starts at 0001.

## Format

Each record has these sections, in this order.

- Status: proposed, accepted, deprecated or superseded by NNNN.
- Context: the forces and constraints that make a decision necessary.
- Decision: what was decided, in the active voice.
- Consequences: what becomes easier, what becomes harder, what is left open.
- Alternatives: options considered and why they were not chosen.

Files are named `NNNN-short-title.md`. Add a row to the index when adding a record.

## Index

| Record | Title | Status |
| --- | --- | --- |
| [0001](0001-model-driven-monitoring.md) | Model-driven monitoring as a core capability | Proposed |
| [0002](0002-monitoring-packs-and-legacy-templates.md) | Monitoring packs and legacy templates coexist | Proposed |
| [0003](0003-standalone-protocol-libraries.md) | Standalone protocol libraries | Superseded by 0018 |
| [0004](0004-common-telemetry-contracts.md) | Common telemetry contracts | Proposed |
| [0005](0005-php-control-plane-independent-collectors.md) | PHP control plane and independent collectors | Superseded by 0018 |
| [0006](0006-yang-processing-strategy.md) | YANG processing strategy | Proposed |
| [0007](0007-raw-samples-and-rrd-sink-semantics.md) | Raw samples and RRD sink semantics | Proposed |
| [0008](0008-data-source-ownership-and-bindings.md) | Data-source ownership and bindings | Proposed |
| [0009](0009-durable-binding-and-ownership-store.md) | Durable binding and ownership store | Proposed |
| [0010](0010-symfony-security-authentication.md) | Symfony Security for login and logout | Superseded by 0015 |
| [0011](0011-native-alert-evaluation.md) | Native alert evaluation | Proposed |
| [0012](0012-alert-history-retention.md) | Opt-in alert history retention | Proposed |
| [0013](0013-boost-run-owned-archives.md) | Boost runs own their archive tables | Accepted |
| [0014](0014-security-architecture-guardrails.md) | Security architecture guardrails | Proposed |
| [0015](0015-replace-legacy-authentication-with-symfony-security.md) | Replace legacy authentication with Symfony Security | Accepted |
| [0016](0016-read-only-rest-api-and-mcp-server.md) | Read-only REST API and MCP server | Accepted |
| [0017](0017-kadupul-graph-platform-contract.md) | Kadupul Graph is the platform contract | Accepted |
| [0018](0018-rust-graph-daemon-and-symfony-application.md) | A Rust graph daemon beside the Symfony application | Accepted |
| [0019](0019-graph-rpc-transport.md) | gRPC on Unix sockets, with gRPC-Web for PHP | Accepted |
| [0020](0020-sqlite-graph-store.md) | SQLite is the graph store | Accepted |
| [0021](0021-graph-identity-aliases-and-time.md) | Opaque identity, time-bounded aliases and two time dimensions | Accepted |
| [0022](0022-graph-scopes-and-access-enforcement.md) | One administrative hierarchy, enforced inside the daemon | Accepted |

Records 0001 to 0009 support [model-driven monitoring](../model-driven-monitoring.md).
Records from 0017 support [Kadupul Graph](../graph/contracts.md).
