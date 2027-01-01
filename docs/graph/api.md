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

Do not give the web server or PHP-FPM the administrative socket path. The
daemon also checks the peer's user id (`read_uids`, `admin_uids`), so run
console commands as an account listed there. Without a read socket, or when the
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
refused with `400` `INVALID_ARGUMENT` on `pageToken`; start the list again.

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

`scope` and `parent` take an id (`ks_...`, `kr_...`) or a resource name
(`graph/scopes/ks_...`). `pageSize` is 25 by default and at most 100. Page
tokens are the daemon's and are opaque. Times are RFC 3339.

```
curl -H "Authorization: Bearer $KADUPUL_TOKEN" \
  "https://kadupul.example/app.php/v1/graph/resources?type=ietf.network/Node&pageSize=50"

curl -H "Authorization: Bearer $KADUPUL_TOKEN" \
  "https://kadupul.example/app.php/v1/graph/resources:resolve?path=lab/switch1&includeAliases=true"
```

## Values

A property has a `state` (`PRESENT`, `UNKNOWN`, `STALE`, `UNSUPPORTED`,
`DELETED`) and a `facet`. `value` and `valueType` are set only for `PRESENT`
and `STALE`.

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
