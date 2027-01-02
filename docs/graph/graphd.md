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
| `data_dir` | | The store. Created with mode 0700 if absent; see [Directory modes](#directory-modes) |
| `runtime_dir` | | The sockets. Created with mode 0750 if absent; see [Directory modes](#directory-modes) |
| `credentials_dir` | | Where a connector resolves `Source.credential_ref` |
| `providers_dir` | | Provider manifests; every `*.json` file in it is loaded |
| `read_uids` | `[]` | User ids that may use `graphd.sock` |
| `admin_uids` | `[]` | User ids that may use `graphd-admin.sock` |
| `limits.max_message_bytes` | 4194304 | Largest message in either direction, 65536 to 67108864 |
| `limits.default_page_size` | 50 | Page size when a request gives none |
| `limits.max_page_size` | 500 | Larger requests are cut to this. At most 500 |
| `limits.max_deadline_ms` | 30000 | Longest time a call may take, whatever the client asks for |
| `limits.max_connections` | 256 | Open connections on each socket, 1 to 65536. One more is closed at once, and the log says so at most once a minute |
| `log.level` | `info` | `error`, `warn`, `info` or `debug` |

The configuration is read once. Restart the daemon to apply a change, including
a change to a provider manifest.

The limit on open files must cover both sockets, one connection for each
enabled source, and some for the store. With 1,000 sources and the defaults,
set it to at least 2,048 (`LimitNOFILE` in a systemd unit).

### Directory modes

The daemon refuses to start when its directories are open to users who have no
business there. The error names the setting, the path, the mode and the
command that corrects it.

| Directory | Refused when | Why |
| --- | --- | --- |
| `data_dir` | The group or others have any access | It holds the whole graph and the key that signs page tokens |
| `runtime_dir` | Others have any access | It decides who can reach a socket or put another one in its place |

Only the mode of the directory itself is checked. Access control lists and the
directories above it are not.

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

A path starts at the highest scope on the way to the resource from which the
caller sees everything down to it. Nothing above that scope appears in any
answer: no name, no identifier, and no sign that there is something.

```text
emea/lab:nodes/sw1    sees both scopes
lab:nodes/sw1         sees only lab
```

Two such starting scopes of one caller can have the same name. Both are then
written by their identifiers, such as `ks_01mb861sc7e4rssq96bcj4zf8m:nodes/sw1`,
and the name alone gives `NOT_FOUND`.

`ResolvePath` reads a path the same way, and accepts the identifier in place of
the name of any scope the caller may see. A hidden scope gives the same
`NOT_FOUND` as one that does not exist, by name and by identifier. A path
copied from a caller with other access can therefore fail. To refer to a
resource for everybody, use its id.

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

`store_writable` in the same answer is false after a commit failed and until
one succeeds. Reads continue meanwhile. A change that is refused for what it
contains does not affect it. `store_error` gives the class:

| `store_error` | Meaning | What to do |
| --- | --- | --- |
| `full` | The disk or the store is full | Free space. Writing resumes by itself |
| `readonly` | The store file cannot be written | Correct the owner, mode or mount |
| `locked` | Another process holds the store | Find it; only the daemon may open the store for writing |
| `damaged` | The store file is malformed | Stop the daemon and restore a backup |
| `io` | The system reported another error | Look at the system log and the disk |

The log has an `ERROR` line with the class when this begins, then at most one a
minute, and an `INFO` line when the store commits again.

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

## Upgrade of the store

The store has a schema version, now 2. A daemon that opens a store of version 1
migrates it at the start in one transaction; if that fails, the store is as it
was. A daemon refuses a store that is newer than it knows, so there is no way
back to an older daemon except a backup. Make one before the upgrade.

Version 2 keeps the times at which a source repeated a value. They are needed
when a late statement arrives for a time before the repeat. Version 1 did not
keep them, so for repeats from before the upgrade such a statement can still
give the value it gave in version 1.

## Connectors

The daemon runs one connector for each enabled source. It restarts the
connector when the source definition changes and stops it when the source is
disabled. A connector that ends by itself is started again after 1 second, then
after delays that double up to 60 seconds.

After a start of the daemon the connectors begin 3 milliseconds apart, so the
last of 1,000 sources begins to connect after 3 seconds.

A source has only the settings its connector declares. `UpsertSource` refuses
another name with `INVALID_ARGUMENT`. Some settings identify the device. They
and the kind of the connector cannot change once the source has reported
resources (`FAILED_PRECONDITION`): the graph would mix two devices. Create
another source instead.

| Connector | Settings | Identify the device |
| --- | --- | --- |
| `gnmi` | `target`, `node_name`, `origin` | `target` |

`GetSourceStatus` shows the state. Besides the error classes a connector
reports, the daemon itself sets these with `PHASE_DEGRADED`:

| `last_error` | Meaning | What to do |
| --- | --- | --- |
| `unsupported` | This build has no connector of the kind `Source.connector` names | Correct the name or use a build that has it |
| `ended` | The connector returned without being told to | Look for its last log lines; it is started again |
| `panic` | The connector hit a programming error | Report it; it is started again |

The status also says what the store could not take from the source:

- `unmodeled_properties` counts the properties whose last value did not fit the
  registered schema or could not be decoded. They have the state `UNMODELED`
  and no value. Everything else the source reported is stored.
- `last_refusal` gives the rule, the type and the property of the last refusal.
  It never contains a value or a key. A source can be live with a refusal. It
  is cleared by a complete snapshot without one, counted from the moment the
  source connected.
- `advertised_models` is what the device last advertised, and
  `advertised_at_ns` is when. Nobody has checked it.

A resource or relationship named by a key of more than 1,024 bytes is skipped
and reported in `last_refusal`. The rest of its batch is stored.

These states are written by one thread in the background. A state that is
replaced before it is written does not appear.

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
`Source.connector` uses, together with the names of its settings and of those
that identify the device. The factory receives a `ConnectorContext` with the
source, a sink that accepts only this source's batches, a status sink,
`credentials_dir` and a cancellation token. It runs on the daemon's async
workers: it must call the sink, which waits for the disk, on a blocking
thread. The status sink returns at once.
