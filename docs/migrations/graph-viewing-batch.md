<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Graph viewing batch

Phase 3 of the [Twig completion plan](twig-completion-plan.md) covers
`graph_view.php`, `graph.php` and `graph_realtime.php` (Twig) and
`graph_image.php`, `graph_json.php`, `graph_xport.php` and `csp_report.php`
(controllers returning image, JSON, CSV and empty responses). This record
covers the first slice, the CSP report endpoint, and why the graph pages
wait.

## CSP report endpoint

`csp_report.php` forwards to `app.php/csp-report` (route
`platform_csp_report`). `lib/csp_report_endpoint.php` is deleted: the route is
the only implementation.

| Legacy behaviour | Symfony |
| --- | --- |
| Any method but an exact `POST`: 405, `Allow: POST`, empty body | Same; the route accepts every method so the reply is not an error page |
| Content type, empty, oversized (16,385 bytes read at most), invalid JSON, non-object root, missing report: 400 with the plain-text reason | Same reasons and status from `Platform\Domain\CspViolationReport` |
| Accepted: 204, one `CACTI CSP-REPORT: ...` line in PHP's error log | Same, through `ErrorLogCspViolationLog` |
| 30 logged reports per `REMOTE_ADDR` and calendar minute; 204 either way | 30 per `REMOTE_ADDR` per one-minute fixed window (`limiter.csp_report`); 204 either way |
| Counters in `<temp>/kadupul_csp`, refused unless private to the web user; one request in twenty sweeps expired buckets | Counters in the `cache.csp_report_rate_limiter` filesystem pool under `var/`; a limiter failure drops the report; one report in twenty prunes expired counters |

Intentional differences: the fixed window starts at the first report rather
than on the minute; counters move from the shared temporary directory to
`var/`, so the private-directory and sweep code is gone; responses carry
`Cache-Control: no-store, private` and the Symfony security headers. The
route reads no session, setting or database row and is locale-neutral.

### Verification

- `tests/Symfony/Platform/CspViolationReportTest.php` (14 tests),
  `tests/Symfony/Platform/CspReportRouteTest.php` (10 tests: the kernel and
  the `csp_report.php` forwarder at `/` and `/cacti/`, a 1 MiB stream read
  only to byte 16,385, counter pruning, and no database read when the browser
  sends cookies) and `tests/Symfony/Platform/CspReportServerTest.php`, which
  posts to the shipped `csp_report.php` under PHP's built-in server.
- Entry-point inventory: `csp_report.php` is `symfony:forward`;
  `app.php/csp-report` is an anonymous-allowed route with its reason. The
  legacy page ratchet drops from 50 to 49.
- Removed with the legacy file: `CspReportEndpointTest`,
  `CspReportHttpNativeTest` and the `csp_report_process_uid` cases of the
  helper union tests.

### Profile

Measured on the PHP 8.4.25 built-in server with OPcache, 200 POSTs after 20
warm-ups, macOS laptop: legacy p50 0.4-0.5 ms, p95 0.8 ms; Symfony p50
47-53 ms, p95 55-70 ms. `app.php/healthz` costs the same 47 ms on this host,
so the difference is the kernel boot every Symfony route pays, not the
report handling. `route-pairs.json` gains no pair because the profiler sends
GET requests and this route only does work on POST.

### Rollback

Revert the pull request. No schema or data change; the old counters were
temporary files.

## Graph pages: blocked on guest entry

All six graph entry points set `$guest_account = true`. `include/auth.php`
then signs an anonymous visitor in as the configured guest account, restores
remembered logins and Basic authentication, and serves the page. The Symfony
identity layer on `main` cannot do any of that for these routes:

- `LegacyBrowserAuthentication::eligible()` rejects the guest account, so
  `ConsoleAccess` and `AuthenticatedAccess` return no actor for a guest.
- `restore()` handles remembered logins and Basic authentication only for
  the About routes.
- `LegacyBrowserWorkerRunner` requires an admitted session with a credential
  binding before it starts a worker, so an anonymous request cannot reach
  the legacy renderer.

ADR 0015 assigns guest entry (an authenticator issuing `ROLE_GUEST` on
guest-capable routes, still subject to the realm check) and the
remember-me and Basic authenticators to stage c of the
[Symfony Security replacement plan](symfony-security-replacement-plan.md).
Converting the graph routes before that stage would either drop anonymous
guest access to graphs, which Weathermap, Thold links and embedded images
rely on, or add a second guest sign-in path outside the identity module.
The graph slices start once stage c provides the guest authenticator.

The kernel boot measured above also matters here: `graph_view.php` requests
one `graph_json.php` per graph, so a Symfony route that renders through a
legacy worker adds at least the kernel boot and a process start to each
image. The graph slices must measure that against
[graphing-render-pipeline.md](graphing-render-pipeline.md#performance-gates)
before cutover.
