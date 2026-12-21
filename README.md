# Kadupul

Network monitoring and graphing. Kadupul polls devices over SNMP and scripts,
stores measurements in RRD files, and renders graphs with RRDtool.
It is an independent fork of [Cacti](https://github.com/Cacti/cacti), without affiliation or endorsement from that project.

This is the `lts/1.2` branch, which tracks the 1.2 series and keeps its
formatting, database schema and plugin API. `main` carries the Symfony
migration and requires a newer PHP.

[Documentation](docs/README.md) · [Issue tracker](https://github.com/kadupulhq/kadupul/issues) · [Discussions](https://github.com/kadupulhq/kadupul/discussions)

## Requirements

- PHP 8.1 or later, built as a CLI binary so data collection can run from cron
- MySQL or MariaDB
- RRDtool 1.3 or later, 1.5 or later recommended
- NET-SNMP 5.5 or later
- A web server with PHP support

`composer.json` requires PHP 8.1, and the database versions below are the ones
regression tests run against rather than a statement of what is supported:

| | Tested against |
|---|---|
| PHP | 8.1, 8.2, 8.3, 8.4 |
| MySQL | 8.0, 8.4, 9.7 |
| MariaDB | 10.6, 10.11, 11.8 |

PHP's POSIX extension is required (`ext-posix` in `composer.json`), which
standard Windows builds of PHP do not provide.

### php-snmp

The php-snmp module is optional. It is safe so long as you are not using IPv6
devices, SNMPv3 engine IDs or SNMPv3 contexts. Otherwise consider uninstalling
it, because it will create problems.

### RRDtool

Multiple RRDtool versions are supported. If graphs fail to render, confirm the
configured RRDtool version first.

## Platform requirements

Local Unix RRD storage requires PHP's POSIX extension for account identity and
filesystem trust checks. This applies to ordinary poller writes as well as
exclusive maintenance. Without it, local writers fail closed and retain queued
samples; enable the extension for both CLI and web PHP before running collection.

Spike removal and exclusive RRD maintenance are unavailable on Windows because
Windows ACL validation is not implemented. Ordinary Windows updates use
synchronous RRDtool acknowledgements; Unix capacity evidence does not establish
Windows throughput. Remote RRDtool proxy storage retains its existing path.
See [filesystem requirements](docs/testing/spikekill-safety.md).

## Running from source

Install the PHP dependencies from `composer.lock` before invoking the web
application, poller, or CLI from a source checkout:

```sh
composer install --no-dev --prefer-dist --no-interaction
```

Repeat this step after updating the checkout. The historical tracked vendor tree
does not replace the locked installation. The release packaging workflow installs
these dependencies into its archive.

Schema changes are committed to `cacti.sql`, used for new installations, and to
the installer upgrade path, used for existing ones. A source checkout does not
change its version number between releases, so the upgrade may not run on its
own. If you see errors about missing tables or columns, back up the database and
force the upgrade from the version you are upgrading *from*:

```sh
sudo -u cacti php -q cli/upgrade_database.php --forcever='<version you are upgrading from>'
```

On a remote collector, add `--local`. Without it the script acts on the main
database. If it then reports that the poller queue must use InnoDB, run
`--migrate-poller-queue --local` first.

Do not pass the version in `include/cacti_version`. That is the version you are
upgrading to, and the script then reports that the database is up to date and
changes nothing. If the database already reports that version, pass the previous
release instead: `1.2.32` when `include/cacti_version` is `1.2.33`. Naming a different version makes the script replay migrations
from the wrong point, which on an existing database can fail part way or change
data it should not touch.

Or set the same version in the database directly and run the installer:

```sql
update version set cacti = '<version you are upgrading from>';
```

Upgrading from a pre-1.x release requires the upgrade script above.

### Upgrading from 1.2.31 or earlier

Both the web installer and `cli/upgrade_database.php` refuse to start until the
RRD storage and poller queue checks pass. In this order:

1. Stop polling and discovery on every collector, then back up the main
   database, each remote collector's own database, the RRD files and
   `include/config.php`.
2. Deploy the new code and run the `composer install` command above.
3. Enable PHP's POSIX extension for both CLI and web PHP. If the web server and
   the poller use different accounts, or the RRD directory is group-writable,
   configure the trusted accounts first
   ([details](docs/testing/spikekill-safety.md)).
4. Convert the poller queue to InnoDB. This keeps queued samples:

   ```sh
   sudo -u cacti php -q cli/upgrade_database.php --migrate-poller-queue
   ```

5. Run the upgrade on the primary, in the web installer or with:

   ```sh
   sudo -u cacti php -q cli/upgrade_database.php
   ```

6. Then, on every remote collector, repeat steps 2 and 3 and run both commands
   with `--local`. Without it they act on the main database and leave the
   collector's own database unchanged:

   ```sh
   sudo -u cacti php -q cli/upgrade_database.php --migrate-poller-queue --local
   sudo -u cacti php -q cli/upgrade_database.php --local
   ```

7. Restart polling and discovery only when every collector is upgraded
   ([details](docs/testing/automation-discovery-recovery.md)).

Recommended MySQL and MariaDB settings are printed at upgrade time; apply the
ones the installer reports for your instance rather than copying a fixed list.

## Functionality

### Data Sources

Data sources gather data through input methods: devices, hosts, databases,
scripts and so on. Data sources are the direct link to the underlying RRD
files, governing how data is stored in them and how it is retrieved.

### Graphs

Graphs are created by RRDtool from the data source definitions.

Aggregate graph and template item updates require persistent InnoDB tables.
If item replacement fails, the previous items remain and graph propagation
stops. Other graph settings saved earlier in the request may remain changed;
review the reported error before retrying.

### Templating

Graph, data source and RRA templates allow the creation and consumption of
portable definitions, so graphing a new device does not start from scratch.

### Data Collection (The Poller)

Local and remote data collection, with configurable collection intervals
through Data Source Profiles. A profile can be applied to graphs at creation
time or at the data template level.

Remote data collection replicates resources to remote data collectors. A remote
collector that loses connectivity to the main installation stores its collected
data until connectivity returns. It requires only MySQL and HTTP or HTTPS access
back to the main installation.

### Network Discovery and Automation

- Multiple definable network discovery rules

- Automation templates that specify how devices are configured

### Plugin Framework

The plugin framework allows functionality to be extended and augmented without
modifying the core. The 1.2 plugin API is preserved on this branch.

### Dynamic Graph Viewing Experience

- Dynamically loaded tree and graph view

- Searching by string, graph and template types

- Viewing augmentation

- Simple time span adjustments

- Convenient sliding time window buttons

- Single click realtime graph option

- Easy graph export to csv

- RRA view with just a click

### User, Groups and Permissions

Per user and per group permissions at a per realm, per graph, per graph tree
and per device level. The permission model is role based access control (RBAC).
Password complexity, password age and expired password changes can be enforced.

## RRDtool Graph Options

Most RRDtool graphing abilities are supported.

### Graph Options

- Full right axis

- Shift

- Dash and dash offset

- Alt y-grid

- No grid fit

- Units length

- Tab width

- Dynamic labels

- Rules legend

- Legend position

### Graph Items

- VDEFs

- Stacked lines

- User definable line widths

- Text alignment

## Documentation

See the [documentation index](docs/README.md). There is no published
documentation site yet.

## Contributing

Both documents live on `main` and apply to this branch too. Read
[CONTRIBUTING.md](https://github.com/kadupulhq/kadupul/blob/main/CONTRIBUTING.md)
before opening a pull request, and report vulnerabilities through
[SECURITY.md](https://github.com/kadupulhq/kadupul/blob/main/SECURITY.md).

## License

[GPL-2.0-or-later](LICENSE) for code inherited from Cacti; files added by this
project are GPL-3.0-or-later. Dependencies retain their own license terms.

-----------------------------------------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
Copyright (c) 2026 - The Kadupul project and contributors
