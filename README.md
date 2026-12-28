# Kadupul

[![CI on main](https://github.com/kadupulhq/kadupul/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/kadupulhq/kadupul/actions/workflows/ci.yml?query=branch%3Amain)
[![Security checks on main](https://github.com/kadupulhq/kadupul/actions/workflows/security.yml/badge.svg?branch=main)](https://github.com/kadupulhq/kadupul/actions/workflows/security.yml?query=branch%3Amain)
[![SonarQube quality gate](https://sonarcloud.io/api/project_badges/measure?project=kadupulhq_kadupul&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=kadupulhq_kadupul)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/kadupulhq/kadupul/badge)](https://scorecard.dev/viewer/?uri=github.com/kadupulhq/kadupul)
[![GPL-3.0-or-later license](https://img.shields.io/badge/license-GPL--3.0--or--later-blue)](LICENSE)

Kadupul is an experimental network monitoring application. It polls devices
using SNMP and scripts, stores measurements in round-robin database (RRD)
files and uses RRDtool to graph changes over time.

Kadupul is an independent fork of [Cacti](https://github.com/Cacti/cacti).
The project tests whether Symfony services can replace one subsystem at a
time while preserving existing devices, graphs, plugin hooks and RRD data.
The Cacti project does not endorse Kadupul.

> [!WARNING]
> Kadupul has no stable release, support commitment or supported migration
> path from Cacti. Use a disposable environment for evaluation. For production
> monitoring, use [Cacti](https://github.com/Cacti/cacti).

[Build from source](#build-from-source) · [Run tests](#run-tests) · [Zero Trust pillars](#seven-zero-trust-pillars) · [Documentation](docs/README.md) · [Discussions](https://github.com/kadupulhq/kadupul/discussions)

## Graph preview

Compare ping latency across devices over the same time window. This screenshot
from `main` uses simulated devices and measurements.

![Graph preview showing seven ping latency graphs](docs/images/graph-preview.png)

## Architecture

Symfony handles site edits on `main`. The Inventory module checks your
permissions and rejects stale changes before saving to MySQL or MariaDB.
Polling runs separately. Collectors queue samples for RRD updates, and
RRDtool renders a graph when you request it.

![A Symfony site edit checks access and revision. A separate poller feeds RRD files for graph requests.](docs/images/architecture.svg)

[Trace both paths in the code](docs/architecture/symfony-and-polling.md) or
[explore the module boundaries](docs/architecture.md).

## Branches and compatibility

| Branch | PHP | phpseclib | Focus |
|---|---|---|---|
| `main` | 8.4.1 or later | 4.x | Symfony 8.2 migration |
| `lts/1.2` | 8.1 or later | 4.x | Experiments on the 1.2 code base |

Existing links such as `host.php` forward to Symfony routes. Other pages and
pollers still use the legacy bootstrap. The [migration notes](docs/symfony-migration.md)
explain which entry points to keep available.

The `v1.3.0-alpha.1` pre-release predates the switch to 0.x numbering.
See [versioning](VERSIONING.md) before comparing releases.

## Build from source

For `main`, start with Git, [mise](https://mise.jdx.dev/) and Composer on your
`PATH`. Review [mise.toml](mise.toml) before trusting the checkout. It pins
PHP, Node.js and Python. The selected PHP runtime also needs the
[extensions listed in composer.json](composer.json), including LDAP and POSIX.

```sh
git clone https://github.com/kadupulhq/kadupul.git
cd kadupul
mise trust
mise install
mise exec -- php "$(command -v composer)" install
mise exec -- npm ci --ignore-scripts
mise exec -- npm run build
mise exec -- php bin/console asset-map:compile
mise exec -- php bin/console about
```

The last command prints the Symfony version and environment. This verifies
that the console starts. To set up a running monitor, follow the
[installer guide](docs/installer-1.3.md) to configure MySQL or MariaDB, load
the initial schema and supply the same `APP_SECRET` to web and CLI processes.
Kadupul reads the process environment and does not load `.env` files.
Graphing also requires RRDtool.

Keep the legacy web entry points available during the migration. Switching
the document root to `public/` alone breaks routes that still use them.
Review the [web server configuration](docs/symfony-migration.md#foundation)
before serving a checkout. For an existing Kadupul installation, follow the
[upgrade and backup instructions](UPGRADING.md) first.

## Run tests

Pest 5 uses a separate Composer installation in `tests/vendor` so its
dependencies can differ from the application packages in `include/vendor`.
After building the checkout, install the test dependencies and run the
Symfony suite and browser asset checks.

```sh
mise exec -- php "$(command -v composer)" install --working-dir=tests
mise exec -- php "$(command -v composer)" test
mise exec -- npm test
```

Some Symfony tests skip when RRDtool or a test database is unavailable.
Use a disposable database for tests that write data. The
[test guide](tests/README.md) lists prerequisites and commands for the
legacy PHP, database and browser suites. Each covers a different part of CI.

## Storage and platform limits

- **Unix.** Enable PHP's POSIX extension for both CLI and web processes.
  Without it, local RRD writers cannot verify ownership and leave samples
  queued.
- **Windows.** Ordinary updates wait for synchronous RRDtool acknowledgements.
  Spike removal and exclusive RRD maintenance require Windows ACL checks
  that Kadupul does not implement. Unix throughput measurements do not
  apply to Windows. Remote RRDtool proxy storage keeps its existing behavior.
  See [RRD filesystem requirements](docs/testing/spikekill-safety.md).
- **Aggregate graphs and templates.** Item updates require persistent InnoDB
  tables. If replacement fails, Kadupul keeps the previous items and stops
  graph propagation. Other settings saved earlier in the request can still
  change. Review the error before retrying.

## Collector security pilot

Keep using the installed poller. The model-driven collector pilot has no
route in the web application and cannot write to RRD files by default.
Single-server installations need no extra service.

### Seven Zero Trust pillars

A collector can present a valid certificate and still have no permission to
report on a device. Kadupul checks the assignment again when a batch arrives.
If one reading falls outside that assignment, the pilot rejects the whole
batch before storage.

| Pillar | What the pilot tests | What remains before deployment |
| --- | --- | --- |
| User | Recheck the operator’s device access and permission to activate an approved plan. | Connect the authorizer to production permissions. |
| Device | Limit each assignment to one site, one device and specific time series. | Invalidate old assignments when a device moves sites. |
| Applications and workloads | Verify the collector’s identity and current assignment for every batch. | Prevent duplicate submissions across workers and restarts. |
| Data | Check each reading’s metric, unit and type. Preserve missing values as gaps. | Store the source and quality alongside each reading. |
| Network and environment | Require mutual TLS and restrict the listener to the allowed network and route. | Verify firewall rules, certificate renewal and revocation at each site. |
| Automation and orchestration | Bound the offline queue by size and age. Recheck permissions on reconnect. | Preserve pending batches across restarts. |
| Visibility and analytics | Require a matching audit receipt for each authorization decision when using the audit socket. | Verify that an independent operator can retrieve records and that the application cannot alter them. |

The [defense reference architecture](docs/architecture/defense-reference-architecture.md#decisions-by-zero-trust-pillar)
explains how Kadupul applies the DoD guidance. Follow the
[collector evaluation guide](docs/README.md#evaluate-the-collector-pilot)
to run the checks and review the evidence for each pillar.

## Contributing

Read the [contribution guide](CONTRIBUTING.md) before opening a pull request.
Use the [issue tracker](https://github.com/kadupulhq/kadupul/issues) for bugs
and [Discussions](https://github.com/kadupulhq/kadupul/discussions) for questions.
Report vulnerabilities privately through the [security policy](SECURITY.md).

## The name

Kadupul (කඩුපුල්) is the Sinhala name for *Epiphyllum oxypetalum*, a cactus
whose flowers open after dark and wilt before dawn.

## License

[GPL-3.0-or-later](LICENSE). Dependencies retain their own license terms.
