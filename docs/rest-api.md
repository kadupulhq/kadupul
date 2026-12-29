<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# REST API

Programs can read devices, sites, graphs, alert incidents and alert rules as
JSON under `/v1`. The API only reads: it cannot change anything, and it does
not return graph images or measured values.
[ADR 0016](adr/0016-read-only-rest-api-and-mcp-server.md) records the design.

## Before you start

1. [Create a token](api-tokens.md#create-and-revoke-a-token) for the account
   the program will read as. It sees what that account sees.
   Display preferences do not apply: graphs of disabled devices are listed even
   if the account hides them on its pages, and so are graphs of an account
   without the list view.
2. Check the [web server settings](api-tokens.md#web-server). Without a rewrite
   rule, put `/app.php` before `/v1` in every address below.
3. Keep the token out of the command line, where other users of the computer can
   see it. These examples read it from a file that only you can read:

   ```sh
   umask 077
   # Write one line to api.conf: header = "Authorization: Bearer kadupul_..."
   curl --config api.conf https://monitor.example/v1/devices
   ```

## Resources

| Request | Returns | Permission of the account |
| --- | --- | --- |
| `GET /v1/devices` | Devices, by display name | Console Access (8) and Sites/Devices/Data (3) |
| `GET /v1/devices/7` | One device, with its site | The same |
| `GET /v1/sites` | Sites, by display name | The same |
| `GET /v1/graphs` | Graphs, by display name | View Graphs (7) |
| `GET /v1/graphs/12` | One graph | The same |
| `GET /v1/incidents` | Alert incidents, newest first | Console Access (8) and Alert Incidents (30) |
| `GET /v1/alertRules` | Alert rules, by number | Console Access (8) and Alert Rules (29) |
| `GET /v1/openapi.json` | The [OpenAPI](https://spec.openapis.org/oas/v3.1.0) document | A working token |

[`docs/api/openapi.json`](api/openapi.json) is a copy of that document. It
lists every field, filter and response. A test fails when the copy and the API
differ, so a change to the API is visible in review.

Each item has a `name`, such as `devices/7`. Other items and filters refer to it
by that name.

## Filter

```sh
curl --config api.conf 'https://monitor.example/v1/devices?state=DOWN&site=sites/3'
curl --config api.conf 'https://monitor.example/v1/graphs?device=devices/7&query=traffic'
curl --config api.conf 'https://monitor.example/v1/incidents?active=true'
curl --config api.conf 'https://monitor.example/v1/alertRules?pageSize=100'
```

A parameter that the list does not have gets 400, so a misspelled filter cannot
return the whole list.

- `state` matches only enabled devices. The state of a disabled device is the
  last one recorded. Use `disabled=true` to list those.
- `active=false` lists only the incidents that have ended. Leave `active` out to
  list both kinds.

## Read every page

A list returns 25 items unless `pageSize` asks for another number, up to 100. A
larger number gives 100. When more items follow, `nextPageToken` holds a value:
send it as `pageToken` with the same filters. It is `null` on the last page.

```sh
curl --config api.conf 'https://monitor.example/v1/devices?pageSize=100'
curl --config api.conf 'https://monitor.example/v1/devices?pageSize=100&pageToken=TOKEN'
```

A page token does not freeze the list. When items are added or removed while
you read, one can appear twice or be missed. Use `name` to recognise items that
you have already read.

## Errors

Every error has the same form. `details` is present only when a parameter is not
valid:

```json
{
  "error": {
    "code": 400,
    "message": "The request is not valid.",
    "status": "INVALID_ARGUMENT",
    "details": [
      {
        "@type": "type.googleapis.com/google.rpc.BadRequest",
        "fieldViolations": [
          {"field": "state", "description": "state must be one of DOWN, RECOVERING, UP, ERROR."}
        ]
      }
    ]
  }
}
```

[API tokens](api-tokens.md#send-a-token) lists each `status`, and its
[limits](api-tokens.md#limits) section says how many requests a token can make.
An item that the account may not see gets the same 404 as one that does not
exist.

## Text from devices

Names, locations and similar fields can hold text that came from a device or
another person. Treat it as data: escape it before you show it in a page, and do
not run it. Bytes that are not valid UTF-8 are replaced with `U+FFFD`.

Responses never hold SNMP communities, passphrases or other credentials.

## Changes to version 1

Fields and filters can be added under `/v1`, so ignore fields that you do not
know. Enum fields can also gain values.
