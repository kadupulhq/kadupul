# Application architecture

Main adopts domain-driven design for module boundaries, hexagonal architecture
inside each module, and Symfony 8.2 as the application framework. LTS is unchanged.

Use the [defense reference architecture](architecture/defense-reference-architecture.md)
when designing access checks, collector assignments, telemetry intake and audit
records. It maps the DoD Zero Trust pillars to Kadupul modules and lists the
tests required before enabling each new monitoring capability.

## Entry points on main

| Start here | Follow the request |
| --- | --- |
| [`app.php`](../app.php) or [`public/index.php`](../public/index.php) | Both start the Symfony kernel. Follow the route to its controller under `src/` and the view under `templates/`. |
| [`host.php`](../host.php), [`plugins.php`](../plugins.php) or [`graphs.php`](../graphs.php) | `LegacyPageForwarder` passes the original request to a Symfony compatibility route. Keeping the URL preserves bookmarks. The old page implementation is gone. |
| [`graph_view.php`](../graph_view.php), [`link.php`](../link.php) or [`auth_changepassword.php`](../auth_changepassword.php) | PHP still prepares the request and checks access before handing presentation to Symfony. Trace both parts when changing a screen. |
| [`graph_image.php`](../graph_image.php) | The authenticated PHP entry point calls [GraphMediaController](../src/Graphing/Infrastructure/Symfony/Controller/GraphMediaController.php) to deliver the image. |
| [`bin/console`](../bin/console) | Run `mise exec -- php bin/console list kadupul` to see registered commands. Some [CLI scripts](migrations/cli-symfony-console-roadmap.md) delegate to these commands while keeping their original arguments. |

Keep the repository-root PHP entry points reachable alongside Symfony. See the
[deployment notes](symfony-migration.md#foundation) before changing the document
root. The [entry-point inventory](../tests/security/baselines/entry_points.baseline.tsv)
records which access check applies to each HTTP script.

## Module boundaries

These are initial boundaries to validate against real use cases during migration,
not a claim that the procedural application has already been decomposed.
The ModelRegistry, Monitoring and Telemetry rows, and the Graphing sample write,
describe the design in
[model-driven monitoring](model-driven-monitoring.md); see its status table for
what exists.

| Module | Owns | Does not own |
| --- | --- | --- |
| Inventory | Device identity, sites, device groups and desired configuration | Collection scheduling or measurement storage |
| Collection | Polling schedules, collector ownership, collection runs and sample acceptance | Device administration or graph presentation |
| ModelRegistry | Known device models (YANG, OpenConfig, Redfish, SNMP MIB), revisions and per-device model associations | Collection decisions or protocol clients |
| Monitoring | Capability discovery results, monitoring packs, collection plans, metric bindings and storage-field writer ownership; it decides what to collect and leaves when and how to a collector, so it does not replace Collection | Device identity, model catalogue or sample storage |
| Telemetry | Protocol-neutral metric, resource and sample contracts, including exact 64-bit counters, raw sample values and the `SampleSink` contract | Scheduling, graph rendering or storage |
| Graphing | Graph definitions, render/export requests and RRD integration, including the gated write of model-driven samples to existing RRD files | User identity, collector scheduling, or deciding which field a series maps to |
| IdentityAccess | Identity, role assignments, authorization policy and audit attribution | Device or graph business rules |
| Alerting | Alert rules, evaluation, incidents and notification intent | Mail transport or device configuration |
| Platform | Operational health and application integration infrastructure | Business rules shared merely for convenience |
| AssetManagement | The equipment register, asset mappings, observations, lifecycle and dependencies (pilot, below) | Monitoring devices or polling state |
| Automation | Automation templates, graph and tree rules, discovery networks, discovered devices and SNMP option sets | Device identity |
| DataInput | Data input method and data query administration | Collection scheduling |
| Extensions | Plugin management and hook dispatch | The business rules of individual plugins |
| GraphDefinition | CDEF and VDEF administration | Graph rendering |
| Navigation | External links and read-only administration and detail views | The records those views list |
| Reporting | Report and report item editing | Graph rendering or mail transport |

Symfony owns the application lifecycle and composition root. Platform owns
health, response security headers and installation configuration adapters.
IdentityAccess owns the current-actor query and public Actor/ConsoleAccess/
ConsoleOperator contracts, including the closed audit-event boundary used to attribute security
decisions. Inventory owns device-list criteria, its ListDevices use case,
read models and DeviceCatalog port, plus the Device aggregate, EditDevice command
and DeviceEditor port. Site administration reads use the ListSites query and
SiteCatalog port; site device counts share Inventory’s device visibility adapter. Other
features remain legacy code until migrated. New modules are introduced with a
working use case, rather than empty entity/repository scaffolding.

## Inside a module

```text
src/
  Kernel.php                         Symfony composition root
  Inventory/                         Device administration module
    Domain/                          Entities, value objects, invariants, events
    Application/
      UseCase/                       Commands/queries and orchestration
      Port/                          Required persistence/integration interfaces
    Contract/                        Public module API and integration event DTOs
    Infrastructure/
      Symfony/Controller/            HTTP adapters
      Console/                       CLI adapters
      Persistence/                   Database adapters
      Legacy/                        Explicit transitional legacy adapters
  Platform/
    Infrastructure/Symfony/Controller/HealthController.php
```

Dependencies point inward: Infrastructure may depend on Application and Domain;
Application may depend on Domain and its ports; Domain is independent of Symfony,
Doctrine, HTTP requests, the service container, the database and legacy globals.
Framework attributes belong on adapters, not domain entities or use cases.

Controllers translate input into use-case arguments and translate results into
responses. Application services own orchestration and transaction boundaries.
Domain objects enforce business rules. Infrastructure implements outbound ports
for SQL, SNMP, RRDtool, mail, clocks and other external capabilities as needed.
Do not add interfaces solely to wrap every class; ports describe real external
dependencies or module boundaries.

Symfony wires adapters to ports explicitly in configuration. Domain entities and
contract DTOs are not automatically registered as services. The initial service
configuration registers infrastructure and explicitly selected application services.

## Between modules

A module calls another module's public `Contract` API or consumes its published
integration events. It must not import another module's domain entities,
persistence adapters or internal use cases, and must not write another module's
tables directly. Use stable IDs and explicit DTOs across boundaries.

Keep synchronous calls for operations that need an immediate result. Introduce
asynchronous delivery only with explicit retry, idempotency and failure behavior;
use an outbox when a committed state change must reliably publish an event.
Distributed transactions and event sourcing are not prerequisites.

The existing schema and database remain in place initially. Ownership can be
made explicit without creating a separate database or service for each module.
Avoid a catch-all Shared domain. Share only small, stable concepts whose meaning
is agreed by the participating modules.

## Legacy migration

An `Infrastructure/Legacy` adapter may call the existing application while a
use case is migrated. Those dependencies cannot leak into Domain or Application.
Do not include a legacy page script inside a controller; its bootstrap, output,
session and termination behavior require a deliberate boundary.

Validate domain invariants with fast unit tests, use cases against fake ports,
and real adapters with integration tests. Keep the behavioral harness as the
external compatibility check for authentication, plugins, devices, collection
and graphing. A feature is migrated when its legacy entry point can be removed
without losing those contracts.

The Inventory list is the first migrated read slice. Symfony owns its routes,
controller and Twig rendering. Its application use case depends on a catalog port
and IdentityAccess's public access contract. Native session and legacy-schema SQL
are confined to adapters; new routes do not bootstrap the procedural application.
Platform's PDO/configuration contracts are technical integration APIs used only
by infrastructure, never domain/application services. Platform's own
`Application/` layer is the exception this constrains rather than escapes: it
holds installation-maintenance use cases such as `AnalyzeDatabase`, and it
reaches the database only through an `Application/Port` such as
`DatabaseMaintenance`, never by importing `Platform/Contract` or `Infrastructure`
directly.

`Platform/Contract/PlatformConfiguration` is the typed copy of the `$config`
values `include/global.php` sets once and nothing writes later: `base_path`,
`url_path`, `library_path`, `include_path`, `poller_id` and `cacti_server_os`.
The container builds it lazily from `include/config.php` with global.php's own
rules, and adapters receive it by constructor injection. `$config` keeps every
key and value for pages, plugins and the poller. `rra_path` is not in it
because RRD maintenance rewrites it at run time, and `is_web` is not because
global.php decides it per entry script.

`lib/database.php` reaches its connection state through
`Platform/Infrastructure/Legacy/LegacyConnectionRegistry`: the session array,
each session's reconnect settings, the default key and a collector's local and
main handles. The state itself stays in the globals of the same names, because
`include/global.php`, the `bin/legacy-*.php` handoffs, `lib/poller.php`,
plugins and test fixtures read and assign them directly after the library
loads. The registry reads them on every call and holds nothing, so a direct
assignment is seen at once. Two declarations remain in `lib/database.php`:
`db_check_reconnect()` writes the default key's parts back to the globals when
`include/config.php` is missing, and `db_dump_data()` reads the account it
hands to the database client. Moving the state out of the globals waits on a
plugin contract for it.

Assignable-site, device-creation choice, device-site filter, device details
and site catalog reads use Doctrine DBAL. Each Inventory infrastructure adapter
receives a module-owned DBAL connection and implements the existing application
port, so neither the use case nor its domain-facing result changes. The
connection factory preserves the installation database's TLS and native-prepare
settings. Other reads and all write transactions continue through their
existing adapters until migrated with equivalent behavioral coverage.

The permission-filtered DBAL reads build their device-visibility predicate from
policies read on the same DBAL connection, so the policy and the query that
embeds it never come from different connections. `DeviceVisibilityRules` holds
the visibility modes and policy defaults once; the PDO predicate used by the
device list and by the locked write checks calls the same rules. Locked checks
stay on PDO inside their write transactions. The device list moves after its
search rewrite lands and is then the last permission-filtered read on PDO.

The Inventory DBAL connection reads `settings`, `sites`, `host`,
`host_template`, `poller`, `graph_local`, `user_auth`, `user_auth_perms`,
`user_auth_group`, `user_auth_group_members` and `user_auth_group_perms`.

Doctrine is a query layer here, not a schema owner. `cacti.sql` and the
`install/upgrades` scripts still create and upgrade every table. The project has
no ORM mapping and no Doctrine Migrations configuration, because a second
migration path could apply changes the installer does not know about. A table
moves to Doctrine-managed schema only after it has one documented owner and
upgrade tests cover both the installer and the migration.

Migrated Twig pages request only assets the installation serves: the base
layout links the installed theme stylesheet, and some pages, such as the console
home, report editors and graph viewer pages, also load local scripts. A template boundary test rejects
static remote resource URLs while allowing ordinary navigation links. Future browser dependencies must use an
exact version and lockfile, build to a repository-owned path, and be present in
the disconnected release verification before a migrated page references them.

Device editing now covers name, address, location, external ID, notes and polling state through a Device aggregate,
EditDevice command, DeviceEditor port and Symfony Form/CSRF adapters. The write
adapter isolates the legacy save API in a CLI process, rechecks authorization and
revision under a row lock, and preserves graph/poller/plugin effects. The local
transaction cannot roll back arbitrary external effects. This is a transitional
adapter to retire as owning modules acquire explicit integration contracts.
Device creation, SNMP, options, templates, collector, placement, enable and
disable, removal, associations and maintenance have their own Symfony
controllers and forms. `host.php` forwards to `LegacyDevicesController`, which
redirects old links to them and answers the old location lookup.

Site name/notes editing uses a Site aggregate, EditSite command and SiteEditor
port. Its legacy-schema adapter owns a transaction and row lock, rechecks access
through IdentityAccess's public contract, validates the editable-field revision,
and updates only migrated fields. Existing-site updates have no legacy save hooks,
so this path needs no procedural bootstrap or process bridge.

## Cutover and retirement criteria

- Inventory list: migrate required filters, saved preferences, exports, plugin
  contributions and navigation; compare behavior before replacing `host.php`.
  `host.php` is now a forwarding shim (#307); legacy device
  list hooks no longer run on core device pages (see "Legacy device entry and
  menus" in [symfony-migration.md](symfony-migration.md)).
- Inventory writes: move edit/bulk commands, validation, resource authorization,
  transactions and audit effects into the module; retire corresponding legacy
  dispatch actions only after regression coverage passes.
- IdentityAccess: migrate credential issuance, external providers, remember-me
  and logout to Symfony security integration before removing native-session
  compatibility. Symfony already owns new HTTP requests, access decisions and
  CSRF tokens. A Symfony sign-in firewall for local accounts, with optional
  two-factor authentication, exists but is reachable only in the test
  environment ([ADR 0015](adr/0015-replace-legacy-authentication-with-symfony-security.md)).
- Persistence: replace legacy-schema adapters as owning modules evolve their
  schema and contracts. Temporary read projections may join the old shared
  schema; they must not write another module's data.

`tests/Symfony/ArchitectureTest.php` checks inward dependencies, cross-module
contract usage, framework isolation and entry points. Behavioral HTTP tests cover
the adapters against a disposable database. Both are required CI checks.
The [architecture atlas alignment ledger](architecture-alignment.md) records
which target gates have evidence and which remain transitional or planned.
The Graphing plans are [Moving `lib/rrd.php` into Graphing](migrations/graphing-rrd.md)
and the [graph rendering pipeline](migrations/graphing-render-pipeline.md).

Symfony Translation is a presentation dependency. Platform's LocaleResolver selects
the request locale for legacy pages and Symfony routes alike; on Symfony routes it is
fed by IdentityAccess's public LocalePreference contract and existing installation
settings. Inventory's Twig/forms/controllers translate UI messages;
domain/application errors and rules remain framework- and locale-independent.

## Asset management pilot

`AssetManagement` owns the independent equipment register, source-to-asset mappings,
observation evidence, lifecycle decisions, dependency graph and reconciliation
history. Inventory continues to own monitoring devices. The bounded read adapter
imports selected device metadata without changing Inventory or polling state.
HTTP reads use the web connection; mutations cross a command-worker boundary and
revalidate the existing administrator account. The pilot is disabled by default.
See [asset management](asset-management.md) for storage bounds and release gates.
