- Add a read-only REST API under `/v1` for devices, sites, graphs, alert
  incidents and alert rules (ADR 0016). It needs an API token and returns only
  what the token's account can see. `/v1/openapi.json` describes it, and
  `docs/rest-api.md` has examples. A web server without a rewrite rule serves it
  at `/app.php/v1`.
