<!--
SPDX-FileCopyrightText: 2004-2026 The Cacti Group
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-2.0-or-later
-->

# Kadupul documentation

The [Kadupul manual](https://kadupulhq.github.io/website/) covers installation,
operation and troubleshooting. Use the guides below with the `main` checkout. Start with the
[build instructions](../README.md#build-from-source) and use a disposable
installation. The [versioning policy](../VERSIONING.md) distinguishes the
0.x development line from `lts/1.2` and the earlier pre-release.

## Install and operate

- [Upgrading](../UPGRADING.md): steps an operator or plugin author must take
- [Model-driven monitoring](model-driven-monitoring.md) and its [architecture decision records](adr/README.md)
- [Native alerting](alerting.md) ([ADR 0011](adr/0011-native-alert-evaluation.md))
- [Legacy JavaScript libraries for plugins](plugin-legacy-javascript.md)
- [Translations on Symfony pages](translations.md)
- [Failure behaviour and recovery](failure-behaviour.md) for the poller, installer, package import, the Data Source Troubleshooter, SNMP walks and plugin tables
- [Upgrading RRD storage and the poller queue](upgrading-rrd-storage.md)
- [Installer workflow](installer-1.3.md) and [unattended configuration](installer-unattended.md)
- [Security headers](security-headers.md)
- [API tokens](api-tokens.md)
- [Asset management pilot](asset-management.md)

## Trace a request or command

- [Application entry points](architecture.md#entry-points-on-main) and [web server configuration](symfony-migration.md#foundation)
- [Twig migration plan](migrations/twig-completion-plan.md) and [architecture decisions](adr/README.md)
- [Console commands and compatibility scripts](migrations/cli-symfony-console.md) and [migration status by script](migrations/cli-symfony-console-roadmap.md)
- [Poller and worker services](../service/README.md)

## Develop and verify

- [Contribution guide](../CONTRIBUTING.md) and [CI workflows](ci.md)
- [Test suite commands](../tests/README.md) and [Pest migration evidence](testing/pest-migration.md)
- [Behavioral characterization](testing/README.md) and [function inventory](migration/functions-inventory/README.md)
- [Playwright tests](../tests/e2e/README.md) and [Docker integration tests](../tests/e2e/docker/README.md)
