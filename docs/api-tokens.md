<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# API tokens

An API token lets a program read Kadupul data over HTTP as one account.
[ADR 0016](adr/0016-read-only-rest-api-and-mcp-server.md) records the design.
The [REST API](rest-api.md) lists what a program can read. AI assistants use the
same tokens for the [MCP server](mcp.md).

## Create and revoke a token

On the account page, open **API Tokens**. Give the token a name and a lifetime
of 1 to 365 days, and confirm your password. The value starts with `kadupul_`
and is shown once. Kadupul stores only its SHA-256 hash, so a lost token cannot
be shown again: revoke it and create another.

The page needs the Update Profile realm (20) and is not available to the guest
account. After five wrong passwords, the account must wait up to 15 minutes on
that web server. A wrong password also counts toward the account lockout when
one is configured. An account can have 20 active tokens, and two active tokens
cannot have the same name.

An account without a local password, such as a directory account, cannot
confirm one. An administrator creates its tokens from the command line:

```sh
php bin/console kadupul:user:api-token-create USER_ID NAME --days=90
php bin/console kadupul:user:api-token-list USER_ID
php bin/console kadupul:user:api-token-revoke USER_ID TOKEN_ID
```

Each command takes `--as=USER` for the operator account, which needs User
Management (realm 1) and Console Access. `api-token-create` writes only the
token to standard output and everything else to standard error, so a script can
store the value without showing it.

Creating and revoking a token is recorded in `log/kadupul-audit.jsonl`, without
the value. If a new token cannot be recorded, it is revoked and not shown.

## Send a token

Send the token in the `Authorization` header, over HTTPS:

```text
Authorization: Bearer kadupul_...
```

A token in the query string or the request body is ignored, and so is a browser
session. Errors are JSON:

```json
{"error": {"code": 401, "message": "The request needs a valid API token.", "status": "UNAUTHENTICATED"}}
```

| HTTP status | `status` | Meaning |
| --- | --- | --- |
| 400 and other 4xx | `INVALID_ARGUMENT` | The request is not valid. |
| 401 | `UNAUTHENTICATED` | The token is missing or does not work. The response does not say why. |
| 403 | `PERMISSION_DENIED` | The account may not do this, or **Force Connections over HTTPS** is on and the request used HTTP. |
| 404 | `NOT_FOUND` | There is no such resource, or no such path. An unknown path gets this answer without a token too. |
| 429 | `RESOURCE_EXHAUSTED` | Too many requests. Wait for `Retry-After` seconds. |
| 500 | `INTERNAL` | The request failed. The Kadupul log has the error. |
| 503 | `UNAVAILABLE` | The database is not available. The token may still work. |

## What a token can do

A token has the permissions its account has at the time of each request. It
ends for good when:

- it expires or is revoked;
- its account's password changes, or its owner uses **Logout Everywhere**;
- an administrator disables or locks its account, or requires a password
  change;
- its account is deleted.

It is refused, but works again afterwards, while:

- its account is locked after too many wrong passwords;
- its account was disabled for inactivity, until it is enabled again. Using a
  token does not count as a sign-in;
- its account is the guest account;
- web authentication is turned off.

Kadupul does not ask the directory about a directory account when its token is
used. Disabling the account in LDAP or Active Directory alone does not stop its
tokens. Disable the account in Kadupul or revoke them.

## Limits

One token can make 300 requests a minute, REST and MCP together. One client address can fail
authentication 30 times a minute; a working token from that address is still
accepted. The counters are kept under `var/` on each web server, so several
servers each apply the limits separately. Behind a proxy, configure
`$proxy_headers` and `$proxy_trusted_addresses`, or all clients share the
proxy's address.

When **Force Connections over HTTPS** is on, tokens are accepted only over
HTTPS. Behind a proxy that ends TLS, set `SYMFONY_TRUSTED_PROXIES` and
`SYMFONY_TRUSTED_HEADERS` so that Kadupul sees the original scheme.

## Web server

Apache hides the `Authorization` header from PHP-FPM and CGI by default. Turn
it on for the installation directory (Apache 2.4.13 or later), in the server
configuration or in a `.htaccess` file where `AllowOverride AuthConfig` is set:

```apache
CGIPassAuth On
```

Nginx passes the header with the FastCGI settings in `tests/e2e/nginx.conf`.

Without a rewrite rule, the paths are `/app.php/v1` and `/app.php/mcp`. To use
`/v1` and `/mcp`, add these rules. For Nginx, before the PHP location:

```nginx
location ^~ /v1/ {
    rewrite ^ /app.php$uri last;
}
location = /mcp {
    rewrite ^ /app.php$uri last;
}
```

For Apache with `mod_rewrite`, in the `<Directory>` section of the installation
directory, or in its `.htaccess` file where `AllowOverride FileInfo` is set:

```apache
RewriteEngine On
RewriteRule ^(?:v1/|mcp$) app.php [END]
```

Below a sub-path such as `/monitor`, the Nginx rules need the prefix. The Apache
rule does not change.

```nginx
location ^~ /monitor/v1/ {
    rewrite ^/monitor(/v1/.*)$ /monitor/app.php$1 last;
}
location = /monitor/mcp {
    rewrite ^ /monitor/app.php/mcp last;
}
```

## Upgrade and rollback

The upgrade to database version 1.2.45 creates the `user_api_token` table and
changes no other table. Rolling back the application leaves the table unused.
Tokens that have not expired work again after the next upgrade, so revoke them
first if they should not.
