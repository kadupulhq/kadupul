# Kadupul Graph platform contract

Kadupul Graph is the one way monitoring, inventory, discovery, topology,
alerting, automation, the web interface, external applications and AI tools
identify and navigate resources. This document is the contract. The wire
format is the protobuf package `kadupul.graph.v1` in
[`graphd/proto`](../../graphd/proto/kadupul/graph/v1); where the two disagree,
fix whichever is wrong in the same change.

Each section says which delivery phase implements it. A section marked for a
later phase is a commitment, not a description of running code; the
[progress ledger](ledger.md) records what exists.

## Authority

One component owns each fact, and only the owner writes it.

| Fact | Owner | Written through |
| --- | --- | --- |
| Resources, relationships, aliases, observations, corrections, scope hierarchy, change journal, derived indexes | `kadupul-graphd` (Rust) | Collection adapters inside the daemon, and `GraphAdmin` commands |
| Source definitions (connector instances) | `kadupul-graphd` | `GraphAdmin.UpsertSource`, called by an authenticated console command |
| Accounts, credentials, API tokens, realms | Symfony, IdentityAccess | Existing account administration |
| Scope grants (which account or group may read which scope) | Symfony, IdentityAccess | Authenticated console commands |
| Monitoring intent, saved queries, policies, alert rules | Symfony | Authenticated console commands and application workflows |
| Samples | The time-series backend, one writer per series | The sample sink (phase 3) |

PHP never opens the graph store. The daemon never reads the application
database. They meet only at the RPC boundary below. The public `/v1` API and
MCP tools are read-only; every change goes through an authenticated internal
command.

## Identifiers (phase 1)

| Kind | Form | Example |
| --- | --- | --- |
| Resource | `kr_` + 26 characters | `kr_06bq2v9d5xj0r8t1m4c7a9w3ke` |
| Relationship | `ke_` + 26 characters | |
| Scope | `ks_` + 26 characters | |
| Source | `kc_` + 26 characters | |
| Observation | `ko_` + 26 characters | |

The 26 characters are the lowercase Crockford base32 rendering of a 128-bit
UUID version 7. An identifier is assigned once by the daemon, is unique in the
installation, and is never derived from a hostname, address, ifIndex, YANG
key, provider identifier or path. Clients treat it as opaque: they compare it
and send it back, and never parse it. The store's `installation_id`, also
opaque, scopes every identifier; an export names it so two installations'
identifiers are never confused.

Everything mutable is an alias or a label:

- `Resource.name` is the label unique among siblings of one type at one time.
- `Resource.path` is the scoped human-readable path
  `<scope>/<scope>:<collection>/<name>/<collection>/<name>`. Scope names run
  from the child of the installation root down; the installation root itself
  is the empty scope path, so a resource filed directly under it has a path
  that starts with `:`. Each segment is percent-encoded (RFC 3986 unreserved
  characters stay literal), so `Ethernet1/1` becomes `Ethernet1%2F1`. A path
  changes on rename and on move. `ResolvePath` resolves it at the read's time
  selection.
- `Alias` is a time-bounded native identifier; see [Identity](#identity-phases-1-and-2).

## Types and the registry (phase 1, extended in phase 2)

A resource type is `<provider namespace>/<TypeName>` and a relationship type
is `<provider namespace>/<name>`. One registry holds provider namespaces,
resource types, relationship types and schema versions, served by
`SchemaRegistry`.

A provider defines what a type means. It is a manifest: the JSON rendering of
the `Provider`, `ResourceType` and `RelationshipType` messages in
`registry.proto`, one file per provider under the daemon's `providers_dir`.
The daemon loads every manifest at start, refuses to start on an invalid one,
and refuses an observation whose type or property is not registered. Adding a
type is adding a manifest; no daemon code changes.

A connector instance (`Source`) obtains observations for one source within
one scope. It never defines types.

Phase 1 ships two providers:

| Namespace | Types | Authority for meaning |
| --- | --- | --- |
| `ietf.network` | `ietf.network/Node` (collection `nodes`) | RFC 8345 network node |
| `openconfig.interfaces` | `openconfig.interfaces/Interface` (collection `interfaces`, parent `ietf.network/Node`) | `openconfig-interfaces`, `/interfaces/interface` |

Kadupul's own extensions use namespaces that start with `kadupul.`. A
platform, a business service or an owner is registered in its own namespace
and needs no YANG model.

## Properties and states (phase 1)

A property has a name from the registered schema, a facet, a state, a typed
value, provenance and two times.

- Facets are stored separately and never merged: `DESIRED_CONFIG`,
  `REPORTED_CONFIG`, `OBSERVED_STATE`, `DERIVED`.
- States are distinct: `PRESENT`, `UNKNOWN`, `STALE`, `UNSUPPORTED`,
  `DELETED`. None of them is rendered as zero, an empty string or an absent
  key. JSON carries the state beside the value.
- An exact unsigned 64-bit value is `uint_value` on the wire, `u64` in Rust,
  an unsigned decimal string in PHP and a decimal string in JSON. It is never
  a float and never a signed integer in application code.
- A property the schema does not register is refused, not stored under a
  guessed name. A value the source did not report is not invented.

## Time (phase 1 storage, phase 2 history reads)

Every fact version carries two intervals.

- Effective time: when the fact was true according to its source.
- Recording time: when Kadupul learned it and when a later record superseded
  it.

A read selects both (`ReadOptions.effective_time_ns`, `known_at_ns`). "What
was true at T according to current evidence" leaves `known_at_ns` unset.
"What did Kadupul know at K" sets it. A late correction adds a record; it
never edits one. Outside the retention boundary a read returns
`HISTORY_UNAVAILABLE`, never an empty answer that looks like absence.

A source time later than the commit is clamped to the commit time, so a
source with a fast clock cannot record a fact as true in the future.

Every committed change has a durable, strictly increasing change position.
Reads report the position they reflect. A change is acknowledged only after
it is durable.

## Identity (phases 1 and 2)

An alias is the tuple provider, authority, scope, resource type, kind, value
and incarnation, valid for an interval in both time dimensions, and resolves
to at most one resource at one effective time.

Phase 1 rules:

- A gNMI source observes one network node. The node's alias is provider
  `kadupul.gnmi`, authority the source id, kind `target`, value the source's
  configured target name.
- An interface's alias is provider `openconfig`, authority the node's
  resource id, kind `yang-key`, value `name=<key>`.
- An observation that matches a current alias updates that resource. One that
  matches none creates a resource and its alias in the same commit.

- A source observes within one scope, which cannot change once the source
  has resources. Two sources may not give sibling resources of one type the
  same name; the second observation is refused and its source reports the
  error.
- `RETIRED` also marks a resource whose alias was taken over by a new
  incarnation.

Phase 2 adds rename, index reuse, hardware replacement, contested identity,
and auditable merge and split corrections. Ambiguity stays visible as
`CONTESTED`. Nothing merges across scopes automatically.

## Administrative scopes and access (phase 1)

One hierarchy governs inherited access and policy. The installation root is
created with the store. A scope has one parent at a time; moving it changes
effective access and no identifier. Location, network attachment and business
ownership are relationships, never scopes.

Symfony derives an `AccessContext` from the authenticated caller for every
request. The daemon enforces it inside execution:

1. A resource is visible when an `ALLOW` grant reaches its scope: a grant on
   the scope itself, or a grant with `inherit` on an ancestor.
2. A `DENY` grant that reaches the scope by the same rule wins over every
   allow.
3. Inheritance is resolved against the hierarchy as it is now, also for
   historical reads.
4. A relationship is visible only when both endpoints are.
5. A scope is visible when a grant reaches it.
6. Anything not visible is reported exactly like something that does not
   exist. Counts, page tokens and warnings are computed after visibility.
7. A page token is bound to the request, to the principal and to
   `policy_version`. Presented by another principal, for another request or
   after a grant change, it is refused with `FAILED_PRECONDITION` and the
   caller starts again.

8. A path is relative to what the caller can see. Its scope part starts at
   the caller's apparent root: the nearest scope, walking up from the one the
   resource is filed under, whose parent is absent or hidden from the caller.
   Nothing above the apparent root appears in any answer: no name, no
   identifier, no segment and no count. Two callers can therefore be given
   different paths for one resource; the identifier is the same for both.
   An apparent root is written by name, unless the caller can see another
   apparent root with the same name, in which case it is written by its
   identifier. `ResolvePath` resolves the first scope segment among the
   caller's apparent roots and accepts an identifier in place of a name in
   any scope segment; a name that matches more than one apparent root, a
   hidden scope, or nothing is answered `NOT_FOUND` alike. A scope name may
   not have the form of an identifier. The same rule gives a `Scope` its
   `path`.
9. A child resource is always filed under its parent resource's scope, so a
   visible resource never has a hidden parent.
10. A list filter that names a hidden scope or parent answers exactly like one
    that names an identifier that does not exist: an empty list.

An empty grant list sees nothing. Parent membership, connectivity and shared
tags grant nothing.

One disclosure is accepted and recorded in
[ADR 0022](../adr/0022-graph-scopes-and-access-enforcement.md): the read
position and `known_at` in an answer belong to the whole store. A caller can
tell from them that something was committed and how many commits there were,
never what, where or by whom.

## RPC boundary (phase 1)

gRPC served by the daemon on two Unix sockets in its `runtime_dir`.

| Socket | Services | Intended peer |
| --- | --- | --- |
| `graphd.sock` | `GraphRead`, `SchemaRegistry` | The web tier |
| `graphd-admin.sock` | `GraphAdmin`, `GraphRead`, `SchemaRegistry` | Console commands run by an operator or a service account |

- Both sockets are created mode `0660`. The daemon also checks the peer's
  user id against `read_uids` or `admin_uids`; an empty list admits only the
  daemon's own user. There is no TCP listener.
- The sockets accept native gRPC over HTTP/2 and gRPC-Web over HTTP/1.1. The
  PHP client speaks binary gRPC-Web with `ext-curl`, because requiring the
  `grpc` extension would add a native build to every installation
  ([ADR 0019](../adr/0019-graph-rpc-transport.md)).
- Deadline: the client sends `grpc-timeout`; the daemon enforces the smaller
  of that and its own maximum, and stops work when the deadline passes or the
  client disconnects.
- Message limit: 4 MiB in each direction by default. `page_size` defaults to
  50 and is capped at 500.
- Errors are gRPC status codes. The PHP adapter maps them to the existing
  `/v1` error envelope in one table and never forwards a daemon message that
  could name a hidden resource.
- One long-lived daemon. PHP does not start it per request and does not use
  FFI.

## Collection: gNMI (phase 1)

A gNMI source has `endpoint` `host:port` and these settings: `target` (the
gNMI prefix target and the node's alias value), `node_name` (the node's
label), and optional `origin` (default `openconfig`).

- TLS is always on and the server certificate is always verified against the
  CA the credential names. There is no switch to disable verification.
- `credential_ref` has the form `file:<relative path>` and is resolved under
  the daemon's `credentials_dir` when a connection starts. The path may not
  leave that directory, also through a symlink. The credential is a TOML file
  with `username`, `password`, `ca_file`, and optional `server_name`,
  `client_cert`, `client_key`; the three file names are paths relative to
  `credentials_dir` under the same rule. Secrets are never stored in the
  graph, returned by a read or logged.
- The client calls `Capabilities`, then `Subscribe` in `STREAM` mode with
  `ON_CHANGE` for `/interfaces/interface`, using structured paths, prefix,
  origin and target, and `JSON_IETF` or typed scalar values as the target
  sends them. The origin is sent in the prefix (gNMI 2.7). `atomic`
  notifications are applied as ordinary updates until phase 2.
- A keyed list entry `/interfaces/interface[name=X]` is one
  `openconfig.interfaces/Interface` resource whose parent is the node. Leaves
  under `state` are `OBSERVED_STATE` properties; leaves under `config` are
  `REPORTED_CONFIG`. Counters are not properties; they bind to series in
  phase 3.
- The source timestamp of an update is kept as the effective time and in the
  provenance.
- An explicit delete of a list entry sets the resource's lifecycle to
  `DELETED`. An explicit delete of a leaf sets that property's state to
  `DELETED`.
- A dropped connection, a partial snapshot or a missing `sync_response`
  deletes and retires nothing. The source becomes `DEGRADED`, reconnects with
  bounded backoff and resynchronizes. Retirement after a complete scan is
  phase 2. A snapshot is partial when the stream ended or `sync_response`
  did not arrive, not because one update in it could not be used.
- An update the connector cannot use never ends the session and never makes
  a snapshot partial, so one bad item cannot cost the rest of the device its
  live stream. When the property is known and its value cannot be decoded,
  the connector reports the property as `UNMODELED`. When the interface
  cannot be identified or stored (no key, a key longer than an alias may be),
  the update is skipped, counted, and reported on the source's status with
  the rule and the type, never the key. The source can be `LIVE` with that
  refusal shown; the refusal stays until a complete snapshot has none.
- Advertised models from `Capabilities` are recorded on the source's status
  with their name, organization and version, and replaced at each connection.
  They are a claim. A path is verified only when the target has returned data
  for it.
- A value that does not fit its registered property (an enumeration member
  the model does not define, a number out of range, the wrong type) sets that
  property to `UNMODELED` without a value. The rest of the notification and
  of the batch is applied, the source's status counts the property and names
  the type and property, never the value. A boolean `loopback-mode` from a
  model release older than 2022-10-25 is mapped only where the upstream
  revision statement defines the mapping; otherwise it is `UNMODELED`.
- A delete of a leaf or container changes only an interface the source has
  reported in the current session and has not deleted. It never creates an
  interface and never makes a deleted one `ACTIVE`.
- The node's label comes from Kadupul's own configuration, so it takes effect
  at the time the session starts, not at a device timestamp.
- When the engine refuses a batch, the connector reports the refusal with its
  reason, ends the session and resynchronizes with bounded backoff. The
  source is `DEGRADED` until a complete snapshot has been accepted; a later
  accepted change does not make it `LIVE`.
- While the store cannot commit, the connector keeps what it holds, retries
  with bounded backoff, logs a rate-limited warning, and the daemon's status
  reports `store_writable` false with a class. Nothing is dropped and nothing
  is reported as applied.
- Setting names are fixed per connector; an unknown name is refused with
  `INVALID_ARGUMENT`, so a secret cannot be filed as a setting. `target`
  identifies the device and cannot change once the source has resources.
- A credential file, and any file it names, must be readable by the daemon's
  user only. A file that its group or others can read is refused with class
  `credentials`. The daemon does not start when `data_dir` is accessible to
  its group or others, or when `runtime_dir` is accessible to others.

## Public API (phase 1 subset, completed in phase 4)

Under the existing `/v1` conventions: bearer token, camelCase fields,
`pageSize` and `pageToken`, the `{"error": ...}` envelope, and `NOT_FOUND` for
hidden and absent alike.

| Operation | Path |
| --- | --- |
| Get a resource | `GET /v1/graph/resources/{resource}` |
| List resources (filters `type`, `scope`, `parent`) | `GET /v1/graph/resources` |
| Resolve a scoped path | `GET /v1/graph/resources:resolve?path=` |
| List and get scopes | `GET /v1/graph/scopes`, `GET /v1/graph/scopes/{scope}` |
| List resource types | `GET /v1/graph/resourceTypes` |

Times are RFC 3339 UTC strings. Unsigned 64-bit values are decimal strings.
Every successful response carries the read position and the time selection,
the resource type list included.

## Deprecation

A contract element is deprecated in a minor release, marked in the registry
or the OpenAPI document, served for at least two further minor releases and
removed only in a new contract version. A provider schema version stays
interpretable for as long as the store holds facts recorded under it.
