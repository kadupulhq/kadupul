# Kadupul

[![Quality gate](https://sonarcloud.io/api/project_badges/measure?project=kadupulhq_kadupul&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=kadupulhq_kadupul)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/kadupulhq/kadupul/badge)](https://scorecard.dev/viewer/?uri=github.com/kadupulhq/kadupul)

Kadupul is a personal experiment: it takes [Cacti](https://github.com/Cacti/cacti)
and replaces its internals with [Symfony](https://symfony.com/) components, one
subsystem at a time, to see how far that approach can go while trying to keep
devices, graphs and plugins working.

Most of what Kadupul does comes from Cacti. Polling devices over SNMP and scripts, storing
measurements in RRD files and rendering graphs with RRDtool all come from Cacti
and the people who maintain it. Kadupul is not affiliated with or endorsed by
the Cacti project.

**This is an experiment, not a product.** There is no stable release, no support
and no migration path. If you need network monitoring, use
[Cacti](https://www.cacti.net/).

[Issue tracker](https://github.com/kadupulhq/kadupul/issues) · [Discussions](https://github.com/kadupulhq/kadupul/discussions)

## Screenshot

![Graph preview with seven ping-latency graphs](docs/images/graph-preview.png)

The graph preview page of a source checkout of `main`, showing ping latency
for demo devices. The device list and the plotted data were generated for the
screenshot and do not come from real equipment.

## Branches

| Branch | PHP | phpseclib | Notes |
|---|---|---|---|
| `main` | 8.4.1 or later | 4.x | The Symfony 7.4 experiment |
| `lts/1.2` | 8.1 or later | 4.x | Experiments on the 1.2 code base |

[VERSIONING.md](VERSIONING.md) and [SECURITY.md](SECURITY.md) describe how
versions are numbered and handled. No stable version has been released. The one
published pre-release, `v1.3.0-alpha.1`, predates the restart of numbering at
0.1.0.

## Running from source

Generated vendor directories are not tracked, so a checkout installs its own
dependencies. Install the runtimes that `mise.toml` selects, then the
dependencies:

```sh
mise install
mise exec -- php "$(command -v composer)" install
mise exec -- npm ci --ignore-scripts
mise exec -- npm run build
mise exec -- php bin/console asset-map:compile
mise exec -- php bin/console about
```

Composer generates `include/vendor/`; npm supplies the browser packages.
See the [Symfony migration notes](docs/symfony-migration.md), the
[documentation index](docs/README.md) and [UPGRADING.md](UPGRADING.md) before
updating an existing installation.

## Running the tests

`mise exec -- php "$(command -v composer)" test` runs the Symfony PHPUnit
suite in `phpunit-symfony.xml`. The legacy Pest suites have their own
dependencies, installed with
`mise exec -- php "$(command -v composer)" install --working-dir=tests`.
[tests/README.md](tests/README.md) lists each suite with its `make` target and
prerequisites. CI runs further checks that no single local command reproduces.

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

Aggregate graph and template item updates require persistent InnoDB tables.
If item replacement fails, the previous items remain and graph propagation
stops. Other graph settings saved earlier in the request may remain changed;
review the reported error before retrying.

## What the experiment is testing

- Whether Symfony services can replace Cacti's internals without breaking
  device polling, data collection or graphing, checked with automated tests.
- Whether plugin APIs, hooks, templates and existing RRD data survive the
  change.
- Whether the result is easier to secure and maintain.

## The name

Kadupul (කඩුපුල්) is the Sinhala name for *Epiphyllum oxypetalum*, a cactus that
flowers at night. The bloom opens after dark and wilts before dawn.

## Contributing

Read [CONTRIBUTING.md](CONTRIBUTING.md) before opening a pull request.
Report vulnerabilities through [SECURITY.md](SECURITY.md).

## License

[GPL-3.0-or-later](LICENSE). Dependencies retain their own license terms.
