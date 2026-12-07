<!--
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Automation pages: remaining legacy actions

This main-only batch finishes the Automation row of the
[Twig completion plan](twig-completion-plan.md). Each root page becomes a
`LegacyPageForwarder` shim, like `automation_templates.php` and
`automation_snmp.php`. Lists, settings editors and the rule bulk actions were
already native; this batch moves what was still served by the legacy pages.

| Page | Already native | Moved in this batch |
| --- | --- | --- |
| `automation_networks.php` | List, create and edit | Delete, Disable, Enable, Discover Now and Cancel Discovery |

## Discovery networks

The Network list selects rows for
`/automation/networks/actions/{delete|enable|disable|discover|cancel}`. A GET
shows the selection on a confirmation page; its POST applies the action.
`automation_networks.php` forwards to `/automation/networks/legacy`, which
sends old links to the list (keeping its filters) or the editor and answers
409 to an old form posted again.

### Authorization and integrity

Every route checks console access and the Automation realm (23) through the
reviewed `AutomationTemplateAccess` before reading anything. The confirmation
form carries a Symfony CSRF token, the selection and a revision per network.
Delete, Disable, Enable and Cancel Discovery run in one audited transaction
on the primary collector, recheck the account and realm, lock the selected
rows and refuse the whole selection when any network changed (409) or is
gone (404). A failure the store cannot confirm answers 502 and says the
outcome is uncertain. A selection holds 1 to 100 networks.

The effects match legacy: Delete removes the networks and their discovered
devices, Disable and Enable set `enabled` to `''` or `on`, and Cancel
Discovery sets `command='cancel'` on each selected network's master process
(`automation_processes` is a MEMORY table, so this update is outside the
transaction, as before).

Discover Now runs `bin/legacy-network-discover.php`, a CLI-only worker that
keeps the legacy checks and calls (`exec_background()` of
`poller_automation.php` on the local collector, `call_remote_data_collector()`
otherwise). The account's access is rechecked just before the worker starts.
The worker reports one outcome per network, reads the database with errors
raised rather than treated as empty results, and is allowed 60 seconds plus 30
per network, enough for the longest Remote Agent Timeout. A large remote
selection can outlast a web server's request limit; the worker then finishes
on its own and the page reports nothing, so check the Network list. The request is
audited as `automation.discovery_network.discover`.

### Differences from legacy

- Discover Now shows each network's outcome (started, already running,
  disabled, missing, or a remote Data Collector whose request failed) on a
  result page instead of session messages on the list. Legacy ignored an
  unanswered remote request. A collector address the request helper refuses
  before connecting still reads as started, as before. It waits two seconds only when it started a
  discovery; legacy always waited.
- A network changed since the confirmation was shown is refused with 409;
  legacy applied the action to whatever the row held.
- A selection is limited to 100 networks.
- Posts of the old `automation_networks.php` bulk form answer 409 and write
  nothing.

### Verification

- `DiscoveryNetworkStoreTest` (SQLite) checks the legacy table effects,
  audit events, stale and missing selections and revoked access.
- `DiscoveryNetworkActionRoutesTest` runs the real kernel: 401 and 403 before
  any read, malformed selections refused before reading, CSRF and extra
  fields, stale, missing, revoked and uncertain writes, Discover Now outcomes,
  the legacy forwarder, subdirectory links and French rendering. It also
  checks the launcher's marker parsing.
- `verify_discovery_networks` in `tests/Symfony/automation_template_scenarios.py`
  drives the installed application over HTTP on MariaDB: the shim, the old
  bulk post, each action's database effect, a replayed confirmation and realm
  revocation.

### Deployment and rollback

Deploy the application, routes, templates and translation catalogs together.
There is no schema or dependency change. Rolling back restores the legacy
page; nothing written through the new routes needs conversion.
