# 0019. gRPC on Unix sockets, with gRPC-Web for PHP

## Status

Accepted on 2026-12-31. Main only.

## Context

The application and the daemon need a typed, versioned boundary with
deadlines, cancellation, message limits and a defined error mapping. The
obvious choice is gRPC over a Unix socket. PHP's gRPC client is a C extension
that the pinned development runtime and the release images do not ship;
requiring it would add a native build to every installation.

## Decision

The contract is Protobuf, package `kadupul.graph.v1`, in `graphd/proto`.

The daemon serves gRPC with tonic on two Unix sockets and has no TCP listener.
`graphd.sock` serves reads and the registry for the web tier.
`graphd-admin.sock` also serves administrative commands and is reachable only
by console commands. Both are mode `0660`, and the daemon checks the peer's
user id against a configured list.

The same sockets accept gRPC-Web over HTTP/1.1. The PHP client speaks binary
gRPC-Web with `ext-curl`, which every supported runtime already has, and uses
the generated `google/protobuf` message classes. Native gRPC clients, such as
Rust tools and tests, use the same sockets unchanged.

- Deadline: the `grpc-timeout` header, bounded by the daemon's maximum. The
  PHP client also enforces it locally.
- Cancellation: closing the connection; the daemon drops the work.
- Limits: 4 MiB per message by default in each direction; page size capped.
- Errors: gRPC status codes, mapped to the `/v1` error envelope in one table
  in the PHP adapter.
- Compatibility: shared golden fixtures decoded by both languages, a drift
  check that regenerates the PHP classes (`cargo run -p xtask -- gen-php
  --check`), and acceptance tests that run the real client against the real
  daemon.

Reads that follow changes use paged unary calls with a cursor, not a stream
held open by a PHP request.

## Consequences

- No PHP extension is added. The PHP side carries a small framing codec that
  has to be tested against the real daemon.
- A web-tier process cannot reach administrative commands even if it is
  compromised, provided it runs as a different user from the daemon and that
  user is absent from `admin_uids`. Where the web tier and the daemon share a
  user, the socket gives no separation and the claim does not hold.
- Generated PHP classes are committed under `graphd/gen/php`, so a PHP-only
  checkout needs no Rust toolchain.
- gRPC-Web has no client streaming. Nothing in the contract needs it.

## Alternatives

- Native gRPC from PHP with `ext-grpc`. Rejected: a native extension on every
  installation, absent from the pinned runtime.
- JSON over HTTP on the socket. Rejected: untyped, and 64-bit integers need a
  second convention.
- A hand-rolled length-prefixed protocol. Rejected: it would reinvent
  deadlines, status codes and framing that gRPC-Web already defines and that
  tonic already implements.
- The Connect protocol. Comparable for unary calls; not chosen because tonic
  serves gRPC-Web without another dependency.
