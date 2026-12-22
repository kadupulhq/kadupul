<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Ten stored configuration views

Status: implemented. These Symfony/Twig
views move stored-settings display out of legacy form rendering. Existing PHP
editors still own validation, mutations, plugin hooks and operational actions.
LTS is unchanged.

Current state at `44e2f7071d`: the host template, data query, discovery network,
notification receiver and collector editors have since moved to Symfony.
`user_domains.php` is still PHP, and `tree.php` and the two automation rule pages
are only partly moved.

| Path under `app.php/configuration/` | Source page | Feature realm |
| --- | --- | --- |
| `device-templates/{id}` | `host_templates.php` | 12 |
| `data-queries/{id}` | `data_queries.php` | 13 |
| `graph-rules/{id}` | `automation_graph_rules.php` | 23 |
| `tree-rules/{id}` | `automation_tree_rules.php` | 23 |
| `discovery-settings/{id}` | `automation_networks.php` | 23 |
| `discovery-schedules/{id}` | `automation_networks.php` | 23 |
| `collectors/{id}` | `pollers.php` | 3 |
| `graph-trees/{id}` | `tree.php` | 4 |
| `authentication-domains/{id}` | `user_domains.php` | 1 |
| `notification-receivers/{id}` | `managers.php` | 15 |

The corresponding native administration catalogs link to each view. Each view
links back to the correct editor, including `domain_id` for authentication
domains. Installation subdirectories and `app.php` front-controller paths remain
supported. GET/HEAD are supported; POST is refused without writing anything.

## State, authorization and storage

Controllers map requests to an application query. The query receives the selected
view, explicit filter values and owner identity; an injected access port applies
the existing administration policy before parsing input or reading the owner.
The existing policy checks current account state, console realm 8 and the feature
realm, including enabled-group grants. Collector routing uses the established
web connection boundary. No new authorization bypass or writer is introduced.

The DBAL reader issues one parameterized lookup of one owner, selecting an
allowlisted set of public fields from the shipped schema. It never loads collector
database credentials, receiver SNMP credentials or LDAP connection credentials.
It converts at most 15 fields into setting/value rows. Search, stable sorting and
pagination operate on that bounded result; no per-field SQL or count query runs.
The one-query budget applies to the reader, separately from authorization and
shared page chrome.

The new controller, application query, contracts, access adapter, DBAL reader and
Twig template do not read globals or superglobals. Field labels and projections
are explicit rather than borrowed from mutable legacy form catalogs. Shared
native authentication/session and database compatibility state remain behind
existing adapters. Legacy editor globals remain while those write paths coexist;
this batch does not retire them or count earlier binding removals as new work.

Owner bounds follow actual column widths: 16-bit collector/tree IDs, 24-bit
device-template/query/rule IDs, and 32-bit network/domain/receiver IDs. Array-shaped
or unknown filter inputs, invalid integer grammar, oversized search values and
unallowlisted sorting produce controlled errors. Results distinguish missing
owners (404), invalid input (400), denied access (401/403), failed reads (502) and
successful searches without matches (200). Responses are private and no-store.

Values are recorded configuration, not effective settings: foreign IDs and enum
codes remain numeric, flags retain their stored representation, and zero-date
schedule values remain literal. Null, empty strings and zero have distinct
renderings. XML paths are text and are never expanded or probed. Rules are not
evaluated, devices are not contacted and schedules are not started. English and
French catalogs translate interface text and setting labels; storage keys and
operator values remain unchanged. Search matches literal stored keys and values,
independent of the UI language; sorting uses those keys or recorded values.

## Verification

`ConfigurationDetailsRoutesTest` drives every route through the real HTTP kernel with controlled readers: escaped stored text, filters, sorting, pagination, the default and explicit page sizes, malformed filters and identities (400/404 before any read), missing parents (404), denial for an account without the realm (401/403 before any read), storage failure (502 without details), POST rejection (405), French through the user's locale preference and a `/monitor/` subdirectory install. It also renders each parent catalog and follows the new link.

`ConfigurationDetailsNativeTest` runs the DBAL reader against the shipped `cacti.sql` table definitions in a disposable MariaDB or MySQL schema: every column and sort direction, stable identities across pages, filter matching, missing parents and the query budget. CI runs it on every database in the matrix.

The `compiled-assets.spec.js` browser test renders all ten views in every shipped theme under the response CSP, checks that stored markup stays inert and submits the native GET filter. The entry-point inventory classifies every route with its realms, and the classifier self-test checks that a changed admission source is no longer certified.

## Deployment and rollback

Deploy the services, routes, templates, catalog links and English/French
translations together, then rebuild the normal Symfony caches. There are no
schema, runtime, dependency, asset-pipeline or session-format changes, and no new
workers. No changes to database/RRD data or queued jobs are needed. Only the
existing PHP paths perform writes throughout rollout.

Rollback restores the previous source revision and rebuilds the Symfony cache.
It removes the new views and links without undoing administrative actions users
have already performed through the existing editors.
