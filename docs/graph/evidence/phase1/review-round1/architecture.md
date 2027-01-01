# Architecture review, phase 1
Verdict: CHANGES REQUESTED
Candidate: af02a4f775be
Reviewer: claude-opus-5-6 (Claude Opus 5.6, Anthropic)

Gating findings: ARCH-1, ARCH-2 and ARCH-3. All three are in the gNMI ingestion path and were reproduced by running the real connector against the real store. The overall design is sound: I found no fault in ownership, identity, access enforcement in the daemon or restart recovery.

## Coverage

**Request, traced in code.**
1. PHP side: `GraphResourceProvider`, `GraphApiCall`, `GetResource`, `SecurityGraphAccess::forCurrentCaller` (grants read fresh from MariaDB, disabled or locked accounts refused), `GrpcGraphReader`, `GrpcWebClient` (Unix socket).
2. Daemon side: `socket.rs` (peer uid), `service.rs get_resource`, `store/read.rs` (`view`, then `base`).
3. Back through `MessageMapper` and `GraphViews`.

The set of visible scopes is computed in the same SQLite read transaction as the lookup, and the row is filtered before any version, fact or alias is read.

**Event, traced in code.**
1. `connector.rs` (TLS, Capabilities, Subscribe), `project.rs`, `batch.rs`, a queue of 4, `supervisor.rs SourceSink`.
2. `store/apply.rs`: validation, then one immediate transaction for resource, alias, facts, journal, idempotency key and checkpoint.
3. Commit, position update, acknowledgement.

**Answers to the brief's questions.**

| Question | Answer | Basis |
| --- | --- | --- |
| One writer per fact | Yes. PHP never opens the graph store. Rust never writes grants. A connector can write only for its own source. Scopes and sources change only through the daemon's admin service. | Code |
| OpenConfig fidelity | `mtu` (uint16), `ifindex` (uint32), `last-change` (timeticks64, nanoseconds since the epoch), `oper-status` and `loopback-mode` (7 values each) match the pinned upstream YANG. Exceptions: ARCH-2, ARCH-3. | Inspection against upstream files |
| Stable identity | Every id is a generated UUIDv7; none is derived from a name, key, address or path. Scope rename or move changes no id. An interface renamed on the device becomes a new resource, because gNMI reports a delete and a new entry; reconciliation is phase 2. | Code |
| Times | Both are stored, from the right clocks: the source timestamp (clamped to the commit) and the daemon's commit time. Exceptions: ARCH-4, ARCH-5. | Code and execution |
| Permission enforcement | Inside the daemon, before lookup, list and paging. Page tokens are bound to the grants. | Code and execution |
| Recovery | A change is durable when `apply` returns (WAL, `synchronous=FULL`, `fullfsync`). After a crash between commit and acknowledgement, the repeated batch matches its stored idempotency key and is not applied twice. | Code; SIGKILL after an acknowledged change was executed, the commit-to-acknowledgement window was not |
| Phases 2 to 5 | Nothing needs a rewrite. Retirement needs an additional per-resource generation record (ARCH-6). ARCH-4 loses evidence that phase 2 cannot recover. | Code |
| Avoidable complexity | None that I would remove. | Judgment |

**Adopted patterns spot-checked in `reference-designs.md`.**

| Pattern | Primary source | Code or test | Result |
| --- | --- | --- | --- |
| `config` and `state` kept separate | `openconfig-interfaces.yang` | `Facet`; acceptance P1-PROP returns both `mtu` facets for Ethernet1 | Holds |
| `sync_response` ends the initial enumeration | gNMI 3.5.2.3 | `ScanMarker`; acceptance P1-NODELETE: a dropped stream and a missing sync leave both interfaces ACTIVE | Holds |
| Removal is an explicit `delete` path | gNMI 3.5.2.3 | `ResourceChange::Delete`, `PropertyValue::Deleted`; acceptance P1-LIFE and P1-FACET | Holds for the tested order only; see ARCH-2 |

**Not examined in depth:** PHP presentation details, performance budgets, packaging, CI wiring, the admin console commands.

## Checks executed

### 1. The daemon itself hides what no grant reaches; clocks; restart
- Requirement IDs: C-11, C-24, X-09, X-10, T-08, scenarios A2, A3, A7.
- Environment and tool versions: macOS 27.3, rustc 1.98.0, system Python 3, debug build of the candidate.
- Command or interaction (exact): `python3 -I /private/tmp/claude-501/s/447677073354/scratchpad/review/p1/architecture/scratch/daemon_access.py`. It starts `kadupul-gnmi-sim` and `kadupul-graphd`, and calls the daemon's sockets with hand-encoded protobuf and gRPC-Web. No PHP and no generated code is involved.
- Fixture and seed: `tests/graph/scenarios/phase1.json`; scopes `site`, `site/lab` and `other`; source in `lab`. No random seed; ids and the simulator password are generated per run.
- Expected result and how you derived it (the oracle): From the contract (hidden and absent are alike; deny wins; no grant means no access), each read that no allow reaches must give exactly the answer for an absent id (gRPC status 5), and an empty list with no page token. From the scenario file, the first change must have effective time 1780315200 s plus one 1 s step. After SIGKILL the resource message must be byte-identical.
- Actual result and exit status: all assertions passed, exit 0. No grants, no `AccessContext`, another scope, a parent allow without inherit, and an inherited deny over a direct allow all gave status 5 with the same message as the absent id. The read socket answered an admin call with 12 (UNIMPLEMENTED).
- Negative control (what you changed, what happened): In `read.rs` line 421 I made the scope filter always true and rebuilt. Six checks failed, each returning the full resource, exit 1. The list checks still passed, because listing filters by scope separately. I restored the file, rebuilt, and the run passed again with exit 0. A first attempt at this control did not compile and so ran the old binary; I discarded it.
- Output saved at: `/private/tmp/claude-501/s/447677073354/scratchpad/review/p1/architecture/scratch/daemon_access.log`, `daemon_access_negative.log` and `daemon_access_restored.log` in the same directory.

### 2. Connector against the real store: deletes, refused batches, node name
- Requirement IDs: O-09, O-11, C-07, C-11, scenario A5, contract "gNMI" and "Identity".
- Environment and tool versions: as check 1.
- Command or interaction (exact): `cargo test --offline -p kadupul-gnmi arch -- --nocapture --test-threads=1`, with my test module placed at `graphd/crates/kadupul-gnmi/src/tests/arch.rs`, `mod arch;` added to `tests/mod.rs`, and `kadupul-graph-store` and `kadupul-graph-proto` added as dev-dependencies.
- Fixture and seed: scripted gNMI notifications through the crate's own TLS test server into a temporary store with the shipped manifests. No seed.
- Expected result and how you derived it (the oracle): From the contract and gNMI 3.5.2.3: a deleted list entry stays `DELETED`; deleting a leaf never creates an interface; a source whose data was refused does not report `LIVE` while serving the old value; one unusable value does not hide a device; a changed `node_name` is applied.
- Actual result and exit status: 3 passed, 5 failed, exit non-zero. The failures are ARCH-1, ARCH-2 (two cases), ARCH-3 and ARCH-5.
- Negative control (what you changed, what happened): Three paired controls differ only in the triggering input, and passed: an entry delete alone (`DELETED`), `loopback-mode` `"NONE"` instead of `false` (3 resources, `LIVE`), and a node rename with the same notification order (renamed).
- Output saved at: `/private/tmp/claude-501/s/447677073354/scratchpad/review/p1/architecture/scratch/connector.log`; test source `connector_arch.rs` in the same directory.

### 3. Effective-time history against the definition
- Requirement IDs: C-11.
- Environment and tool versions: as check 1.
- Command or interaction (exact): `cargo test --offline --locked -p kadupul-graph-store --test arch_review -- --nocapture --test-threads=1`, with my file placed in `graphd/crates/kadupul-graph-store/tests/`.
- Fixture and seed: value 1 at 10, repeated at 50, value 2 at 80, then value 3 arriving late for 30. No seed.
- Expected result and how you derived it (the oracle): The value at T is the latest statement not after T. This is the definition in the module's own test reference, which I reimplemented. At 55 that is value 1.
- Actual result and exit status: at 55 the store returned 3. Times 15, 35, 85 and the present were right. 1 passed, 1 failed, exit non-zero.
- Negative control (what you changed, what happened): The same sequence without the statement at 80 passed at all five times, so the check accepts correct behavior and the intervening change is the trigger.
- Output saved at: `/private/tmp/claude-501/s/447677073354/scratchpad/review/p1/architecture/scratch/temporal.log`; test source `arch_review.rs` in the same directory.

### 4. Supplied acceptance run
- Requirement IDs: scenarios A1 to A7.
- Environment and tool versions: as check 1, plus PHP 8.4.25, Python 3.12.12, Docker 29.10.2.
- Command or interaction (exact): `tests/graph/bin/acceptance phase1`, in the unmodified clone.
- Fixture and seed: the shipped scenario.
- Expected result and how you derived it (the oracle): The expectations are the candidate's own, so this is supporting evidence and not an independent oracle.
- Actual result and exit status: 132 assertions, 0 failed, 0 steps not run, exit 0. The result file names the candidate commit and no uncommitted changes.
- Negative control (what you changed, what happened): none for this run.
- Output saved at: `/private/tmp/claude-501/s/447677073354/scratchpad/review/p1/architecture/scratch/acceptance.log`.

### 5. Manifest against upstream YANG
- Requirement IDs: O-09, O-10.
- Environment and tool versions: inspection of files fetched from `openconfig/public` at 966c94ea195b.
- Command or interaction (exact): manual comparison of `graphd/providers/openconfig.interfaces.json` with the fetched modules.
- Fixture and seed: none.
- Expected result and how you derived it (the oracle): types, units and enumerations as the upstream modules define them.
- Actual result and exit status: `mtu`, `ifindex`, `last-change`, `oper-status`, `loopback-mode` and the module revision match.
- Negative control (what you changed, what happened): none; this was an inspection.
- Output saved at: `/private/tmp/claude-501/s/447677073354/scratchpad/review/p1/architecture/scratch/src/` (the upstream files).

## Findings

### ARCH-1
- ID: ARCH-1
- Severity: major (gating)
- Location: `graphd/crates/kadupul-gnmi/src/connector.rs:234-263` (`write`)
- Expected: When the store refuses data, the source reports the error (contract, "Identity": "the second observation is refused and its source reports the error") for as long as the refused data is missing.
- Observed: The source reports `DEGRADED` once. The next accepted batch reports `LIVE` and clears `last_error`. The refused data is not sent again until the next reconnection.
- Reproduction or reasoning: Test `r1_a_refused_resync_is_not_reported_live`. After a reconnect, the snapshot says eth0 is `DOWN` and contains one unknown enum value for eth1. The whole batch is refused. One later MTU update is accepted, and the final state is `PHASE_LIVE`, no error, eth0 `UP`. An operator sees a healthy source and a wrong interface state, with no end time.
- How to verify a fix: That test passes. `LIVE` should return only after a complete, accepted resynchronization.

### ARCH-2
- ID: ARCH-2
- Severity: major (gating)
- Location: `graphd/crates/kadupul-gnmi/src/project.rs:184-209` (`delete`, the `Container` and `Leaf` arms)
- Expected: An explicitly deleted interface stays `DELETED` (contract "gNMI", A5, C-07). Deleting a leaf creates nothing.
- Observed: A leaf or container delete is sent as an upsert of the interface. In a notification after the entry's delete, it sets the lifecycle back to `ACTIVE`. For an interface never seen, it creates an `ACTIVE` one.
- Reproduction or reasoning: Tests `d1_...` (lifecycle 1, expected 2) and `d2_...` (a resource `ghost` appears). gNMI allows deletes per leaf or at a branch (3.5.2.3) and does not guarantee timestamp order, so a target may send both in separate notifications. The existing guard covers one notification only. Container deletes share the code path; I ran only the leaf case.
- How to verify a fix: Both tests pass, plus a container variant, and a real re-creation through an update still makes the interface `ACTIVE`.

### ARCH-3
- ID: ARCH-3
- Severity: major (gating)
- Location: `graphd/crates/kadupul-gnmi/src/value.rs:74-76`; `graphd/providers/openconfig.interfaces.json` (`loopback-mode`); `validate` in `graphd/crates/kadupul-graph-store/src/apply.rs:143`
- Expected: The code says it supports the older boolean `loopback-mode` ("Older model releases define loopback-mode as a boolean"). The contract says the daemon refuses "an observation" it cannot accept.
- Observed: The connector emits a boolean, the manifest registers only an enum, and the store refuses the entire batch, up to 500 resources. In the test the device ingested nothing: 0 resources instead of 3, `DEGRADED`, `protocol`. One unknown enum value has the same effect, as ARCH-1 shows.
- Reproduction or reasoning: Test `l1_...`. The control with `"NONE"` passes. Upstream changed the leaf from boolean to an enumeration in revision 2022-10-25, so devices with older models can send it.
- How to verify a fix: The test gives 3 resources, with `loopback-mode` mapped or omitted and counted. A test with one unknown enum value keeps the other interfaces.

### ARCH-4
- ID: ARCH-4
- Severity: minor (not gating; fix before phase 2 opens history reads)
- Location: `graphd/crates/kadupul-graph-store/src/apply.rs:1125-1127` and `1271-1275`; `graphd/crates/kadupul-graph-store/src/timeline.rs`
- Expected: The value at T according to current evidence is the latest statement not after T.
- Observed: When a row is split, its earlier part loses its confirmation time. A statement that arrives later for an earlier time then overrules evidence that was already confirmed.
- Reproduction or reasoning: Check 3. The property test covers only values that do not repeat, so the gap is partly disclosed by its name. The lost confirmation time is not kept in the split row, so a later read-side fix cannot restore it there.
- How to verify a fix: Check 3 passes, and the property test compares history with the definition for repeating values.

### ARCH-5
- ID: ARCH-5
- Severity: minor (not gating)
- Location: `graphd/crates/kadupul-gnmi/src/batch.rs:71-99` (`add_node`)
- Expected: A changed `node_name`, which is Kadupul configuration, takes effect from the time of the change.
- Observed: The node takes the timestamp of whichever interface notification arrives first. If that is older than the node's last confirmed time, the new name is recorded as past history and the node keeps its old name.
- Reproduction or reasoning: Test `n1_...`: the node stays "Leaf One" after a reconnect as "Leaf Two" when the notification order differs.
- How to verify a fix: Both `n0_...` and `n1_...` give "Leaf Two".

### ARCH-6
- ID: ARCH-6
- Severity: note
- Location: documents and comments that disagree with the code
- Expected: Decisions and contracts describe the running code.
- Observed:
  - `graphd/crates/kadupul-graph-core/src/observation.rs:161` says the engine records which resources each generation reported. Only the source's generation is stored. Phase 2 retirement needs that record; it can be added without a rewrite.
  - `docs/graph/reference-designs.md` says "Tests are still to be written", and lists "no new version for an unchanged value" as planned for phase 2. Tests exist and the behavior is implemented.
  - `graphd/proto/kadupul/graph/v1/common.proto:89` defines `RETIRED` only as missing from a complete scan. The contract also uses it for an alias taken over by a new incarnation.
  - `docs/adr/0019-graph-rpc-transport.md:48` says a compromised web process cannot reach admin commands. That is true only if the web user differs from the daemon's user and is left out of `admin_uids`, as `docs/graph/graphd.md` explains. The ADR should state the condition.
- Reproduction or reasoning: reading.
- How to verify a fix: reading.

## Limitations
- Everything ran against simulators and scripted servers. I do not know how often real devices send the sequences in ARCH-1 to ARCH-3.
- The crash between commit and acknowledgement was checked by reading. I executed SIGKILL only after an acknowledged change.
- SIGKILL tests process loss. Power loss was not tested.
- ARCH-2 was run for leaf deletes only, ARCH-4 for a property only; the container and header paths were read.
- I did not run the full Symfony suite, the deptrac rules or the benchmarks.
- I removed my test files and edits from the clone. Besides the untracked `tests/vendor`, it matches the candidate commit. I left no process or container running; containers of other reviewers were not touched.

## Recommendations (not binding)
- Validate each observation separately, accept the good ones, and report the refused ones as a count and error class on the source. This would limit the damage in both ARCH-1 and ARCH-3.
- Add the store as a dev-dependency of the connector's tests. I reproduced all three gating findings by running the two together.
- Plan retention for `applied_batch` and `admin_request` with the phase 2 retention work; I found no compaction for either.
