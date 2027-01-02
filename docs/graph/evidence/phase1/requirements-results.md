# Phase 1 results by requirement

One row for every requirement with a phase 1 part in [requirements.md](../../requirements.md): what was observed on the candidate and where the evidence is. "Shown so far" means the part due in phase 1 is shown and later phases add to it. Assertion names such as `P1-DUR` are groups in the [acceptance result](round2/acceptance-result.json). Test file names are under `graphd/crates`. "Round reports" are the reviewer verdicts kept beside this file.

| ID | Result | Observed | Evidence |
| --- | --- | --- | --- |
| M-01 | shown so far | Branch `feat/kadupul-graph` from `main` at `e6e0c8e34`; no LTS ref moved; nothing pushed, released or deployed | `git log e6e0c8e34..`; ledger work log |
| M-02 | shown | Baseline revision, sources read and baseline check results recorded | [baseline.md](../../baseline.md) |
| M-03 | shown | Keep, replace, remove decision for every affected module | [baseline.md](../../baseline.md) |
| M-04 | shown so far | ADRs 0003 and 0005 marked superseded by 0018; 0006 is superseded in phase 2 | `docs/adr/README.md` |
| M-05 | shown so far | Round 1 security review found one disclosure caused by a ruling (SECURITY-1); rule 8 rewritten, requirement not amended. One residual channel recorded (ADR 0022, X-16a) | Round 1 and round 2 security reports; `P1-HIDE-*` |
| M-06 | shown | Every database is a disposable container, every device a local simulator | `P1-DB`, `P1-SIM`; harness source |
| C-02 | shown | `kadupul.graph.v1` defines each contract; golden fixtures round-trip in Rust and PHP | `kadupul-graph-conformance/tests/golden.rs`; `tests/Symfony/GraphContract` |
| C-04 | partly shown | The contract and store carry relationships with identity, direction and endpoint types, and store tests exercise them. No provider registers a relationship type yet and cardinality is not enforced; both are phase 2 | `kadupul-graph-store/tests/store.rs`; known limits |
| C-06 | shown | Reported configuration and observed state of one leaf are kept apart end to end | `P1-FACET`, `P1-PROP` |
| C-07 | shown so far | PRESENT, UNKNOWN, STALE, UNSUPPORTED, DELETED and UNMODELED stay distinct from the wire to the API | `WireToApiTest`; `P1-LIFE`, `P1-UNMODELED` |
| C-08 | shown | Identifiers are generated UUIDv7 values and unchanged across restart, rename and move | `P1-ID`, `P1-DUR`; round 1 architecture report |
| C-09 | shown so far | Aliases carry validity times; an old alias resolves at the earlier time | `V-08a`; store alias tests |
| C-11 | shown so far | Effective and recorded time stored; a late statement between repeated values no longer overrules confirmed evidence | `kadupul-graph-store/tests/history.rs`; `P1-TIME` |
| C-13 | shown so far | Interfaces are filed under the OpenConfig type whatever reports them; SNMP equivalence is phase 2 | Provider manifests; registry tests |
| C-16 | partly shown | The scenario uses only loopback endpoints and no cloud integration exists yet. Egress is not blocked or measured | `P1-SEC-NET`; gap recorded |
| C-17 | shown so far | One registry of providers, types and schema versions; provider and connector instance are separate. SDK and ModelRegistry disposition is in the matrix | `SchemaRegistry` tests; [baseline.md](../../baseline.md) |
| C-20 | shown | One scope hierarchy; location and attachment are not scopes | `kadupul-graph-store` scope tests; contract |
| C-22 | shown so far | Opaque identifiers, scoped paths from the caller's apparent root, time-bounded aliases | `P1-PATH`, `P1-HIDE-*`, `V-08a`; `tests/paths.rs` |
| C-23 | shown so far | A scope move changes access and no identifier | `V-08a`, `P1-HIDE-D` |
| C-24 | shown | Inheritance and deny precedence are deterministic | `P1-DENY`, `P1-ACCESS`; access property tests |
| C-27 | shown so far | Grant change, scope move and revocation apply on the next request; old page tokens are refused, also for another principal | `P1-REV`, `P1-AUTHZ`; `kadupul-graphd/tests/rpc.rs` |
| C-28 | shown | Parent membership, connectivity and tags grant nothing | Access tests; `P1-HIDE-C` |
| C-29 | shown | Five reference families with adopt, adapt or reject decisions and the test that holds each adopted pattern | [reference-designs.md](../../reference-designs.md) |
| O-06 | partly shown | `ietf.network/Node` is registered and an interface is filed under its node. Links, termination-point relationships and supporting layers are phase 2 | Provider manifests; registry tests |
| O-07 | shown so far | Keyed entries become resources and leaves typed properties; a value that does not fit is UNMODELED | `kadupul-gnmi` projection tests; `P1-PROP`, `P1-UNMODELED` |
| O-09 | shown | Rust gNMI client with TLS, Capabilities, Subscribe ON_CHANGE against the simulator and cross-checked with gnmic | `kadupul-gnmi` tests; `sim-interop` 9 of 9 |
| O-10 | shown | Source timestamps kept; advertised models recorded with name, organization and version and kept apart from returned data | `P1-TIME`, `P1-ADVERT` |
| O-11 | shown so far | An interrupted or partial snapshot deletes nothing; the assertion now runs after the stream is dropped | `P1-NODELETE`; round 1 TESTS-2 mutant |
| O-12 | shown | TLS always verified; credentials resolved at run time from owner-only files; no secret in store, logs, console or API | `P1-SEC-TLS`, `P1-SEC-CRED`, `P1-SEC-LOG` |
| O-15 | shown | 2^53+1, 2^63 and 2^64-1 are exact from the device to the API, before and after a kill | `P1-EDGE`; golden fixtures |
| T-01 | shown | One daemon binary and the Symfony application; no other process | Workspace manifest; `P1-BUILD` |
| T-02 | shown | Lockfiles committed, toolchain pinned, `unsafe_code = forbid` | `graphd/Cargo.lock`, `rust-toolchain.toml`, workspace lints |
| T-03 | shown | Protobuf over two Unix sockets with deadlines, limits and a connection cap; a late answer is DEADLINE_EXCEEDED | ADR 0019; `kadupul-graphd/tests/rpc.rs`, `blocked.rs` |
| T-04 | shown | One writer per fact; PHP never opens the graph store, Rust never writes grants | Contract authority table; round 1 architecture report |
| T-04a | shown so far | Collection, validation and storage are in Rust; identity, grants and the API are in PHP | Round 1 architecture report |
| T-05 | shown | The daemon enforces scope inside execution, checked without PHP | `kadupul-graphd/tests/rpc.rs`; round 1 architecture check 1 |
| T-06 | shown | SQLite chosen over redb by measurement | ADR 0020; [store-evaluation.md](../../store-evaluation.md) |
| T-07 | shown so far | Facts, evidence and aliases persisted; indexes by type, source, scope and time | `kadupul-graph-store/tests/store.rs` |
| T-08 | shown | Atomic commits, ordered positions, idempotency keys, checkpoints | `crash.rs`; `bench crash` 10 of 10 |
| T-11 | shown so far | Bounded queues, page and message limits, deadlines, connection cap; unavailable storage is logged and reported | `blocked.rs`, `status.rs`; `P1-STORE` |
| T-12 | shown | No acknowledged batch is lost or partial after SIGKILL | `crash.rs`; `bench crash` |
| T-20 | shown so far | Per-source phase, last success, last full sync, position, refusals and advertised models; reconciliation is phase 2 | `P1-INGEST`, `P1-ADVERT`; `status.rs` |
| X-01 | shown so far | Six read routes under `/v1/graph` with OpenAPI, the `/v1` error envelope and paging | `OpenApiContractTest`; `P1-READ` |
| X-05 | shown so far | The public routes are read-only; changes go through console commands on the administrative socket | `P1-ADMIN`, `P1-SEC-ADMIN`, `P1-SEC-WEB`; container walk test |
| X-09 | shown so far | Token, realm and scope grants enforced on every graph route | `P1-AUTHN`, `P1-AUTHZ`, `P1-ACCESS` |
| X-10 | shown so far | Visibility is applied before lookup, listing and paging | `P1-HIDE-*`; daemon access tests |
| X-11 | partly shown | Every commit records the principal and request id that caused it, and the administrative socket is separate. There is no interface to read those records yet, and separate service users were not exercised (one local user) | Store schema; `P1-SEC-ADMIN`; known limits |
| X-16 | partly shown | Read position and time selection on every successful route; nothing above the apparent root is disclosed. The position is store-wide (accepted, X-16a) | `P1-META`, `P1-HIDE-*`; ADR 0022 |
| P-01 | shown so far | Phase 1 is the only phase started | This ledger |
| P-01a | shown | Fresh clone, committed locks and pinned toolchains build the Rust binaries and the PHP application | `P1-BUILD`; clean-clone gate run |
| P-01b | shown | The simulator's interface is returned through Symfony before and after `kill -9` of the daemon | `P1-READ`, `P1-DUR` |
| P-02 | shown so far | Four implementers, one researcher, six reviewers a round; the lead integrated and verified | Ownership table; work log |
| P-03 | shown | Two families each round: Anthropic and OpenAI | Model table; verdict headers |
| P-04 | shown | Requirements (OpenAI) and implementation (Anthropic) reviewers ran A1 to A3 independently, each with expectations written first | Round reports |
| P-05 | shown so far | Plan, scenarios, controls and budgets recorded in `7515b0975`, before the implementation branches were merged | This ledger; `git log` |
| P-06 | shown so far | One worktree and branch per owner; the lead's direct edits are listed | Ownership table; work log |
| P-07 | shown per round | Candidate frozen; six fresh reviewers in parallel, none an author | Round tables |
| P-07a | shown per round | Each report gives the checks of its role | Round reports |
| P-08 | shown | This table | This file |
| P-09 | shown | An authorized operator reads the same interface before and after restart; an out-of-scope account gets 404 | `P1-READ`, `P1-DUR`, `P1-ACCESS` |
| P-10 | shown per round | Every report has commands, environment, oracle, result and a negative control | Round reports |
| P-11 | shown so far | Budgets recorded before measurement and unchanged; benchmark records give hardware, build, durability, load and repetitions | Performance table; `evidence/phase1` |
| P-11a | shown per round | Security report covers TLS, credentials, local RPC and scope denial | Round security reports |
| P-11b | shown per round | Performance report measures ingestion, reads, end-to-end latency, memory and restart | Round performance reports |
| P-12 | open until the gate | Six verdicts on one candidate with every finding disposed | Round tables |
| P-13 | shown so far | No review simulated. Checks that did not run are stated: power loss, benchmarks on Linux, the container image, SonarQube analysis until it was started by hand | Known limits |
| P-13a | shown so far | Work log entry per increment with what was run | Work log |
| V-06 | shown so far | Daemon killed during and after ingest; the same identifiers, values and positions return | `P1-DUR`; round 1 implementation check 4 |
| V-07a | shown so far | Hybrid 1's phase 1 part runs in the acceptance scenario | `V-08a` |
| V-08 | shown so far | Phase 1 part only, see V-08a | `V-08a` |
| V-08a | shown | Interface read by identifier and path; the parent move changes access and keeps identity; the earlier time returns the old path and alias | `V-08a` (9 assertions) |
| V-13 | shown so far | Golden fixtures, property tests for access and history, projection tests, fault tests; no reference-graph differential yet (phase 2) | `cargo test` 219; Pest graph tests |
| V-14 | shown | Repository checks kept and run, locally and on GitHub. Baselines changed only for new routes, the schema version, new tests and the graph route digests. The domain coverage gate was amended so that files with nothing to measure are not applicable and ignored code is counted; thresholds unchanged | Ledger, second pre-freeze table |
| V-15 | shown | The `Graph` workflow ran on GitHub for draft pull request 1838: the Rust job with the drift check and the end-to-end scenario both passed on Linux. The lead altered one generated file locally: the drift check named it and exited 1, and exited 0 again once restored. That negative control was not run on GitHub | Ledger, second pre-freeze table; `.github/workflows/graph.yml` |
| D-06 | shown so far | None of the excluded items is present | Round architecture reports |
| U-01 | shown so far | Fail-closed file and directory checks, setting allowlist, principal-bound tokens, no disclosure above the apparent root; one residual channel recorded; no compliance claim; no baseline named yet | Round security reports; ADR 0022 |
