# 0022. One administrative hierarchy, enforced inside the daemon

## Status

Accepted on 2026-12-31. Main only. Extends
[0014](0014-security-architecture-guardrails.md) and
[0016](0016-read-only-rest-api-and-mcp-server.md); neither is weakened.

## Context

Access today is a set of realms plus per-account and per-group visibility of
devices, graphs and graph templates. There is no hierarchy to inherit from and
no way to say "this team sees this site". A graph adds ways to leak: a
traversal can pass through a hidden node, a count or a page token can reveal
that hidden things exist, and a historical read can outlive a revocation.
Filtering results in PHP after the daemon has computed them cannot prevent
those.

## Decision

- One administrative hierarchy of scopes governs inherited access and policy.
  Every resource is filed under exactly one scope. Location, network
  attachment and business ownership are relationships.
- The Symfony application owns who may read which scope. IdentityAccess stores
  grants for accounts and groups, each with an effect (allow or deny) and an
  inherit flag, behind a realm that gates graph reads at all.
- For every request the application derives an `AccessContext` from the
  authenticated caller and sends it with the read. It never sends a request
  without one.
- The daemon applies the context inside execution, before lookup, traversal,
  ranking, aggregation, caching and pagination, using the rules in the
  contract: an allow must reach the resource's scope, a deny that reaches it
  wins, inheritance follows the hierarchy as it is now, a relationship needs
  both endpoints visible, and anything not visible is indistinguishable from
  absent.
- Page tokens and, later, change cursors are bound to the request and to the
  caller's policy version. A grant change invalidates them.
- The public API stays read-only. Scopes, grants and sources change only
  through console commands, and graph changes only through the administrative
  socket.
- The existing device and graph visibility rules keep governing the existing
  `/v1` resources until those are served from the graph (phase 4). The two
  are not combined: a graph grant gives no access to a legacy resource and the
  reverse.

## Consequences

- Hidden data does not appear in a result: no resource, scope, name,
  identifier, path segment, count, warning or page token is derived from
  anything the caller cannot see.
- One channel remains and is accepted for now. The read position and
  `known_at` are those of the whole store, so any caller who can read at all
  learns that a commit happened and how many commits lie between two reads.
  It reveals change volume and timing, not content, location or author. The
  brief requires a read position for consistent reads, and a position that
  reveals nothing needs one counter per visible set. Closing the channel is
  tracked as requirement X-16a for phase 4, where permission parity across
  every interface is verified; until then an installation that must not
  disclose activity between tenants should not give those tenants read
  access to one store.
- The daemon trusts the context it is given. That trust rests on the socket
  permissions and the peer check of [0019](0019-graph-rpc-transport.md); a
  process that can open the read socket can read as any principal, so the
  socket must be reachable only by the web tier.
- Two access models coexist until phase 4. Operators grant graph scopes
  explicitly; nothing is migrated from device visibility automatically.
- A deny cannot be overridden lower in the tree. Exceptions are expressed by
  granting narrower scopes, not by allowing inside a denied one.

## Alternatives

- Filter in PHP after the daemon answers. Rejected: traversal, counts and
  pagination would already have used hidden data.
- Give the daemon the application database to read grants itself. Rejected:
  two readers of permission state, and the daemon would need application
  credentials.
- Per-resource access lists. Rejected as the primary model: they do not
  inherit and cannot be reasoned about at a million resources. Source ACL
  intersection (phase 2) narrows scopes where a source demands it.
