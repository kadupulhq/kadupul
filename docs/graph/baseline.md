# Baseline and keep/replace/remove matrix

Kadupul Graph starts from `main` at `e6e0c8e3488dc743121e2da0fdff6180d385f2ca`
(2026-12-30). This page records what worked at that revision, what was only
designed, and what the graph work keeps, replaces or removes. "Read in code"
means a wiring or call site was inspected; it does not mean the path was run.

## Baseline checks

Run on 2026-12-31, macOS 27.3 arm64, PHP 8.4.25 and Node 22.22.2 from
`mise.toml`, without a database and without the PCOV extension.

| Check | Command | Result |
| --- | --- | --- |
| Locked PHP dependencies | `mise exec -- composer install --no-interaction --ignore-platform-req=ext-ldap` | exit 0 (the pinned runtime lacks `ext-ldap`) |
| Test dependencies | `mise exec -- composer install --no-interaction --working-dir=tests` | exit 0 |
| Frontend | `mise exec -- npm ci`, `mise exec -- npm run build` | exit 0, 0 vulnerabilities reported |
| Symfony suite | `mise exec -- php -d memory_limit=2G tests/vendor/bin/pest --test-directory=. --configuration phpunit-symfony.xml --fail-on-empty-test-suite` | 11,837 passed, 1,727 skipped, 5 failed, 791 s |

The five failures are all in `NativeCoverageCompositionTest` and all start a
child PHP with `pcov.*` settings; the local runtime has no PCOV. They are
environmental and unrelated to this work. The skipped tests need
`KADUPUL_TEST_MYSQL_DSN`. Database-backed tests, static analysis and the
browser suites were not part of this baseline run; each phase runs the checks
its changes touch and the ledger records them.

There was no Rust, Protobuf or gRPC code in the repository.

## What worked and what was designed

| Area | State at baseline | Evidence |
| --- | --- | --- |
| Legacy polling, RRD storage, graph rendering | Working product paths (legacy poller, `lib/rrd.php`, `graph_image.php`) | Read in code |
| Inventory device and site administration | Working Symfony use cases on `host` and `sites`; no device-lookup `Contract`; no interface entity, interfaces exist only as `host_snmp_cache` rows keyed by SNMP index | Read in code |
| IdentityAccess | Working: realms, per-account and per-group visibility of devices, graphs and templates; API tokens. No scope hierarchy, no tenant | Read in code |
| REST `/v1` and MCP | Working, read-only: devices, sites, graphs, incidents, alert rules; OpenAPI and MCP tool list drift-checked | Read in code; suite passes |
| Alerting | Implemented and launched by the poller when enabled (off by default); rules key on `(local_data_id, rrd_name)`; no affected-service or dependency concept | Read in code |
| Collection | Working collector administration; not model-driven | Read in code |
| ModelRegistry | Wired, in-memory only, no entry point | Read in code |
| Monitoring (packs, plans, capabilities) | Wired, in-memory, no entry point, discovery has no providers; bindings and writer claims durable in two tables with no production caller | Read in code |
| Telemetry contracts | Exact counter types and `SampleSink` exist; intake has no caller | Read in code |
| Graphing sample sink (`RecordSamples`) | Implemented behind a write gate that is closed with no configuration to open it; no production caller; does not create files | Read in code |
| AssetManagement | Wired, disabled by default, pilot limits of 500 assets and 2,000 edges, records and edges stored as JSON | Read in code |
| Topology, LLDP, impact analysis | None | Search |
| Protocol clients (gNMI, model-driven SNMP) | None; ports only | Search |
| Provider or connector SDK | None. The nearest things are the `CapabilityProvider` port and JSON monitoring packs | Search |

The brief asks to "extend the existing SDK and ModelRegistry". No SDK exists,
so the connector contract in `kadupul-graph-core` and the provider manifests
are new, and ModelRegistry's catalogue role moves to the graph registry.

## Matrix

**Keep** means the graph integrates with it and it stays authoritative for its
responsibility. **Replace** means a graph-based implementation takes over the
responsibility and the old one is removed once the replacement is verified.
**Remove** means it is deleted without a like-for-like successor.

| Area | Decision | Replacement or integration | Phase |
| --- | --- | --- | --- |
| Legacy poller and Spine collection of existing data sources | Keep | Unchanged writer for the fields it owns; the graph references its series | 3 |
| RRD storage | Keep | The time-series backend behind the series port; one writer per field | 3 |
| Graphing: chart rendering | Keep | Charts stay charts; the Explorer links to them | 3-4 |
| Graphing: `RecordSamples` sink and ADR 0007 rules | Keep | Becomes the real RRD write path for graph-bound series | 3 |
| Telemetry value types and `CounterNormalizer` | Keep | Sample normalization for graph-bound series | 3 |
| IdentityAccess accounts, tokens, realms | Keep | Adds graph scope grants and the `AccessContext` | 1 |
| IdentityAccess device and graph visibility | Keep until phase 4 | Governs the existing `/v1` resources until they are served from the graph | 4 |
| REST `/v1` conventions, OpenAPI check, API tokens | Keep | Graph routes follow them | 1, 4 |
| MCP server | Keep | Gains graph read tools over the same services | 4 |
| Alerting evaluation, incidents, notifications | Keep | Rules and incidents reference graph resources; incidents gain affected services | 3 |
| Monitoring bindings and writer ownership (ADR 0008, 0009) | Keep | Key moves from device id and interface name to the graph resource id | 3 |
| Monitoring packs and planner | Keep, rework | Plans select by graph resource and policy; plan store becomes durable | 3 |
| Collection plan v2 JSON contract | Replace | A graph-keyed plan version consumed by connectors in the daemon | 3 |
| Inventory device and site administration | Keep, integrate | Devices and sites are projected into the graph; Inventory stops being the identity authority for network nodes | 3-4 |
| Interface identity in `host_snmp_cache` | Replace | `openconfig.interfaces/Interface` resources with aliases | 2-3 |
| ModelRegistry catalogue and per-device associations | Replace | Graph provider registry and advertised or verified capability facts | 2 |
| Monitoring capability discovery (`CapabilityProvider`, no adapters) | Replace | Connectors report capabilities as observations | 2 |
| AssetManagement register, mappings, observations and dependency graph | Replace | Graph resources, aliases, observations and relationships; service catalogue connector | 2-3 |
| Automation network discovery | Keep, integrate | Discovered devices become observations from a connector | 3 |
| Telemetry remote-collector intake adapters with no caller | Remove or absorb | Decided in phase 3 against the series write path | 3 |
| ADR 0003 PHP protocol packages | Remove | Never existed; superseded by ADR 0018 | 1 |
| ADR 0005 "no Rust now" | Remove | Superseded by ADR 0018 | 1 |
| ADR 0006 YANG strategy (deferred) | Replace | A build-time YANG toolchain decision | 2 |

A row is closed in the phase named, with the verification that allowed the
old path to go. Until then the old path stays and is listed here.
