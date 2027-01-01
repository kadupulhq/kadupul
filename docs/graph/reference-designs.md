# Kadupul Graph reference designs and decision record

This record says which patterns from five references Kadupul Graph adopts, adapts or rejects. Quotas, retention periods, prices, paid tiers and query syntax cited here are examples of how others behave, not Kadupul requirements. Kadupul never depends on a cloud subscription.

Tests are still to be written; "planned" elements do not exist in the [contract](contracts.md) or code.

## OpenConfig, RFC 8345 and gNMI

| Pattern | Source | Decision | Why | Kadupul element | Proving test and phase |
| --- | --- | --- | --- | --- | --- |
| Generate schemas from a pinned repository release and record each module's own `openconfig-version` | [Releases](https://github.com/openconfig/public/releases); [extensions, `openconfig-version`](https://raw.githubusercontent.com/openconfig/public/master/release/models/openconfig-extensions.yang) | Adopt | Modules version independently of the release | `Provider.upstream_reference`, `artifact_sha256`; per-module versions planned, phase 2 | Regeneration is byte identical; changed input fails the checksum. Phase 2 |
| Treat changed paths, types, keys or removed nodes as breaking | [semver.md](https://raw.githubusercontent.com/openconfig/public/master/doc/semver.md) | Adopt | Stored facts must stay interpretable | `ResourceType.schema_version`, `Provider.supported_schema_versions`; contract "Deprecation" | Breaking diff needs a new schema version; old facts decode. Phase 2 |
| Keep `config` and `state` leaves separate, even when names repeat | [openconfig-example.yang, container groupings](https://raw.githubusercontent.com/openconfig/public/master/doc/openconfig-example.yang) | Adapt | Merging would hide drift between set and running values | `Facet`; `config` is `REPORTED_CONFIG`, `state` is `OBSERVED_STATE`, intent is `DESIRED_CONFIG` | Differing `config/mtu` and `state/mtu` are both returned. Phase 1 |
| Nodes, termination points and unidirectional links are distinct, and `supporting-*` maps upper layers to underlays | [RFC 8345, sections 4.1 and 4.2](https://www.rfc-editor.org/rfc/rfc8345.html) | Adapt | Layering fits; containment does not. A node keeps one identity across networks | `RelationshipType.layer`, `RelationshipKey.discriminator`; termination point and supporting types planned, phase 2 | Parallel and overlay links keep ids and reach underlays. Phase 2 |
| A reference may arrive before its target (`require-instance false`) | [RFC 8345, sections 4.4.3 and 6](https://www.rfc-editor.org/rfc/rfc8345.html) | Adapt | Hold the edge hidden; never invent an endpoint | Unresolved relationship state planned, phase 2 | Early edge appears once, after both endpoints. Phase 2 |
| `sync_response` ends the initial enumeration | [gNMI 3.5.2.3](https://raw.githubusercontent.com/openconfig/reference/master/rpc/gnmi/gnmi-specification.md) | Adopt | The only safe retirement point | `ScanMarker::SnapshotPart`, `SnapshotComplete`; `SourceStatus.Phase` | Early disconnect retires nothing (phase 1); full resync retires the missing interface (phase 2) |
| Removal is an explicit `delete` path | [gNMI 3.5.2.3](https://raw.githubusercontent.com/openconfig/reference/master/rpc/gnmi/gnmi-specification.md) | Adopt | Silence is not deletion | `ResourceChange::Delete`, `PropertyValue::Deleted`, `LIFECYCLE_DELETED` | Leaf and list deletes produce distinct tombstones. Phase 1 |
| An `atomic` notification replaces everything earlier under its prefix | [gNMI 2.1.1](https://raw.githubusercontent.com/openconfig/reference/master/rpc/gnmi/gnmi-specification.md) | Adopt | Applying it as a merge keeps stale leaves | Replace-subtree change in `ResourceObservation` planned, phase 2 | A second atomic update omitting a leaf marks it deleted. Phase 2 |

## Azure Resource Graph

| Pattern | Source | Decision | Why | Kadupul element | Proving test and phase |
| --- | --- | --- | --- | --- | --- |
| Change notifications plus a regular full scan | [Overview, "How Resource Graph is kept current"](https://learn.microsoft.com/en-us/azure/governance/resource-graph/overview) | Adopt | Notifications can be missed or bypassed | `ScanMarker::Delta` plus scheduled snapshots | Drop one fixture notification; the next full scan repairs it. Phase 2 |
| One inherited hierarchy scopes queries, and results cover only readable resources | [Query scope](https://learn.microsoft.com/en-us/azure/governance/resource-graph/concepts/query-language); [permissions](https://learn.microsoft.com/en-us/azure/governance/resource-graph/overview) | Adapt | Kadupul keeps its own hierarchy and deny rule | `Scope`, `AccessContext`, `ScopeGrant`; contract "Administrative scopes and access" | Hidden resources change no result, count, token or warning. Phase 1 |
| Skip-token paging for large results | [Large data sets, "Paging results"](https://learn.microsoft.com/en-us/azure/governance/resource-graph/concepts/work-with-data) | Adapt | Tokens must also be bound to access policy | `PageRequest.page_token`, `policy_version`, order by id | Token reused after a grant change is refused. Phase 1 |
| A truncated result can arrive with no continuation token | Same page: `resultTruncated` without `$skipToken` | Reject | Callers must finish a list or learn they cannot | `next_page_token`, `CODE_TRUNCATED` | Every list either pages to the end or warns. Phase 1; query engine phase 4 |
| Saved shared queries are access-controlled resources | [Shared query template](https://learn.microsoft.com/en-us/azure/governance/resource-graph/shared-query-template) | Adapt | Sharing must not share the author's visibility | Saved queries owned by Symfony (contract "Authority"); planned, phase 4 | Two users run one query and each sees only their scopes. Phase 4 |
| Change records carry type, before and after values, and correlation | [Get resource changes](https://learn.microsoft.com/en-us/azure/governance/resource-graph/changes/get-resource-changes) | Adapt | Diff versioned facts; store actor only when reported | Bitemporal store, `ReadOptions`; diff and actor provenance planned, phase 2 | Diff of two times lists old and new values and invents no actor. Phase 2 |
| Short fixed change window with manual export beyond it (14 days in this example) | [Change Analysis, "Data retention"](https://learn.microsoft.com/en-us/azure/governance/resource-graph/changes/resource-graph-changes) | Reject | Retention is the operator's policy | `CODE_HISTORY_UNAVAILABLE`; retention setting planned, phase 2 | A read past a configured boundary returns the warning, not an empty result. Phase 2 |

## Microsoft Graph delta query

All rows cite [Delta query overview](https://learn.microsoft.com/en-us/graph/delta-query-overview).

| Pattern | Source | Decision | Why | Kadupul element | Proving test and phase |
| --- | --- | --- | --- | --- | --- |
| Initial enumeration pages, then hands off to deltas through a token (`nextLink`, then `deltaLink`) | "Use delta query to track changes" | Adopt | No gap between baseline and increments | `SnapshotPart`, `SnapshotComplete`, then `Delta`; `ObservationBatch.checkpoint` | A change made during paging appears after handoff. Phase 2 |
| Tokens are opaque, stored by the client, and encode the original query | "State tokens" | Adopt | The consumer cannot alter the meaning of a cursor | `checkpoint`; public change cursor bound to filter and `policy_version` planned, phase 4 | Restart resumes; altered filter is refused. Phases 2, 4 |
| An expired or reset token (`410 Gone`, `syncStateNotFound`) forces a full resync | "Synchronization reset", "Token duration" | Adopt | Skipping the gap silently loses deletes | `SourcePhase::Synchronizing`; cursor-expired error planned in `Source` status and the change feed, phases 2 and 4 | Expiry triggers a full scan retiring gap deletes. Phase 2 |
| Removed items are returned as tombstones with a reason | "Resource representation" (`@removed`) | Adopt | Consumers must drop deleted items, and restorable differs from gone | `LIFECYCLE_DELETED`, `LIFECYCLE_RETIRED`; feed tombstones planned, phase 4 | Delete, retire and restore are each visible in the feed. Phase 4 |
| The same change may be replayed | "Replays" | Adopt | At-least-once delivery is the safe assumption | `idempotency_key`; no new version for an unchanged value planned, phase 2 | Replayed items add no history. Phase 2 |
| "Sync from now" skips the baseline (`$deltatoken=latest`) | "Use delta query" note | Reject | Without a baseline, absent and unseen look alike | Every connector starts with a snapshot | A new source reports no completeness before its first `SnapshotComplete`. Phase 2 |

## Google Cloud Asset Inventory and application topology

| Pattern | Source | Decision | Why | Kadupul element | Proving test and phase |
| --- | --- | --- | --- | --- | --- |
| A full resource name and an ancestor list locate an asset | [Asset names](https://docs.cloud.google.com/asset-inventory/docs/asset-names); [RPC reference, `Asset`](https://docs.cloud.google.com/asset-inventory/docs/reference/rpc/google.cloud.asset.v1) | Adapt | Native names are aliases. Reuse rules: not verified | `Alias` with `incarnation`; ancestors map to `Scope` | Move keeps the id; a new generation gets a new id. Phase 2 |
| Feed events carry an observation window, a `deleted` flag and the prior asset with its own validity state | [Monitor changes](https://docs.cloud.google.com/asset-inventory/docs/monitor-asset-changes); [`TemporalAsset`](https://docs.cloud.google.com/asset-inventory/docs/reference/rpc/google.cloud.asset.v1) | Adapt | Derive "before" from history; the prior copy can be invalid. Ordering guarantees: not verified | `observed_at_ns`, `ResourceChange::Delete` | Reordered and duplicated fixtures converge to the same state. Phase 2 |
| Inventory is eventually consistent | [Overview](https://docs.cloud.google.com/asset-inventory/docs/asset-inventory-overview) | Adapt | Say how current an answer is | `ReadMetadata.position`, `min_position`, `SourceStatus.last_full_sync_ns`, `CODE_STALE` | A lagging source yields a stale state, not a current one. Phase 2 |
| Search across organization, folder or project scope | [Search resources](https://docs.cloud.google.com/asset-inventory/docs/search-resources) | Adapt | Filter by permission before ranking | Full-text search planned, phase 4 | Hidden matches affect no rank, count or page. Phase 4 |
| Relationship data behind a paid tier | [Relationship types](https://docs.cloud.google.com/asset-inventory/docs/relationship-types) | Reject | Derive VM, NIC, subnet and network edges from resource properties | `RelationshipObservation` from the read-only adapter | Fixtures without relationship content produce the four-type chain. Phase 2 |
| Discovered resources are distinct from those registered to an application, which carry owner and criticality | [App Hub overview](https://docs.cloud.google.com/app-hub/docs/overview) | Adapt | Discovery is evidence; membership is intent | `kadupul.*` types, `FACET_DESIRED_CONFIG`; planned, phase 3 | Rediscovery never alters declared membership. Phase 3 |
| Observed edges come from traces over a bounded window (one hour in this example) | [Application topology](https://docs.cloud.google.com/monitoring/docs/application-topology) | Adapt | Silence does not prove independence | `layer` "observed" with a validity interval; planned, phase 3 | A quiet declared dependency remains and is not reported healthy or removed. Phase 3 |
| Structured traversal correlating several domains | [App Topology overview](https://docs.cloud.google.com/app-topology/overview) | Adapt | Semantics not verified; Kadupul defines rooted, bounded patterns | Typed query engine planned, phase 4 | A rooted pattern never crosses a hidden node and warns when bounded. Phase 4 |

## AWS Config and CloudWatch application map

| Pattern | Source | Decision | Why | Kadupul element | Proving test and phase |
| --- | --- | --- | --- | --- | --- |
| Identity includes account, region, type and resource id, not a display name | [`ConfigurationItem`](https://docs.aws.amazon.com/config/latest/APIReference/API_ConfigurationItem.html) | Adopt | A short id alone is not a safe key | `Alias.authority`, `resource_type`, `value`; region carried in the authority | Equal ids in two accounts or regions stay two resources. Phase 2 |
| A per-resource state id orders items (`configurationStateId`), separate from capture time | Same page; [components](https://docs.aws.amazon.com/config/latest/developerguide/config-item-table.html) | Adopt | Late delivery must not overwrite newer state | `observed_at_ns` exists; source ordering token planned, phase 2 | An older item delivered late enters history without becoming current. Phase 2 |
| "Not recorded" is distinct from "deleted" | [`configurationItemStatus`](https://docs.aws.amazon.com/config/latest/APIReference/API_ConfigurationItem.html); [non-recorded resources](https://docs.aws.amazon.com/config/latest/developerguide/select-resources.html) | Adopt | A collection gap must never look like removal | Per-source, per-partition, per-type coverage planned, phase 2 | Excluding a type retires nothing and marks it not collected. Phase 2 |
| Initial discovery, incremental items, and periodic history and on-demand snapshots | [How AWS Config works](https://docs.aws.amazon.com/config/latest/developerguide/how-does-config-work.html) | Adapt | Require no recorder; replay captured batches | `ObservationBatch`, scheduled snapshots; replay planned, phase 2 | Replaying a captured batch sequence rebuilds identical facts. Phase 2 |
| Each item lists the resource's relationships; these exclude network and data flow | [Components, note 1](https://docs.aws.amazon.com/config/latest/developerguide/config-item-table.html) | Adapt | Omission means removal only if the set is declared complete | `RelationshipType.layer`; "complete relationship set" marker planned, phase 2 | A detached ENI edge ends; no traffic dependency is inferred from configuration. Phase 2 |
| Configurable history retention (30 to 2557 days in this example) | [`RetentionConfiguration`](https://docs.aws.amazon.com/config/latest/APIReference/API_RetentionConfiguration.html) | Adopt | Operators trade storage for history | Retention setting planned, phase 2 | Compaction moves the boundary and old reads warn. Phase 2 |
| Known but uninstrumented services stay on the map, visibly distinct | [Application map](https://docs.aws.amazon.com/AmazonCloudWatch/latest/monitoring/ServiceMap.html) | Adopt | Missing telemetry is information | `PROPERTY_STATE_UNKNOWN`; planned health view, phase 3 | An unmonitored dependency shows unknown, never healthy. Phase 3 |
| Service health (SLI and SLO) is overlaid on observed topology | Same page, "Service insights" | Adapt | Health is a conclusion, not configuration | `FACET_DERIVED`; ALL, ANY and quorum rules planned, phase 3 | Each rule gives expected health with unknown inputs preserved. Phase 3 |

## Cross-cutting decisions

- **Hierarchy.** Azure nests management groups and subscriptions; Google nests organization, folder and project; AWS records per account and region. Kadupul keeps one scope tree. `Scope.kind` is informational. Region is location, not a scope, but is a synchronization partition.
- **Snapshot completion.** `SnapshotComplete` names resource types only. Phase 2 must also name the partition and relationship types it covers, so one region cannot retire another's resources.
- **Relationships.** Availability and meaning differ, including a paid tier. Kadupul derives configuration edges itself and keeps declared, configured and observed layers separate.
- **History.** Retention differs (14 days, 35 days, configurable years) and delta tokens expire. Kadupul uses operator-set retention, reports the boundary, and resyncs on expiry. Google's 35-day figure is from the [overview](https://docs.cloud.google.com/asset-inventory/docs/asset-inventory-overview).
- **Deletion.** References use explicit events, tombstones or full scans. Kadupul accepts only explicit deletion or absence from a completed, covered scan.

## Sources read

Fetched 2027-01-01 through an extracting tool; some long pages only in part.

- https://raw.githubusercontent.com/openconfig/public/master/release/models/openconfig-extensions.yang
- https://raw.githubusercontent.com/openconfig/public/master/doc/semver.md
- https://raw.githubusercontent.com/openconfig/public/master/doc/openconfig-example.yang
- https://github.com/openconfig/public/releases
- https://www.rfc-editor.org/rfc/rfc8345.html
- https://raw.githubusercontent.com/openconfig/reference/master/rpc/gnmi/gnmi-specification.md
- https://learn.microsoft.com/en-us/azure/governance/resource-graph/overview
- https://learn.microsoft.com/en-us/azure/governance/resource-graph/concepts/work-with-data
- https://learn.microsoft.com/en-us/azure/governance/resource-graph/concepts/query-language
- https://learn.microsoft.com/en-us/azure/governance/resource-graph/shared-query-template
- https://learn.microsoft.com/en-us/azure/governance/resource-graph/changes/resource-graph-changes
- https://learn.microsoft.com/en-us/azure/governance/resource-graph/changes/get-resource-changes
- https://learn.microsoft.com/en-us/graph/delta-query-overview
- https://docs.cloud.google.com/asset-inventory/docs/asset-inventory-overview
- https://docs.cloud.google.com/asset-inventory/docs/asset-names
- https://docs.cloud.google.com/asset-inventory/docs/monitor-asset-changes
- https://docs.cloud.google.com/asset-inventory/docs/search-resources
- https://docs.cloud.google.com/asset-inventory/docs/search-query-syntax
- https://docs.cloud.google.com/asset-inventory/docs/relationship-types
- https://docs.cloud.google.com/asset-inventory/docs/reference/rpc/google.cloud.asset.v1
- https://docs.cloud.google.com/app-hub/docs/overview
- https://docs.cloud.google.com/monitoring/docs/application-topology
- https://docs.cloud.google.com/app-topology/overview
- https://docs.aws.amazon.com/config/latest/developerguide/config-item-table.html
- https://docs.aws.amazon.com/config/latest/developerguide/how-does-config-work.html
- https://docs.aws.amazon.com/config/latest/developerguide/stop-start-recorder.html
- https://docs.aws.amazon.com/config/latest/developerguide/select-resources.html
- https://docs.aws.amazon.com/config/latest/APIReference/API_ConfigurationItem.html
- https://docs.aws.amazon.com/config/latest/APIReference/API_Relationship.html
- https://docs.aws.amazon.com/config/latest/APIReference/API_RetentionConfiguration.html
- https://docs.aws.amazon.com/AmazonCloudWatch/latest/monitoring/ServiceMap.html
