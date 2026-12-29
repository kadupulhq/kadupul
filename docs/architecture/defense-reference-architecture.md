<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Defense reference architecture for Kadupul

Keep the Symfony application in charge of what may run. Give each collector
permission to observe only its assigned devices. Check every sample against
that assignment before it reaches storage. Preserve enough evidence to explain
who authorized collection, what ran and which data an operator can trust.

This is the target design for new work on main. The
[implementation inventory](../architecture-alignment.md) and
[monitoring status](../model-driven-monitoring.md#status) describe today's
deployment. Existing PHP and Spine polling continue unchanged. This design
makes no claim of DoD certification or authorization to operate.

## What crosses each boundary

The diagram shows the target flow. The [traceability matrix and threat
model](collector-assurance.md) identify tested adapters, deployment assumptions
and unresolved controls. No remote intake or external audit export is enabled.
The boxes describe responsibilities
and can share a host. Small installations can keep a single application and
local polling.

```mermaid
flowchart LR
    User[Operator or scheduled job] -->|Authenticated request| App
    subgraph Application
        App[Symfony use case] -->|Actor, action, resource| IAM[IdentityAccess]
        IAM -->|Decision| App
        App -->|Approved change| Plan[Monitoring]
        Intake[Collection intake] -->|Validated sample| Sink[Graphing]
        Sink -->|Owned field| RRD[(RRD)]
        App --> Audit[Audit trail]
        Intake --> Audit
    end
    subgraph Site
        Worker[Collector] -->|Approved observations| Device[Device]
        Device -->|Readings| Worker
    end
    Plan -->|Active plan and assignment| Worker
    Worker -->|Authenticated batch| Intake
    Audit -->|Restricted export| SOC[Site security team]
```

Keep domain logic behind [module contracts](../architecture.md#module-boundaries).
HTTP, CLI and worker adapters establish caller identity. Each application
command checks the action on its resource. A gateway can reject malformed
requests early. A job must recheck permission when it executes, even when the
user could schedule it earlier. A deployment supplies its identity provider,
workload credentials, network isolation, secret storage and log retention.

## Decisions by Zero Trust pillar

| Pillar | Evidence in Kadupul today | Rule for new work |
| --- | --- | --- |
| User | [BindingApprovalGuard](../../src/Monitoring/Infrastructure/Workflow/BindingApprovalGuard.php) compares the signed-in actor with the requested actor and requires an audited decision. | Derive identity from the authenticated context. Check device access and action permission separately, including on exports. |
| Device | Inventory owns device IDs and sites. [CollectorIdentity](../../src/Platform/Infrastructure/Legacy/CollectorIdentity.php) reports local topology. | Track the monitored device separately from the collecting workload. Bind each workload identity to its permitted site and devices. Hostnames can change. |
| Applications and workloads | [ActivateCollectionPlan](../../src/Monitoring/Application/ActivateCollectionPlan.php) gates approval and activation. The [authorization adapter](../../src/Monitoring/Infrastructure/Security/IdentityPlanActivationAuthorizer.php) is tested in isolation. Production grants are absent. | Deny by default. Check the exact plan and transition. Recheck permission and revision inside the transaction that changes state. |
| Data | [Sample](../../src/Telemetry/Contract/Sample.php) carries device, metric, resource, protocol, UTC time, unit and quality. [RecordSamples](../../src/Graphing/Application/Command/RecordSamples.php) checks bindings and field ownership. | Join samples to an authenticated producer and active plan. Treat source text as metadata. Preserve unknown values through storage and display. |
| Network and environment | [ADR 0005](../adr/0005-php-control-plane-independent-collectors.md) proposes versioned plans with credential references. | Use mutually authenticated TLS for remote intake and plan retrieval. Resolve credentials at the site. Give new remote collectors no central database credentials or writable RRD mounts. |
| Automation and orchestration | Plans progress from proposed to approved to active. [Native alerting](../alerting.md) optionally evaluates data source rates and queues email. | Keep collection and remediation permissions separate. An incident grants no authority to change a device. |
| Visibility and analytics | [AuditEvent](../../src/IdentityAccess/Contract/AuditEvent.php) defines a closed event format. [Local audit storage](../architecture-alignment.md#audit-event-policy) covers selected operations. | Correlate decisions and outcomes by trusted ID. Link incidents to stable device IDs within the site's access scope. Restrict and monitor off-host export. |

## From approval to a graph

1. **Decide whether the request can proceed.** A disabled activation policy,
   missing authorizer or blank actor stops activation before the plan store is
   read. Otherwise load the requested plan once for the resource decision.
   Check the actor on that plan before enumerating other plans or changing
   state. Approval alone grants no right to activate.
2. **Commit the change.** Before exposing activation, persist the plan,
   supersession and pack change atomically. Record the authorization decision
   and the final outcome separately under one correlation ID. Block a change
   if the decision cannot be recorded. Persist pending outcome delivery with
   the change so an export outage cannot erase evidence. Exclude credentials,
   raw requests, exception text and arbitrary labels from audit events.
3. **Issue a bounded assignment.** Keep the existing
   [v1](../schemas/collection-plan.schema.json) and
   [v2](../schemas/collection-plan.v2.schema.json) formats readable. Carry the
   site, permitted collector, plan ID and expiry in a separate versioned
   assignment. For operational technology sites, start with passive inputs.
   Require site approval for active polling and explicit rate limits.
4. **Accept readings.** At intake, match the authenticated collector, current
   assignment, device, protocol, metric and resource. Reject revoked or expired
   assignments. Deduplicate retries by producer, assignment and batch ID.
   The server resolves the storage field from the approved binding. Only one
   writer owns a field, including during migration from the legacy poller.
5. **Handle disconnection.** Stop new collection at assignment expiry. Bound
   the local queue by age and size. Report loss and stale data as gaps. On
   reconnect, revalidate queued batches before replay and count rejections.
   Operators must be able to distinguish missing data from a healthy device.

## Rollout and evidence

Keep each capability disabled until its checks pass. Change the
[status table](../model-driven-monitoring.md#status) with each implementation.

| Stage | Evidence required before enabling it |
| --- | --- |
| Internal policy checks, implemented | [Activation tests](../../tests/Symfony/Monitoring/ActivateCollectionPlanTest.php) cover denied reads and denied transitions. [Container tests](../../tests/Symfony/ModelDrivenWiringTest.php) verify the default activation and write gates stay closed. |
| Operator activation, partial | Exercise signed-in, revoked and wrong-device actors with a durable store. Race two approvals and two activations. Inject audit and commit failures. Verify one active plan per device and pack, no partial changes and accurate outcomes. |
| Collector pilot, partial | Test one isolated site without writes. Reject cross-site, expired and replayed batches. Disconnect, fill the queue, reconnect and verify loss counters and deduplication. Measure throughput and storage against the site's sample rate and outage budget. |
| Storage and visibility, pending | Compare readings and gaps with the existing poller. Test writer handoff, incident visibility, restricted audit export and [rollback](../testing/release-rehearsal.md). To roll back, close intake, stop the new writer and verify ownership before resuming the old writer. |

## Design sources

The [DoD Cybersecurity Reference Architecture v5 (2023)](https://dowcio.war.gov/Portals/0/Documents/Library/CS-Ref-Architecture.pdf#page=7)
provides the security baseline. The [DoD Zero Trust Reference Architecture v2 (2022)](https://dowcio.war.gov/Portals/0/Documents/Library/%28U%29ZT_RA_v2.0%28U%29_Sep22.pdf#page=23)
provides the seven pillars and separates policy decisions from enforcement.
The following service architectures and implementation guidance inform the
specific Kadupul choices above.

- [Army Unified Data Reference Architecture v1.1](https://api.army.mil/e2/c/downloads/2025/02/07/37ae5c1c/udra-v1-1.pdf#page=5), tables 1 and 8, informs sample metadata and quality checks.
- [Department of the Air Force API Reference Architecture v2.0](https://www.dafcio.af.mil/Portals/64/Documents/Strategy/DAF%20API%20Reference%20Architecture%202.0.pdf#page=4), principle 5.3, informs the split between gateway checks and resource decisions.
- [Zero Trust for Operational Technology Activities and Outcomes (2025)](https://dowcio.war.gov/Portals/0/Documents/Library/ZT-OperationalTechnologyActivitiesOutcomes_v2.pdf#page=27), activities 7.1.1.OT and 7.1.3.OT, informs site capacity and log analysis.
- [NSA's 2026 implementation guidance](https://www.nsa.gov/Press-Room/Press-Releases-Statements/Press-Release-View/Article/4393480/nsa-releases-phase-one-and-phase-two-of-the-zero-trust-implementation-guidelines/) includes [Visibility and Analytics](https://www.nsa.gov/Cybersecurity/ZIG/Capabilities/Visibility-and-Analytics/). Activities 7.1.1, 7.1.2 and 7.2.4 guide sizing, parsing and asset correlation.
- [DoD Enterprise DevSecOps Fundamentals v2](https://dl.dod.cyber.mil/wp-content/uploads/devsecops/pdf/DoDEnterpriseDevSecOpsFundamentals.pdf#page=31) informs pipeline controls and release evidence.
- [NSA operational technology guidance, October 2026](https://www.nsa.gov/Press-Room/Press-Releases-Statements/Press-Release-View/Article/4621936/nsa-releases-zero-trust-guidance-for-protecting-operational-technology-systems/) informs repeated workload checks and site isolation.
