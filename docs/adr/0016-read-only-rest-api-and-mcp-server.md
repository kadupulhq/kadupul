# 0016: Read-only REST API and MCP server

## Status

Accepted by maintainer decision on 2026-12-27. Main only; `lts/1.2` is not
affected because it has no Symfony firewall or API. All three parts are
implemented; see [API tokens](../api-tokens.md), the
[REST API](../rest-api.md) and the [MCP server](../mcp.md).

## Context

Scripts and AI assistants have no supported way to read Kadupul data. They need
an HTTP API with a published contract, and a Model Context Protocol (MCP) server.

[ADR 0015](0015-replace-legacy-authentication-with-symfony-security.md),
decision 12, reserves `/v1` behind a stateless firewall that refuses every
request. Three things are missing:

- Kadupul has no API credential.
- `ConsoleAccess` resolves to the legacy browser session, and `RealmVoter` and
  `TokenSecurityActor` accept only `SessionIdentity`.
- Graphing has no use case that lists the graphs an account may see.

## Goals

- Read devices, sites, graphs, alert incidents and alert rules over REST.
- Follow Google's API design guide (the AIPs) and publish an OpenAPI document.
- Offer the same reads as MCP tools, with the same authorization.
- Use Symfony components and conventions on PHP 8.4.1 and Symfony 8.2.

Not goals: changing data, graph images or time series, OAuth, webhooks, and a
plugin API for adding resources. The API must never show an account more than
the web interface shows it.

## Decision

1. **Read-only.** Version 1 exposes `GET` operations only, and every MCP tool is
   a read. Adding a write needs a new decision.

2. **Personal access tokens.** A token belongs to one account and has a name and
   a required expiry date. It is 32 random bytes with a recognizable prefix, shown
   once. Only its SHA-256 hash is stored, which is sufficient because the value is
   random and not a password.
   - It grants no more than the account has. Realms and object visibility are
     read for each request.
   - It stops working when it is revoked or expires, when the account is locked,
     disabled, deleted or must change its password, and when the credential
     generation changes. A password
     change and Logout Everywhere both change the generation. An administrator
     who disables or locks the account revokes its tokens; a lockout after wrong
     passwords only suspends them.
   - The guest account cannot have tokens.
   - Two active tokens of an account cannot have the same name, so a form that is
     sent twice creates one token.
   - An account creates and revokes its tokens on its account page. Creating one
     requires the current password, so an unattended session cannot issue a
     lasting credential. Accounts without a local password get tokens from an
     administrator through the console command.
   - Creating and revoking a token is audited, without the token value.

3. **Symfony authentication.** The `api` firewall uses Symfony's `access_token`
   authenticator with a token handler, `AccountUserProvider` and
   `AccountUserChecker`. It reads only the `Authorization: Bearer` header. Tokens
   in query strings or bodies are ignored, because URLs are logged. A session
   cookie never authenticates an API request.

4. **One caller, resolved at the boundary.** IdentityAccess answers its public
   contracts from the API token on the `api` firewall and from the session
   elsewhere. It never falls back from one to the other. Use cases such as
   `ListDevices` stay unchanged and keep making the authorization decision.

5. **API Platform 5.1.** Resources are DTOs in each module's
   `Infrastructure/Symfony/Api/`. State providers call the module's existing
   application queries and map the read models. Domain classes and read models
   are not exposed. Graphing gains a query for visible graphs that uses the shared
   visibility rules in `VisibilitySql`.

6. **Google API conventions.**

   | Operation | Path |
   | --- | --- |
   | List and get devices | `/v1/devices`, `/v1/devices/{device}` |
   | List sites | `/v1/sites` |
   | List and get graphs | `/v1/graphs`, `/v1/graphs/{graph}` |
   | List incidents | `/v1/incidents` |
   | List alert rules | `/v1/alertRules` |

   - Each resource has a `name` such as `devices/7`. Fields are camelCase and enum
     values are `UPPER_SNAKE_CASE`.
   - Lists accept `pageSize` and `pageToken` and return `nextPageToken`. A
     `pageSize` above the maximum is reduced to it; a negative one is refused. A
     page token is opaque and is refused when the filters differ from those that
     produced it.
   - Errors use `{"error": {"code", "message", "status", "details"}}` for every
     failure under `/v1`, including authentication and routing failures.
   - A resource the account may not see returns the same `NOT_FOUND` as one that
     does not exist.
   - Only `application/json` is served. JSON-LD, Hydra and Swagger UI are off.

7. **The contract is checked.** `/v1/openapi.json` serves the document to
   authenticated callers. A copy is committed, and CI fails when the generated
   document differs from it.

8. **MCP over HTTP at `/mcp`.** `api-platform/mcp` and `symfony/mcp-bundle` expose
   `list_devices`, `get_device`, `list_sites`, `list_graphs`, `get_graph`,
   `list_incidents` and `list_alert_rules` through the same state providers. The
   `api` firewall and its `access_control` rule are extended to `/mcp`. The server
   is off by default and answers 404 until an administrator turns it on. The
   allowed hosts are configured. There is no stdio transport, because it has no
   authenticated caller.

9. **Limits and secrets.** Requests are rate limited per token, and failed
   authentication is limited per client address. Responses never contain SNMP
   communities, passphrases or other credentials. Text from devices is untrusted
   data, and the MCP documentation says so for people connecting assistants.

## Consequences

- Tokens add a table, which needs the fresh-install SQL, the audit baseline and a
  reachable upgrade. Rolling back the application leaves an unused table.
- API Platform's MCP support is marked experimental, and `symfony/mcp-bundle` is
  at 1.0.0-BETA1. `composer.lock` holds both at exact versions, and REST does
  not depend on either.
- MCP clients must be able to send a fixed bearer header. Clients that only
  support OAuth cannot connect.
- Web servers must route `/v1` and `/mcp` to the front controller and pass the
  `Authorization` header to PHP. The shipped configurations and documentation
  change to match.

## Delivery

Three pull requests, each usable and tested alone, merged in this order:

1. Personal access tokens and the `api` firewall.
2. The REST resources and the OpenAPI contract.
3. The MCP server.

## Alternatives

- **Symfony controllers with a hand-written OpenAPI file.** Fewer dependencies,
  but the document can drift from the code, and MCP needs a second mapping.
- **`symfony/mcp-bundle` alone, with its own tool classes.** Avoids API Platform's
  experimental layer, but repeats the input schemas and output mapping. This is
  the fallback if that layer cannot enforce the firewall's identity.
- **Reads and writes in version 1.** More useful for provisioning, but legacy
  saves need audit, retry and duplicate handling for each operation.
- **The browser session as the API credential.** Rejected: it needs CSRF
  protection and gives scripts a full interactive login.
