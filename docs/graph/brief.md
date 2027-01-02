# Kadupul Graph product brief

This is the goal the Kadupul Graph work was given on 2026-12-31, reproduced
with its wording unchanged. Tables are set as Markdown. It is the source text
for the [requirements](requirements.md); reviewers derive acceptance
scenarios from it, not from the implementation.

## Goal

Rebuild kadupulhq/kadupul on main around Kadupul Graph, a unified, permission-aware, temporal infrastructure graph and developer platform. Implement it in Rust and PHP/Symfony with OpenConfig YANG as the canonical foundation for networking. Use parallel implementation agents and require independent architecture, implementation, test, security, performance and requirements reviews with cross-model checks and empirical verification at every phase as specified in section 7. Apply the Azure, Google Cloud and AWS patterns in sections 2–8 to one hybrid inventory, policy and query platform. Ship working software, tests, documentation and a reproducible demonstration. Continue through all required milestones. A design document, skeleton, isolated library, mocked integration or topology viewer alone is incomplete.

## 1. Product mandate and freedom to redesign

Kadupul is pre-release and has no deployed user base to preserve. Choose the best coherent architecture for a fresh installation. You may replace schemas, module boundaries, APIs, transports, authentication integrations, collector protocols, plan formats, legacy routes, storage and UI. Remove redundant implementations after their useful behavior has a verified replacement. No Cacti compatibility layer, dual API, old database upgrade chain, plugin ABI or permanent feature flag is required solely for compatibility. Keep useful functionality by deliberate choice. Prefer one authoritative implementation per responsibility.

Work on a safe main-based branch or worktree. Read AGENTS.md and applicable nested instructions. Preserve unrelated edits and leave LTS alone. Permission to redesign code does not authorize destroying user data, resetting a working tree, publishing releases or changing live infrastructure. Use disposable databases and local device simulators. Provide a clean install and a clear development reset procedure. Document intentional breaks, retained capabilities and removed features.

Start by tracing the actual repository at its current revision. Read docs/architecture.md, docs/model-driven-monitoring.md, docs/architecture/defense-reference-architecture.md, the ADR index, especially 0001–0009 and 0014–0016, and the REST, MCP, asset, alert and testing docs. Inspect implementations, service wiring, schema, fixtures, CLI and CI. Distinguish working paths from proposed designs. Record baseline checks and a short keep/replace/remove matrix. Supersede conflicting design decisions with new ADRs following repository conventions. Do not treat historical proposals as constraints or silently weaken access controls.

## 2. Define the platform contract first

Make Kadupul Graph the common way that monitoring, inventory, discovery, topology, alerting, automation, UI, external applications and AI tools identify and navigate resources. A single logical graph may use several physical stores. A new application must be able to discover resource types, navigate relationships, inspect evidence, read current and historical state and follow changes without querying another module's private tables.

Implement versioned contracts for resource, relationship, schema, source, observation, metric series, event, incident, policy, identity and permission scope. Give relationships stable IDs, direction, endpoint constraints, cardinality, properties, provenance and lifecycle. Support parallel edges and cycles. Define ownership, deletion, retention and conflict rules for each fact. Separate desired configuration, device-reported configuration, observed state and derived conclusions. Preserve unknown, stale, unsupported and explicitly deleted as distinct states.

Use opaque stable IDs scoped to the installation or tenant. Maintain time-bounded aliases for source identifiers. A hostname, IP, ifIndex, YANG key or mutable path alone cannot establish permanent identity. Handle renames, index reuse, hardware replacement, duplicate observations, contested identities, merge and split corrections with auditable evidence. Ambiguity must remain visible. Never automatically merge across isolation boundaries.

Record effective time and recording time. Support both “what was true at T according to current evidence?” and “what did Kadupul know at T?” Implement as-of reads, change history and graph diffs with documented retention boundaries. Return explicit history-unavailable results outside retention.

### Resource providers, administrative scopes and identity

Make OpenConfig the semantic authority for supported network concepts, whether discovered by gNMI, SNMP or cloud inventory. Keep the resource envelope provider-neutral. Use explicit, versioned bindings for exact matches and document partial, derived and unmapped fields. Preserve native cloud semantics, source IDs and evidence. Never manufacture YANG values for missing properties or conflate a cloud virtual network, a VRF and a physical forwarding path. Platforms, business services and owners can stand alone without a YANG model. A local network installation must work offline with every cloud integration disabled.

Use one registry for provider namespaces, resource types, relationship types and schema versions. A provider defines resource semantics and capabilities. A connector instance obtains observations for a specific source and scope. Extend the existing SDK and ModelRegistry to implement this distinction. Register schemas, supported API versions, lifecycle rules, minimum permissions, discovery modes, metric bindings, health rules and available read operations. Publish machine-readable discovery, compatibility checks, deprecation policy and conformance tests. Demonstrate adding and upgrading a third-party type without editing core code or losing historical interpretation.

Model a single administrative hierarchy for inherited access and policy, with separate graph relationships for physical location, network attachment and business ownership. Import native account, subscription, folder, project, region and resource-group membership as applicable. Do not force every cloud into the same nesting order. Define canonical opaque IDs, scoped human-readable paths and a time-bounded index of native aliases. Qualify aliases by provider, partition or cloud, authority, scope, resource type and incarnation as applicable. A move can change effective permission without changing identity. A replacement reusing a name must not inherit history automatically. Keep references between resources distinct from assertions that two observations identify the same resource.

Define deterministic scope inheritance, deny precedence, source ACL intersection, tag provenance and policy exceptions. Treat sharing a saved definition separately from access to its results. Invalidate affected decisions on role changes, scope moves and revocation. Recheck current access for historical reads and cached answers. Parent membership, connectivity and shared tags never independently grant access.

### Reference designs and decision record

The architecture agent must consult the following primary references and record which patterns were adopted, adapted or rejected, the corresponding Kadupul implementation and a test for each adopted pattern. Treat product-specific quotas, retention periods, paid features and syntax as examples. Do not require a cloud subscription to build or test.

| Reference | Design to evaluate |
| --- | --- |
| OpenConfig models | Pinned vendor-neutral network definitions and typed configuration and state |
| Azure Resource Graph and shared queries | Scoped provider inventory, incremental indexing, periodic repair, reusable queries and change analysis |
| Microsoft Graph delta | Initial synchronization and resumable changes |
| Google Cloud Asset Inventory and App Topology | Searchable global inventory, structured directional traversal, cross-source application context |
| AWS Config items and CloudWatch application map | Point-in-time configuration, relationships, related events and observed service health |

## 3. Use OpenConfig as executable networking semantics

Pin an identifiable upstream OpenConfig release or commit, module revisions, namespaces, dependency closure, checksums and license notices. Use maintained YANG tooling at build time to resolve imports, includes, augments, identities, typedefs, leafrefs, list keys, deviations and units for the supported profile. Generate deterministic schema artifacts consumed by both languages. Provide offline runtime operation, regeneration instructions, schema diffs and a CI drift check. Do not handwrite a YANG compiler or claim support for untested paths.

Implement a tested profile for interfaces and subinterfaces, counters and operational state, platform components, LLDP neighbors, network instances and BGP peers. Publish an exact support matrix of modules, paths, types, mappings and limitations. Use IETF RFC 8345 concepts for network nodes, links, termination points and supporting layers where applicable. Keep Kadupul extensions in their own namespaces. Demonstrate an independent service/owner schema so non-network entities need no artificial OpenConfig representation.

Define explicit projection rules. Selected keyed list entries become resources, scalar leaves become typed properties, resolved references become typed relationships where semantically valid, counters bind to series, and notifications become evidence or events. Avoid creating a vertex for each YANG container or sample. LLDP reports are directional observations. Reconcile remote chassis and port identity, distinguish one-sided from corroborated adjacency, expire stale evidence and retain conflicting claims. A physical connection does not prove traffic flow or a service dependency.

Implement a real read-only Rust gNMI client against a local standards-compatible simulator. Exercise Capabilities, Get and Subscribe, structured paths, prefix, origin, target, keyed lists, typed values, JSON_IETF, sync boundaries, explicit deletes, partial updates, reconnection and resynchronization. Preserve source timestamps and distinguish advertised from verified support. Never infer mass deletion from an interrupted or partial snapshot. Verify TLS, resolve credential references at runtime and keep secrets out of graph data.

Implement a second working provider using SNMP IF-MIB and high-capacity counters against a local simulator or existing isolated collector. Map equivalent observations to the same interface and series semantics when evidence warrants it. Test mixed-provider fallback, disagreement, freshness, protocol switching and deduplication. Preserve raw unsigned 64-bit values exactly across Rust, PHP, JSON and storage, including values above PHP_INT_MAX. Cover counter wraps, resets, discontinuities, unit conversion and missing data.

## 4. Implement one coherent Rust and PHP runtime

Default to a modular Rust workspace with one deployable kadupul-graphd and a Symfony application. Keep deployment simple. Split processes only for measured operational reasons. Use maintained dependencies, lockfiles, pinned toolchains and safe first-party Rust. Prefer versioned Protobuf with a local Unix socket RPC boundary. If PHP tooling or packaging warrants a different transport, document the decision and preserve typed cross-language contracts, deadlines, cancellation, message limits, error mapping and compatibility tests. Avoid PHP FFI and per-request daemon startup.

Rust owns collection adapters, observation validation, identity reconciliation, durable graph changes, indexing, traversal, history, graph analytics and change delivery. PHP owns user-facing workflows, identity and permission policy, public API, applications, monitoring intent and administrative commands. Define the authority for every write. Prevent PHP and Rust from independently mutating the same fact. Enforce the authorized scope inside execution as well as at the public boundary.

Choose a durable store and traversal indexes based on measured workload, crash safety, packaging, memory use and operational cost. Start with a single-node deployment. Persist authoritative graph facts, evidence, aliases and corrections. Maintain forward and reverse adjacency and indexes for type, source, scope and time. Use atomic commits, durable ordered change positions, idempotency keys, checkpoints and deterministic rebuilds. Use a transactional outbox or equivalent wherever changes cross storage boundaries. Specify acknowledgement, retry, ordering and compaction semantics. Demonstrate recovery after a crash between commit and delivery, interrupted rebuilds and duplicate replay.

Bound queues, traversal work, result size and memory. Handle backpressure, timeouts, shutdown, unavailable storage, disk exhaustion and stale indexes explicitly. Never acknowledge an uncommitted change as durable. Keep high-volume samples in a time-series backend behind a port. Implement one real backend, reusing RRD where practical. Leave Rondo replaceable. A graph outage must not silently lose measurements or create duplicate writers.

### One inventory, multiple ways to read it

Maintain a durable journal and versioned configuration items per resource. Each revision includes typed attributes, related edge IDs, source API and schema versions, tags, capture and effective times, revision, prior revision, operation, property diff and correlated event IDs. Keep actor, tool and change-request attribution only where supported by evidence. Distinguish observed correlation from causation. Redact sensitive fields before persistence. Make retention configurable by data class, including snapshot, event, audit and telemetry retention. Preserve replay anchors through compaction and test expiry.

Expose inventory rows, adjacency, text search, historical state, analytical aggregates and series references through the same IDs, access decisions and consistent read position. Make derived indexes rebuildable. Implement full-text resource search and indexed filtering. Benchmark a Rust-native baseline against Arrow/DataFusion for columnar aggregation and evaluate Tantivy for text search. Adopt dependencies only for demonstrated benefit. Document index memory, ingest cost, recovery and query latency. Avoid creating a separate operational database for every view.

Use notification or incremental ingestion plus scheduled authoritative reconciliation. Record per-source coverage, last successful full scan, input checkpoint, last applied position and observation freshness. Atomically hand off a snapshot to deltas with a high-water mark, replay overlaps idempotently and reconcile gaps. Stage full scans by generation. Only retire missing observations after a successful complete scan of the same authorized scope and resource types, with explicit source-specific grace rules. Permission loss, throttling, partial pagination and connector retirement are distinct from deletion. Keep independent corroborating evidence intact. Recheck authoritative permissions even when inventory is eventually consistent.

## 5. Integrate Kadupul end to end

Trace Inventory, AssetManagement, ModelRegistry, Monitoring, Collection, Telemetry, Graphing, IdentityAccess, alerts, Automation and existing API/MCP consumers. For each, implement the new integration or consolidate its responsibilities into a named replacement. Eliminate competing identity registries and disconnected dependency graphs. Keep visualization of metric charts distinct from resource traversal.

Carry one monitored interface through discovery, schema verification, resource resolution, policy selection, collection plan, sample normalization, storage binding, real time-series write, chart, threshold evaluation, incident and affected service. Reuse or supersede the existing v2 gNMI plan fixture in docs/schemas/examples. Preserve the invariant of one active writer per series or storage field, including during failover. Test that a late former writer cannot overwrite the current owner's data.

Implement a connector contract and manifest for namespaced schemas, minimum permissions, source ownership, full and incremental synchronization, checkpoints, tombstones, retry and health. Ship the gNMI and SNMP providers plus a small independent service-catalog import connector mapping services to teams and dependencies. Include a runnable third-party example consuming only published contracts. New connectors must not require changes to graph-core code.

Implement directional dependencies with ALL, ANY and quorum evaluation. Provide bounded neighborhoods, path explanations, reverse dependencies, impact analysis and ranked probable causes based on time, evidence, collector health, redundancy and maintenance state. Terminate on cycles and distinguish unknown from healthy. Preserve individual alerts and explain correlation. Never infer a confirmed outage from adjacency alone.

### Three thin, working cloud adapters

Implement one read-only vertical slice per provider. Verify current upstream API contracts and pin representative sanitized fixtures. For each, provide a native API client with explicit opt-in credentials, a replayable export or response importer, a local protocol stub exercising the real client and a mapping table. Exercise pagination, retries with bounded backoff, rate limits, scoped checkpoints, deletion, version drift and recovery from lost changes. Use source-native incremental mechanisms when supported, otherwise compare complete snapshots and document freshness limits. Run all acceptance checks locally. Keep real-account smoke tests optional and separately authorized. No cloud provisioning, live mutations or paid dependencies.

| Source | Required initial slice | Evidence to preserve |
| --- | --- | --- |
| Azure Resource Graph | VM, NIC, subnet and virtual network across scoped subscriptions | Native resource IDs, resource group, references and tags. Import a change record where supported. |
| Google Cloud Asset Inventory | Compute instance, embedded network interface, subnetwork and network across projects | Full resource name, project ancestry and attachment references. Derive edges from documented fields when premium relationship data is unavailable. |
| AWS Config | EC2 instance, network interface, subnet and VPC across accounts and regions | Account, region, configuration item revisions, capture time, recording status, available native relationships and events |

Connect these inventories to OpenConfig interfaces and service-catalog resources through explicit attachment, routing or declared dependency evidence. Support unresolved endpoints and later resolution. Preserve physical, logical, declared and observed dependencies as separate layers. Add a small OpenTelemetry trace import example for observed service calls with a freshness window. Render service health, deployment changes and incidents on the same topology. Never infer a dependency solely from matching private IPs, tags or a shared region.

### Declarative policy and digital twin

Implement versioned, scoped policies with typed selectors, inherited defaults, explicit exceptions, evaluation reason and supporting evidence. Evaluate incrementally on relevant resource, edge, membership and freshness changes. Compare to full recomputation. Deliver working examples for independent uplink targets, missing service ownership, drift from declared intent and automatic monitoring-plan selection. Distinguish compliant, noncompliant, unknown and not applicable. Do not silently activate a second writer. Keep public and cloud-provider interfaces read-only.

Implement a bounded what-if overlay on a pinned graph revision. Allow hypothetical link or resource loss, restoration and proposed configuration changes. Reuse actual dependency and policy evaluation to compare before and after. Report affected services, remaining paths, uncertainty and evidence. Isolate by caller and scope, expire overlays and prove discard leaves live facts, series, notifications and policy assignments unchanged. Clearly label simulated outcomes and avoid claims of full packet-level or routing simulation.

## 6. Deliver the developer and operator experience

Expose one versioned Kadupul Graph API with OpenAPI, consistent errors, stable pagination, filtering, field selection, schema discovery, resource reads, relationships, bounded traversal, series references, history, diffs, impact and resumable delta reads. Prefer the existing Symfony /v1 conventions where useful. Publish a concise route and migration table if replacing them. Implement a generated or contract-tested client and a working example that discovers a service, follows its dependencies and resumes from a change cursor. Keep public v1 read-only unless a documented product decision requires writes. Use authenticated internal commands for ingestion and administrative changes.

Expose corresponding read tools through MCP using the same application services. Implement an interactive Graph Explorer linked from device, chart and incident views. Include search, progressive expansion, resource details, source evidence, freshness, relationship direction, time slider, before/after comparison and an impact explanation. Provide an accessible table equivalent, keyboard navigation and clear empty, stale, partial and unavailable states. Never send the entire installation graph to the browser.

Enforce account, object, field, relationship and source permissions on every interface. Derive scope from trusted identity and revalidate revocation. Apply visibility before traversal, ranking, aggregation, caching and pagination. Protect hidden intermediate nodes, historical versions, inferred relationships, cursors, counts and exports. Do not expose restricted dependencies through explanations. Report incomplete analysis without disclosing hidden data. Include audit events, request correlation, least-privilege service identities and source ACL changes.

### One query engine and shared definitions

Define a versioned typed query representation with two composable entry points. Support inventory pipelines with filter, project, group, aggregate, sort and limit, and rooted topology patterns with typed neighbors, direction, edge filters, aliases, bounded paths and optional time. Compile both to the same authorized logical plan. Support a query that traverses dependencies and then groups results by owner. Provide a structured client and Explorer builder with readable examples inspired by KQL and graph patterns. Full KQL or Cypher compatibility is outside scope. Expose only validated operations with work, memory, depth and time budgets, cancellation and deterministic ordering.

Implement saved queries as versioned resources with ownership, parameter schemas, sharing, revision pinning and validation on schema change. Create and administer them through authenticated internal commands. Reuse one definition for a dynamic group, dashboard panel, monitoring selection, report and API/MCP lookup. Demonstrate alert and automation evaluation in dry-run mode. Execute under the current caller or explicitly scoped service identity. Reject circular definitions and never grant the author's visibility to readers.

Provide resource, relationship and change feeds with opaque, query-bound and authorization-bound cursors, tombstones, explicit expiry and a documented resync path. Return read position, as-of time, freshness, visible scope coverage and truncation or staleness warnings when safe. Never disclose hidden scope names, counts or their existence. Distinguish no visible matches from verified absence in the caller's defined scope.

## 7. Deliver in working increments

1. Establish the baseline, ADRs, provider contracts, immutable addressing, administrative scopes, reference decisions and clean build. Prove one real OpenConfig interface can travel from a local gNMI target through Rust persistence to an authorized Symfony API response and survive restart.
2. Complete schema generation, network profile, SNMP equivalence, identity reconciliation, history, replay, connector SDK, all three cloud adapters and reconciliation.
3. Integrate monitoring, time-series storage, charts, alerts, services, owners, trace-backed topology, dependency reasoning, policy evaluation and simulation.
4. Finish API, MCP, Explorer, change feeds, permission parity, full-text search, shared inventory and traversal queries, analytics and independent client example.
5. Complete resilience, performance, packaging, documentation and clean-install verification, including combined hybrid and cloud-disabled runs. Remove superseded paths and dead scaffolding.

### Parallel work and independent review for every phase

The five numbered increments above are the five delivery phases. Apply the following workflow to every phase, including the first working slice and final release verification. Use actual subagents. The lead agent coordinates, owns shared contracts, resolves conflicts, integrates changes, verifies results and maintains the progress ledger.

Cross-model assignment. Before each phase, check which authorized model families can actually run independent review agents with access to the candidate and test environment. Schedule at least two distinct model families across the six reviewers. Assign the requirements reviewer to a different family from the primary implementer for the phase. Record the actual model IDs and families for implementers and reviewers from runtime metadata. Separate sessions, reasoning settings, aliases and minor versions of one family do not count as different families. Use only approved execution environments. Do not send repository contents to a new provider without authorization.

Give the requirements reviewer and at least one reviewer from another family the same high-impact acceptance scenario. Have them independently derive expected behavior from the original goal, run it and record their results before comparing notes. Investigate disagreements by reproducing the behavior against the stated requirement. Never resolve them by majority vote. If a second family is unavailable or unverifiable, complete available work, identify the missing capability and mark the phase BLOCKED until the missing review runs. Same-model review can supply additional evidence but cannot satisfy this gate.

Plan and dispatch. Before coding, record the baseline revision, acceptance scenarios, dependencies, interface contracts, file ownership and test commands. Assign at least two independent tasks concurrently. Use the following three workstreams by default. Once contracts are agreed, start fixture and acceptance-test development alongside production code. Keep the business rules in the acceptance oracle independent of the implementation.

| Phase | Rust and data agent | PHP and application agent | Test and integration agent |
| --- | --- | --- | --- |
| 1 | Define provider contracts, persist a gNMI interface and expose RPC | Wire Symfony identity, client and API | Build the simulator, cross-language fixtures and restart test |
| 2 | Generate schemas, ingest three clouds, reconcile sources and replay history | Integrate registry, connector manifests and history reads | Exercise ambiguous identity, conflict, late corrections and SDK compatibility |
| 3 | Bind series, enforce writer ownership and evaluate live and hypothetical impact | Integrate policies, charts, incidents and service ownership | Verify counters, failover, quorum, alert recovery and real storage |
| 4 | Implement search, aggregates, bounded queries, scoped traversal and resumable changes | Deliver saved queries, REST, MCP, Explorer and client | Check permission parity, cursor revocation, browser behavior and accessibility |
| 5 | Measure performance, recovery and backpressure | Finish packaging, clean install, runbook and API documentation | Rehearse restore, run hybrid and offline scenarios and reproduce benchmarks |

Give each worker a bounded brief, named deliverables and explicit write scope. Prefer separate worktrees or isolated patches. In a shared checkout use disjoint files, isolated databases, sockets and build outputs. Assign one writer for shared schemas, generated files, dependency locks and CI. Coordinate contract changes through the lead, regenerate once and rerun affected consumers. Workers return their diff, commands, results, limitations and outstanding decisions. The lead checks for lost or unrelated edits and runs integrated checks.

Freeze and review. After integrating each phase, record the exact candidate commit or reproducible tree snapshot including new files, the baseline and the acceptance criteria. Release worker slots as needed. Launch six fresh, distinct, read-only reviewers in parallel against that same candidate. No reviewer may have authored the work being reviewed or act as the lead. Give each the requirements, source, diff, fixtures and reproduction instructions. Withhold other reviewers' conclusions until all six submit. Reviews cover the integrated system and prior behavior affected by the phase.

| Independent reviewer | Required checks |
| --- | --- |
| Architecture | Trace a real request and event across boundaries. Challenge design decisions, ownership, OpenConfig semantics, stable identity, temporal correctness, permission enforcement, recovery and avoidable complexity. Check ADRs against running code. |
| Implementation | Inspect executable paths, wiring, persistence, concurrency, failure behavior, bounds, exact counters and compatibility across Rust and PHP. Independently build and run a representative end-to-end path with a failure or restart case. |
| Tests | Map acceptance criteria to assertions, independently rerun relevant suites, inspect skipped tests and mocks, and check deterministic isolation. In a disposable copy demonstrate at least one test catches a deliberately wrong outcome or add a concrete missing-case finding. |
| Security | Independently verify the documented security controls using local fixtures and the project's defensive conformance tests. Record the expected policy, observed result and evidence for each relevant boundary. Confirm least privilege, data isolation, credential handling and safe failure behavior. |
| Performance | Independently run a reproducible workload on the candidate and a comparable baseline. Confirm equivalent results and durability, quantify latency, throughput and resource use, and check that limits hold under load. |
| Requirements | Independently evaluate the original product intent and explicit user decisions from an operator's or developer's perspective. Derive acceptance scenarios before reading the implementation team's conclusions. Exercise the real product through supported interfaces. Report missing behavior, unintended scope changes, unjustified removals and technically passing features that fail the user workflow. Keep recommendations separate from binding requirements. |

Requirements and empirical verification. At phase start, assign stable IDs to requirements in the original goal and map each to its delivery phase. The requirements reviewer checks this mapping independently against the source text. Record each requirement's source, expected observable outcome, test or demonstration, observed result, evidence location and status. Recheck earlier requirements affected by the diff. A future requirement can remain scheduled only until its assigned phase. Phase 5 reconciles the entire goal, including approved changes, against the delivered product.

| Phase | Minimum independent demonstration |
| --- | --- |
| 1 | An authorized operator retrieves the same discovered interface through Symfony before and after restart. An out-of-scope account cannot read it. |
| 2 | A connector developer feeds matching gNMI and SNMP observations, then a rename and index reuse. Compare resource IDs and both historical views against a hand-authored timeline. |
| 3 | An operator sees a sample on a chart, then distinguishes a redundant link failure, complete path loss and collector outage. Verify the affected service, owner, incident and recovery against a predetermined event sequence. |
| 4 | An external developer uses published contracts alone to discover dependencies and resume changes. Compare visibility through REST, MCP and Explorer before and after permission revocation. |
| 5 | A new operator follows only the documented clean-install and restore procedure. Compare recovered identities, history, series ownership and access decisions with the pre-failure record. Repeat the complete section 8 scenario. |

Each reviewer must independently execute at least one relevant check on the frozen candidate. For every material acceptance claim record the requirement ID, snapshot, environment and tool versions, exact command or interaction, fixture and seed, independently derived expected result, actual result, exit status where applicable and a durable reference to sanitized output. Use an independent oracle such as a hand-calculated fixture, reference implementation or specified invariant. Include a negative control in each phase to show the check distinguishes success from failure. Reuse shared fixtures while recording independent runs. Architecture judgments also require a written rationale. A green aggregate CI status, model agreement or implementer summary alone cannot establish correctness.

A reproducible mismatch requires CHANGES REQUESTED. Missing, inconclusive or irreproducible evidence requires BLOCKED. Rerun disputed cases and affected checks after fixes. Keep the prior result and link the replacement evidence to the final candidate. Do not weaken requirements or redefine expected outcomes to match observed behavior.

Security and performance evidence by phase. Assign these roles to separate agents in addition to the other four. Each supplies its own evidence even when a related check also appears in another review.

| Phase | Security reviewer | Performance reviewer |
| --- | --- | --- |
| 1 | Confirm simulator TLS verification, credential references, local RPC access and permitted versus denied Symfony reads. | Establish a repeatable baseline for ingestion, indexed reads, end-to-end latency, memory and restart time. |
| 2 | Verify connector scope, schema provenance, source isolation and current permissions on historical reads. | Measure reconciliation throughput, memory per resource and relationship, duplicate replay cost and index rebuild time. |
| 3 | Verify collector assignments, writer ownership, service visibility and redaction of incident evidence. | Measure sample-to-chart and alert latency, queue depth, failover recovery and impact traversal on a high-degree graph. |
| 4 | Confirm REST, MCP and Explorer visibility parity, including revocation, pagination, cached results, deltas and derived explanations. | Measure concurrent reads, bounded neighborhood expansion, response sizes, Explorer render time and change-feed lag. |
| 5 | Recheck controls across the clean install, package defaults, service identities, logs, backup and restored instance. | Reproduce section 8 benchmarks, compare with prior phase baselines, and measure recovery and sustained resource use. |

Before implementation, record applicable control expectations, performance budgets, regression tolerances and workload definitions in the ledger. For a new operation establish a baseline on first delivery and check absolute limits. For comparisons hold hardware, seed, concurrency, cache and durability settings constant. Record warmup, repetitions, variability, sample counts and raw results. Isolate benchmarks from other agents' workloads. Recheck noisy results before concluding that a regression occurred. Do not relax thresholds after seeing results to obtain approval. Missing required measurements or inconclusive control evidence earns BLOCKED. A failed control, missed required budget or confirmed regression beyond tolerance earns CHANGES REQUESTED. Repeat affected checks after fixes.

Each reviewer returns a separate PASS, CHANGES REQUESTED or BLOCKED verdict tied to the candidate, with coverage, commands actually run, evidence, limitations and findings. For each finding include severity, location, expected and observed behavior, reproduction or reasoning, and a verification step. A reviewer may run checks in an isolated copy but must never modify the candidate or approve their own fix.

Resolve and verify. The lead triages every finding against the requirements, assigns fixes to implementers and requests regression tests for defects. Resolve disagreement with a reproducer or explicit design rationale and independent recheck. Document rejected findings and obtain reviewer agreement or a fresh independent adjudication. Reintegrate, rerun affected checks and obtain all six verdicts on the final candidate. Reviewers can focus on the delta if their prior review still applies. Preserve the original findings and their dispositions.

Advance only after the integrated acceptance checks pass and all six reviewers approve the same candidate. Missing evidence, a skipped required test, a blocked review or an unresolved correctness, authorization or data-integrity defect prevents approval. Track optional improvements separately with rationale. If capacity is limited, run agents in waves while preserving reviewer independence. Retry unavailable agents, continue unrelated work and report any remaining gap honestly. Never simulate independent reviews or count the lead's review as a substitute. Continue automatically after each successful gate.

At each increment run focused tests, inspect the diff and update a short progress ledger with commands, results and outstanding failures. Continue automatically. Resolve routine design questions with evidence. If one external dependency is unavailable, work on independent milestones and document the exact unverified boundary. Never replace an unavailable integration with a passing stub.

## 8. Prove the result

Provide one documented command that starts a disposable stack, seeds deterministic fixtures and runs the acceptance scenario without production credentials. Include two switches, parallel uplinks, a monitored server, a service with a team owner, a quorum dependency, two independently scoped accounts and local gNMI/SNMP sources.

- Discover both ends of a link, reconcile duplicate reports and prove repeated imports create no duplicate resources or samples.
- Rename an interface, reuse an old index on replacement hardware and show correct identity history. Replay a late correction and prove both historical time dimensions.
- Fail one redundant uplink and show degraded redundancy with the service still available. Fail the final path and explain affected resources and evidence. Restore it and verify incident recovery. Repeat with a collector failure and show uncertainty.
- Verify the same permitted resource IDs through REST, MCP, the Explorer and the sample client. Revoke access during pagination and delta consumption. Verify no restricted object or relationship leaks.
- Restart the daemon mid-ingestion, resume a connector, rebuild indexes from durable state and compare canonical graph digests, query answers and series ownership before and after.
- Register an additional connector type without editing the engine. Show valid data, invalid schema rejection and clean source retirement.

### Hybrid acceptance tests and review evidence

Include these in the named phases and repeat them cumulatively in phase 5. Apply the six independent reviews, cross-model reproduction and evidence requirements to every added capability. The architecture reviewer checks the standards mapping, implementation reviewer traces real clients through persistence, test reviewer compares against hand-authored fixtures, security reviewer verifies scope and source permissions, performance reviewer measures incremental versus full work, and requirements reviewer independently demonstrates the operator outcome.

1. Install without cloud access. Retrieve an OpenConfig interface by stable ID and scoped path, move its parent and check inherited permissions, alias history and offline operation.
2. Replay all three provider clients over paged local responses. Use overlapping private addresses, identical display names and a cross-project reference. Verify the expected node and edge set, native aliases and unknown fields. Drop a change and prove a full scan repairs it. Interrupt a scan, reduce permissions and replay duplicates. Verify no false deletions, merged identities or residual access. Compare historical snapshots before and after actual removal.
3. Model an AWS workload that depends on an Azure-hosted service and a Google Cloud data service via two on-premises OpenConfig uplinks. Explicitly declare which links each service requires. Prove one failed uplink breaches the redundancy policy while service remains available. Simulate both failing, compare with a controlled fixture outage and restore. Show how stale telemetry changes confidence. Verify intent drift, actor evidence and zero live side effects from simulation.
4. Ask which AWS workloads rely on the Azure service through the named site. Return the authorized dependency paths, changes and owners, then aggregate by owner. Compare the table, topology, saved definition, dashboard and policy membership against the same expected IDs. Revoke access mid-sync, test cursor expiry, verify safe resync and check that shared definitions expose no extra data.
5. Restore onto a fresh instance, rebuild derived indexes and compare graph, history, search, policy and query answers at a pinned revision. Measure ingestion lag, full reconciliation time, text search, aggregate and traversal latency, policy reevaluation and overlay cost on skewed cross-provider data. Report measured storage and retention costs and document the limits of each adapter.

Use shared PHP/Rust golden fixtures, differential tests against a simple independent reference graph, property-based tests for reconciliation and temporal invariants, deterministic clocks, real database integration tests and browser tests. Cover cyclic graphs, high-degree hubs, malformed observations, partial snapshots and competing writers. Preserve applicable architecture and harness checks. Run the repository's pinned mise, Composer, frontend, static analysis and database checks plus cargo fmt --check, cargo clippy --workspace --all-targets --locked -- -D warnings and cargo test --workspace --locked. Add CI for generated-contract drift and the end-to-end scenario. Do not weaken checks, suppress failures or silently update baselines to pass.

Build a reproducible benchmark with a CI-sized profile and a scale profile of 1 million resources and 10 million relationships. Publish seed, topology distribution, hardware, concurrency, cache state, durability settings, RSS, disk usage, ingest throughput, p50/p95/p99, recovery time and correctness checks. Initial engineering targets on documented reference hardware are p95 under 5 ms for indexed lookup, under 100 ms for two-hop queries capped at 500 returned resources and 10,000 examined edges, and 10,000 durable batched observation updates per second. Report truncation. Measure daemon and end-to-end latency separately. Investigate misses, optimize and rerun. Report unrun scale tests and unmet targets honestly.

## 9. Definition of done

Deliver a five-phase review ledger with at least 30 independent final verdicts. For each phase record agent identities or task IDs, work ownership, candidate revision, acceptance results, six review reports, verified model assignments, requirements traceability and reproducible evidence, fixes, rechecks and gate outcome. Phase 5 must also review the cumulative change against the original baseline and reproduce the clean-install scenario.

A fresh checkout builds and demonstrates all required paths with documented commands. Deliver implementation, schema artifacts and generation scripts, tests, CI, clean-install tooling, architecture diagrams, ADRs, API and connector guides, operator runbook, backup and verified restore procedure, monitoring metrics, performance report and an explicit list of breaking changes. Include precise status for every milestone with evidence, remaining limitations and reproducible commands. A simulated device is acceptable. A simulated graph engine, fake storage or disconnected UI is not.

Keep distributed sharding, cloud coverage beyond the three required slices, GraphQL, autonomous remediation, a bespoke database and a replacement time-series engine outside this first release unless essential to a measured requirement. Preserve extension points. Prioritize a complete, maintainable Kadupul Graph that another application can use today.
