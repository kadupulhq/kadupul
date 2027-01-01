# Security review, phase 1
Verdict: CHANGES REQUESTED
Candidate: af02a4f775be
Reviewer: claude-opus-5-6 (Anthropic)

One finding is gating: SECURITY-1. Answers to a scoped account disclose that hidden ancestor scopes exist, how many there are, and their identifiers, which requirement X-16 forbids. SECURITY-2 to SECURITY-7 are not gating. Controls S1, S2, S3 and S5 held in every runtime check I made. S4 held for every read, filter, token and revocation check through Symfony. It had three failures, described in SECURITY-1, SECURITY-2 and SECURITY-4.

## Coverage

| Area | Expected policy | Result |
| --- | --- | --- |
| S1 TLS | Only a certificate chaining to the named CA; otherwise nothing ingested, `DEGRADED`, class `tls`; no switch to disable verification | Held, 13 of 13 checks |
| S2 Credentials | Reference only; secret absent from store, debug logs, RPC and API; escapes refused | Held, 23 of 23. See SECURITY-5 for other secret-like settings |
| S3 Local RPC | No TCP listener; sockets 0660; unlisted uid refused; no `GraphAdmin` on the read socket | Held, 23 of 23 |
| S4 Reads | Hidden equals absent; deny wins; tokens bound; changes immediate | 110 of 113 passed. Failures: SECURITY-1, SECURITY-2, SECURITY-4 |
| S5 Web tier | Web process has no administrative socket | The web tier serves all reads without it. The project's own harness does not run that way (SECURITY-3) |
| API input | Client error, never 5xx or internals | Held, 25 of 25 |
| PHP to daemon trust | ADR 0022 must be honest | It states that the daemon trusts the context, and that any process able to open the read socket can read as any principal. One other sentence is inaccurate (SECURITY-2) |
| Dependencies, committed secrets | No known advisory, no secret | None found |

## Checks executed

Shared environment: macOS 27.3.1 arm64, rustc 1.98.0, PHP 8.4.25, Python 3.12.12, Docker 29.10.2, MariaDB 10.11 in a disposable container. Candidate release binaries of `kadupul-graphd` and `kadupul-gnmi-sim`. `R` below is `/private/tmp/claude-501/s/447677073354/scratchpad/review/p1/security`.

Checks 1 to 6 come from one script, `R/scratch/review.py`, with a protobuf and gRPC-Web client I wrote from the `.proto` files (`R/scratch/pb.py`). It reuses `tests/graph/lib` only to start the stack.
- Command: `mise exec -C ../clone -- python3 R/scratch/review.py` (run from `R/scratch`).
- Fixture: the phase 1 simulator scenario (one node, two interfaces), scopes `hid-region/site-a`, `site-b` and `hold`, and seven accounts. Passwords and keys are random per run; there is no fixed seed.
- Result: 198 checks, 195 passed, 3 failed. The script always exits 0, so the counts are the result.
- Output: `R/scratch/out/review.txt`, `R/scratch/out/review.json`.

### 1. S1 TLS
- Requirement IDs: S1
- Environment and tool versions: shared
- Command or interaction (exact): script function `s1_s2`. Cases: wrong CA; wrong `server_name`; plaintext listener that replies; plaintext listener that closes; wrong CA plus source settings `insecure`, `skip_verify`, `tls=false`. The daemon ran with `SSL_CERT_FILE` naming the correct CA, so a fallback to system trust would show.
- Fixture and seed: shared
- Expected result and how you derived it (the oracle): from the S1 text: `DEGRADED`, class `tls`, 0 resources, and no RPC counted by the simulator.
- Actual result and exit status: as expected in all five cases. Both plaintext listeners received only TLS ClientHello records, never the password or an HTTP/2 preface. The simulator's RPC counters stayed at 0.
- Negative control (what you changed, what happened): with the right CA, the right CA plus `server_name="localhost"`, and a symlink that stays inside the directory, the source went `LIVE` and ingested.
- Output saved at: `R/scratch/out/review.txt`

### 2. S2 credentials
- Requirement IDs: S2
- Environment and tool versions: shared; daemon log level `debug`, the most verbose it accepts
- Command or interaction (exact): refusal cases: `..`, absolute path, missing `file:` prefix, empty reference, the password itself as the reference, file symlink, directory symlink, and `ca_file` escaping by `..`, absolute path and symlink. Then a search for the password and API tokens (raw, base64, hex) over 2436 files, including 6 store files, the daemon and web logs, and 155 API bodies. `ListSources` was searched for the password.
- Fixture and seed: shared
- Expected result and how you derived it (the oracle): S2 text: refused at registration (`INVALID_ARGUMENT`) or `DEGRADED` with class `credentials`; zero hits.
- Actual result and exit status: as expected; zero hits. The log contained DEBUG lines.
- Negative control (what you changed, what happened): a planted password file was detected. Removing the containment check made all three symlink cases go `LIVE` (check 7).
- Output saved at: `R/scratch/out/review.txt`

### 3. S3 sockets
- Requirement IDs: S3
- Environment and tool versions: shared, `lsof`
- Command or interaction (exact): script function `s3`: listening sockets, modes, seven `GraphAdmin` methods and four path variants on the read socket, and daemons whose `read_uids` or `admin_uids` excluded my uid.
- Fixture and seed: shared
- Expected result and how you derived it (the oracle): S3 text. An unserved gRPC service answers `UNIMPLEMENTED` (12) by the gRPC specification.
- Actual result and exit status: no TCP or UDP socket; both sockets 0660; staging directory 0700; all seven methods returned 12 and every path variant was refused. An excluded uid was closed without an answer, and the refusal was logged with the uid.
- Negative control (what you changed, what happened): `lsof` found the simulator's listener; `GetStatus` worked on the admin socket; a mutated peer check was caught (check 7).
- Output saved at: `R/scratch/out/review.txt`

### 4. S4 through Symfony
- Requirement IDs: S4, X-16
- Environment and tool versions: shared; web server on PHP's built-in server
- Command or interaction (exact): script function `s4`: get, resolve, list and scope reads as accounts with a grant, another site's grant, no grant, root allow plus region deny, no realm, and no token.
- Fixture and seed: shared
- Expected result and how you derived it (the oracle): hidden and absent ids give the same status, body and headers; lists are empty without a token; 401 without a token, 403 without the realm; tokens refused after a grant change, for another account, another filter, another endpoint, or when altered; revocation and scope moves apply on the next request. X-16 adds that hidden scope names, counts and existence are never disclosed.
- Actual result and exit status: all held except two X-16 checks (SECURITY-1, SECURITY-2). An account with identical grants was refused another account's token.
- Negative control (what you changed, what happened): a permitted answer differs from an absent one, so the comparison can fail. See also check 7. List comparisons exclude `ETag`, `Content-Length`, position and timestamps; two identical requests for an absent id also get different ETags.
- Output saved at: `R/scratch/out/review.txt`

### 5. S4 directly at the daemon
- Requirement IDs: S4
- Environment and tool versions: shared
- Command or interaction (exact): hand-encoded gRPC-Web calls on the read socket with eight grant combinations, missing and empty contexts, tokens, relationships, and historical reads.
- Fixture and seed: shared
- Expected result and how you derived it (the oracle): rules 1 to 7 and 10 in `docs/graph/contracts.md`, and the review brief for tokens of another principal.
- Actual result and exit status: raw bytes for hidden and absent are identical. Every deny and inheritance case was correct. Median `GetResource` time was 78 us for both hidden and absent (400 each). One failure: another principal's token is accepted (SECURITY-4).
- Negative control (what you changed, what happened): the permitted read returns status 0; see check 7.
- Output saved at: `R/scratch/out/review.txt`

### 6. S5 and API input handling
- Requirement IDs: S5
- Environment and tool versions: shared
- Command or interaction (exact): web server started without `KADUPUL_GRAPH_ADMIN_SOCKET`, its environment read with `ps`; 24 malformed requests (ids, page sizes, tokens, paths, times, unknown parameters) and one oversized page size; daemon stopped during use.
- Fixture and seed: shared
- Expected result and how you derived it (the oracle): S5 text; the `/v1` error envelope; 503 when the daemon is down.
- Actual result and exit status: only `KADUPUL_GRAPH_SOCKET` was present and every read worked. All 24 malformed requests got a 400 or 404 envelope without internals. Daemon down gave 503 without a socket path.
- Negative control (what you changed, what happened): the oversized page size is accepted and returns 200, so the input checks do not simply refuse everything.
- Output saved at: `R/scratch/out/review.txt`

### 7. Negative control: a deliberately broken build
- Requirement IDs: S2, S3, S4
- Environment and tool versions: shared
- Command or interaction (exact): `zsh R/scratch/run.sh`. It changed my clone so that visibility was not checked when loading a resource, credential containment was not enforced, and any non-root uid was admitted. It then reran the script.
- Fixture and seed: shared
- Expected result and how you derived it (the oracle): the matching checks must fail.
- Actual result and exit status: 13 of 68 checks failed, covering all three changes. The S4 part stopped early because the hidden resource was served instead of an error.
- Negative control (what you changed, what happened): this check is the control. The sources were restored with `git checkout` and the daemon rebuilt (exit 0). `git diff` is empty.
- Output saved at: `R/scratch/out/review-mutated.txt`, `R/scratch/out/mutated.json`, `R/scratch/out/mutation.diff`

### 8. The project's own tests
- Requirement IDs: S1 to S5
- Environment and tool versions: shared
- Command or interaction (exact): `cargo test --workspace --locked`; `tests/graph/bin/acceptance phase1`; `pest --configuration phpunit-symfony.xml --filter 'GraphApiTest|GraphGrantTest|GraphConsoleTest|GrpcWeb|GraphSchemaUpgrade|ValueMapping|OpenApiContract'` against a disposable MariaDB.
- Fixture and seed: the project's own
- Expected result and how you derived it (the oracle): all pass with a nonzero count.
- Actual result and exit status: 158 Rust tests passed, exit 0. 132 acceptance assertions passed, exit 0. 123 Pest tests (6305 assertions) passed, exit 0.
- Negative control (what you changed, what happened): none for these suites; check 7 is the control for my own script.
- Output saved at: `R/scratch/out/cargo-test.txt`, `acceptance.txt`, `pest.txt` in the same directory

### 9. Dependencies and committed secrets
- Requirement IDs: review brief, dependency and secret checks
- Environment and tool versions: cargo-audit 0.22.2 (1729 advisories), Composer, gitleaks
- Command or interaction (exact): `cargo audit` on `graphd/Cargo.lock`; `composer audit --locked`; `gitleaks dir` on a copy of every file added or modified since `e6e0c8e34`; a search of the same files for PEM blocks.
- Fixture and seed: none
- Expected result and how you derived it (the oracle): no advisory, no secret.
- Actual result and exit status: no advisory in 238 crates (exit 0) and none from Composer. gitleaks scanned 4.34 MB and found no leak. No PEM block.
- Negative control (what you changed, what happened): gitleaks detected a synthetic key in a scratch file.
- Output saved at: `R/scratch/out/cargo-audit.txt`, `R/scratch/out/build.txt`. The Composer and gitleaks output was not saved.

## Findings

- ID: SECURITY-1 (gating)
- Severity: major
- Location: `graphd/crates/kadupul-graph-store/src/read.rs`, `path()` (line 558) and the scope `segments` call it makes; rule 8 in `docs/graph/contracts.md`
- Expected: `docs/graph/requirements.md` X-16 (phases 1 and 4) and `docs/graph/brief.md` section 6: hidden scope names, counts and existence are never disclosed. Contract rule 6: anything not visible is reported like something that does not exist.
- Observed: an account granted only `site-a` gets the path `<identifier of the hidden region>/site-a:nodes/sw1`. Each hidden ancestor adds one segment, so the answer discloses that it exists, how many there are, and a stable identifier that links sites under the same hidden parent. The same answer set withholds `parent`, and a read of that identifier returns 404. Names are not disclosed.
- Reproduction or reasoning: create `hid-region/site-a`, grant an account `site-a` only, and read the resource or the scope. Contract rule 8 documents this behaviour on purpose, so the code follows the contract, but the contract contradicts the requirement. X-16 is listed as "scheduled" and no record I found reconciles the two.
- How to verify a fix: either start paths at the topmost visible scope (and accept that form in `ResolvePath`), or have the project owner amend X-16 and section 6 to allow masked identifiers. For a code fix, assert that no hidden ancestor identifier or extra segment appears in any answer to the scoped account.

- ID: SECURITY-2
- Severity: minor
- Location: `graphd/crates/kadupul-graph-store/src/read.rs`, `metadata()` (line 384); `docs/adr/0022*`, Consequences
- Expected: X-16, and contract rule 6 (counts are computed after visibility). Section 6 asks for a read position "when safe".
- Observed: `readMetadata.position` is store-wide. An account with no grants saw it go from 12 to 14 when two hidden scopes were created. With `knownAt` it also shows when hidden changes were committed (14 before a hidden change, 15 after). ADR 0022's sentence "Hidden data cannot influence a result" is therefore not accurate.
- Reproduction or reasoning: list resources as an account without grants, create a scope, list again. I rated this minor because it reveals only change volume and timing, and the brief does require a read position.
- How to verify a fix: return an opaque position, or record the disclosure as accepted in ADR 0022 and X-16. For a code fix, repeat the steps above and expect no usable difference.

- ID: SECURITY-3
- Severity: minor
- Location: `tests/graph/lib/kgstack.py`, lines 102 to 104 (`Application.env`) and 160 (`serve`)
- Expected: S5 and `docs/graph/api.md` line 17: the administrative socket is configured for console commands only.
- Observed: the acceptance harness starts the web server with `KADUPUL_GRAPH_ADMIN_SOCKET` set. The acceptance run therefore gives no evidence for S5 and would not notice a web path that used the socket.
- Reproduction or reasoning: read those lines. My run without the variable served every read, so the product itself meets S5.
- How to verify a fix: remove the variable from the web server's environment, pass it only to console calls, and assert its absence from the web process.

- ID: SECURITY-4
- Severity: minor
- Location: `graphd/crates/kadupul-graphd/src/token.rs`, line 31
- Expected: the review brief for S4: a page token from another principal is refused, also directly at the daemon.
- Observed: the daemon accepts a token issued to `user:1` when `user:2` presents it with the same grants and `policy_version`. This is deliberate and has a unit test. Through Symfony it is refused, because `policy_version` includes the account.
- Reproduction or reasoning: take a token from `ListResources` and replay it with another `principal`. No extra data is exposed, since the grants must match.
- How to verify a fix: include the principal in the token binding and change the unit test, or state in the contract that the caller must make `policy_version` unique per principal.

- ID: SECURITY-5
- Severity: minor
- Location: `graphd/crates/kadupul-graph-store/src/admin.rs`, line 28 (`SECRET_WORDS`)
- Expected: S2: the source definition holds a reference only.
- Observed: settings named `community`, `passphrase`, `api_key`, `credential` and `pwd` are accepted and their values stored in the clear. Unknown setting names are not rejected.
- Reproduction or reasoning: register a source with such a setting. It needs the administrative socket and an operator mistake.
- How to verify a fix: accept only the setting names the connector defines, and expect `INVALID_ARGUMENT` for the five names above.

- ID: SECURITY-6
- Severity: note
- Location: `tests/graph/lib/kgstack.py` (daemon configuration)
- Expected: the secret scan covers the most verbose log level.
- Observed: the harness runs the daemon at the default `info` level. My scan at `debug` was clean, so this is a gap in regression coverage only.
- Reproduction or reasoning: the generated daemon configuration has no `[log]` section.
- How to verify a fix: set `level = "debug"` in the harness and assert that a DEBUG line exists.

- ID: SECURITY-7
- Severity: note
- Location: daemon start-up (`graphd/crates/kadupul-graphd/src/lib.rs`); `graphd/crates/kadupul-gnmi/src/credentials.rs`
- Expected: none stated in phase 1.
- Observed: the daemon starts without a warning when `data_dir` and `runtime_dir` already exist with mode 0755. The store is still 0600 and the sockets 0660, so nothing was exposed. From reading the code, credential file permissions are not checked either.
- Reproduction or reasoning: create both directories with mode 0755 and start the daemon.
- How to verify a fix: warn or refuse when these paths, or a credential file, are open to other users.

## Limitations

- I had no second uid. Peer refusal was tested by excluding my own uid from the lists, not by connecting as another user. Linux peer credentials were not tested.
- The web tier ran on PHP's built-in server. No production web server, packaging or service unit was reviewed.
- Timing was compared only for `GetResource` at the daemon, on a busy machine. API timing was not measured.
- Credential loading resolves the path and then opens it. I noted that window by reading but did not test a race. It requires write access to the credentials directory.
- The S4 part of the broken-build run stopped at its first hidden-resource checks, so later S4 checks have no mutation evidence.
- `cargo deny` was not run. An earlier gitleaks run over git history reported 0 commits, so history was not scanned; only current content of the changed files was. An earlier gitleaks run over a much larger tree (1.01 GB) reported 39 matches, which I did not triage; the scan of the changed files alone was clean.
- All containers and processes I started are gone. Containers still running belong to other work and were not touched. My script and outputs remain in `R/scratch`.

## Recommendations (not binding)

- Settle SECURITY-1 and SECURITY-2 together, since both turn on what X-16 allows, and record the decision in ADR 0022 and the contract.
- Add regression tests for the masked path, the position seen by an account without grants, and the web process environment.
- Run the daemon under separate read and admin users in at least one Linux CI job, so the uid check is exercised for real.
