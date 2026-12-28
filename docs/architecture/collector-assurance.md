<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Collector authorization and evidence

**Production status: disabled.** Keep using the installed poller. The adapters
below have no application route, active plan provider or production write
permission. Enabling a listener alone cannot create an authorized collector.
See the [architecture and sources](defense-reference-architecture.md#design-sources)
and [implementation inventory](../model-driven-monitoring.md#status).

## Traceability matrix

Read each status against the boundary in that row. Implemented means code
and automated tests exist at that boundary. Partial means additional controls
are required before deployment. Pending means the control is still a design
decision. No row represents an accreditation finding.

| Pillar and guidance | Boundary and status | Test or acceptance criterion |
| --- | --- | --- |
| User, DoD Zero Trust and cybersecurity architectures | **Partial.** The [plan authorizer](../../src/Monitoring/Infrastructure/Security/IdentityPlanActivationAuthorizer.php) requires the current console actor, device management, device visibility and separate permission for the exact transition. No production permission provider is configured. | [Revoke visibility or change actor](../../tests/Symfony/Monitoring/IdentityPlanActivationAuthorizerTest.php) between approval and activation. Expect denial and no state change. Before rollout repeat against a locked durable plan store. |
| Device, NSA visibility activity 7.2.4 | **Partial.** [Assignment](../../src/Telemetry/Contract/SampleAssignment.php) binds a workload and site to a device and explicit series. | [Reject a mixed-device batch](../../tests/Symfony/Telemetry/IngestSamplesTest.php) before claiming it. A site move must invalidate old grants. Verify the authoritative feed and incident correlation before rollout. |
| Applications and workloads, DAF API principle 5.3 | **Implemented at intake.** [The adapter](../../src/Telemetry/Infrastructure/Collector/CollectorIntake.php) checks listener identity, format and limits. [The use case](../../src/Telemetry/Application/IngestSamples.php) checks the live grant at submission and requires a final atomic claim. | [Request tests](../../tests/Symfony/Telemetry/CollectorIntakeTest.php) require rejection for identity headers alone, unexpected fields, malformed readings and oversized bodies. Keep this path isolated from browser, CLI and personal API credentials. |
| Data, Army UDRA tables 1 and 8 | **Partial.** The server supplies provenance. The grant fixes protocol, metric, resource, unit and type. Unknown readings preserve a gap. [Storage](../../src/Graphing/Application/Command/RecordSamples.php) independently checks field ownership. | [Storage tests](../../tests/Symfony/Graphing/RecordSamplesTest.php) and [wiring tests](../../tests/Symfony/ModelDrivenWiringTest.php) require no default writes. Pending work includes durable quality and provenance alongside RRD values. |
| Network and environment, OT visibility activity 7.1.1.OT | **Partial.** [Example listener](../../deployment/collector/apache.conf) restricts network, certificate issuer, client identity, path and method. | Test the isolated listener with a valid peer, wrong network, missing certificate and wrong issuer. Verify site firewall, renewal, revocation and private pool permissions in the actual deployment. |
| Automation and orchestration, NSA OT guidance | **Partial.** [Outbox](../../src/Telemetry/Infrastructure/Collector/CollectorOutbox.php) limits disconnected batches by age, count and grant validity. | [Outage tests](../../tests/Symfony/Telemetry/CollectorIntakeTest.php) require identical retries, explicit overflow, expiry counts and fresh authorization on reconnect. Persistent buffering and a read-only site pilot remain pending. |
| Visibility and analytics, NSA activities 7.1.2 and 7.2.4 | **Partial.** [Audit handoff](../../src/IdentityAccess/Infrastructure/Audit/UnixSocketAuditTrail.php) verifies a receipt for the specific authorization event. | [Socket tests](../../tests/Symfony/IdentityAccess/UnixSocketAuditTrailTest.php) reject missing, late and mismatched receipts. **Pending.** Demonstrate immutable retention with a separate operator, deletion refusal, retrieval and reconciliation against committed changes. |
| Delivery across pillars, DoD DevSecOps | **Partial.** Symfony tests run in [CI](../../.github/workflows/ci.yml). The [release pipeline](../../.github/workflows/release.yml) verifies archive and image provenance. | Require current checks and review before merging. Retain the signed release evidence, SBOM and [restore results](../testing/release-rehearsal.md) for the exact candidate. Test collector rollback with legacy polling before pilot approval. |

## Threat model

The operator account, device, collector process, transport and storage writer
occupy separate trust boundaries. Treat any one collector as potentially
compromised. Protect the site credential store, plan revisions, measurements,
RRD files and evidence of changes.

| Failure or threat | Enforcement and residual risk |
| --- | --- |
| A stolen operator session submits a different actor or a stale plan. | Recheck the actor and transition on each call. The in-memory store catches sequential duplicate IDs. Durable transactional checks are still required to handle concurrent writers. |
| A workload uses another site's assignment or changes one series. | Match the provisioned site and every tuple before writing. A compromised authorized source can still send false values in scope. Compare with an independent observation before acting on them. |
| A connection fails after a partial write. | Reserve a batch before storage. Replays are refused even if a receipt was lost. Reconcile the batch with storage before resubmission. There is no exactly-once guarantee. |
| A partition outlasts approval. | Expire the local buffer and report gaps. A disconnected collector cannot learn of immediate revocation. Use short leases, stop polling at expiry and validate again on delivery. |
| An administrator can change the application's log. | The operator must independently preserve acknowledged records. An accepted receipt establishes the receiver's assertion only. A compromised receiver or lost retention policy still requires detection. |

## Decision record for the collector boundary

### Status

Proposed for isolated deployments. The production services remain disabled.

### Context

A collector can observe a device without needing access to the application
database. Legacy sites still need local PHP and Spine polling. The site may be
disconnected when an assignment changes.

### Decision

Keep the [versioned collection plan](../adr/0005-php-control-plane-independent-collectors.md)
unchanged. Supply a separate, expiring assignment for one authenticated
workload and one device. Resolve device credentials at the site. Use a private
FastCGI pool for remote intake. A site can retain existing local polling
without the listener, an identity provider or a new daemon.

### Consequences

The site operator owns certificate and grant lifecycle, reliable time and
evidence retention. A revoked or stale grant blocks the entire batch. The
application retains the authority to accept each series and choose storage.

### Alternatives

Direct central database access would grant each collector unnecessary reach.
Using sample labels as identity would allow each producer to choose its own
authority. A mandatory remote service would prevent standalone installations.

## Verify the pilot locally

After [building Kadupul](../../README.md#build-from-source) and
[installing the test dependencies](../../README.md#run-tests), run these
checks from the repository root in a disposable checkout.

```sh
mise exec -- tests/vendor/bin/pest --test-directory=. -c phpunit-symfony.xml \
  tests/Symfony/ModelDrivenWiringTest.php \
  tests/Symfony/Monitoring/ActivateCollectionPlanTest.php \
  tests/Symfony/Monitoring/IdentityPlanActivationAuthorizerTest.php \
  tests/Symfony/Telemetry/CollectorIntakeTest.php \
  tests/Symfony/Telemetry/IngestSamplesTest.php \
  tests/Symfony/Graphing/RecordSamplesTest.php \
  tests/Symfony/IdentityAccess/UnixSocketAuditTrailTest.php
```

Check the test summary for failures and skips. The tests cover loss of
permission between approval and activation, batches outside the assigned
device or series, failed audit receipts and the default ban on pilot writes.
A skipped check leaves that behavior unverified on your platform.

Run the [isolated transport check](../../deployment/collector/README.md#isolated-transport-check)
separately. It sends requests to a temporary Apache listener on loopback.
A valid client must reach the PHP probe. Each peer must reject a certificate
from an untrusted issuer. This probe has no connection to the assignment
store or RRD files. A passing result leaves durable replay protection and
audit retention to be verified before rollout.

## Pilot contract

The [listener](../../deployment/collector/README.md) supplies verified
`SSL_CLIENT_VERIFY` and `KADUPUL_COLLECTOR_ID` server parameters on a private
socket. The operator maps that identity to one positive site ID. Provision
unique identities under a dedicated collector CA. Never expose the handler
through the normal web pool or trust a forwarded client identity.

Send only `POST /collector/v1/samples` with `Content-Type: application/json`.
Include a fixed Content-Length. The limit is 65,536 bytes and 128 samples. The example is illustrative and
grants no access.

```json
{
  "assignment": "west-19",
  "plan": "bdc88047-ef60-8562-9bb4-8bb17c4d362a",
  "batch": "cycle-17",
  "samples": [
    {
      "device": 42, "protocol": "snmp", "metric": "interface.in_octets",
      "kind": "interface", "resource": "eth0", "type": "counter",
      "unit": "octets", "time": 1760000000, "value": "18446744073709551615",
      "quality": "good"
    }
  ]
}
```

Use whole UTC epoch seconds and exact decimal strings. Only good readings
may carry numbers. Use `null` for non-good quality until the storage path
can preserve quality separately. The first version excludes labels, credential
references, restart flags and counter widths. HTTP 200 returns an ordered
`outcomes` array. Check every position for `accepted` or a rejection code.
A 403 can mean a revoked or consumed grant. A 503 leaves the write outcome
uncertain. Never generate a new ID to evade a previous claim. Account for
all samples before acknowledging the head of the in-memory queue. Restart
loses pending batches. Plan for a visible gap on restart.

The [assignment store contract](../../src/Telemetry/Application/Contract/SampleAssignments.php)
requires an authoritative read and an atomic claim shared across workers.
The production store is pending. Keep intake disabled until the store rechecks
site membership, grant expiry and revocation at claim time, and preserves
unexpired claims across restarts. Never reuse an assignment ID. A full store
must refuse new claims. Test concurrent submissions, clock rollback and crash
recovery before enabling intake.

## Audit and rollout

The optional Unix socket adapter sends the existing `kadupul.audit.v1`
JSON and a line feed. The receiver must durably append that exact line, reply
with `STORED`, one space and the lowercase SHA-256 digest of the line including
its terminator, send one line feed and close. Use a dedicated collector UID
and restricted socket directory. Keep the application outside the receiver's
administrative group. Deny authorization if the receipt fails. A decision
event reports the result of the permission check. It cannot prove a transaction
committed.

Start with passive observation at one approved site and a recording sink.
Measure queue growth, expiry and refusal counts. Do not enable active OT
polling, automated device changes or production writes. Test disconnect,
revocation, corrupted state, audit failure, capacity exhaustion and restart.
Rollback closes intake first, stops the new writer and verifies legacy field
ownership before restoring the previous poller. Preserve the replay ledger
and audit records until all relevant assignments expire and retention policy
allows disposal.
