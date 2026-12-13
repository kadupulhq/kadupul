# Versioning

Kadupul follows [Semantic Versioning 2.0.0](https://semver.org/). Releases are
tagged `vMAJOR.MINOR.PATCH`, and the tag is the only source of truth for what a
release contains.

## What the version number covers

Semantic versioning only means something once you say what the public interface
is. For Kadupul it is these five things, and nothing else:

1. **The plugin API.** Hook names, their arguments, and the functions a plugin
   is expected to call.
2. **The database schema**, as far as a plugin or an external report reads it.
3. **The command line interface**: script names, their flags, exit codes, and
   the shape of what they print to stdout.
4. **The configuration file** and the settings stored in the database.
5. **The HTTP API**, once there is one.

The web interface, internal functions, file layout, and anything marked
experimental are not covered. They can change in a patch release.

## What forces a major release

- Removing or renaming a plugin hook, or changing what it is passed.
- A schema migration a plugin cannot survive without a code change.
- Removing a CLI flag, or changing what an existing one does.
- Raising the minimum PHP, MySQL or RRDtool version.
- Changing a default in a way that alters what gets polled or stored.

## Deprecations

A deprecated function, field or variable keeps working for at least one minor
release after the one that deprecates it, and `UPGRADING.md` names its
replacement. The csrf-magic compatibility functions (`csrf_get_tokens()`,
`csrf_check()`, `csrf_conf()`, `csrf_startup()`, `csrf_ob_handler()`), the
`__csrf_magic` field and the `csrfMagicToken` variable are deprecated since the
move to Symfony CSRF.

## What forces a minor release

New hooks, new CLI flags, new settings, new graph or data source types, and
anything else additive. A plugin written against the previous minor keeps
working.

## What is a patch

Bug fixes and security fixes that keep the interface identical.

## Security releases

A security fix ships as a patch on every supported branch. It is never bundled
with a feature, so an operator can take the fix without taking anything else.

## Release target

Kadupul numbers its own releases, starting at **`v0.1.0`**. The next release
is `v0.1.0-alpha.1`, and it carries the Kadupul rename and the new features
from `main`. A tag with a pre-release suffix such as `-alpha.1` is published
as a GitHub pre-release.

While the major version is 0, the interface above may still change: a release
that breaks it raises the minor version, and everything else raises the patch.
`v1.0.0` is the first release that promises the rules below.

The earlier pre-release `v1.3.0-alpha.1` (2026-10-10) used Cacti's numbering
and is superseded by the 0.x series. Semantic Versioning orders it above
`v0.1.0`, so do not compare versions across that change.

## Long-term support

**`v1.2.32`** is the planned long-term support release on the `lts/1.2` branch. That branch
starts at Cacti 1.2.31 and takes upstream 1.2.x bug fixes, security fixes and
hardening, plus Kadupul's own security fixes where the same code exists. It takes
no features and keeps the interface above identical, so an existing 1.2.31 install
or script keeps working. The rename and new features ship only in the Kadupul
releases from `main`.

## Commits and releases

Commits follow [Conventional Commits](https://www.conventionalcommits.org/).
`feat:` implies a minor, `fix:` a patch, and a `!` or a `BREAKING CHANGE:`
footer implies a major (a minor while the major version is 0). The mapping is a guide for the maintainer cutting the
release, not an automation that tags on its own. Releases are deliberate.
[.github/RELEASING.md](.github/RELEASING.md) lists the steps.

## Release notes

The release workflow publishes the `## [<version>]` section of `CHANGELOG.md`
at the tagged commit as the release notes, and refuses a tag that has none.
Pull requests record their changes as fragments in `changelog.d/` (see
[CONTRIBUTING.md](CONTRIBUTING.md#changelog)), so the release preparation pull
request assembles them first:

```sh
python3 tools/changelog.py preview          # review the pending fragments
python3 tools/changelog.py release 0.1.0-alpha.1    # date defaults to today (UTC)
git add CHANGELOG.md changelog.d
```

`release` moves the existing `[Unreleased]` entries and the fragments, grouped
by category, into a new `## [0.1.0-alpha.1] - <date>` section below an empty
`[Unreleased]` heading, and deletes the fragments it used. It refuses a version
that already has a section, an invalid fragment and an empty release, and then
changes nothing. Merge that pull request, then tag its merge commit.

The workflow takes every line after the first heading that matches the version
up to the next `## ` heading it does not match. A version that is a prefix of an
older heading, such as `0.1.0` ahead of `0.1.0-alpha.1`, also matches that heading
and gains its notes, so check the draft release before publishing it.
