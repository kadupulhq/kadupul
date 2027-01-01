# Running kadupul-graphd

`kadupul-graphd` keeps the graph store and serves it to the local machine over
two Unix sockets. It has no TCP listener. The RPCs, their meaning and their
status codes are in [contracts.md](contracts.md).

```sh
kadupul-graphd check-config --config /etc/kadupul/graphd.toml
kadupul-graphd --config /etc/kadupul/graphd.toml
```

`check-config` reads the configuration and every provider manifest and changes
nothing. Both commands exit with 1 on an error and with 2 on wrong arguments.

## Configuration

```toml
data_dir = "/var/lib/kadupul/graph"
runtime_dir = "/run/kadupul"
credentials_dir = "/etc/kadupul/credentials"
providers_dir = "/usr/share/kadupul/providers"
read_uids = [33]
admin_uids = [0, 990]

[limits]
max_page_size = 200

[log]
level = "info"
```

The four directories are required and must be absolute. An unknown key is an
error.

| Key | Default | Meaning |
| --- | --- | --- |
| `data_dir` | | The store. Created with mode 0700 if absent |
| `runtime_dir` | | The sockets. Created with mode 0750 if absent |
| `credentials_dir` | | Where a connector resolves `Source.credential_ref` |
| `providers_dir` | | Provider manifests; every `*.json` file in it is loaded |
| `read_uids` | `[]` | User ids that may use `graphd.sock` |
| `admin_uids` | `[]` | User ids that may use `graphd-admin.sock` |
| `limits.max_message_bytes` | 4194304 | Largest message in either direction, 65536 to 67108864 |
| `limits.default_page_size` | 50 | Page size when a request gives none |
| `limits.max_page_size` | 500 | Larger requests are cut to this. At most 500 |
| `limits.max_deadline_ms` | 30000 | Longest time a call may take, whatever the client asks for |
| `log.level` | `info` | `error`, `warn`, `info` or `debug` |

The configuration is read once. Restart the daemon to apply a change, including
a change to a provider manifest.

## Who may connect

Two checks apply. The sockets have mode 0660, so the operating system admits
the daemon's user and the group that owns the socket. The daemon then compares
the peer's user id with the list for that socket and closes the connection if
it is not there. An empty list admits only the user the daemon runs as. A
list that is not empty is complete: add the daemon's own user if it needs
access.

The daemon does not change the group of a socket. Let the service manager
create `runtime_dir` with the group of the web server, and with the set-group-id
bit if the daemon's primary group is another one. Keep the administrative
socket out of reach of the web server by leaving its user out of `admin_uids`.

A connection to either socket is trusted to state the access of the user it
acts for. The daemon enforces the grants in `AccessContext`; it cannot tell
whether the web tier computed them correctly.

## Scopes in paths

A path starts with the names of the scopes that lead to the resource. A scope
on the way that the caller may not see is given by its identifier instead:

```text
emea/lab:nodes/sw1                             sees both scopes
ks_01mb861sc7e4rssq96bcj4zf8m/lab:nodes/sw1    sees only lab
```

`ResolvePath` accepts the identifier of any scope in a path, and the name of a
scope the caller may see. The name of a hidden scope gives the same `NOT_FOUND`
as a name that does not exist, so nobody can confirm a name by guessing it. A
path copied from a caller with wider access can therefore fail for another
one; a path that uses identifiers for all scopes works for every caller who may
see the resource. An identifier also survives a rename of the scope.

`CreateScope` and `RenameScope` refuse a name that looks like a scope
identifier: `ks_` and 26 letters or digits, in either case. The answer is
`INVALID_ARGUMENT`.

A resource is always in the scope of the resource that contains it. A source
writes only to its own scope and finds a container only there, so a batch that
reports a resource inside one from another scope is rejected as a whole.

## Start and stop

The sockets appear after the store is open and recovered, so a successful
connection means that the daemon serves. `GetStatus` reports `ready`, the last
durable position and the number of resources.

SIGTERM and SIGINT stop it. Calls in progress and connectors get up to 10
seconds to finish, then the socket files are removed. After a crash the socket
files stay behind; the next start replaces them. It refuses to replace anything
that is not a socket. A second daemon on the same `data_dir` or `runtime_dir`
refuses to start.

A change is durable when the call that made it returns. Tests kill the process
with SIGKILL to check this; behaviour on power loss has not been tested. See
[store-evaluation.md](store-evaluation.md).

## Backup

Stop the daemon and copy all of `data_dir`. Do not copy it while the daemon
runs: recent changes are in a separate log file, and the copy can be
inconsistent. The directory holds the key that signs page tokens, so protect a
copy like the original. It holds no device credentials. There is no online
backup command yet, and nothing removes old history.

## Connectors

The daemon runs one connector for each enabled source. It restarts the
connector when the source definition changes and stops it when the source is
disabled. A connector that ends by itself is started again after 1 second, then
after delays that double up to 60 seconds.

`GetSourceStatus` shows the state. Besides the error classes a connector
reports, the daemon itself sets these with `PHASE_DEGRADED`:

| `last_error` | Meaning | What to do |
| --- | --- | --- |
| `unsupported` | This build has no connector of the kind `Source.connector` names | Correct the name or use a build that has it |
| `ended` | The connector returned without being told to | Look for its last log lines; it is started again |
| `panic` | The connector hit a programming error | Report it; it is started again |

## Logs

Each line on standard error is a JSON object. An error in the arguments or the
configuration is reported as plain text, before logging starts. Administrative
changes are logged at `info` with the method, principal, request id, status
code and duration, and reads at `debug`. Credentials and property values are
not logged. This is an operating log; the record of who changed what is the
change journal in the store.

## Status codes beyond the contract

| Code | Case |
| --- | --- |
| `OUT_OF_RANGE` | The request is larger than `limits.max_message_bytes` |
| `RESOURCE_EXHAUSTED` | The answer to a single read is larger than that. Lists are split into pages that fit |
| `DEADLINE_EXCEEDED` | The time ran out, which includes waiting for `min_position` |
| `UNAVAILABLE` | The store could not read or write. The cause is in the log |

## Adding a connector kind

A kind is registered in `connectors()` in
[`main.rs`](../../graphd/crates/kadupul-graphd/src/main.rs) under the name that
`Source.connector` uses. The factory receives a `ConnectorContext` with the
source, a sink that accepts only this source's batches, a status sink,
`credentials_dir` and a cancellation token.
