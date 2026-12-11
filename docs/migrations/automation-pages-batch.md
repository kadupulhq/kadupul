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
| `automation_devices.php` | List | Add Device, Delete Device, Export and Purge |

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

## Discovered devices

The Discovered Device list selects rows for
`/automation/discovered-devices/actions/{add|delete}`, links to
`/automation/discovered-devices/export`, which follows the list's search, and
to `/automation/discovered-devices/purge`. `automation_devices.php` forwards
to `/automation/discovered-devices/legacy`, which sends old list links to the
list (mapping the legacy sort columns), `action=export` to the export and
`action=purge` to the purge confirmation, and answers 409 to an old form
posted again.

### Authorization and integrity

Every route checks console access and the Automation realm (23) before
reading anything, as the Network actions do. Delete Device and Purge run in
one audited transaction on the primary collector that rechecks the account
and realm; Delete locks the selected rows and refuses the whole selection
when any result changed (409) or is gone (404). Purge asks for confirmation
with a CSRF token and an optional Network, and deletes that Network's results
or all of them.

Add Device opens on the Device Template and Availability Method that every
selected result's Device Rule matches (`automation_find_os()`), as legacy
did, with every Data Collector and Device Template to choose from. Its POST
rechecks the account, refuses a result changed since the confirmation, and
runs `bin/legacy-discovered-device-add.php`, a CLI-only worker that calls
`automation_add_device()` with the legacy per-device settings (the chosen
collector, template and availability method, the finding Network's ping
options and the legacy note). `api_device_save()` and its plugin hooks
therefore run unchanged. The worker reports one outcome per result, shown on
a result page; the request is audited as `automation.discovered_device.add`.
The worker is allowed 60 seconds plus 30 per result.

Export streams `discovery_results.csv` with the legacy columns in address
order. Operator-controlled text is kept literal in spreadsheets as
`cacti_csv_safe()` does.

### Differences from legacy

- Purge asks for confirmation and a POST with a CSRF token; legacy deleted on
  a GET. It deletes rows inside the audited transaction instead of
  truncating the table. A Purge link naming a Network without results returns
  to the list.
- Add Device and Delete Device refuse a result changed since the confirmation
  (409), take at most 100 results, and are audited. Add Device lists each
  result's outcome on a result page instead of session messages.
- Export takes the list's text search only; the list has no status, Network,
  SNMP or OS filters. Fields are quoted as CSV requires; legacy wrote them
  unquoted, so a comma split a field.
- Posts of the old `automation_devices.php` bulk form answer 409 and write
  nothing.

### Verification

- `DiscoveredDeviceStoreTest` (SQLite) checks Delete, Purge and Export
  against the legacy table, audit events, stale and missing selections,
  revoked access and literal search of `%` and `_`.
- `DiscoveredDeviceRoutesTest` runs the real kernel: 401 and 403 before any
  read, the Add Device choices and matched template, CSRF, invalid choices,
  stale and revoked writes, uncertain adds, the CSV, Purge and the legacy
  forwarder. It also checks the worker's marker parsing and the access
  recheck.
- `verify_discovered_devices` drives the installed application over HTTP on
  MariaDB: the shim, the old purge link (which now deletes nothing), the old
  bulk post, Export, Delete, Add Device through `automation_add_device()`,
  Purge and realm revocation.
