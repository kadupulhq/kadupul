<!-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors -->
<!-- SPDX-License-Identifier: GPL-3.0-or-later -->

# Template export, template import and package import

This main-only slice moves `templates_export.php`, `templates_import.php` and
`package_import.php` to Symfony. The three root files are now
`LegacyPageForwarder` shims. LTS is unchanged.

| Page | Route below `app.php` | Legacy behaviour it replaces |
| --- | --- | --- |
| Template export | `/templates/export` (GET form, POST export) | the export form, `action=save` |
| Template import | `/templates/import`, `POST /templates/import/confirm` | the upload, AJAX preview and import |
| Package import | `/templates/packages`, `POST /templates/packages/confirm` | the upload, preview and import |
| Package file difference | `GET /templates/packages/diff` | `action=diff` |
| Legacy entries | `/templates/{export,import,packages}/legacy` | the old URLs, which now only navigate |

## Authorization

All routes go through the native session firewall (`NativeSessionRoutes`) with
console admission (realm 8). `TemplateExchangeGate` then asks `RealmVoter` for
realm 16 (export) or realm 17 (import and packages) before any read, upload
handling or worker call. The worker `bin/legacy-template-exchange.php` rechecks
that the account exists, is enabled, is not locked, is not the guest account and
still holds both realms before it reads or writes. It answers `denied`, which
the controllers turn into 403.

The entry-point classifier admits the nine routes only while the gate, the
three controllers and `RealmVoter` keep their reviewed bytes.

## Uploads and staging

Uploads are Symfony `UploadedFile`s validated by a `File` constraint: size (16
MiB for templates, 8 MiB for packages) and the MIME type `finfo` reports, not the
client's. Symfony only accepts files that PHP moved in with `UPLOAD_ERR_OK`.

A package is verified before it is staged or parsed. `PackageVerifier` reads at
most 32 MiB of decompressed bytes, requires exactly one well-formed signature
line, and checks the signature against the built-in keys only. The 32 MiB
limit is the one `lib/import.php` uses, so `IMPORT_PACKAGE_MAX_EXPANDED_BYTES`
in `include/config.php` raises both. Keys below 2048
bits never verify. XML is parsed only after that, and a signed document type is
refused without being fetched.

The preview stages the upload in `var/import-staging` (directory 0700, file
0600, created exclusively). The file name binds the account, the kind and a
random 128-bit token. A staged upload can only be read by the account and kind
that staged it, expires after an hour and is never followed through a link.
A preview that fails, is denied or finds nothing to import discards the
upload. The confirm step claims the upload by renaming it, so of two confirms
of one token only the first imports; the other gets 409. It then re-verifies a
package, discarding one that no longer verifies. A successful import discards
the upload; a failed, refused or uncertain one returns it so the operator can
retry. A claim the worker never returned is swept ten minutes after the upload
would have expired.

## Writes

Export and import are POSTs with stateless CSRF tokens. GET never exports or
imports. Template selections must be template hashes and package files must be
plain UTF-8 names; at most 10,000 of each, and together small enough for the
worker's 1 MiB command. The diff route accepts only `token` and
`file`, and the worker resolves `file` only inside `scripts/` or `resource/`
(or a plugin's) under the base path, with no links or `..` components.

Downloads use `HeaderUtils::makeDisposition()` with the name
`cacti_<type>_<name>.xml`, cleaned as `clean_up_file_name()` cleaned it.

## Remote collectors

The routes are not on the online-collector allowlist in
`InstallationConfiguration`, so a remote collector refuses them as it refuses
the other migrated administration pages. Templates are managed on the main
collector.

## Intentional behaviour differences

- Import is two explicit steps, upload-and-preview then confirm. The preview no
  longer runs over AJAX and the package no longer lives in the session.
- Package details and files come only from a verified package. The never-created
  `package_public_keys` table and the "trust signer" option are no longer
  consulted. On main the import already refused keys that were not built in.
- A package signed by a key below 2048 bits is refused; the log names the key
  size. Other failures log "File has been Tampered with, or is not signed by a
  built-in trusted key."
- The difference view is plain text with `<del>`/`<ins>` marks instead of
  coloured swatches.
- A download whose export reports errors answers 422 with the warning and the
  details `lib/export.php` raised, instead of a file. The page view lists the
  same details under the warning. Raw XML keeps the warning line in front of the
  document.
- The worker returns message codes and hash type keys, and the page translates
  them in the reader's language. The legacy page rendered them in the session's
  language too; the CLI worker alone would have used the installation default.
- Legacy GET URLs open the new pages (keeping a valid `export_type`). A POST to
  a legacy entry answers 409 and asks the operator to reload.
- Refusals are 401, 403, 400, 409, 422 or 502 with a short translated body.

## Verification

- `TemplateExchangeRoutesTest` drives the real kernel, firewall, voters, forms
  and CSRF with the worker replaced at its port. It covers:
  - 401 and 403 for every route, with admitted cases for each realm;
  - CSRF and origin checks, extra fields, wrong MIME types and option ranges;
  - staging bound to the account and kind, expiry, and a confirm that claims
    the upload while the worker runs;
  - failure, refusal or uncertainty keeping the upload, a package that no longer
    verifies and a failed preview discarding it, and success discarding it with
    a 303;
  - a template's script and resource files listed as Exists, Not Readable or
    Not Found;
  - French form, constraint and range messages;
  - the download name and headers, and hostile names escaped in every view;
  - legacy GET navigation and POST refusal.
- `PackageVerifierTest` covers every bundled package, tampered and malformed
  signature lines, an untrusted key, a 1024-bit key, an undeclared signer, a
  signed document type without network access, malformed XML and the expanded
  size limit.
- `FilesystemImportStagingTest` covers permissions, ownership, expiry, links,
  and claims: one claim per token, release for a retry, and the claim sweep.
- `LegacyTemplateExchangeWorkerTest` checks the message and type tables against
  `include/global_arrays.php`, refuses unrecognised worker results, and applies
  the configured expanded-size limit.
- `TemplateExchangeWorkerNativeTest` (MariaDB 10.11) runs the worker unmodified:
  preview, import, export with and without errors, re-import, the diff path
  checks and the account checks.
- `tests/Unit/Security/TemplateExchangeDiffPathTest.php` runs the worker's path
  resolver against links, traversal and directories outside the package roots.
- `PackageSigningTest`, `ImportParentRollbackDatabaseTest` (MariaDB 10.11) and
  the package Pest suites run the shared `lib/import.php` readers.
- `tests/e2e/tests/rrd-proxy.spec.ts` now exports and imports through the new
  pages.

## Rollback

No schema, configuration or dependency change. Reverting restores the PHP
pages. Staged uploads in `var/import-staging` expire and can be deleted.
