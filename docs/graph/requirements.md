# Kadupul Graph requirements

Every requirement in the [product brief](brief.md) has a stable ID here, the
phase that delivers it, and how it is shown. IDs are never reused. The
requirements reviewer checks this table against the brief at every phase.

Status is one of `scheduled` (its phase has not been gated), `met` (shown on
the gated candidate, evidence in the [ledger](ledger.md)), `partial` (the part
due so far is shown, the rest is scheduled) or `open` (due and not shown). A
requirement spanning phases lists each phase; it is `partial` until the last.

Columns: **Src** is the brief section. **Ph** is the delivery phase.

## 1. Mandate

| ID | Src | Requirement | Ph | Shown by | Status |
| --- | --- | --- | --- | --- | --- |
| M-01 | 1 | Work on a main-based branch; LTS untouched; no user data destroyed, no release published, no live infrastructure changed | 1-5 | `git` history of the branch; ledger | partial |
| M-02 | 1 | Baseline traced: working paths separated from proposed designs, baseline checks recorded | 1 | [baseline.md](baseline.md) | scheduled |
| M-03 | 1 | Keep/replace/remove matrix recorded | 1 | [baseline.md](baseline.md) | scheduled |
| M-04 | 1 | Conflicting earlier decisions superseded by new ADRs in the repository's format | 1-5 | `docs/adr` index | scheduled |
| M-05 | 1 | Access controls are never silently weakened | 1-5 | Security review each phase | scheduled |
| M-06 | 1 | Only disposable databases and local simulators are used | 1-5 | Acceptance harness | scheduled |
| M-07 | 1 | Clean install and development reset procedure | 5 | Documented commands, run by the requirements reviewer | scheduled |
| M-08 | 1 | Intentional breaks, retained capabilities and removed features documented | 5 | Breaking-changes list | scheduled |
| M-09 | 1 | Redundant implementations removed once a verified replacement exists; one authoritative implementation per responsibility | 3-5 | Keep/replace/remove matrix closed out | scheduled |

## 2. Platform contract

| ID | Src | Requirement | Ph | Shown by | Status |
| --- | --- | --- | --- | --- | --- |
| C-01 | 2 | A new application discovers types, navigates relationships, inspects evidence, reads current and historical state and follows changes using published contracts only | 4 | Independent client example | scheduled |
| C-02 | 2 | Versioned contracts for resource, relationship, schema, source, observation, identity and permission scope | 1 | `kadupul.graph.v1`; golden fixtures | scheduled |
| C-03 | 2 | Versioned contracts for metric series, event, incident and policy | 3 | Contract additions; golden fixtures | scheduled |
| C-04 | 2 | Relationships have stable IDs, direction, endpoint constraints, cardinality, properties, provenance and lifecycle; parallel edges and cycles work | 1-2 | Store tests; registry validation | scheduled |
| C-05 | 2 | Ownership, deletion, retention and conflict rules defined for each fact | 2 | Contract; reconciliation tests | scheduled |
| C-06 | 2 | Desired config, reported config, observed state and derived conclusions are separate | 1 | Facet tests; acceptance phase 1 | scheduled |
| C-07 | 2 | Unknown, stale, unsupported and explicitly deleted are distinct states end to end | 1-2 | Golden fixtures; API tests | scheduled |
| C-08 | 2 | Opaque stable IDs scoped to the installation; no hostname, IP, ifIndex, YANG key or path establishes identity | 1 | ID tests; restart test | scheduled |
| C-09 | 2 | Time-bounded aliases for source identifiers | 1-2 | Alias tests | scheduled |
| C-10 | 2 | Renames, index reuse, hardware replacement, duplicates, contested identities, merge and split handled with auditable evidence; ambiguity visible; no automatic merge across isolation boundaries | 2 | Phase 2 demonstration against a hand-authored timeline | scheduled |
| C-11 | 2 | Effective time and recording time recorded; both historical questions answerable | 1-2 | Store tests (1); history API (2) | scheduled |
| C-12 | 2 | As-of reads, change history and graph diffs with documented retention; explicit history-unavailable outside retention | 2 | History tests | scheduled |
| C-13 | 2 | OpenConfig is the semantic authority for network concepts however discovered; envelope stays provider-neutral | 1-2 | Registry; SNMP equivalence | scheduled |
| C-14 | 2 | Explicit versioned bindings; partial, derived and unmapped fields documented; no manufactured YANG values; virtual network, VRF and physical path never conflated | 2 | Support matrix; cloud mapping tables | scheduled |
| C-15 | 2 | Services, platforms and owners exist without a YANG model | 2-3 | Service/owner schema | scheduled |
| C-16 | 2 | A local network installation works offline with every cloud integration disabled | 1, 5 | Acceptance with no network egress | scheduled |
| C-17 | 2 | One registry for provider namespaces, resource types, relationship types and schema versions; provider and connector instance are distinct | 1-2 | `SchemaRegistry`; manifests | scheduled |
| C-18 | 2 | Registry records schemas, API versions, lifecycle rules, minimum permissions, discovery modes, metric bindings, health rules and read operations; machine-readable discovery, compatibility checks, deprecation policy, conformance tests | 2 | Manifest schema; conformance suite | scheduled |
| C-19 | 2 | A third-party type is added and upgraded without editing core code or losing historical interpretation | 2, 5 | Third-party example | scheduled |
| C-20 | 2 | One administrative hierarchy for inherited access and policy; location, attachment and ownership are relationships | 1 | Scope tests | scheduled |
| C-21 | 2 | Native account, subscription, folder, project, region and resource-group membership imported without forcing one nesting order | 2 | Cloud adapter tests | scheduled |
| C-22 | 2 | Canonical opaque IDs, scoped human-readable paths and a time-bounded alias index qualified by provider, partition, authority, scope, type and incarnation | 1-2 | Path and alias tests | scheduled |
| C-23 | 2 | A move changes effective permission, not identity; a replacement reusing a name does not inherit history; references are distinct from same-resource assertions | 1-2 | Hybrid test 1; reconciliation tests | scheduled |
| C-24 | 2 | Deterministic scope inheritance and deny precedence | 1 | Access tests incl. property tests | scheduled |
| C-25 | 2 | Source ACL intersection, tag provenance and policy exceptions | 2-3 | Security review phases 2-3 | scheduled |
| C-26 | 2 | Sharing a saved definition is separate from access to its results | 4 | Saved-query tests | scheduled |
| C-27 | 2 | Decisions invalidated on role change, scope move and revocation; current access rechecked for historical reads and cached answers | 1-2, 4 | Token refusal test (1); history (2); caches and cursors (4) | scheduled |
| C-28 | 2 | Parent membership, connectivity and shared tags never grant access | 1 | Access tests | scheduled |
| C-29 | 2 | Reference designs consulted; adopted, adapted and rejected patterns recorded with implementation and test | 1 | [reference-designs.md](reference-designs.md) | scheduled |

## 3. OpenConfig

| ID | Src | Requirement | Ph | Shown by | Status |
| --- | --- | --- | --- | --- | --- |
| O-01 | 3 | Upstream OpenConfig release or commit, module revisions, namespaces, dependency closure, checksums and license notices pinned | 2 | Pin file; CI check | scheduled |
| O-02 | 3 | Maintained YANG tooling at build time resolves imports, includes, augments, identities, typedefs, leafrefs, keys, deviations and units; no hand-written compiler | 2 | Generation script | scheduled |
| O-03 | 3 | Deterministic schema artifacts used by both languages; offline runtime; regeneration instructions, schema diffs, CI drift check | 2 | Artifacts; CI job | scheduled |
| O-04 | 3 | Tested profile: interfaces and subinterfaces, counters and operational state, platform components, LLDP neighbors, network instances, BGP peers | 2 | Profile tests | scheduled |
| O-05 | 3 | Exact support matrix of modules, paths, types, mappings and limitations; no claim for untested paths | 2 | Support matrix checked against tests | scheduled |
| O-06 | 3 | RFC 8345 nodes, links, termination points and supporting layers where applicable; Kadupul extensions in their own namespaces | 1-2 | Registry | scheduled |
| O-07 | 3 | Projection rules: keyed entries to resources, leaves to typed properties, resolved references to relationships, counters to series, notifications to evidence or events; no vertex per container or sample | 1-3 | Projection tests | scheduled |
| O-08 | 3 | LLDP as directional observations; chassis and port identity reconciled; one-sided versus corroborated adjacency; stale evidence expires; conflicting claims kept; a link proves neither traffic nor dependency | 2 | LLDP tests | scheduled |
| O-09 | 3 | Real read-only Rust gNMI client against a local standards-compatible simulator: Capabilities, Get, Subscribe, structured paths, prefix, origin, target, keyed lists, typed values, JSON_IETF, sync boundaries, deletes, partial updates, reconnection, resynchronization | 1 | Client tests; simulator interop evidence | scheduled |
| O-10 | 3 | Source timestamps preserved; advertised distinguished from verified support | 1 | Acceptance phase 1 | scheduled |
| O-11 | 3 | No mass deletion inferred from an interrupted or partial snapshot | 1-2 | Interrupted-stream test | scheduled |
| O-12 | 3 | TLS verified; credential references resolved at run time; no secrets in graph data | 1 | Security review phase 1 | scheduled |
| O-13 | 3 | Second provider: SNMP IF-MIB with high-capacity counters against a local simulator | 2 | SNMP tests | scheduled |
| O-14 | 3 | Equivalent observations map to one interface and series when evidence warrants; mixed-provider fallback, disagreement, freshness, protocol switching, deduplication tested | 2 | Equivalence tests | scheduled |
| O-15 | 3 | Unsigned 64-bit values exact across Rust, PHP, JSON and storage, above PHP_INT_MAX | 1 | Shared golden fixtures | scheduled |
| O-16 | 3 | Counter wraps, resets, discontinuities, unit conversion and missing data covered | 3 | Counter tests | scheduled |

## 4. Runtime

| ID | Src | Requirement | Ph | Shown by | Status |
| --- | --- | --- | --- | --- | --- |
| T-01 | 4 | Modular Rust workspace, one deployable `kadupul-graphd`, plus the Symfony application; processes split only for measured reasons | 1 | Workspace | scheduled |
| T-02 | 4 | Maintained dependencies, lockfiles, pinned toolchains, safe first-party Rust | 1 | `Cargo.lock`, `rust-toolchain.toml`, `unsafe_code = forbid` | scheduled |
| T-03 | 4 | Versioned Protobuf over a local Unix socket, or a documented alternative, with typed contracts, deadlines, cancellation, message limits, error mapping, compatibility tests; no FFI, no per-request daemon start | 1 | ADR 0019; RPC tests | scheduled |
| T-04 | 4 | Authority defined for every write; PHP and Rust never mutate the same fact | 1 | Contract authority table; architecture review | scheduled |
| T-05 | 4 | Authorized scope enforced inside execution as well as at the public boundary | 1 | Daemon access tests | scheduled |
| T-06 | 4 | Durable store chosen on measured workload, crash safety, packaging, memory and operating cost; single node | 1 | ADR 0020; store evaluation | scheduled |
| T-07 | 4 | Facts, evidence, aliases and corrections persisted; forward and reverse adjacency; indexes by type, source, scope and time | 1-2 | Store tests | scheduled |
| T-08 | 4 | Atomic commits, durable ordered change positions, idempotency keys, checkpoints | 1 | Crash and replay tests | scheduled |
| T-09 | 4 | Deterministic rebuild of derived state | 2, 5 | Rebuild digest comparison | scheduled |
| T-10 | 4 | Transactional outbox where changes cross storage boundaries; acknowledgement, retry, ordering, compaction specified; recovery after crash between commit and delivery, interrupted rebuild, duplicate replay | 2-3 | Recovery tests | scheduled |
| T-11 | 4 | Queues, traversal work, result size and memory bounded; backpressure, timeouts, shutdown, unavailable storage, disk exhaustion and stale indexes handled explicitly | 1-5 | Limit tests each phase | scheduled |
| T-12 | 4 | An uncommitted change is never acknowledged as durable | 1 | Crash test | scheduled |
| T-13 | 4 | Samples kept in a time-series backend behind a port; one real backend reusing RRD; Rondo replaceable | 3 | Series port; RRD adapter | scheduled |
| T-14 | 4 | A graph outage neither loses measurements silently nor creates duplicate writers | 3 | Outage test | scheduled |
| T-15 | 4 | Durable journal and versioned configuration items per resource with attributes, edge IDs, API and schema versions, tags, times, revision, prior revision, operation, diff, correlated events | 2 | Journal tests | scheduled |
| T-16 | 4 | Actor, tool and change-request attribution only with evidence; correlation distinguished from causation; sensitive fields redacted before persistence | 2-3 | Journal and redaction tests | scheduled |
| T-17 | 4 | Retention configurable by data class; replay anchors survive compaction; expiry tested | 2, 5 | Retention tests | scheduled |
| T-18 | 4 | Rows, adjacency, text search, history, aggregates and series references through the same IDs, access decisions and read position; derived indexes rebuildable | 4 | Query tests | scheduled |
| T-19 | 4 | Full-text search and indexed filtering; Rust-native baseline benchmarked against Arrow/DataFusion; Tantivy evaluated; dependencies adopted only for shown benefit; index memory, ingest cost, recovery, latency documented | 4 | Benchmark report | scheduled |
| T-20 | 4 | Incremental ingestion plus scheduled authoritative reconciliation; per-source coverage, last full scan, checkpoint, last applied position, freshness recorded | 1-2 | Source status (1); reconciliation (2) | scheduled |
| T-21 | 4 | Snapshot-to-delta handoff with a high-water mark, idempotent overlap replay, gap reconciliation, generation-staged scans | 2 | Reconciliation tests | scheduled |
| T-22 | 4 | Retirement only after a complete scan of the same scope and types with source-specific grace; permission loss, throttling, partial pagination and connector retirement are not deletion; corroborating evidence kept | 2 | Hybrid test 2 | scheduled |

## 5. Integration

| ID | Src | Requirement | Ph | Shown by | Status |
| --- | --- | --- | --- | --- | --- |
| I-01 | 5 | Inventory, AssetManagement, ModelRegistry, Monitoring, Collection, Telemetry, Graphing, IdentityAccess, alerts, Automation and API/MCP each integrated or consolidated into a named replacement; no competing identity registry or disconnected dependency graph | 3-5 | Matrix closed out | scheduled |
| I-02 | 5 | Metric charts stay distinct from resource traversal | 3-4 | Architecture review | scheduled |
| I-03 | 5 | One interface carried through discovery, schema verification, resolution, policy selection, plan, normalization, storage binding, real write, chart, threshold, incident, affected service | 3 | Phase 3 demonstration | scheduled |
| I-04 | 5 | The v2 gNMI plan fixture reused or superseded | 3 | Plan contract | scheduled |
| I-05 | 5 | One active writer per series or storage field, also during failover; a late former writer cannot overwrite | 3 | Writer tests | scheduled |
| I-06 | 5 | Connector contract and manifest: schemas, minimum permissions, source ownership, full and incremental sync, checkpoints, tombstones, retry, health | 2 | Connector SDK | scheduled |
| I-07 | 5 | gNMI and SNMP providers, a service-catalog import connector, and a runnable third-party example using published contracts only; no graph-core change for a new connector | 2 | Examples | scheduled |
| I-08 | 5 | Directional dependencies with ALL, ANY and quorum | 3 | Dependency tests | scheduled |
| I-09 | 5 | Bounded neighborhoods, path explanations, reverse dependencies, impact analysis, ranked probable causes using time, evidence, collector health, redundancy, maintenance | 3 | Impact tests | scheduled |
| I-10 | 5 | Terminates on cycles; unknown distinguished from healthy; individual alerts preserved and correlation explained; no outage inferred from adjacency alone | 3 | Impact tests | scheduled |
| I-11 | 5 | Azure Resource Graph slice: VM, NIC, subnet, virtual network across scoped subscriptions; native IDs, resource group, references, tags, a change record | 2 | Adapter tests over a local stub | scheduled |
| I-12 | 5 | Google Cloud Asset Inventory slice: instance, embedded interface, subnetwork, network across projects; full resource name, ancestry, attachment references; edges from documented fields | 2 | Adapter tests over a local stub | scheduled |
| I-13 | 5 | AWS Config slice: instance, network interface, subnet, VPC across accounts and regions; account, region, item revisions, capture time, recording status, relationships, events | 2 | Adapter tests over a local stub | scheduled |
| I-14 | 5 | Each adapter: native client with opt-in credentials, replayable importer, local protocol stub exercising the real client, mapping table; pagination, bounded-backoff retries, rate limits, scoped checkpoints, deletion, version drift, lost-change recovery; upstream contracts verified and sanitized fixtures pinned | 2 | Adapter tests | scheduled |
| I-15 | 5 | No cloud provisioning, mutation or paid dependency; real-account tests optional and separately authorized | 2 | Security review phase 2 | scheduled |
| I-16 | 5 | Cloud inventories connect to OpenConfig interfaces and services only through explicit attachment, routing or declared evidence; unresolved endpoints supported; physical, logical, declared and observed layers separate; no dependency inferred from matching IPs, tags or region | 2-3 | Hybrid tests 2-3 | scheduled |
| I-17 | 5 | OpenTelemetry trace import example with a freshness window | 3 | Import test | scheduled |
| I-18 | 5 | Service health, deployment changes and incidents shown on the same topology | 3-4 | Explorer | scheduled |
| I-19 | 5 | Versioned scoped policies: typed selectors, inherited defaults, exceptions, reason, evidence; incremental evaluation compared with full recomputation | 3 | Policy tests | scheduled |
| I-20 | 5 | Policy examples: independent uplink targets, missing service ownership, drift from intent, automatic monitoring-plan selection; compliant, noncompliant, unknown, not applicable distinct; no second writer activated silently | 3 | Policy tests | scheduled |
| I-21 | 5 | Bounded what-if overlay on a pinned revision: hypothetical loss, restoration, proposed changes; real dependency and policy evaluation reused; affected services, remaining paths, uncertainty, evidence | 3 | Overlay tests | scheduled |
| I-22 | 5 | Overlays isolated by caller and scope, expire, and leave live facts, series, notifications and assignments unchanged; outcomes labelled simulated | 3 | Overlay side-effect test | scheduled |

## 6. Experience

| ID | Src | Requirement | Ph | Shown by | Status |
| --- | --- | --- | --- | --- | --- |
| X-01 | 6 | One versioned API with OpenAPI, consistent errors, stable pagination, filtering, field selection, schema discovery, resource reads | 1, 4 | OpenAPI contract test (1 subset; 4 complete) | scheduled |
| X-02 | 6 | Relationships, bounded traversal, series references, history, diffs, impact, resumable delta reads | 2-4 | API tests | scheduled |
| X-03 | 6 | Route and migration table where `/v1` routes are replaced | 4 | Route table | scheduled |
| X-04 | 6 | Generated or contract-tested client and a working example that discovers a service, follows dependencies and resumes from a cursor | 4 | Client example | scheduled |
| X-05 | 6 | Public v1 is read-only; changes go through authenticated internal commands | 1-5 | Route inventory; admin socket test | scheduled |
| X-06 | 6 | MCP read tools over the same application services | 4 | MCP tests | scheduled |
| X-07 | 6 | Graph Explorer linked from device, chart and incident views: search, progressive expansion, details, evidence, freshness, direction, time slider, before/after, impact explanation | 4 | Browser tests | scheduled |
| X-08 | 6 | Accessible table equivalent, keyboard navigation, clear empty, stale, partial and unavailable states; never the whole graph in the browser | 4 | Browser and accessibility tests | scheduled |
| X-09 | 6 | Account, object, field, relationship and source permissions on every interface; scope from trusted identity; revocation revalidated | 1, 4 | Security review phases 1 and 4 | scheduled |
| X-10 | 6 | Visibility applied before traversal, ranking, aggregation, caching and pagination; hidden intermediates, history, inferred relationships, cursors, counts, exports and explanations protected; incomplete analysis reported without disclosure | 1, 4 | Parity tests | scheduled |
| X-11 | 6 | Audit events, request correlation, least-privilege service identities, source ACL changes | 1-5 | Audit tests; socket split | scheduled |
| X-12 | 6 | Versioned typed query representation with inventory pipelines and rooted topology patterns compiled to one authorized plan; traverse then group by owner; budgets, cancellation, deterministic order | 4 | Query engine tests | scheduled |
| X-13 | 6 | Structured client and Explorer builder with readable examples | 4 | Examples | scheduled |
| X-14 | 6 | Saved queries as versioned resources: ownership, parameters, sharing, revision pinning, validation on schema change; administered by internal commands; reused for group, panel, monitoring selection, report, API/MCP lookup; dry-run alert and automation; caller's or scoped service identity; circular definitions rejected; author's visibility never granted | 4 | Saved-query tests | scheduled |
| X-15 | 6 | Resource, relationship and change feeds with opaque query-bound and authorization-bound cursors, tombstones, expiry, resync path | 4 | Feed tests | scheduled |
| X-16 | 6 | Read position, as-of time, freshness, visible coverage and warnings returned; hidden scope names, counts and existence never disclosed; no visible matches distinguished from verified absence | 1, 4 | API tests | scheduled |

## 7. Delivery process

| ID | Src | Requirement | Ph | Shown by | Status |
| --- | --- | --- | --- | --- | --- |
| P-01 | 7 | Five phases delivered in order as working increments | 1-5 | Ledger | partial |
| P-02 | 7 | Actual subagents; the lead coordinates, owns contracts, integrates, verifies, keeps the ledger | 1-5 | Ledger task IDs | partial |
| P-03 | 7 | At least two model families across the six reviewers, verified from runtime metadata; requirements reviewer from a different family than the primary implementer; no new provider without authorization | 1-5 | Ledger model table | scheduled |
| P-04 | 7 | Requirements reviewer and a reviewer of another family run the same high-impact scenario independently; disagreements resolved by reproduction | 1-5 | Ledger | scheduled |
| P-05 | 7 | Baseline revision, scenarios, dependencies, contracts, file ownership and test commands recorded before coding; at least two tasks concurrent; oracle independent of implementation | 1-5 | Ledger plan section | partial |
| P-06 | 7 | Bounded briefs, explicit write scopes, isolated worktrees, one writer per shared file | 1-5 | Ledger ownership table | partial |
| P-07 | 7 | Candidate frozen; six fresh read-only reviewers in parallel; none authored the work or is the lead; conclusions withheld until all submit | 1-5 | Ledger | scheduled |
| P-08 | 7 | Requirement IDs assigned and mapped; mapping checked by the requirements reviewer | 1 | This file | scheduled |
| P-09 | 7 | The named minimum demonstration for each phase | 1-5 | Ledger | scheduled |
| P-10 | 7 | Each reviewer executes a check; evidence recorded with ID, snapshot, environment, command, fixture, expected, actual, exit status, output reference; independent oracle; negative control each phase | 1-5 | Ledger evidence | scheduled |
| P-11 | 7 | Security and performance evidence per the phase table; budgets, tolerances and workloads recorded before implementation; thresholds not relaxed afterwards | 1-5 | Ledger budgets | partial |
| P-12 | 7 | PASS, CHANGES REQUESTED or BLOCKED per reviewer tied to the candidate; findings triaged; fixes with regression tests; rechecks; advance only when all six approve the same candidate | 1-5 | Ledger | scheduled |
| P-13 | 7 | No review simulated; gaps reported; unavailable integrations never replaced by a passing stub | 1-5 | Ledger | partial |

## 8. Proof

| ID | Src | Requirement | Ph | Shown by | Status |
| --- | --- | --- | --- | --- | --- |
| V-01 | 8 | One documented command starts a disposable stack, seeds fixtures and runs the acceptance scenario without production credentials: two switches, parallel uplinks, a monitored server, a service with a team owner, a quorum dependency, two scoped accounts, local gNMI and SNMP sources | 5 | The command | scheduled |
| V-02 | 8 | Both ends of a link discovered; duplicates reconciled; repeated imports create no duplicate resources or samples | 2-3, 5 | Scenario | scheduled |
| V-03 | 8 | Rename, index reuse on replacement hardware, correct identity history; late correction shows both time dimensions | 2, 5 | Scenario | scheduled |
| V-04 | 8 | One uplink fails: degraded redundancy, service available; final path fails: affected resources and evidence; restore: incident recovers; collector failure: uncertainty | 3, 5 | Scenario | scheduled |
| V-05 | 8 | Same permitted IDs through REST, MCP, Explorer and client; revocation during pagination and delta consumption leaks nothing | 4, 5 | Scenario | scheduled |
| V-06 | 8 | Daemon restarted mid-ingestion, connector resumes, indexes rebuilt; graph digests, answers and series ownership equal before and after | 1 (restart), 5 | Scenario | scheduled |
| V-07 | 8 | A connector type registered without editing the engine: valid data, invalid schema rejected, clean source retirement | 2, 5 | Scenario | scheduled |
| V-08 | 8 | Hybrid 1: offline install; interface by ID and scoped path; parent move changes inherited permission; alias history | 1-2, 5 | Scenario | scheduled |
| V-09 | 8 | Hybrid 2: three provider clients over paged local responses; overlapping addresses, identical names, cross-project reference; dropped change repaired by full scan; interrupted scan, reduced permissions, duplicates: no false deletion, merged identity or residual access; history before and after removal | 2, 5 | Scenario | scheduled |
| V-10 | 8 | Hybrid 3: AWS workload depending on Azure and Google services through two OpenConfig uplinks; declared links; one failure breaches redundancy with service available; simulated double failure compared with a fixture outage; stale telemetry changes confidence; intent drift, actor evidence, no live side effects | 3, 5 | Scenario | scheduled |
| V-11 | 8 | Hybrid 4: which AWS workloads rely on the Azure service through the site; authorized paths, changes, owners, aggregate by owner; table, topology, saved definition, dashboard and policy membership agree; revocation mid-sync, cursor expiry, safe resync; shared definitions expose nothing extra | 4, 5 | Scenario | scheduled |
| V-12 | 8 | Hybrid 5: restore to a fresh instance, rebuild indexes, compare graph, history, search, policy and query answers at a pinned revision; measure lag, reconciliation, search, aggregate, traversal, policy, overlay; report storage and retention cost and adapter limits | 5 | Scenario; performance report | scheduled |
| V-13 | 8 | Shared golden fixtures, differential tests against a reference graph, property tests for reconciliation and temporal invariants, deterministic clocks, real database tests, browser tests; cyclic graphs, hubs, malformed observations, partial snapshots, competing writers | 1-4 | Test suites | scheduled |
| V-14 | 8 | Repository checks kept and run: mise, Composer, frontend, static analysis, database, `cargo fmt --check`, `cargo clippy --workspace --all-targets --locked -- -D warnings`, `cargo test --workspace --locked`; no check weakened, no baseline silently updated | 1-5 | Ledger commands | scheduled |
| V-15 | 8 | CI for generated-contract drift and the end-to-end scenario | 1, 5 | Workflow | scheduled |
| V-16 | 8 | Reproducible benchmark with a CI profile and a 1M-resource, 10M-relationship profile; seed, distribution, hardware, concurrency, cache, durability, RSS, disk, throughput, percentiles, recovery, correctness published | 5 | Performance report | scheduled |
| V-17 | 8 | Targets on reference hardware: p95 under 5 ms indexed lookup; under 100 ms two-hop capped at 500 resources and 10,000 edges; 10,000 durable batched updates per second; truncation reported; daemon and end-to-end measured separately; misses investigated; unrun and unmet reported | 5 | Performance report | scheduled |

## 9. Done

| ID | Src | Requirement | Ph | Shown by | Status |
| --- | --- | --- | --- | --- | --- |
| D-01 | 9 | Five-phase ledger with at least 30 independent final verdicts and the per-phase records | 5 | [ledger.md](ledger.md) | scheduled |
| D-02 | 9 | Phase 5 reviews the cumulative change against the baseline and reproduces the clean install | 5 | Ledger | scheduled |
| D-03 | 9 | A fresh checkout builds and demonstrates every required path with documented commands | 5 | Requirements review phase 5 | scheduled |
| D-04 | 9 | Delivered: implementation, schema artifacts and generators, tests, CI, clean-install tooling, diagrams, ADRs, API and connector guides, runbook, backup and verified restore, metrics, performance report, breaking changes | 5 | Documentation index | scheduled |
| D-05 | 9 | Status for every milestone with evidence, limitations and commands | 5 | Ledger | scheduled |
| D-06 | 9 | Out of scope kept out: sharding, further cloud coverage, GraphQL, autonomous remediation, a bespoke database, a replacement time-series engine; extension points preserved | 1-5 | Architecture review | scheduled |
