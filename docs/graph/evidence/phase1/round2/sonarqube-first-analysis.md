# SonarQube Cloud: first analysis of the branch

Run 53255756748 of the `SonarQube Cloud` workflow, started by hand with
`run_sonar=true` on `feat/kadupul-graph` at `10997aefa6f4`, 2027-01-02. The
pull request trigger skips the analysis for this branch name, so the pull
request's own `SonarQube Cloud` check reports the scope decision only.

Figures are for new code against `main`, read from the SonarQube Cloud API
after the run.

## Quality gate: failed

| Condition | Threshold | Value | Result |
| --- | --- | --- | --- |
| Reliability rating on new code | A | C | failed |
| Security rating on new code | A | A | passed |
| Maintainability rating on new code | A | A | passed |
| Coverage on new code | at least 80% | 39.2% (1,808 of 2,974 lines uncovered) | failed |
| Duplicated lines on new code | at most 3% | 5.1% | failed |
| Security hotspots reviewed | 100% | 100% (none raised) | passed |

No vulnerability and no security hotspot was raised.

The gate of `main` at the baseline commit `e6e0c8e3488d` also fails, on the
reliability and security ratings of its own new code. That is outside this
branch.

## Where the coverage and duplication figures came from

| Tree | Lines to cover | Uncovered | Duplicated lines |
| --- | --- | --- | --- |
| `graphd/gen/php` (63 generated protobuf classes) | 1,721 | 1,721 | 1,970 |
| Everything else that is new | 1,253 | 87 | 114 |

Outside the generated classes, coverage on new code is 93.1%. The 87
uncovered lines are spread over 23 files; the largest groups are the
administrative calls to the daemon (`GrpcGraphAdministration.php` 21,
`ScopeCalls.php` 13), which the acceptance scenario exercises against a
running daemon and the PHP coverage run does not. The 114 duplicated lines are
in `GraphGrantAddCommand.php` and `GraphGrantRemoveCommand.php` (24 each),
`kadupul-graphd/src/service.rs` (42) and `kadupul-graph-store/src/admin.rs`
(24).

The Rust crates are analysed by rules. No Rust coverage report is imported,
so they contribute nothing to the coverage figure in either direction.

## Findings: 19

| Rule | Place | Count | Disposition |
| --- | --- | --- | --- |
| `rust:S3776` function too complex | `kadupul-graph-store/src/apply.rs` `validate` (36, limit 30) | 1 | Fixed in `d78bd10e4`: split into `validate_resource` and `validate_relationship` |
| `rust:S3776` function too complex | `kadupul-gnmi-sim/src/path.rs` `parse` (35, limit 30) | 1 | Fixed in `d78bd10e4`: split into three readers |
| `rust:S7493` blocking file call in async code | `kadupul-gnmi-sim/src/main.rs` ready file | 1 | Fixed in `d78bd10e4`: `tokio::fs::write` |
| `rust:S7487` blocking process call in async code | `kadupul-graphd/tests/process.rs` stop signal | 1 | Fixed in `d78bd10e4`: `spawn_blocking` |
| `rust:S7488` blocking sleep in async code | `kadupul-graphd/src/service.rs` test `an_answer_after_the_deadline_is_not_given`, the held task | 1 | False positive, marked with its reason in SonarQube Cloud. The test holds the only runtime thread on purpose; a non-blocking sleep would remove what it checks |
| `rust:S7488` blocking sleep in async code | same test, the work closure | 1 | False positive, marked. `GraphService::run` executes the closure with `spawn_blocking` |
| `rust:S7488` blocking sleep in async code | `kadupul-graphd/tests/rpc.rs` commit hook | 1 | False positive, marked. The hook runs inside the store call, which the daemon executes with `spawn_blocking` |
| `plsql:S1192` repeated literal | `kadupul-graph-store/tests/data/store-v1.sql` | 12 | Not applicable. The file is an SQL dump of a first-candidate store, kept byte for byte as the migration test's input, and was read as PL/SQL. Fixture data under `graphd/crates/*/tests/data` is now excluded, as `tests/**` already is (`e5df5c8f5`) |

## Scanner configuration changed in `e5df5c8f5`

- `sonar.coverage.exclusions=graphd/gen/**` and
  `sonar.cpd.exclusions=graphd/gen/**`. The generated classes stay in the
  analysis, so rules still run on them. They are checked against the
  generator's output by the `Graph` workflow (`gen-php --check`).
- `graphd/crates/*/tests/data/**` added to `sonar.exclusions`.

Thresholds, the quality profile and the gate itself are unchanged.
