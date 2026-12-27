# How Kadupul saves a site and draws a graph

On `main`, Kadupul uses Symfony 7.4 for migrated features alongside the PHP
poller and existing web entry points. Follow a site edit to see how modules
interact, or follow a measurement to see how Kadupul draws a graph.

![SiteEditController calls EditSite, which uses Site, ConsoleAccess and SiteEditor. Separately, collectors queue samples for RRD updates and graph rendering.](../images/architecture.svg)

## Follow a site edit

1. **HTTP.** [SiteEditController](../../src/Inventory/Infrastructure/Symfony/Controller/SiteEditController.php)
   handles `/inventory/sites/{id}/edit`. Routing selects the controller,
   HttpFoundation supplies the request and Twig renders the page. On POST,
   [Symfony Form](../../src/Inventory/Infrastructure/Symfony/Form/SiteEditType.php)
   checks the CSRF token and carries the revision from the original form.
2. **Application.** [EditSite](../../src/Inventory/Application/Command/EditSite.php)
   asks the IdentityAccess module's `ConsoleAccess` contract whether the
   current user can manage devices. It loads the site through the
   [SiteEditor](../../src/Inventory/Application/Port/SiteEditor.php) interface.
3. **Domain.** [Site](../../src/Inventory/Domain/Site.php) compares the submitted
   revision with the current fields. If they differ, the controller returns
   HTTP 409 so an older form cannot overwrite another operator's edit.
4. **Persistence.** [The service container](../../config/services.yaml) connects
   `SiteEditor` to [LegacySiteEditor](../../src/Inventory/Infrastructure/Legacy/LegacySiteEditor.php).
   This PDO adapter checks access again inside a transaction, locks the row
   and checks the revision again before writing. The second check catches a
   change made after the command loaded the site.

## Follow a measurement

[poller.php](../../poller.php) launches `cmd.php` or Spine to collect samples.
[Output processing](../../lib/poller.php) reads queued rows from the database.
RRD updates can run directly or in batches through [Boost](../../lib/boost.php).
On a separate browser request, [graph_image.php](../../graph_image.php) loads
the existing authentication bootstrap and calls the [graph media controller](../../src/Graphing/Infrastructure/Symfony/Controller/GraphMediaController.php).
That handler can ask RRDtool to render the requested time range. This ordinary graph request
uses stored samples. Real-time graphs have a separate collection path.

## Where Symfony runs

| Component | Role on `main` |
| --- | --- |
| [HttpKernel and Routing](../../src/Kernel.php) | Dispatch migrated web requests. The controller selects the response, including Twig pages, redirects and data exports. |
| [Security](../../config/packages/security.yaml) | Authenticates selected routes from native sessions. The separate Symfony sign-in firewall is enabled only in tests. |
| [Console](../../bin/console) | Exposes commands alongside existing CLI scripts. The [CLI inventory](../migrations/cli-symfony-console-roadmap.md) tracks migration by command. |
| [Scheduler and Messenger](../../config/packages/messenger.yaml) | Run explicitly enabled [row cache cleanup](../../src/IdentityAccess/Infrastructure/Symfony/RowCacheSchedule.php) and [Boost jobs](../../src/Graphing/Infrastructure/Symfony/BoostSchedule.php). Site edits stay synchronous. |
| [Workflow](../../config/packages/workflow.yaml) | Defines the states and transitions for device capabilities and metric bindings in model-driven monitoring. |

The [migration ledger](../architecture-alignment.md) tracks remaining work.
The installer still owns schema upgrades. Creating RRD files for new series
is a future step in [model-driven monitoring](../model-driven-monitoring.md).
