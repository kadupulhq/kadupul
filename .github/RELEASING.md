# Releasing Kadupul

A release is a signed `v<version>` tag on a commit that is already on its
branch and green. Pushing the tag runs
[`.github/workflows/release.yml`](workflows/release.yml), which builds, attests,
verifies and publishes the release. This guide is the order of work for the
maintainer cutting it. [VERSIONING.md](../VERSIONING.md) decides the number;
the organisation's
[release process](https://github.com/kadupulhq/.github/blob/main/docs/releasing.md)
describes the shared workflow the tag calls.

Track each release in an issue opened from the **Release checklist** form, so
the commit, the workflow run and any exception are recorded in one place.

## 1. Decide what is being released

Before a final release whose pre-releases are still in `CHANGELOG.md`, check
that the pinned shared workflow matches the changelog heading by exact version.
An older pin also publishes the pre-release sections in the notes, as
[VERSIONING.md](../VERSIONING.md#release-notes) explains.

- Pick the version from [VERSIONING.md](../VERSIONING.md). A suffix such as
  `-alpha.1` makes it a pre-release.
- Releases from `main` carry new work. `lts/1.2` takes fixes only, and a tag
  there runs the workflow file on that branch.
- A security fix ships alone, as a patch on every supported branch. Prepare it
  under [SECURITY.md](../SECURITY.md) and keep its details private until the
  release is published.

## 2. Prepare the release pull request

Review the pending changelog fragments, then assemble them:

```sh
python3 tools/changelog.py preview
python3 tools/changelog.py release <version>
git add CHANGELOG.md changelog.d
```

In the same pull request:

- Add the steps an operator or plugin author must take to
  [UPGRADING.md](../UPGRADING.md), if the release has any.
- Add `docs/releases/<version>.md` with what the release is for, its known
  limits and its acceptance record.
- Leave `include/cacti_version` alone unless the schema changed. It is the
  legacy schema compatibility marker and is separate from the tag.

Merge it through the merge queue like any other change.

## 3. Check the commit you will tag

Tag the merge commit of the release pull request, not a later head. On that
commit, confirm that the checks on `main` passed, including:

- the Sonar quality gate,
- the offline bundle build,
- release artifact acceptance (the container boots and serves without network),
- the upgrade and rollback rehearsal
  ([docs/testing/release-rehearsal.md](../docs/testing/release-rehearsal.md)).

Record the commit and the run links in `docs/releases/<version>.md` or the
checklist issue. A check that was skipped or still running has not passed.

## 4. Tag and push

```sh
git fetch origin
git tag -s v<version> <commit> -m "v<version>"
git push origin v<version>
```

## 5. Watch the workflow

The tag starts the `Release` workflow. It:

1. builds the offline bundle on a GitHub-hosted runner;
2. checks that the tag is a semantic version and that `CHANGELOG.md` has a
   `## [<version>]` section, then creates a **draft** release with that section
   as its notes;
3. builds, attests and signs the container image at
   `ghcr.io/kadupulhq/kadupul`;
4. attests the offline archive and attaches it with its checksum and
   provenance files, while the image builds;
5. downloads the attached files again and verifies the checksum, the archive's
   attestation against the tagged commit, and the image's attestation against
   the tagged commit and the pinned shared workflow. Only then does it publish
   the draft.
   A version with a suffix is published as a pre-release and does not become
   the latest release.

Nobody publishes the draft by hand. If a job fails, the release stays a draft.

## 6. When it fails

- Rerun the failed jobs when the cause was outside the repository, such as a
  registry or runner outage.
- When the tagged commit itself is wrong, do not move or delete the tag. Delete
  the draft, fix the problem on the branch, and release the next version. The
  attestations name the tagged commit, so a tag that moved can no longer be
  verified.
- The image is pushed before verification. After a failed final release,
  `ghcr.io/kadupulhq/kadupul:latest` and the version tags may already point at
  the unverified image; the next release replaces `latest`.
- When the changelog section is missing, the workflow stops before it creates
  anything. Fix the changelog in a new pull request and release the next
  version.

## 7. After publishing

- Verify the published artefacts the way a user would:

  ```sh
  gh release download v<version> --repo kadupulhq/kadupul --pattern 'kadupul-offline.tar.gz*'
  sha256sum --check kadupul-offline.tar.gz.sha256
  gh attestation verify kadupul-offline.tar.gz --repo kadupulhq/kadupul
  gh attestation verify oci://ghcr.io/kadupulhq/kadupul:<version> --repo kadupulhq/kadupul
  ```

- For a security release, publish the advisory once the release is out.
- Announce the release in
  [Discussions](https://github.com/kadupulhq/kadupul/discussions) under
  Announcements, linking the release and `UPGRADING.md`.
- Close the checklist issue.
