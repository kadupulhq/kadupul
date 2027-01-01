# Requirements review, phase 1
Verdict: CHANGES REQUESTED
Candidate: af02a4f775be
Reviewer: not reported by runtime

## Coverage
The shared demonstration passed with the simulator offline during recovery. REQUIREMENTS-1 through REQUIREMENTS-4 are gating. REQUIREMENTS-5 is a documentation issue.

I saved the brief-only oracle in `expected-before-run.md` before opening the other candidate files. I compared all nine sections with the 150 unique IDs, reviewed the baseline matrix, ADRs 0017 to 0022, reference decisions, contract, ledger, CI and changes from `e6e0c8e34`. I exercised the real console and HTTP interfaces. I sampled prior service wiring and compared every published OpenAPI path and method. I found no unjustified removal. ADR 0018 explicitly supersedes 0003 and 0005. The matrix distinguishes code inspection from executed checks and schedules the YANG decision for phase 2.

## Checks executed
All paths below use `S=/private/tmp/claude-501/s/447677073354/scratchpad/review/p1/requirements/scratch`. Commands ran from the assigned clone. Scripts in that directory preserve the exact interactions.

### Build and setup
- Requirement IDs: T-01 to T-03, V-14, V-15, brief §7.1
- Environment and tool versions: macOS 27.3.1 arm64, mise 2026.12.22, Rust and Cargo 1.98.0, PHP 8.4.25, Composer 2.11.4
- Command or interaction (exact): `bash "$S/build.sh"` and `bash "$S/setup.sh"`
- Fixture and seed: Empty Cargo target, cached dependencies, candidate locks, supplied PHP vendor tree. No random seed.
- Expected result and how you derived it (the oracle): §7 requires a clean build of the slice. §8 and ADR 0019 require matching generated bindings.
- Actual result and exit status: Both binaries built offline and all 62 PHP files matched, exit 0. The first build exited 101 when the host compiler cache was unwritable. The retry disabled that cache. Composer dry runs exited 2 and 0 respectively.
- Negative control (what you changed, what happened): With the LDAP exception omitted, Composer rejected the platform. The baseline exception restored success.
- Output saved at: `$S/build.log`, `$S/rebuild.log`, `$S/setup.log`

### Shared demonstration, scopes and discovery
- Requirement IDs: P-09, C-06, C-08, C-22 to C-24, C-27, O-09, O-10, O-12, T-05, T-08, V-06, V-08, X-01, X-09 to X-11, X-16
- Environment and tool versions: Same host and binaries, Python 3.12.12, Docker 29.10.2, MariaDB 10.11.20, jq 1.8.2
- Command or interaction (exact): `TMPDIR="$S" mise exec -- python -Bu "$S/review.py"`, `bash "$S/compare.sh"`, `bash "$S/metadata.sh"`
- Fixture and seed: `tests/graph/scenarios/phase1.json`, starting at 1780315200000000000 ns. Real accounts req-west (5) and req-east (6), realm 31, separate inherited grants. Source edge in west/lab. Fresh database, random local ports, IDs and credentials.
- Expected result and how you derived it (the oracle): Brief §§2, 7 and 8 and the input leaves require stable identity, separate configured and observed MTUs of 9214 and 9000, and access following the parent. The contract requires indistinguishable missing and hidden reads and read metadata.
- Actual result and exit status: Driver exited 0. I stopped the simulator, killed PID 95515 (exit -9), observed HTTP 503 and started PID 96361. Both interfaces returned 200 by ID and path before and after. Ethernet1 retained `kr_01mb9qnbjze2zt7agxvpnrm1pe`, revision 1 and position 12. All fields except request metadata matched. East saw an empty list and byte-identical 404s to a missing ID. Moving lab to east reversed visibility. With access to both parents, the earlier time selection recovered the old path, ID and alias. Deny, deny removal and revocation gave 404, 200 and 404. The registry metadata check failed. The stock web launch failed S5.
- Negative control (what you changed, what happened): Expected UP, then DOWN, then UP on the same saved pair. jq exited 0, 1, 0. A wrong CA yielded DEGRADED, tls and zero observations. Anonymous GET returned 401.
- Output saved at: `$S/review.log`, `$S/compare.log`, `$S/metadata.log`, `$S/{before,after,moved}-Ethernet*.json`, `$S/history.json`, `$S/registry.json`

### Live restart, partial snapshot and advertised support
- Requirement IDs: O-09 to O-11, O-15, C-07, V-06
- Environment and tool versions: Same stack as the shared demonstration, fresh database.
- Command or interaction (exact): `TMPDIR="$S" mise exec -- python -Bu "$S/extra.py"`
- Fixture and seed: `$S/extra.json`, same clock, three interfaces and an additional advertised model `review-advertised` version 1.2.3 with no data.
- Expected result and how you derived it (the oracle): A6 and §3 require exact decimal strings for 2^53+1, 2^63 and 2^64−1. The contract separates advertisement from observation and requires explicit deletion.
- Actual result and exit status: Driver exited 0. All three last-change values matched before and after SIGKILL. Subscriptions rose from one to two and a later DOWN update reached the same ID. Both capability exchanges logged two models. The added model identity was missing from the product evidence.
- Negative control (what you changed, what happened): Withholding sync after one entry kept all three IDs. Explicitly deleting Ethernet3 then returned DELETED by ID and left two listed interfaces.
- Output saved at: `$S/extra.log`, `$S/values.json`, `$S/recovered.json`, `$S/changed.json`, `$S/node.json`, `$S/registry2.json`

### Baseline, obligations and evidence
- Requirement IDs: M-01 to M-04, C-17, C-29, P-05, P-08, P-11, V-14, V-15
- Environment and tool versions: Same host, Git 2.98.0, Python 3.12.12, jq 1.8.2
- Command or interaction (exact): `bash "$S/records.sh"` and `bash "$S/evidence.sh"`. Read the brief against each mapping row, the ADR index, baseline, reference tables, contract and ledger.
- Fixture and seed: Git trees `e6e0c8e34`, `7515b0975`, `40d98c040` and HEAD. No random input.
- Expected result and how you derived it (the oracle): §§1, 2 and 7 require deliberate retention decisions, phase assignments, primary reference choices, controls and workload limits.
- Actual result and exit status: Both scripts exited 0. Baseline is an ancestor. Six GET paths were added, no published paths or methods removed. All five reference families have decisions and test descriptions. A1 to A7, S1 to S5, five absolute budgets and a 20% later regression tolerance exist in the initial ledger. Only ledger and evidence files changed after `40d98c040`. Mapping gaps remain.
- Negative control (what you changed, what happened): The baseline path set lacks all six new routes. The same comparison found all six on HEAD.
- Output saved at: `$S/records.log`, `$S/evidence.log`

## Findings
- ID: REQUIREMENTS-1
- Severity: major
- Location: tests/graph/lib/kgstack.py:102-104, 155-160, 211-212
- Expected: S5 and docs/graph/api.md:19 require the administrative socket setting to be confined to console commands.
- Observed: The acceptance web process launches with both sockets configured. The fixture also puts the same UID on both allowlists.
- Reproduction or reasoning: The subprocess launch observer recorded both settings on the unmodified launcher. The second launch omitted the administrative setting and served all reads. This finding concerns the supplied stack. I did not establish a production exposure.
- How to verify a fix: Assert the actual web launch omits the administrative setting, retain console administration, and verify separate service identities where supported.

- ID: REQUIREMENTS-2
- Severity: major
- Location: graphd/crates/kadupul-gnmi/src/connector.rs:165-180, docs/graph/contracts.md:254-255
- Expected: O-10 requires advertised support to remain distinct from verified data. The phase 1 contract explicitly records advertised models.
- Observed: The connector logs the model count and checks the encoding. It discards the model identities and versions.
- Reproduction or reasoning: The simulator advertised an extra model without returning data for it. The source status, source list, node, registry and interfaces gave no record of that advertisement. The connector sends only connection phase and projected observations onward.
- How to verify a fix: Advertise two model sets of equal size with identical interface data. Recover the distinct names and versions after restart and confirm that only returned paths count as verified.

- ID: REQUIREMENTS-3
- Severity: major
- Location: docs/graph/requirements.md:48, 120-132, 152, 169-172, 187, 193, 204
- Expected: P-08 and brief §7 require phase assignments and observable outcomes for every obligation.
- Observed: The phase 1 clean build has no explicit mapping. D-03 covers all paths in phase 5 and V-14 lists checks. V-08 spans phases 1 and 2 without assigning hybrid 1 alias history to phase 1, and A4 stops at moving and resolving. P-08 omits per-requirement actual results and evidence links. P-11 omits workload isolation.
- Reproduction or reasoning: Other losses include the SDK and ModelRegistry disposition (C-17), service-to-team and dependency mappings (I-07), native incremental collection or complete-snapshot fallback and freshness limits (I-14), later resolution of unresolved endpoints (I-16), edge, membership and freshness triggers (I-19), and the specific pipeline and topology operators and budget dimensions (X-12). These are mapping gaps. Their later implementations are outside this verdict.
- How to verify a fix: Trace each clause to a stable ID, phase, expected outcome and evidence. Include an explicit phase 1 build and historical alias assertion. Keep full reconciliation and two-time history in phase 2.

- ID: REQUIREMENTS-4
- Severity: major
- Location: docs/graph/contracts.md:269-272, src/ResourceGraph/Infrastructure/Symfony/Api/GraphResourceTypeList.php:13-18
- Expected: The phase 1 public contract promises read position and time selection on every response.
- Observed: Authenticated GET /v1/graph/resourceTypes returned 200 with only `resourceTypes`. Clients cannot identify its read position or time selection.
- Reproduction or reasoning: The same jq predicate passed on resource detail and failed on discovery. The response type has only the list field.
- How to verify a fix: Check position and time selection on every successful published read, including registry discovery, against the contract and OpenAPI.

- ID: REQUIREMENTS-5
- Severity: minor
- Location: docs/graph/testing.md:12-20, 29
- Expected: A developer can prepare the listed checks on the pinned runtime.
- Observed: The prerequisite command fails the platform check here. The guide also invokes Pest without listing the separate tests dependency install.
- Reproduction or reasoning: PHP lacks LDAP on this host. The baseline documents both commands. This is an environment and documentation issue.
- How to verify a fix: Follow the testing page from a clean checkout, including the local LDAP caveat and test dependency setup.

## Limitations
The sandbox denied System V semaphore operations. The first two runs exited 1 after PHP timed out, including a 200 response containing a timeout message. See `$S/initial.log`, `$S/operator.log` and `$S/php-timeout.log`. The escalation request failed. I selected Symfony's flock store only in the disposable app configuration and kept rate limiting enabled. I used the harness's provisioning helpers with short scratch paths and independent assertions. I did not run the stock acceptance command unchanged, reinstall all dependencies, run the full suites or measure performance.

The first committed plan and the first connector implementation are sibling commits. I cannot establish the time of pre-coding decisions from that history. The ledger reports concurrent Symfony work during benchmarks and performance.md:107 reports other agents working. The raw results do not prove isolation. I make no budget verdict. I did not re-fetch primary references, verify other reviewers or assess later-phase delivery. I removed the disposable stacks and build output. Tracked files were unchanged.

## Recommendations (not binding)
Show one continuous console-to-HTTP example with a scoped path, an alias and a read after restart. Validate the OpenAPI warmup body as JSON so a PHP timeout with status 200 cannot count as readiness.
