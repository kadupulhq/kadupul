- Add a read-only MCP server at `/mcp`, so that AI assistants can read devices,
  sites, graphs, alert incidents and alert rules (ADR 0016). It uses API tokens
  and returns only what the token's account can see. It is off until
  `KADUPUL_MCP_HOSTS` names its hosts; see `docs/mcp.md`.
