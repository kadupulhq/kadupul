<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Testing Kadupul Graph

The checks here are written from [the contract](contracts.md) and the gNMI
specification, not from the code they test. Expected values are written by
hand. Never produce one by running the system under test.

## Prerequisites

- `mise`, for the pinned Rust, PHP and Python.
- Docker, for the disposable MariaDB and for gnmic.
- The application dependencies, for `include/vendor`:
  `mise exec -- composer install --no-interaction --ignore-platform-req=ext-ldap`.
  The flag is needed only where PHP has no `ext-ldap`, as the mise-pinned one
  does not; nothing here uses LDAP.
- The test dependencies, for the Pest runs:
  `mise exec -- composer install --no-interaction --working-dir=tests`.
- The PHP golden tests also need `google/protobuf` and the PSR-4 mapping
  `Kadupul\Graph\Rpc\` to `graphd/gen/php/Kadupul/Graph/Rpc/`.
- `lsof` on macOS and `ps`, for the listener and environment checks. Linux
  uses `/proc`.

Nothing is installed on the host by these commands.

## Commands

| Command | What it proves |
| --- | --- |
| `cd graphd && cargo test -p kadupul-gnmi-sim` | The simulator behaves as specified, driven by a generated gNMI client over TLS. |
| `tests/graph/bin/sim-interop` | A third-party client (gnmic, pinned by digest) agrees. Writes `tests/graph/out/gnmic-interop.txt`; `tests/graph/evidence/gnmic-interop.txt` is the dated record of one run. |
| `cd graphd && cargo test -p kadupul-graph-conformance` | The Rust types decode the golden binaries to the hand-written JSON, and the gNMI connector, run against the simulator, reports what the scenario holds. |
| `mise exec -- php tests/vendor/bin/pest --test-directory=. -c phpunit-symfony.xml tests/Symfony/GraphContract --fail-on-empty-test-suite` | The generated PHP classes decode the same bytes to the same values. |
| `tests/graph/bin/acceptance phase1 --self-test` | Each acceptance assertion function accepts a right answer and refuses wrong ones. Needs nothing running. |
| `tests/graph/bin/acceptance phase1 --partial` | Database, application copy, accounts, tokens, web server and simulator work. Says nothing about the graph. |
| `tests/graph/bin/acceptance phase1` | Phase 1 end to end. Needs the daemon, its `gnmi` connector and the PHP module. |
| `tests/graph/bin/bench phase1` | Read latency against the phase 1 budget. |

## The acceptance harness

A run creates a directory under `/tmp` (short, because Unix socket paths are
limited), a MariaDB container named `kgraph-accept-<random>`, and a copy of the
checkout with its own `include/config.php`. The checkout's configuration is
never read or written. Containers and processes are removed on every exit. The
directory is removed on success; on failure the logs stay and the files that
hold secrets are deleted. The result is in `tests/graph/out/phase1-result.json`,
including the assertions that failed and the steps that did not run. A run with
no assertions fails. A run directory that is kept holds its own copy of the
result, which a later run does not overwrite.

A failed step stops the run only up to the first reads; after that the later
steps still run, so one defect does not hide the others.

The web server is started without `KADUPUL_GRAPH_ADMIN_SOCKET`, which only the
console commands get. The daemon logs at `debug`, and every credential, CA and
key file is written with mode 0600 in a 0700 directory.

`--keep` keeps the run directory. Environment:

| Variable | Use |
| --- | --- |
| `KADUPUL_GRAPH_ACCEPT_DSN`, `_USER`, `_PASSWORD_FILE` | Use an existing server. The DSN is `mysql:host=..;port=..;dbname=..`. The database must be empty and is not cleaned up. |
| `KADUPUL_GRAPH_ACCEPT_IMAGE` | Another MariaDB image. |
| `KADUPUL_GRAPH_ACCEPT_REALM` | The id of the graph-read realm. |
| `KADUPUL_GRAPH_ACCEPT_TMPDIR` | Where the run directory goes. |
| `KADUPUL_GRAPH_ACCEPT_PHP` | A PHP binary to use instead of the mise-pinned one. CI sets it. |

The accounts are copied from a template that holds only the graph-read realm,
so an administrator's rights cannot hide a scope failure; one account has no
realm at all. `kadupul:user:copy` forces a password change, which blocks token
issue, so the harness clears that flag on its accounts.

A second simulator serves `scenarios/edge.json`: `last-change` at 2^53+1, 2^63
and 2^64-1, and an `oper-status` member the model does not define.

Every assertion prints `PASS` or `FAIL` with a requirement id:

| Id | Requirement |
| --- | --- |
| `P1-ID`, `P1-PATH`, `P1-READ` | Opaque ids, percent-encoded paths, reads by id and path, the parent node, a complete scope read. |
| `P1-PROP`, `P1-FACET` | Properties by facet and state, uint64 as decimal strings, no counters. |
| `P1-META` | Every successful route carries the read position and time selection. |
| `P1-EDGE` | Values above 2^53 are exact, before and after `kill -9`. |
| `P1-UNMODELED` | A value outside the model makes only that property `UNMODELED`; the status counts and names it; the value appears nowhere. |
| `P1-ADVERT` | Advertised models are on the source status, also after a restart, and attribute nothing to the graph. |
| `P1-LIFE`, `P1-NODELETE` | Explicit deletes only. A leaf delete never creates or revives. An abandoned partial snapshot changes no lifecycle or revision, checked while the target refuses to resubscribe. |
| `P1-INGEST`, `P1-REV`, `P1-TIME` | Changes appear with a newer revision and the source timestamp. |
| `P1-DUR` | After `kill -9`, the same ids, paths and values, a position that did not go back, and collection resumes. |
| `P1-STORE` | While another process holds the store's write lock the daemon warns and says the store is not writable, reads work, and the change is applied afterwards. |
| `P1-ACCESS`, `P1-AUTHN`, `P1-AUTHZ`, `P1-DENY` | A hidden resource answers byte for byte like an absent one. No token, no read. No realm, 403. A deny beats an inherited allow. |
| `P1-HIDE-A` to `P1-HIDE-F` | Contract access rules 7 to 10. Paths start at the apparent root and nothing above it appears (A); hidden prefixes resolve to nothing (B); the full view keeps the full path (C); a scope move changes access at once and no identifier (D); page tokens and filters (E); two apparent roots with one name (F). |
| `V-08a` | A read at an earlier time gives the old path and alias with the same id; an account granted only the old parent is refused current reads. |
| `P1-SEC-*` | Socket modes, no listener, no administrative socket in the web process, no GraphAdmin on the read socket, untrusted certificates and open credential files are never used, open directories stop the daemon, unknown settings are refused, no password or token in logs, data, command output or responses. |

## Latency benchmark

```sh
tests/graph/bin/bench phase1 [--requests 200] [--warmup 20] [--runs 3]
```

It brings up the same stack as the acceptance run and times sequential reads
from one client: `GET` by id, the list with `pageSize=50`, resolve by path,
and the denied account's `404`. Every response is checked, so an error page or
an empty answer stops the run instead of being timed. Each run prints p50,
p95, p99, minimum and maximum; the verdict compares the median of the runs'
p95 for `GET` by id with the budget in [ledger.md](ledger.md), under 300 ms.
`tests/graph/out/phase1-bench.json` records the numbers with the PHP version,
opcache state, server, machine, load average and commit.

The times include opening the TCP connection and PHP's own work. The daemon's
share is not measured separately. The API admits 300 requests a minute for each
token, so the benchmark issues several tokens for each account and uses them in
turn; the limiter stays in force. Compare results only from the same machine,
PHP settings and load.

## Readings of the contract

The contract does not settle these. The harness takes the reading below. Change
the harness and this list together.

- **Graph-read realm.** The contract gives no realm id. The harness takes
  `KADUPUL_GRAPH_ACCEPT_REALM`, then `graphReadRealm` in
  `tests/graph/expected/phase1.json`, then the only realm in
  `include/global_arrays.php` labelled "Kadupul Graph", "Graph Resources" or
  "Graph Read". A full run fails if none applies.
- **Public JSON shape.** The id comes from `id` or the end of `name`; the
  parent from `parent` or `parentId`; `properties` may be a list or a map;
  enum names may keep or drop their prefixes; a value may be bare or
  `{"uintValue": ..}`. The values themselves must match exactly and with the
  same JSON type.
- **uint64.** `mtu` and `ifindex` are `uint_value`, so they are decimal strings.
- **Deleted resources.** Reading one by id answers 200 with lifecycle
  `DELETED`. The list leaves it out.
- **Effective time** is a property's `effectiveTime`, `effectiveFrom` or
  `effectiveFromTime`, compared as an instant.
- **Read metadata** is `readMetadata` with `position`, `effectiveTime` and
  `knownAt`, all three on every successful route.
- **Console commands** and their `--json` output are those named in
  `tests/graph/bin/acceptance`. Source status reports `phase`, `lastError`,
  `unmodeledProperties`, `lastRefusal`, `advertisedModels` (`name`,
  `organization`, `version`) and `advertisedAtNs` or `advertisedAt`; status
  reports `storeWritable` and `storeError`. An untrusted certificate has the
  error class `tls`, a refused credential file `credentials`.
- **Refused credentials.** A `..` reference is refused by the upsert with
  `INVALID_ARGUMENT` naming `credential_ref`. A well-formed reference that
  cannot be used (a symlink out of the directory, a readable file or CA)
  leaves the source `DEGRADED` without reaching the target.
- **Changing `target`** is refused with `INVALID_ARGUMENT` or
  `FAILED_PRECONDITION`; the contract names no status.
- **`ca_file`** is relative to `credentials_dir`, as the connector requires.
  The contract only says so for `credential_ref`.
- **Stale page token.** The contract names the daemon's
  `FAILED_PRECONDITION`; [api.md](api.md) maps it to `400`
  `INVALID_ARGUMENT`. The harness accepts either status word with `400`.
- **"Answers exactly like"** for two empty lists leaves out
  `readMetadata.position` and `knownAt` (commits anywhere in the store) and
  `readMetadata.effectiveTime` (the moment of the request).
- **gRPC on the read socket.** A GraphAdmin call gets `UNIMPLEMENTED` or
  `PERMISSION_DENIED`.

## The simulator

```sh
kadupul-gnmi-sim --scenario FILE --state-dir DIR --username NAME \
  --password-file FILE [--listen 127.0.0.1:0] [--control SOCKET] [--san NAME]...
```

It serves TLS only and requires the username and password in gRPC metadata.
It writes `ca.pem`, `server.pem`, `server.key` and `other-ca.pem` (a CA that
signed nothing, for the negative test) in the state directory, and prints and
writes to `ready.json` its address and control socket. Set is unimplemented.

Behaviour follows gNMI 0.11.0 (openconfig/reference commit
`ba9fb52d1456bb1ec9c58a786fe2f3131ff4af35`), RFC 7951 for `JSON_IETF`, and
`openconfig-interfaces` 3.11.1 (openconfig/public commit
`966c94ea195b33f7d597e438cd667bf1e98fe15c`). Only origin `openconfig` is
served. `emission: "container"` sends one value for a container, which is more
aggregation than the specification's default and is there because real targets
do it. The shortest SAMPLE interval is 10 ms; zero means 100 ms.

### Scenarios

JSON, unknown fields refused:

| Field | Meaning |
| --- | --- |
| `description` | Text. |
| `start_time_ns`, `step_ns` | The clock: it moves by a step per change. Strings. |
| `encodings` | Default `JSON`, `JSON_IETF`, `PROTO`. |
| `emission`, `atomic` | `leaf` or `container`; atomic notifications. |
| `models` | `name`, `organization`, `version`. |
| `system` | `boot-time`. |
| `interfaces` | `name`, `config`, `state`. Counters sit in `state.counters`. |

uint64 values, counters included, are strings; smaller integers are numbers.

To add a scenario, put it in `tests/graph/scenarios/`, write its expected
values by hand in `tests/graph/expected/`, and, if the harness should run it,
add the steps to `tests/graph/bin/acceptance`.

### Control channel

A Unix socket (mode 0600). One JSON command per line, answered by
`{"ok":true,"time_ns":".."}` or `{"ok":false,"error":".."}`.

| `cmd` | Fields |
| --- | --- |
| `set`, `delete` | `path`, `value` (set), optional `timestamp_ns` |
| `add_interface` | `interface` |
| `rename_interface` | `from`, `to` |
| `advance_clock` | `ns` |
| `drop_streams` | |
| `restart` | `boot_time_ns`: drops streams, sets the boot time, zeroes counters |
| `withhold_sync` | `entries`: the next subscription gets that many and no `sync_response` |
| `close_after` | `notifications`: closes the next subscription after that many |
| `refuse_subscribe` | `refuse`: while true every `Subscribe` fails with `UNAVAILABLE` |
| `announce_delete` | `path`, `timestamp_ns`: sends a delete without changing the data, also for something that never existed |
| `stats` | Counts of RPCs, authentication failures, streams and notifications |
| `subscriptions` | The latest subscription requests as received: mode, encoding, origin, target, paths |

Paths are written as `/interfaces/interface[name=Ethernet1/2]/state`.

## Golden fixtures

See [graphd/fixtures/README.md](../../graphd/fixtures/README.md). A change to a
fixture is a change to the expected behaviour: edit the JSON by hand, then
regenerate the binaries.

PHP has no unsigned 64-bit integer. The generated getters return values above
2^63-1 as negative numbers, so convert with
`is_string($v) ? $v : sprintf('%u', $v)`. The setters are a trap in the other
direction: with the pure-PHP runtime, `setUintValue("18446744073709551615")`
silently stores `PHP_INT_MAX`. Code that sends a uint64 must not rely on them
above that limit. `ext-protobuf` has not been tested.
