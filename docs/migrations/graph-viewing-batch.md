<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Graph viewing batch

Phase 3 of the [Twig completion plan](twig-completion-plan.md) covers
`graph_view.php`, `graph.php` and `graph_realtime.php` (Twig) and
`graph_image.php`, `graph_json.php`, `graph_xport.php` and `csp_report.php`
(controllers returning image, JSON, CSV and empty responses). This record covers those six graph entry points and the CSP report endpoint.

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

## Graph pages and guest entry

The six public PHP URLs keep their existing guest-capable bootstrap. Embedded images,
remembered logins and Basic authentication still resolve the actor through the same
session. The pages then hand the admitted request to a Symfony controller in the
same PHP process. Direct requests to the internal routes require context supplied
by that bootstrap.

| Public entry | Controller responsibility |
| --- | --- |
| `graph_view.php` | Tree, preview, list, search, report selection and preferences. Twig renders tree settings, list filters and the report selector. Shared native widgets still render the graph rows and plugin controls. |
| `graph.php` | Graph existence, per-graph access, archive selection, properties, overview and zoom. Twig renders the detail and zoom layouts around native plugin output. |
| `graph_realtime.php` | Popup and polling actions, access decisions and cached image reads. The popup uses Twig. The existing poller and RRD cache run under the native session. |
| `graph_image.php`, `graph_json.php` | The physical pages invoke the same Symfony HttpFoundation controller directly. The controller preserves local and remote rendering and emits image bytes or JSON metadata and a base64 image. |
| `graph_xport.php` | The export controller selects the table or CSV representation and sets the response headers. The native RRDtool reader handles the graph data. |

The [Symfony authentication bridge](symfony-security-authentication.md) currently
restores remembered and Basic logins on the About and spike removal routes
(`NativeSessionRoutes::ACCOUNT_ROUTES`). The graph URLs continue
to use the native guest bootstrap for embedded images and bookmarked graphs.

### Media latency

The original integration-branch benchmark used a local PHP 8.4.25 web server with OPcache. It served 20 warm-up requests followed by
200 timed requests per endpoint and version. Requests alternated between the old
and migrated pages. Both used the same fixture for authentication and graph
definitions and RRDtool 1.11 to render a generated RRD.

| Endpoint | Previous p50 / p95 | Migrated p50 / p95 |
| --- | --- | --- |
| Image | 69.33 / 81.15 ms | 69.90 / 81.87 ms |
| JSON | 70.48 / 85.60 ms | 70.95 / 85.98 ms |

These measurements cover one image per request. The deployed database, graph
cache and a browser loading 24 graphs together have separate performance gates
in the [render pipeline plan](graphing-render-pipeline.md#performance-gates).
