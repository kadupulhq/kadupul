<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Kadupul Graph API and commands

The web application answers `/v1/graph` by asking `kadupul-graphd` over its
read socket. It never opens the graph store. The platform contract is
[contracts.md](contracts.md).

## Configuration

| Variable | Who needs it | Meaning |
| --- | --- | --- |
| `KADUPUL_GRAPH_SOCKET` | Web and console | Path of `graphd.sock` |
| `KADUPUL_GRAPH_ADMIN_SOCKET` | Console only | Path of `graphd-admin.sock` |

The web process must not be given `KADUPUL_GRAPH_ADMIN_SOCKET`. Run the web
server and PHP-FPM as a different user from the daemon, and keep that user out
of the daemon's `admin_uids`. Without both, the socket split does not protect
administration from a compromised web tier
([ADR 0019](../adr/0019-kadupul-graphd-authority-and-rpc.md)). The daemon
checks the peer's user id (`read_uids`, `admin_uids`), so run console commands
as an account listed there. Without a read socket, or when the
daemon cannot be reached, the API answers `503` `UNAVAILABLE`.

## Access

A caller needs an [API token](../api-tokens.md), the **Graph Resources**
permission, and a grant on a scope. Without the permission the API answers
`403` `PERMISSION_DENIED`. With the permission and no grant, lists are empty
and every resource is `404`. A hidden resource and an absent one are the same
`NOT_FOUND`.

An account's effective grants are its own plus those of its enabled groups. A
deny wins over every allow. A grant with inherit covers descendant scopes.
Disabled and locked accounts have no grants.

The `policyVersion` the daemon receives is a fingerprint of the account, its
permission generation and its effective grants. Adding, changing or removing a
grant, changing membership of a group that holds grants, enabling or disabling
such a group, and any permission reset change it. An old page token is then
refused by the daemon with `FAILED_PRECONDITION`. The API reports that as `400`
`INVALID_ARGUMENT` on `pageToken` ("pageToken is not valid for this list."), the
same answer other `/v1` lists give for a token they cannot use. Start the list
again. A page token is also bound to the account it was issued to: another
account presenting it gets the same answer.

Removing an account or group leaves its grant rows. They give nothing, and
`kadupul:graph:grant:list` shows them without a name. Grants are not copied to
remote data collectors, whose web tier therefore refuses graph reads.

## Routes

All are `GET`.

| Route | Query parameters |
| --- | --- |
| `/v1/graph/resources` | `type`, `scope`, `parent`, `includeDescendantScopes`, `includeAliases`, `pageSize`, `pageToken`, `effectiveTime`, `knownAt` |
| `/v1/graph/resources/{resource}` | `includeAliases`, `effectiveTime`, `knownAt` |
| `/v1/graph/resources:resolve` | `path` (required), `includeAliases`, `effectiveTime`, `knownAt` |
| `/v1/graph/scopes` | `parent`, `pageSize`, `pageToken`, `effectiveTime`, `knownAt` |
| `/v1/graph/scopes/{scope}` | `effectiveTime`, `knownAt` |
| `/v1/graph/resourceTypes` | none |

Every successful response carries `readMetadata`: the read position, the time
selection and any warnings. The resource type list takes no time parameters, so
its metadata is the position and time the daemon answered at.

`scope` and `parent` take an id (`ks_...`, `kr_...`) or a resource name
(`graph/scopes/ks_...`). `pageSize` is 25 by default and at most 100. Page
tokens are the daemon's and are opaque. Times are RFC 3339.

```
curl -H "Authorization: Bearer $KADUPUL_TOKEN" \
  "https://kadupul.example/app.php/v1/graph/resources?type=ietf.network/Node&pageSize=50"

curl -H "Authorization: Bearer $KADUPUL_TOKEN" -G \
  --data-urlencode 'path=lab:nodes/sw1/interfaces/Ethernet1%2F1' \
  --data-urlencode 'includeAliases=true' \
  "https://kadupul.example/app.php/v1/graph/resources:resolve"
```

## Paths

A path is `<scope>/<scope>:<collection>/<name>/<collection>/<name>`: scopes
from the top down, a colon, then the resource and its parents. Each segment is
percent-encoded, so the interface `Ethernet1/1` is written `Ethernet1%2F1`, and
the whole value is then URL-encoded in the query string. The example above asks
for `lab:nodes/sw1/interfaces/Ethernet1%2F1`.

The scope part is relative to what the caller can see. It starts at the
caller's apparent root: the nearest scope, walking up from the one the resource
is filed under, whose parent is absent or hidden from the caller. Nothing above
it appears in any answer, whether as a name, an identifier, a segment or a
count. Two callers can therefore be given different paths for one resource. Its
identifier is the same for both, so store the identifier, not the path.

An apparent root is written by name. If the caller can see another apparent
root with the same name, it is written by its identifier. Resolving looks up
the first scope segment among the caller's apparent roots and accepts an
identifier in place of a name in any scope segment. A name that matches more
than one apparent root, a hidden scope and a name that matches nothing all get
the same `404` `NOT_FOUND`. A scope's `path` follows the same rule.

## Rate limit

Graph reads fall under the limit of every API token: 300 requests a minute for
each token, shared with the rest of `/v1` and with MCP. Over it the API answers
`429` with status `RESOURCE_EXHAUSTED` and a `Retry-After` header in seconds.
The limit is `framework.rate_limiter.identity_api_token` in
`config/packages/rate_limiter.yaml` (sliding window). See
[API tokens](../api-tokens.md#limits) for the limit on failed sign-ins.

The daemon can also answer `RESOURCE_EXHAUSTED`. The API reports that as `429`
too, without `Retry-After`.

## Values

A property has a `state` (`PRESENT`, `UNKNOWN`, `STALE`, `UNSUPPORTED`,
`DELETED`, `UNMODELED`) and a `facet`. `value` and `valueType` are set only for `PRESENT`
and `STALE`.

`UNMODELED` means the source reported a value the registered schema cannot
represent, such as an enumeration member the model does not define. No value is
returned, and no earlier value is presented as current.

| `valueType` | JSON `value` |
| --- | --- |
| `string`, `enum`, `decimal` | string |
| `int`, `uint64` | decimal string, exact |
| `bytes` | base64 string |
| `time` | RFC 3339 UTC string |
| `bool` | boolean |
| `double` | number, or `"NaN"`, `"Infinity"`, `"-Infinity"` |
| `list` | array of `{"valueType": ..., "value": ...}` |

`revision` and `readMetadata.position` are decimal strings.
`readMetadata.warnings` holds codes (`HISTORY_UNAVAILABLE`, `TRUNCATED`,
`STALE`, `INCOMPLETE`); the daemon's warning text is not passed on.

## Console commands

Every command takes `--json` (one JSON document on standard output) and
`--as=<username>` (default: the `admin_user` setting). Exit code 0 is success,
1 is failure and 2 is invalid input. Grant commands need user management; the
others need installation administration.

| Command | Arguments and options |
| --- | --- |
| `kadupul:graph:status` | |
| `kadupul:graph:scope:create` | `--name`, `--kind`, `--parent`, `--idempotency-key` |
| `kadupul:graph:scope:move` | `<scope>`, `--parent`, `--expected-revision`, `--idempotency-key` |
| `kadupul:graph:scope:rename` | `<scope>`, `--name`, `--expected-revision`, `--idempotency-key` |
| `kadupul:graph:scope:list` | |
| `kadupul:graph:grant:add` | `--user` or `--group`, `--scope`, `--deny`, `--no-inherit` |
| `kadupul:graph:grant:remove` | `--user` or `--group`, `--scope`, `--deny`, `--no-inherit` |
| `kadupul:graph:grant:list` | `--user`, `--group`, `--scope` |
| `kadupul:graph:source:upsert` | `--name`, `--connector`, `--scope`, `--endpoint`, `--credential-ref`, `--setting key=value` (repeat), `--disabled`, `--idempotency-key` |
| `kadupul:graph:source:list` | |
| `kadupul:graph:source:status` | `<name or id>` |

`grant:remove` removes the allow grant, or the deny grant with `--deny`; with
`--no-inherit` only a grant without inherit. `--idempotency-key` is also
accepted by the grant commands, where repeating a change already changes
nothing.

`kadupul:graph:status` also reports `storeWritable`, and `storeError` (a class
such as `locked`, `full` or `io`) while the store cannot commit.
`kadupul:graph:source:status` also reports `unmodeledProperties`,
`lastRefusal`, `advertisedModels` and `advertisedTime`. Advertised models are
what the target claims to support, not what it has delivered.

A scope change sends the revision it read just before. To repeat a change
exactly, pass the same `--idempotency-key` and `--expected-revision`.
Commands never retry on their own.

```
bin/console kadupul:graph:scope:create --name=lab --kind=site --json
bin/console kadupul:graph:grant:add --user=alice --scope=ks_... --json
bin/console kadupul:graph:source:upsert --name=switch1 --connector=gnmi \
  --scope=ks_... --endpoint=switch1.example:57400 \
  --credential-ref=file:gnmi/switch1.toml --setting target=switch1 --setting node_name=switch1
```
