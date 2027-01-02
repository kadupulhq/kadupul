# 0018. A Rust graph daemon beside the Symfony application

## Status

Accepted on 2026-12-31. Main only. Supersedes
[0003](0003-standalone-protocol-libraries.md) and
[0005](0005-php-control-plane-independent-collectors.md).

## Context

0005 kept everything in PHP, described collectors only as a JSON plan contract
and deferred Rust until a requirement appeared. 0003 planned protocol clients
as standalone PHP packages, none of which exists. The graph needs long-lived
gNMI subscriptions, exact 64-bit arithmetic, bounded traversal over millions
of edges and a store that survives a crash in the middle of a commit. None of
those fits a PHP request lifecycle.

## Decision

Kadupul runs two first-party components.

- `kadupul-graphd`, one Rust binary built from a workspace in `graphd/`. It
  owns collection adapters, observation validation, identity reconciliation,
  durable graph changes, indexing, traversal, history and change delivery. It
  alone opens the graph store.
- The Symfony application. It owns accounts and permission policy, the public
  API, MCP tools, the web interface, monitoring intent and administrative
  commands. It never opens the graph store, and the daemon never reads the
  application database.

Each fact has one writer, listed in the contract's authority table. The two
components meet only at the RPC boundary of [0019](0019-graph-rpc-transport.md).
The daemon enforces the caller's authorized scope inside execution; PHP
decides what that scope is.

Protocol clients are Rust crates in the workspace, used by connectors inside
the daemon. A connector depends on `kadupul-graph-core` and on nothing else in
the engine, and is registered with the daemon by connector kind. The process
is split further only for a measured operational reason.

The workspace forbids `unsafe`, pins its toolchain in
`graphd/rust-toolchain.toml` and commits `Cargo.lock`. The protoc binary used
for code generation is pinned by the lockfile.

## Consequences

- Streaming collection, exact counters and bounded graph work have a runtime
  that suits them.
- Installations run and supervise a second process and build or install a
  second artifact. Packaging, service units and the runbook are phase 5 work.
- Contributors need Rust for graph work. PHP-only changes do not.
- The JSON collection plan of 0005 stays a contract for monitoring intent; its
  consumer is now a connector in the daemon (phase 3).
- The PHP package names in 0003 are dropped. No code depended on them.

## Alternatives

- PHP workers for collection and the graph in the application database.
  Rejected: long-lived subscriptions and large traversals in PHP workers need
  their own supervision and memory discipline, and the database would have two
  writers for graph facts.
- Several Rust services (collector, graph, query). Rejected until a
  measurement asks for it: one process is simpler to deploy and recover.
- PHP FFI into a Rust library. Rejected: many hardened PHP builds disable FFI,
  and it ties request lifetime to store lifetime.
