<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# MCP server

AI assistants can read devices, sites, graphs, alert incidents and alert rules
over the Model Context Protocol (MCP) at `/mcp`. The server only reads, and it
is off until you name its hosts.
[ADR 0016](adr/0016-read-only-rest-api-and-mcp-server.md) records the design.

## Before you turn it on

Everything a tool returns goes to the assistant and to whoever runs its model.
Create the token for an account that sees only what the assistant needs.

Names, locations and similar fields can hold text that came from a device or
another person. That text can be written to look like an instruction to the
assistant. Do not connect an assistant that can also change systems, or send
data elsewhere, without a person who approves those steps.

Tools never return SNMP communities, passphrases or other credentials.

## Turn it on

1. Set `KADUPUL_MCP_HOSTS` in the PHP environment of the web server to the host
   names that clients use, separated by commas and without ports. In a PHP-FPM
   pool file:

   ```ini
   env[KADUPUL_MCP_HOSTS] = monitor.example
   ```

   In the container image, set it in the environment of the container. Write an
   IPv6 address in brackets. A wildcard or a URL is ignored. Restart PHP-FPM
   afterwards.

   A reverse proxy in front of the web server must pass the client's `Host`
   header unchanged. The check does not read `X-Forwarded-Host`.
2. Check the [web server settings](api-tokens.md#web-server). Without a rewrite
   rule, the address ends in `/app.php/mcp`.
3. [Create a token](api-tokens.md#create-and-revoke-a-token) for the account the
   assistant will read as.

To turn the server off, remove the variable and restart PHP-FPM. `/mcp` then
answers 404, as it does before it is configured.

## Connect a client

The client must support the Streamable HTTP transport and send a fixed header.
A client that can sign in only with OAuth cannot connect. There is no stdio
transport.

| Setting | Value |
| --- | --- |
| URL | `https://monitor.example/mcp` |
| Header | `Authorization: Bearer kadupul_...` |

Many clients read a JSON file like this one. Keep it readable only by you, or
use the client's own way to read the token from a secret store:

```json
{
  "mcpServers": {
    "kadupul": {
      "type": "http",
      "url": "https://monitor.example/mcp",
      "headers": {"Authorization": "Bearer kadupul_..."}
    }
  }
}
```

## Tools

Each tool returns the same JSON as its [REST](rest-api.md) path, for the same
account.

| Tool | Arguments | REST path |
| --- | --- | --- |
| `list_devices` | `query`, `state`, `disabled`, `site`, `pageSize`, `pageToken` | `/v1/devices` |
| `get_device` | `device` | `/v1/devices/{device}` |
| `list_sites` | `query`, `pageSize`, `pageToken` | `/v1/sites` |
| `list_graphs` | `query`, `device`, `pageSize`, `pageToken` | `/v1/graphs` |
| `get_graph` | `graph` | `/v1/graphs/{graph}` |
| `list_incidents` | `active`, `pageSize`, `pageToken` | `/v1/incidents` |
| `list_alert_rules` | `pageSize`, `pageToken` | `/v1/alertRules` |

[`mcp-tools.json`](api/mcp-tools.json) has the full input and output schemas.
Every client sees all seven tools. A tool that the account may not use answers
`This request is not allowed.`

## Limits and errors

- MCP and REST requests count together toward the
  [limits](api-tokens.md#limits) of a token.
- One request holds one message of at most 8 KiB. A batch is refused.
- A session belongs to the account that started it and ends after an hour
  without a request, or when the application cache is cleared. The client then
  starts a new one. Sessions are kept under `var/cache/` on each web server.
  With several servers, send each client to the same one.
- The server sends nothing on its own. A `GET` gets 405, and
  `subscriptions/listen` gets 400.

| Answer | Meaning |
| --- | --- |
| 401 | The token is missing or does not work. |
| 403 | The `Host` header is not one of `KADUPUL_MCP_HOSTS`. Or the request has an `Origin` header that differs from the server's own scheme, host and port; behind a proxy that ends HTTPS, set `SYMFONY_TRUSTED_PROXIES`. Or **Force Connections over HTTPS** is on and the request used HTTP. |
| 404 | The server is off, or the session is unknown or has ended. The client must start a new one. |
| 413 | The message is too large. |
| 429 | Too many requests. Wait for `Retry-After` seconds. |
| A tool result with `isError` | The account may not do this, the item was not found, or an argument cannot be used. The text says which. |
| `Internal server error.` | The request failed. The Kadupul log has the error. |

## Stability

`symfony/mcp-bundle` is a beta and API Platform calls its MCP support
experimental. Tools and their arguments can change between Kadupul versions. Use
the REST API when you need a fixed contract.
