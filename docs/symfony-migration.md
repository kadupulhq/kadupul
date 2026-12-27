# Symfony migration on main

This work is limited to `main`. The runtime floor, dependency distribution and
application structure on `lts/1.2` are unchanged.

The target is [DDD modules with hexagonal internals](architecture.md), composed by Symfony.

## Foundation

Main requires PHP 8.4.1 or later. `mise.toml` selects PHP 8.4.25 for development,
Node 22.22.2 for asset builds and Python 3.12.12 for the behavioral harness and
release builder. CI checks the application on PHP 8.4.

Symfony 7.4 owns the migrated application's request lifecycle, service container,
routes, controllers, responses, console and Twig rendering. Both `public/index.php`
and the compatibility URL `app.php` enter the Symfony kernel directly. Neither
loads `include/global.php`, `include/auth.php`, nor a legacy page script.

Keep both sets of [entry points](architecture.md#entry-points-on-main) available.
Device and plugin administration now forward to Symfony. Login, logout, graph
media and the poller still use the legacy bootstrap. A Twig view can also rely
on PHP request handling, as the password change page does. Serving only
`public/` would leave these scripts unreachable.

For Nginx repository-root deployments, apply the non-public-directory, dotfile,
metadata and internal-PHP deny locations in `tests/e2e/nginx.conf` **before** the
generic PHP location. Nginx does not read `.htaccess`. Preserve the PATH_INFO
handling shown there for `/app.php/...` routes. Never expose `src/`, `config/`,
`templates/`, `bin/`, `tools/`, `tests/` or runtime state as static content or PHP
entry points. The PHP build, verification and assessment tools also reject HTTP
execution before loading dependencies or configuration.

## Shared identity compatibility

The native account-lockout check now uses `IsAccountLocked` and its native
persistence port. It preserves the disabled-policy lookup bypass, exact identity,
caller errors and the ordering before directory binds or remembered-token rotation.
Deploy its facade, query, port, adapter and configuration together and rebuild caches;
rollback restores the bundle without a data migration. Failure counting and timed
unlocking remain native operations.

Password-complexity checks now live in `PasswordComplexity`. Its native adapter
preserves settings and translated first-error results for login, password changes
and administrator check/save paths. Native scalar/byte/comparison behavior stays
compatible; the POT/PO references move while compiled translation catalogs remain
byte-identical. Deploy the facade, domain class, adapter and service wiring together
and rebuild caches. Rollback restores that bundle without reversing password writes.

After native password verification, `ApplyLocalLoginPolicy` now coordinates
forced-change handoff and login activity through a native adapter. Settings-read
order, local-realm writes, messages and the existing password-change session
handoff remain intact. Deploy its command, port, adapter, native facade and service
wiring together. Rollback restores that bundle without undoing persisted policy
flags or activity. Complexity and lockout checks use their shared services through
native compatibility helpers.

Local password verification now passes through `VerifyLocalCredentials`, which
confirms the fresh account hash and coordinates optional rehashing through a
native persistence port. The native facade retains plugin ownership and timing;
password policy, credential-generation writes and session issuance keep their
existing implementations. Deploy the facade, command, port, adapter and service
configuration together and rebuild caches. Rollback restores that bundle without
changing persisted formats or undoing credential mutations.

The native login entry now renders Twig sections through an injected
`LoginPageRenderer`. Rendering remains interleaved with native hooks so plugins
observe preceding output and can change later values or stop rendering. The
existing native POST path, CSRF rewriting, credential operations, header/footer
and form selectors remain active. This presentation slice adds no HTTP route,
schema change or dependency upgrade. Deploy entry, service, template and service
wiring together and rebuild the environment cache; rollback restores those four
files together and rebuilds the cache without reversing credential changes.


Logout Everywhere persistence now lives in the injectable IdentityAccess
`NativeSessionRevocation` adapter. The native POST profile action uses its thin
facade and retains authorization, CSRF, audit and post-commit browser teardown.
The transaction and credential-generation format are shared with future Symfony
use cases; a Symfony mutation form remains planned.

Symfony Security now authenticates `/session`, `/about` and `/about/legacy`
through the native session adapters. This first slice retains each route's
existing admission policy and response contract; credential issuance, logout
and password changes retain native credential mutations. Logout GET/HEAD requests
now render Symfony/Twig confirmation; only a native-CSRF-validated POST runs
teardown and plugin hooks. Automatic browser logout callers submit POST, and
reason messages render through Symfony/Twig. See the
[authentication migration record](migrations/symfony-security-authentication.md)
for verification, remaining stages and deployment/rollback instructions.

Logout Everywhere rotates the existing credential generation and removes stored
sessions and remembered-login tokens in one transaction. Existing file sessions
are rejected by the same generation check on their next request. A failure returns
HTTP 503 and preserves the transaction's previous state. The current browser is
logged out only after a confirmed commit.

Native password helpers share a Symfony-compatible `LegacyPasswordHasher`,
preserving PHP algorithms, costs, byte semantics and existing MD5 verification.
The login HTTP operation remains native; the hasher performs no account or session
writes.

Legacy remembered login rotation binds the token to its admitted generation with
a message authentication code (MAC). The generation stays on the server. Both
adapters reject tokens bound to an older generation, even if an in-flight request
stores a replacement after revocation. The legacy transition keeps the generation
that admitted the original token. A password login binds its new token to the
generation of the session it creates. Existing unversioned cookies remain
compatible and are converted when restored. Passwords and unrelated preferences are unchanged.

Deploy these authentication changes to all application instances together. Older
versions do not validate the marker in rotated remembered tokens, so mixed-version
revocation is not verified. Do not treat reverting application code as restoring
revoked credentials or preserving this protection; require fresh authentication
and revoke remembered credentials through the supported administrative process
before rolling back to an older authentication implementation.

`GET /session` (also HEAD) returns the authenticated user's ID and username.
In an existing deployment use `/app.php/session`; the server must support PHP
PATH_INFO. The equivalent route through `public/index.php` now accepts the same
valid session, because Symfony owns the complete request lifecycle.

An injected IdentityAccess adapter reads the existing session and rechecks the
account and console realm 8, including enabled-group grants, using prepared SQL.
Disabled, locked and deleted accounts revoke the presented session. Guest and
pending-password-change identities are rejected. Anonymous and ineligible
requests return JSON 401; they do not render a legacy login page. Visit the
existing login/password-change flow first. Legacy login, remember-me restoration,
Basic/LDAP authentication, session rotation and logout still issue or revoke
credentials; the new routes do not authenticate headers or remember-me cookies.
Provider-specific flows remain to be migrated and validated separately.

Native file sessions and the legacy database session schema are supported. The
adapter preserves the session name, cookie scope, root ownership and payload.
Its database handler reads existing credentials and touches access time, but
cannot create a login or overwrite the legacy session payload. Expired database
sessions fail closed. Symfony's separate session bag remains disabled to avoid a
second payload format during this transition. Application/domain code sees only
Actor and access contracts, not PHP session globals.

Installation configuration is read from the fixed trusted `include/config.php`
path by a Platform adapter; no request data controls that include. Connection
credentials are never part of a response. This slice supports the primary MySQL
installation; remote-poller database routing is not yet migrated. Database TLS
requires a CA and verifies the server certificate. HTTPS-only installations reject
insecure authenticated requests, and Symfony emits response security headers.
Use request-per-process PHP deployment; long-running application workers require
an explicit session-lifecycle migration before enabling them.

## Inventory read slice

Open `/app.php/inventory/devices` after logging in. Symfony routes the request to
`DeviceListController`, which invokes `Inventory\Application\Query\ListDevices`.
The use case obtains identity through IdentityAccess's public `ConsoleAccess`
contract, requires device realm 3 in addition to console realm 8, then queries
its `DeviceCatalog` port. The legacy-schema adapter applies user/group visibility
before pagination and projects only ID, name, hostname, enabled state, status, location and external ID.
Legacy null location/external ID values are represented as empty strings.
SNMP secrets and notes are never selected or returned.

Twig renders `templates/inventory/devices.html.twig`, including escaped data,
search/filter controls, an empty state and previous/next links. A JSON read
representation is available at `/app.php/inventory/devices.json`. Both accept
`q`, `state=all|enabled|disabled`, `status=all|up|down|recovering|unknown|error|disabled`,
`page`, and `size=25|50|100`. Status matches the displayed column: disabled
devices appear only under Disabled, regardless of their last observed status.
Status and polling-state filters intersect, so contradictory choices return an
empty result. Status filtering happens before pagination and is retained in page
and CSV links. Search matches name, hostname, location and external ID as
literal text rather than treating percent or underscore as SQL wildcards.
Use `sort=name|hostname` and `direction=asc|desc` to choose ordering. The default
is ascending name. Device ID breaks equal-value ties in the same direction,
keeping pages deterministic for an unchanged inventory. Text ordering follows the
installation database collation. Sorting is retained in page and CSV links;
lookahead avoids stale permission counts.
The `site` filter accepts an empty value for all sites, `0` for unassigned
(site ID zero), or a positive site ID. Inventory's `ListDeviceSites` query obtains
choices through the `DeviceSites` port; its Doctrine DBAL adapter applies the
same device visibility rules as the list, reading the policies on its own
connection. Only sites with accessible, non-deleted devices
are named. Hidden, empty and deleted-only sites are omitted. An unavailable
selected site retains a generic label without revealing its name. Search, state,
status and site intersect before pagination. Site selection survives CSV and
editor navigation; this does not change device site assignments.

All responses are private/no-store, and mutation methods are rejected.

“Export this page (CSV)” uses `/app.php/inventory/devices.csv` with the same
filters, ordering, page size and authorization as the list. This is a current-page
download (at most 100 devices), not a complete inventory export. The Symfony
controller invokes the same `ListDevices` application query and passes its read
model to an infrastructure CSV encoder; no export-specific SQL or domain format
dependency is introduced. The file includes ID, name, hostname and displayed status, followed by the
Location and External ID columns, with UTF-8 identification and CSV quoting.
Name, hostname, location and external ID cells always
receive a leading apostrophe to mark them as literal spreadsheet text, including
formula-like values preceded by whitespace. Raw CSV readers retain that prefix.
Empty pages return column headers. Downloads are private/no-store; HEAD returns
headers only and mutation methods are rejected.

The adapter projects the four legacy graph/device visibility modes without the
legacy fast path that overlooks device exceptions. Default-allow exceptions are
explicitly checked. The explicit state filter replaces legacy saved display
preferences for this new screen. `host.php` remained operational at this slice; advanced filters,
full exports, advanced edits, bulk actions, plugin-provided list hooks/columns and navigation
cutover were left as later migration work, not claimed parity. `host.php` now only
forwards to Symfony; see [Legacy device entry and menus](#legacy-device-entry-and-menus).

Run the module/kernel checks with `composer test`. Run real HTTP/database checks:

```sh
mise exec -- python tests/Symfony/session_bridge.py
mise exec -- python tests/Symfony/session_bridge.py --database-sessions
```

These create and remove a disposable Docker stack. They check session sharing,
account restrictions, group realms, visibility modes, device exceptions, search,
paging, escaping and input rejection. CI runs both session configurations.

## Site catalog slice

`/app.php/inventory/sites` now lists sites through Symfony and Twig, with the same
read representation at `/app.php/inventory/sites.json`. Inventory's `ListSites`
query requires console access and realm 3 (Sites/Devices/Data), matching the legacy
site administration boundary. Its `SiteCatalog` port returns site names, IDs, city,
state, country and accessible-device counts. All positive-ID sites are listed,
including empty sites and sites with no accessible devices. This is a site
administration view; the device filter still names only sites with visible devices.

Counts apply the existing device visibility policy, read through the Inventory
DBAL connection, exclude deleted devices, and
count each device once even when it has multiple graphs. Count links open the
permission-filtered device list for that site. Neither notes nor other site fields
are selected. Legacy null address fields display as empty text.

Search (`q`) matches name, city, state or country as literal text. `direction=asc|desc`
sorts by name with an ID tie-breaker; `page` and `size=25|50|100` provide bounded
pagination with lookahead. Twig escapes site text and carries filters between
pages. Controller responses are private/no-store. GET/HEAD are supported; Symfony
rejects mutations at routing with a generic 405. Site deletion/duplication, remaining edit fields,
other sort columns, saved preferences and legacy navigation cutover were left to
later slices, and `sites.php` remained operational. See
[Completed Sites workflow on main](#completed-sites-workflow-on-main) for the current state.

## Site editing slice

Site names now open `/app.php/inventory/sites/{id}/edit`. Symfony Forms and Twig
edit the name and notes through Inventory's Site aggregate, EditSite command and
SiteEditor port. Console access and realm 3 authorize all site edits, including
empty sites, consistent with legacy site administration. Anonymous requests return
401, revoked access 403, and absent/deleted sites 404. Editing never creates a missing site; creation has its own route below.

Names are trimmed and require 1–100 Unicode characters; notes preserve whitespace
and allow up to 1,024 Unicode characters, matching the database column. Symfony
normalizes textarea line endings to LF. The domain enforces character limits;
browser UTF-16 maxlength attributes are omitted so astral characters count correctly. Empty notes
clear the field; legacy NULL notes read as empty text. Both fields reject invalid
UTF-8 and NUL characters. Symfony's stateless CSRF protection requires its token and
same-origin evidence. Unknown fields are rejected. Validated list search, order,
page and size survive errors and saves; no supplied return URL is followed.

The legacy-schema adapter uses prepared statements and a local transaction. It
rechecks the actor and realm before acquiring a site-row lock, compares the name/notes
revision under that lock, and updates only those two fields. IdentityAccess uses
current locking reads during this transaction: account, authentication policy,
and the direct or group grants that authorize the write stay locked through
commit. Concurrent revocations wait for the write; revocations committed first
are observed and rejected. Session storage uses its own database connection so
rolling back a rejected site write cannot restore a revoked credential. Stale saves return
409; concurrent address, timezone, map or alternate-ID changes are preserved.
The legacy update-site path has no plugin/poller save hooks or cache invalidation
for existing sites, so this adapter does not bootstrap procedural code or launch
a CLI worker. Site creation's cache effects are outside this slice. Existing legacy
editors do not enforce the new revision protocol, so they can still overwrite later.

Failed persistence attempts roll back when the transaction remains active. An
uncertain failure returns 502 and asks the operator to reload before retrying;
there is no automatic retry. Controller responses are private/no-store. Other settings and destructive/bulk operations stayed in `sites.php` until the [Completed Sites workflow](#completed-sites-workflow-on-main).

## Inventory details slice

Device names open `/app.php/inventory/devices/{id}` (GET/HEAD). Symfony invokes
`FindDeviceDetails`, which authorizes through IdentityAccess and reads through
Inventory's `DeviceDetailsReader` port. Its Doctrine DBAL adapter applies the
same visibility rules as the list and selects only the displayed fields. Twig shows
metadata, site, status and escaped plain-text notes; SNMP credentials are never
selected. Missing/hidden/deleted devices return 404, anonymous requests 401, and
revoked device-realm access 403. Responses produced by the details controller are
private/no-store. Unsupported methods receive Symfony’s generic routing-level 405
before the controller runs, without its cache headers or any device data.
Status projection is shared with the list, including Error and
Disabled. A missing site reference shows Unavailable; site ID zero is Unassigned.

The details page, explicit list Edit action, and editor retain the validated list
context. The existing editor remains the only mutation path in this slice.

## Inventory editing slice

Use the Edit action to open `/app.php/inventory/devices/{id}/edit`. Symfony Forms
and Twig edit its name, address, location, external ID, notes and polling state. The Device aggregate validates these
fields; the EditDevice command authorizes through IdentityAccess and saves through
the DeviceEditor port. The list and editor share the same visibility policy.
The polling choice is required and accepts only Enabled or Disabled; missing or
invalid choices are rejected. Polling state participates in the revision so an
older details form cannot overwrite a concurrent enable/disable operation. Saving
uses the legacy device-save path: disabling resets observed status to unknown,
and enabling leaves status discovery to the next poll. Historical data is retained.
Location and external ID are optional Unicode text, limited to 40 characters to
match the existing schema. Empty values clear the fields; neither field implies
uniqueness or changes site membership. Both participate in stale-edit detection
and pass through the existing graph-title and plugin save effects. The new form
does not yet provide the legacy location autocomplete.
Opening a device from the list preserves its search, filters, sorting, page and
page size through validation errors and successful saves. “Back to devices”
returns to that view. Only validated list parameters are carried in `list[...]`;
form actions and links use fixed Symfony routes, never a supplied return URL.
Other settings, including SNMP credentials, templates and poller assignment, stayed
in the legacy editor at this slice and cannot be submitted through this form. Later
slices moved them: [Device SNMP editing](#device-snmp-editing),
[Device template assignment](#device-template-assignment) and
[Device collector assignment](#device-collector-assignment).

Symfony's built-in stateless CSRF protection requires the form token and same-origin
browser evidence. Missing or cross-origin evidence fails closed; no second session
payload is introduced. A revision derived from editable fields rejects stale saves
with HTTP 409. Hidden devices return 404; revoked device access prevents saving.

The transitional outbound adapter invokes a fixed PHP CLI worker using Symfony
Process with JSON on stdin, never a shell command assembled from user input. The
worker rechecks account, realms and visibility, locks the current device row,
validates its revision and calls the existing device-save API with fresh settings.
It retains legacy poller/remote synchronization, graph-title updates and host-save
hooks without bootstrapping legacy globals inside Symfony's HTTP process. Successful
saves retain the human-readable actor and device entry. The adapter also
generates an opaque correlation identifier for the worker. After commit or
rollback, the worker records a versioned audit event containing only actor,
action, target, authorization decision and outcome. Denied and
post-authorization failed attempts contain no submitted fields, credentials,
session data, plugin output or exception messages. See
[architecture-alignment.md](architecture-alignment.md) for current sink
limitations. Structured events append to the fixed private
log/kadupul-audit.jsonl file independently of generic Cacti log destination and
verbosity settings. A PHP CLI binary at PHP_BINDIR/php and process execution
must be available to the web runtime.

Local writes use a database transaction. External plugin and remote-collector
effects cannot universally be rolled back. Timeouts or failures report an uncertain
outcome and ask the operator to reload before retrying; writes are never retried
automatically. Existing legacy editors do not enforce the new revision protocol.
Remote collectors and arbitrary third-party plugins require separate parity testing.

The HTTP suite checks invalid/extra fields, CSRF rejection, hidden devices, revoked
realms, stale saves, polling transitions, escaped notes, persistence, graph-title refresh, host-save hooks
and audit attribution with both session handlers. Domain/application tests check
atomic validation and authorization before persistence.

## Source installation

Install the selected runtimes with `mise install`, then:

```sh
mise exec -- php "$(command -v composer)" install
mise exec -- npm ci --ignore-scripts
mise exec -- npm run build
mise exec -- php bin/console asset-map:compile
mise exec -- php bin/console about
mise exec -- php "$(command -v composer)" test
```

Composer generates `include/vendor/`; npm supplies browser packages and the
build generates legacy-compatible URLs in `include/js/`, `include/fa/` and
`include/vendor/flag-icons/`. None of these generated distributions belongs in
Git. The existing vendor location is retained so plugins and legacy includes
do not need to change together with the framework migration.

Run the separate Symfony development endpoint with:

```sh
mise exec -- php -S 127.0.0.1:8080 -t public public/index.php
```

The bootstrap defaults to `APP_ENV=prod` and `APP_DEBUG=0`. Supply configuration
through the process environment; it does not read `.env` files. Configure a
deployment-specific `APP_SECRET` before enabling features that use it. There is
no committed application secret. The repository root is still the web root, so
apply the deny rules described above; a web server that serves only Symfony
routes should expose only `public/`.

## Compiled browser assets

Symfony AssetMapper compiles the stylesheets, scripts, images and fonts that
legacy pages load. `config/packages/asset_mapper.yaml` maps `include/` and
`images/` under their repository paths, so the logical path of a file is the
path a page already emits, such as `include/themes/modern/main.css`.

```sh
mise exec -- php bin/console asset-map:compile
```

The command writes digested copies and `manifest.json` to `public/assets/`.
Because the repository root stays the web root, a compiled file is served as
`<url_path>public/assets/include/themes/modern/main-<digest>.css`. Theme
`url()` and `@import` references are rewritten to the digested copies, and an
unresolved reference fails the compile. `get_md5_include_css()` and
`get_md5_include_js()` read the manifest through `CompiledAssetManifest`,
without booting the kernel, and emit the compiled path without a query.

A path the manifest does not map keeps the previous `<path>?<md5>` URL. That
covers an installation that has not compiled, `include/themes/custom.css`
(excluded so edits apply without a compile), plugin files, and the flag-icons
stylesheet. AssetMapper's exclusions apply to every mapped directory, so
`include/vendor/` stays out as a whole rather than exposing Composer's files
under a new URL. PHP files, the `include/config*`, `include/global*` and
`include/plugins*` bootstrap names, `include/content/`, `include/fonts/` and
`include/cacti_version` are never compiled. Midwinter source `@import` URLs retain generated per-child SHA-256 queries for
this uncompiled fallback. `npm run build` refreshes them recursively after a
child stylesheet edit; commit those generated source URL changes with the edit.
AssetMapper replaces these queries with its own digested paths when compiling.
The original files under
`include/themes/` and `include/js/` remain in place for plugins.

The compile does not remove stale output or notice later source changes. Rerun
it after every upgrade or edit to a mapped file; to return to the `?md5` URLs,
delete `public/assets/`. The production image and the offline bundle compile
during their build. The kernel caches its configuration in `var/cache/`.

Stop web traffic and collectors while deploying new application code. The web
installer's CLI worker and normal `cli/upgrade_database.php` command clear and
warm the production Symfony cache before upgrade schema writes, using their running
PHP interpreter. The CLI also refreshes the cache when the database version is
already current. Special maintenance modes such as `--check-rrd-storage` keep
their existing behavior and do not refresh it. Cache refresh has a 120-second
timeout; a failure stops the upgrade before schema or version writes. Ensure
the upgrade user can write `var/cache/`, correct the reported problem and retry.

`cache:clear` swaps the cache directory, so it locks two sibling files,
`var/cache/prod.gate` and `var/cache/prod.lock`. Web requests hold a shared
lock on `prod.lock` from kernel boot until the request ends, so a request does
not load services from a directory that is being replaced. A refresh first
takes `prod.gate`, which stops new web requests from starting, and then waits
at most 30 seconds for running requests to finish; otherwise it fails before
changing the cache and can be retried. A steady stream of new requests cannot
keep a refresh waiting. While the refresh runs, new web requests wait up to 15
seconds and then receive HTTP 503 with `Retry-After: 5`. Console commands do
not take the shared lock.

The lock files are created with mode 0640 and missing parent directories with
mode 0750 or stricter: the process umask is tightened while they are created.
The directory that holds `var/cache/prod` must be owned by the application user
or root and must not be writable by other users; group write is allowed. Root
uses existing lock files that the application user owns, but does not create
missing ones in that user's directory: a root-owned lock file would be
unreadable to web requests. That root run proceeds without the lock and logs a
notice; the next web request creates the files. Run upgrades as the
application user. An
existing lock file must be a regular file, not a symlink, with no access for
other users, owned by the running user, root or the directory owner.
Otherwise web requests run without the lock and log a warning naming the
files, at most once an hour, and a refresh fails with an error naming these
requirements. Users who can write `var/cache/` can already change
the compiled PHP it holds, so keep that directory private to the application.

Run scheduled Symfony commands as the deployment or service account that owns
`var/cache/`. A root cron job can create root-owned files in `var/cache/prod`
and prevent later web requests or workers from rebuilding the cache. If this
happens, stop the affected processes, restore the deployment's intended cache
ownership, and clear and warm the cache as that account before restarting them.

For deployments that skip the installer and database upgrade command, or after
changing `asset_mapper.yaml`, run this from the application directory as the
deployment user before restoring traffic:

```sh
php bin/console cache:clear --env=prod --no-debug
```

This command clears and warms the production cache. Restart long-running
workers after deploying. On code rollback, refresh the cache again with the
restored code before restarting workers and traffic. Clearing the cache does
not reverse database changes; follow the relevant migration's recovery steps.

Web servers must serve `public/assets/` as static files and never execute
anything there. The compile skips PHP files, but a deny keeps a hand-placed
script inert. Digested names change with their content, so long cache lifetimes
are safe for this directory only. For Nginx, place this before the generic PHP
location shown in `tests/e2e/nginx.conf`:

```nginx
location ^~ /public/assets/ {
    location ~ \.php(/|$) { return 404; }
    add_header Cache-Control "public, max-age=31536000, immutable";
    try_files $uri =404;
}
```

Adjust the prefix when Kadupul is installed under a sub-path. An `add_header`
in this block replaces those inherited from the server block, so repeat any
security headers set there. For Apache, add the equivalent to the virtual host;
the directives inside `<Directory>` also work in a `public/assets/.htaccess`
where `AllowOverride` permits them:

```apache
<Directory "/var/www/html/kadupul/public/assets">
    <FilesMatch "\.(?i:php|phar|phtml)$">
        Require all denied
    </FilesMatch>
    <IfModule mod_headers.c>
        Header set Cache-Control "public, max-age=31536000, immutable"
    </IfModule>
</Directory>
```

Do not add `immutable` to `include/themes/` or `include/js/`; their URLs keep
the same name across upgrades and rely on the `?md5` query.

## Console layout and list templates

Converted pages extend `templates/base.html.twig` and fill its `title` and
`body` blocks; `stylesheets` and `javascripts` are available for page assets.
The layout links `{{ asset(theme_stylesheet(), 'legacy') }}`. The
`theme_stylesheet()` Twig function returns the signed-in user's theme
`main.css`, falling back to the system theme and then `modern`. The `legacy`
asset package, `LegacyAssetPackage`, uses `CompiledAssetVersionStrategy`, which
returns the compiled `public/assets/` copy when the manifest lists it and the
source path with an `?md5` query otherwise, as legacy pages do. Do not use
`asset()` without a package for these files: AssetMapper's default package
emits a digested `/assets/` URL even before a compile, and nothing serves it.

URLs below the installation root, from the `legacy` package and from the
`installation_path()` Twig function, start at the configured `url_path`, as
legacy pages do. The request base path is not used because it depends on the
front controller: `/public/index.php` would put every link under `/public/`.
An invalid `url_path`, or one that cannot be read, falls back to `/`.

`console_menu()` returns the console menu for accounts with console access.
`LegacyConsoleMenu` mirrors both `$menu` branches in
`include/global_arrays.php`, with each page's realm from
`$user_auth_realm_filenames`, and adds enabled console-style external links.
`ConsoleMenuTest` fails when the copies drift. The full menu applies on the
primary and on an online remote collector; when the installation configuration
refuses an offline or recovering collector, the four-entry offline menu
applies, although such a collector usually cannot identify the user and shows
no menu. Items are filtered through the session adapter's `RealmGrants`, and
only relative script paths are rendered. The menu is display only; every route
still authorizes its own request. Flash messages render from `app.flashes`.

Markup reuses the legacy IDs and classes (`cactiPageHead`, `cactiContent`,
`navigation`, `cactiConsoleNavigationArea`, `menuitem`, `menu_parent`,
`cactiTable`, `tableHeader`, `sortable`, `filterTable`, `navBarNavigation`) so
installed themes and `custom.css` apply without changes. It avoids `#main`,
`#nav` and `.breadCrumbBar`, which themes hide until `main.js` reveals them.
The layout does not render the console and graph tabs or the breadcrumb bar.
Twig pages do not load `main.js` or `layout.js`, so collapsible menu sections,
AJAX sorting and paging, select-all checkboxes and row highlighting are absent.
Symfony requests do not run the legacy bootstrap, so plugin menu entries added
through the `config_arrays` hook come from `bin/legacy-console-menu.php`, an
isolated worker with the same authenticated session handoff as the console home
worker. It returns the resulting `$menu` as data with each script's realm;
`LegacyConsoleMenu` keeps entries that are not built in, have a positive realm
the user holds, and point at a relative script (`isAppPath()` or
`isPluginPath()`).

Only an enabled non-internal `config_arrays` hook starts the worker, and its
validated answer is kept in the `cache.plugin_console_menu` pool for five
minutes. One query fingerprints the enabled hooks, `plugin_config`,
`plugin_realms` and the user's direct and group realms; the key adds the user
ID, that fingerprint, the request and preferred locales, the catalogue locale
that `Accept-Language` selects (not the raw header, so a client cannot create
an entry per spelling) and the collector connection state, so entries are never shared between users and
a plugin, realm or locale change misses the cache. The menu worker receives
only the session cookie and no query string, referrer, origin or AJAX header,
so a hook cannot vary the cached entries on client-chosen input. Edits to plugin code on disk show within the lifetime, or after
`bin/console cache:pool:clear cache.plugin_console_menu`. The worker has a
3-second budget. A timeout, failure or invalid answer logs a warning and leaves
the built-in menu, and the failure is cached under the same key for 60 seconds
so a broken plugin does not cost the full budget on every page.

Cache hits are shape-validated too. An unusable session-cookie name refuses
worker startup; an invalid cached value leaves the built-in menu and logs a
warning. Clearing the pool retries a corrupt cached entry immediately.

Three differences from `draw_menu()` are deliberate. Plugin items whose script
has no realm, or realm -1, are hidden; legacy showed them inside a section
that already had a visible item. Labels are escaped as text, so HTML a plugin
puts in a label shows literally. A POST re-render cannot hand its session to a
worker, so it shows the cached entries when a GET has filled the cache and the
built-in menu otherwise.

To render a page without the layout, override `page` with `{{ block('body') }}`.

### Request profiling

Profiling exists to compare a migrated route with its legacy page; it is off in
production and should be enabled only for a measurement.

- Symfony side: in `APP_ENV=dev` or `test` every response carries a
  `Server-Timing` header (`app`, `mem`, and `db` when the kernel runs with
  debug, since Doctrine counts queries only then). The production container
  does not define the listener.
- Legacy side: set `KADUPUL_PROFILE=1` in the web server's PHP environment.
  Any other value, or the variable being absent, disables it.
- A request that sends `X-Kadupul-Profile-Id` (1 to 64 letters, digits or
  hyphens) appends one JSON line per hop, `{id, path, ms, queries, peak_bytes}`,
  to `var/profile/requests.jsonl`, or to the path in `KADUPUL_PROFILE_LOG`.
  `queries` is `null` when no counter was available or its data could not be
  counted. A redirect logs each hop
  under the same id because clients resend the header.
- The log is never rotated or pruned. Enable profiling for the measurement,
  then unset it and delete the log.
- The log records request paths. Keep `var/` unserved: Apache uses the shipped
  `var/.htaccess`, and Nginx installs must keep the `var` deny location from
  `tests/e2e/nginx.conf`.

`tests/tools/profile_routes.py` drives both passes; `.github/workflows/route-profile.yml`
shows the environment for each.

`templates/_list.html.twig` holds macros for list pages: `rows_per_page`,
`sort_header`, `selection_cell` and `pagination`. Each takes the caller's
translation domain, and every visible string is a message key in that domain.
Embed `templates/_list_filter.html.twig` for the GET filter form. The palette
and VDEF lists use them; `ListTemplateRenderingTest` compares their output with
fixtures captured before the change, ignoring class attributes.

## Transitional dependencies

`tools/dependencies/legacy-files.json` pins the exact source revision, archive SHA-256 and individual SHA-256
of the remaining legacy compatibility files. Composer's post-install/update
step retrieves only those files from a pinned Kadupul source archive and checks
every selected file before writing. Existing matching files need no download.
A file listed under `patches` is checked against its archived source digest,
receives its recorded replacements, and is then checked against its installed digest.
PHPMailer and some old translation/SNMP/diff helpers contain local
behavior or security fixes; this preserves those fixes without tracking their
entire distributions. These snapshots are **not** independently updated or
audited by Composer or Dependabot. Replace them feature by feature below.

The npm build preserves the checked-in DOMPurify, D3 and jQuery UI patch recipes
and upstream checksums in `tools/dependencies/assets.json`. Font Awesome retains
the existing `fa-circle-thin` alias. The small unminified tablesorter pager stays
as pinned source because the npm distribution omits it. Other small legacy
browser libraries remain until their owning screens migrate.

Symfony's migrated Twig templates request only local browser assets: the base
layout's theme stylesheet and a few page scripts served by the installation. The test
suite rejects static remote script, stylesheet, image, media and frame URLs in
those templates. When a migrated page first needs a browser dependency, pin its
exact version in `package.json` and `package-lock.json`, build it to a local path,
and add that output to `tools/verify-offline.php` before referencing it.

## Offline installation

Build on a connected machine with the required PHP extensions and selected
runtimes. New source files must be staged so the release source inventory includes
them; ignored configuration, secrets, caches and dependencies are never copied.

```sh
mise exec -- python tools/build-offline.py
```

The builder installs locked production PHP dependencies into a clean staging
directory, builds npm assets, verifies the Symfony container, compiles
`public/assets/`, and writes
`dist/kadupul-offline.tar.gz` and its SHA-256 checksum. It includes dependency
licenses, lockfiles and a source hash manifest, but no `node_modules`, development
PHP test runner, database configuration or compiled cache.

Transfer the archive and checksum to the disconnected host, verify the checksum,
and extract it. Neither Composer nor Node nor internet access is needed on that
host. PHP and its extensions, MySQL/MariaDB, RRDtool and net-snmp are still host
prerequisites; the archive does not bundle operating-system packages. Configure
the legacy installer and writable state directories as for a normal installation.

`tools/verify-offline.php`, run from the extracted directory, verifies framework
boot, PHP autoloading, compatibility file hashes and browser assets. CI runs it
in a container with `--network none`; this is not a substitute for the full
database-backed installation/polling harness. The release workflow builds and
attaches the offline archive in addition to the existing release outputs.

## Legacy function library

`lib/functions.php` is being replaced by delegates that call classes under `src/`, one function at a time,
with recorded behavior as the gate. The approach, decisions and current state are in
[Decomposing lib/functions.php](migration/functions-decomposition.md). Settings storage is the first slice
moved: the statements of the settings functions run through Platform ports and DBAL adapters.

## Replacement sequence

| Existing dependency | Destination | Migration condition |
| --- | --- | --- |
| CSRF Magic | Symfony Security CSRF and Forms | Done on `main`; see [CSRF with Symfony](migrations/csrf-symfony.md) |
| `cacti_log()` for Symfony code | PSR-3 `logger` service writing cacti.log and syslog | Symfony services log through `LoggerInterface`; legacy callers keep `cacti_log()`. See [Logging from Symfony services](migrations/logging-symfony.md) |
| PHPMailer | Symfony Mailer and Mime | SMTP, sendmail, attachments and failure behavior reproduced |
| gettext helpers | Symfony Translation | Existing catalogs, plural forms and locale fallback verified (module domains use YAML files; legacy helpers remain) |
| HTML Purifier | Evaluate Symfony HTML Sanitizer | Existing accepted markup and security fixtures reproduced |
| jQuery UI and tablesorter | Twig, Symfony UX, server-side filtering | Migrate each screen and its keyboard/accessibility behavior |
| phpseclib | Retain maintained Composer package | SSH and existing key compatibility remain necessary |
| DOMPurify | Retain while client-side HTML needs sanitizing | Server-side sanitization does not protect later DOM mutations |
| SNMP and RRDtool | Retain behind application services | Symfony does not replace collection or RRD storage |

Dependabot targets main for root/test Composer, root/E2E npm, Actions and Docker
dependencies. Local patch checks intentionally fail if an update needs a reviewed
patch or checksum refresh. No automated merge is enabled.

## Baseline

The pre-migration source is `c035db65f` on main. The original upstream goldens
remain untouched; `tests/Golden/symfony-baseline/php-8.2/` captures this main
revision's 34 scenarios, including login, device create/delete, SNMP, graph
creation, poller acknowledgements, plugin hooks and fault paths.

A second pre-change run matched 33 scenarios. `poller/device-unreachable`
differed only in its unnormalized `Total[...]` elapsed time (`0.0211` versus
`0.0203` seconds). Both runs returned zero and recorded five RRD acknowledgements.
This is recorded as baseline nondeterminism, not a migration regression or an
approved golden rewrite.

The existing coverage suite aborts at `tests/handoff/AggregateDataHandoffTest.php`
because `lib/type_secure.php` is missing, on both the local runtime and the Linux
container. Focused CSV tests passed (4 tests); header tests also passed. These
pre-existing failures must not be represented as a passing full test suite.

The dependency-installed candidate also completed all 34 scenarios. Comparing
scenario payloads directly against the pre-change capture gave 33 exact matches;
the only difference was the same elapsed-time field (`0.0494` seconds). This
comparison is not a claim of identical build provenance: the Docker dependency
build inputs intentionally changed.

The security inventories exclude generated Symfony cache (`var/`), Font Awesome
(`include/fa/`) and npm packages. The four new reviewed inventory entries are CLI-only build/verification
operations: a fixed bootstrap under the current release directory, a pinned HTTPS
archive download, its temporary file, and checksum-verified writes to allowlisted
legacy dependency paths. No HTTP request data controls these operations.

Foundation validation before the Inventory slice: Symfony kernel/console/Twig/identity tests passed (5 tests, 29
assertions), asset patch tests pass (19 tests), RSA compatibility passes, mailer
compatibility passes (16 tests), HTML Purifier/runtime-floor checks pass (2 tests),
and CSV paths pass (4 tests). Offline verification succeeded on PHP 8.2 with
Docker networking disabled. The standalone `CsrfHardeningTest` retains one
pre-existing source-text assertion failure: it expects a literal `'delete'` in
unchanged `include/global.php`; its other three checks pass.

The production Docker image builds successfully. An initial attempt exhausted
the local Docker build filesystem; a subsequent complete build passed. The
application harness image and disconnected archive verification also completed.

The shared-authentication HTTP suite passes with both file and database sessions,
including direct and enabled-group grants, revocation, disabled/locked/deleted
accounts, mandatory password changes and legacy logout. These checks do not
claim coverage of every external authentication provider or plugin.

The Inventory slice adds architecture boundary tests and application/domain tests.
The configuration include added by this slice is allowlisted in the security
inventories: its path comes exclusively from Symfony's project directory, and
the loaded file is trusted installation configuration, not a request-selected
script or legacy application bootstrap.

Inventory validation: module/kernel/architecture tests pass (16 tests). The HTTP
suite verifies shared sessions, all four legacy visibility modes, deny exceptions,
enabled/disabled group grants, paging, escaped Twig output and malformed inputs.
The dependency-complete archive boots the Inventory route without network access.

Device-edit validation: module/kernel/architecture tests pass on PHP 8.3.33
(25 tests, 1,750 assertions). Both real HTTP session configurations pass, including
the graph-title, plugin-hook and audit checks. Container/Twig lint, staged-content
checks and both security inventories pass. The production image builds and the
extracted offline archive verifies with Docker networking disabled. These focused
checks do not resolve the pre-existing full-suite failures described above.

Polling-state validation: 27 module/kernel/architecture tests pass on PHP 8.3.33
(1,813 assertions). File- and database-session HTTP suites pass for explicit
choices, rejected missing/invalid states, concurrent changes, enable/disable
persistence, status reset, list filters and retained notes. Container/Twig lint,
security inventories and staged-content checks pass; the rebuilt offline archive
verifies with Docker networking disabled.

Location/external-ID validation: 36 module/kernel/architecture tests pass on
PHP 8.3.33 (2,014 assertions). Both HTTP session configurations pass metadata
persistence, Unicode limits, explicit clearing, escaping, stale revisions and
graph-title substitution checks. Container/Twig lint, security inventories and
staged-content checks pass. The rebuilt offline archive verifies with Docker
networking disabled.

Current-page CSV validation: 49 module/kernel/architecture tests pass on PHP
8.3.33 (2,077 assertions). File- and database-session HTTP suites verify matching
list/export visibility and page boundaries, state filters, revoked access,
malformed filters, empty pages, HEAD responses and multiline Unicode/formula-like
cells. Container/Twig lint, security inventories, focused Semgrep and staged-content
checks pass. The rebuilt offline archive verifies with networking disabled.

Shared-session hardening and coverage validation: unknown cookie IDs are rejected
without adopting or creating the supplied ID, and query parameters cannot resume
an authenticated session. Both session-handler HTTP suites pass. The local merged
PHP report measures 459/521 statements (88.1%); the offline builder measures 94.1%
line coverage, and all 40 JavaScript build/maintenance tests pass. Nine malformed
coverage-evidence cases fail closed. These local totals are not a substitute for
Sonar's independently calculated new-code quality gate.

## Inventory translation slices

Symfony Translation now owns UI messages for the site list and name/notes editor, plus the device list,
details and editor.
The initial catalogs are English and French in `config/translations/inventory.*.yaml`.
They cover Twig text, accessible labels, form labels/help, and editor validation and
failure messages. Device status labels and polling choices are translated only in
HTML; stored names, notes, locations and site names remain user data. Polling choice
values stay `enabled`/`disabled`. Dynamic site names remain escaped after parameter substitution.
The HTML language attribute follows the request locale. JSON and CSV representations retain their existing language/data contracts,
including status values and CSV headers.

Platform's `LocaleSubscriber` runs after routing and before Symfony's locale
listener. IdentityAccess exposes a read-only `LocalePreference` contract backed by
the existing native session and `settings_user.user_language`. No locale global,
gettext bootstrap, session write, or PHP process-wide `setlocale()` is introduced.
Domain/application errors stay as they are; the HTTP adapter translates them for
presentation. Those error strings currently serve as catalog IDs.

### One locale resolver

Legacy pages and Symfony routes select the locale with the same application
service, `Kadupul\Platform\Application\Locale\LocaleResolver`. It is pure: it
takes a `LocaleInput` value object and returns a `LocaleResolution`, and reads no
global, session or request. `include/global_languages.php` builds the input from
the legacy settings, `$i18n_force_language`, the `language` request parameter,
`sess_user_language`, the saved `user_language` and `HTTP_ACCEPT_LANGUAGE`, then
applies the result to the request, session and globals as before. The legacy
bootstrap includes that file before the Composer autoloader, so it requires the
resolver's four files directly; they use no other class, and `require_once` and
the autoloader resolve the same real path. The locale table moved into
`KnownLocales::ALL`, which `get_list_of_locales()` returns unchanged.

Precedence, for both paths:

1. `i18n_language_support=0` forces English.
2. The installation's `$i18n_force_language`, else the legacy `language`
   request parameter.
3. `sess_user_language`, when it is a known locale exactly.
4. The saved `user_language`.
5. Accept-Language, unless `i18n_auto_detection` disables detection.
6. `i18n_default_language`, then the settings default, then `en-US`.

Every value except Accept-Language is repaired as legacy `repair_locale()`
always did: `_` becomes `-`, and a value that is not one of the 50 known locales
takes the first listed locale with the same first two characters (`de-AT` →
`de-DE`, `pt-AO` → `pt-PT`, `zh-Hant-TW` → `zh-CN`). A value that names a known
locale ends the search even when that locale ships no catalog, and the page is
then English: a saved `zh-HK` or `en-GB` shows English, not the browser's
language. Strict mode (`i18n_language_support=2`) also shows English unless
every row of `plugin_config` has a catalog for the locale under
`plugins/<directory>/locales/LC_MESSAGES/`.

Symfony routes map the result to their catalog names: English regions to `en`,
French regions to `fr` (the YAML file names), and other shipped locales to their
gettext identity with an underscore (`de_DE`, `pt_BR`). They still differ from
legacy pages in three deliberate ways:

- They never read the `language` query parameter, and they write no session,
  user setting or process locale. A legacy `?language=` link still changes the
  session language, which Symfony routes then use.
- `LocalePreference` supplies the session language, or the saved one when the
  session has none, only for an authenticated account that is not changing its
  password; the resolver repairs either value like a saved language. A session
  language that is not a known locale therefore hides a valid saved language
  on Symfony routes, where legacy pages would fall through to it. Legacy writes
  only known locales or `''` to the session, so this needs a stale session.
- Anonymous requests without cookies are English without opening installation
  or session storage, and the probe, installer, session, login handoff and
  JSON/CSV routes set no locale, as before. JSON and CSV keep their data
  contracts. Every other route, including new ones, uses the resolver; there is
  no route allowlist. Strict mode counts a plugin whose directory is not a plain
  name as lacking a catalog.

Before this step Symfony routes ran their own copy of the rules over the
shipped catalog list. Using the shared resolver changes these Symfony results to
the legacy ones: a saved or forced `zh-HK` now shows English instead of
the next source; `pt-AO` shows `pt_PT` instead of the next source;
`zh-Hant-TW` in Accept-Language shows `zh_CN` instead of English; and strict mode
now applies.

#### Decisions recorded for step 1

- **`?language=` (decision 1).** Kept exactly. A requested or forced language
  that names a known locale clears `sess_current_date1`/`sess_current_date2`,
  calls `set_user_setting('language', …)` and, through the normal session write,
  sets `sess_user_language`. Nothing reads a user setting named `language`; the
  profile reads and writes `user_language`. So the parameter lasts only for the
  session, and the write that nothing reads stays until it is decided
  separately.
- **Accept-Language (decision 2), the one intentional behaviour change.** Legacy
  pages used only the header's first comma-separated entry, untrimmed and with
  its parameters, through `repair_locale()`. Both paths now read the header as an
  RFC 9110 weighted list: ranges are ordered by `q` and then by position, `q=0`,
  invalid weights and empty members are ignored, and tags are compared without
  regard to case. The first range that names a locale with a shipped catalog, or
  any English locale, wins; otherwise the default language applies. When the
  first entry names a shipped locale the result is unchanged. Legacy pages now
  differ when it does not:

  | Accept-Language | Before (first entry) | Now (weighted) |
  | --- | --- | --- |
  | `xx-YY,de-DE;q=0.8` | default language | `de-DE` |
  | `fi-FI,de;q=0.5` | English (fi-FI has no catalog) | `de-DE` |
  | `de;q=0.5,fr` | `de-DE` | `fr-FR` |
  | `pt-BR;q=0.9` | `pt-PT` (first two characters of `pt-BR;q=0.9`) | `pt-BR` |
  | empty header | `en-US` | default language |

  Symfony routes already weighted the header; only the shared repair rule
  changes them (the `zh-Hant-TW` row above).
- **Strict mode with plugins, en/fr collapse, `zh-HK` and `pt-AO`.** Legacy
  behaviour is kept on legacy pages, and Symfony routes now follow it, as listed
  above.

`tests/Symfony/LegacyLocaleResolutionTest.php` runs the real
`include/global_languages.php` in a child process for each source and records
the locale, country, session, request parameter, user-setting writes, text
domains and a translated string. It also sends the same settings, forced
language, preference, Accept-Language and plugins through `LocaleSubscriber`
and requires the language the legacy page shows.
`tests/e2e/locale_http_mariadb.py` repeats the comparison over nginx and PHP-FPM
with the Compose MariaDB: a legacy page and a Symfony route share one login,
session and Accept-Language, and must render the same German or French text.

### Module translation catalogs

Module domains under `config/translations` have a complete YAML file for each of
40 locales. Nine more shipped locales (`ar_EG`, `ar_MA`, `en_GB`, `es_MX`,
`fr_CA`, `fr_MA`, `mg_MG`, `rw_RW`, `so_SO`) have partial files that hold only
the messages differing from their fallback (`fr` for the two French regions, `en`
otherwise). The text comes from the legacy `.po` catalogs as the former runtime
fallback produced it, written into the YAML files once; Symfony no longer reads
the `.po` files. [Translations](translations.md) describes the lookup order.
Arabic and Hebrew pages do not yet set `dir="rtl"`.

The existing gettext catalogs, legacy `__()` helpers, plugin gettext domains and
legacy pages are unchanged. Translating the remaining keys, right-to-left page
direction, locale-aware dates/numbers and migration of the preference editor
are follow-up slices. Module YAML catalogs reside under `config/` and are included
in offline bundles together with the locked translation component. LTS is
unchanged.

## Translation audit of migrated code

An audit of `src/`, `templates/` and `config/` found no untranslated visible text in
the migrated Twig templates, form types or HTTP adapters, and one catalog gap:
`inventory.en.yaml` lacked "Invalid location search.", which the French catalog and
the device list adapter already used. Legacy pages and plugins keep gettext
(`include/global_languages.php`); that is out of scope here.

| Module | Gettext calls in `src/` | Literal template text | Literal PHP text (Presentation/Infrastructure) | en/fr gaps | Catalog keys not referenced |
| --- | --- | --- | --- | --- | --- |
| IdentityAccess | 7 (sign-in and password rule messages in the `Native*` classes) | 0 | 0 | 0 | 0 |
| Platform | 0 (one comment mentions `__()`) | 0 | 0 | 0 | 0 |
| Inventory | 0 | 0 | 0 | 1 (en) | 10 |
| DataInput | 0 | 0 | 0 | 0 | 8 |
| Graphing (data source profile, gprint, palette) | 0 | 0 | 0 | 0 | 9 |
| Administration, Navigation, GraphDefinition, Automation | 0 | 0 | 0 | 0 | 1 |

Method: Twig text nodes and title, alt, placeholder, aria-label and button value
attributes outside `trans` blocks (the product name is a brand); JavaScript strings in
templates; form `label`, `help`, `placeholder` and `choices` literals, domain and
application exception messages, and constant arrays checked against the catalogs;
`bin/console translation:extract fr --dump-messages` for message IDs without a catalog;
and en/fr key sets per domain. Unreferenced keys are a substring search of `templates/` and
`src/` and are reported, not removed, because some IDs are built at run time.

Remaining gaps, not changed here: the `console` domain (home page, permission denied
page) has no catalog under `config/translations` and depends on the gettext catalogs
being loaded by Symfony; JSON list errors and console output keep their data contracts.

`tests/Symfony/TranslationCatalogTest.php` keeps this state: every domain has identical
en and fr keys, French placeholders are a subset of the ID's placeholders, `src/`
gains no gettext calls, and no template emits literal visible text.


## First Symfony Mailer path

On main, `php bin/console kadupul:mail:test` sends one plain-text test message to
`settings_test_email`, using the installation database and existing mail settings.
Run it as an installation operator with access to `include/config.php`; it sends
real mail when invoked. Success means the SMTP server accepted the message, not
that the recipient received it. Failures return exit code 1 and deliberately omit
raw database/SMTP errors, credentials and recipients, including in verbose mode.
Check server logs before retrying: a lost acknowledgement can leave the send outcome
unknown. The command never automatically resends a message.

Symfony Console and the container compose Alerting's `SendTestMail` application
use case with its `TestMailDelivery` outbound port and a Symfony Mailer adapter.
The application layer has no globals, database calls or Symfony dependencies.
Settings and network access are lazy, so console discovery and health checks do
not require an installed database or SMTP server. No legacy bootstrap is loaded.

This first path requires `settings_how=2` (SMTP), one hostname or IP in
`settings_smtp_host`, port 1–65535, timeout 1–300 seconds, and single bare email
addresses in `settings_from_email` and `settings_test_email`. Sender display name
comes from `settings_from_name`. Missing host/port/timeout settings default to
localhost/25/10; explicitly invalid values fail. Semicolon-separated failover
hosts, PHP mail and sendmail are not supported by this command.

`settings_smtp_secure=none` disables TLS, `tls` requires STARTTLS, and `ssl` uses
implicit TLS; normal certificate/hostname verification remains enabled. ESMTP is
required: HELO fallback is blocked because it can bypass the component's required-TLS
check. A configured SMTP username requires advertised authentication; credentials
are supplied through transport setters, never a DSN. The local tests use loopback
SMTP servers, including authenticated STARTTLS and implicit-TLS delivery with a
temporary test CA, untrusted/wrong-host certificate rejection before authentication,
lost acknowledgements and TLS downgrade refusal. Machine trust is unchanged; these
tests do not establish delivery through a production SMTP server.

Existing web test-mail, report attachments and daemon notifications still use the
legacy mailer. Migrating those callers and removing PHPMailer are follow-up slices.
Composer locks the new component, and offline archives include its production
dependencies. No vendor directories are tracked. LTS is unchanged.


## Administrator notification migration

On main, existing `admin_email()` callers now enter a Symfony-composed Alerting
`NotifyAdministrator` use case through `include/admin_notifications.php`.
Alerting owns the enabled/configured policy and the delivery decision. IdentityAccess
owns account contact lookup and exposes it through `UserContacts`; an Alerting
adapter maps that contract to its recipient model. Domain and application code
contain no globals, legacy functions, database calls or Symfony dependencies.

Legacy infrastructure adapters deliberately reuse `read_config_option()` and the
active collector database connection. This preserves installation defaults,
preferences and remote-collector context without loading a second installation
configuration/database connection. Disabled or unset administrators are checked
before account lookup; unknown accounts and empty addresses retain their warnings.
The bridge catches notification failures so collection continues and logs a generic
uncertain-outcome warning without raw exception messages. SMTP acceptance is logged
without recipient addresses, subjects or credentials.

A single ordinary SMTP host, explicit sender name and bare sender/recipient
addresses now use the same Symfony SMTP sender as `kadupul:mail:test`. Administrative
HTML messages retain a plain-text alternative. Required STARTTLS, implicit TLS,
certificate verification and sanitized errors are shared with the tested mail path.
The existing callers still supply their translated subject/body and control their
own notification frequency; this change introduces no schedule, queue or retries.

Compatibility is chosen before any send attempt. PHP mail, sendmail, host lists or
embedded host protocols/ports, complex address formats, implicit sender-name lookup,
legacy template substitutions and other unsupported SMTP settings retain the
legacy delivery path. The literal SMTP username `0` also retains that path because
Symfony treats it as empty during authentication. Once Symfony SMTP is attempted,
errors or lost acknowledgements never trigger a second send through PHPMailer.

Reports and attachments still use their existing mailer. Legacy functions remain
inside the compatibility adapters until their callers/configurations are migrated;
this is not removal of PHPMailer or all global state. New source is included in
offline bundles. LTS is unchanged.

## Opt-in row-count cache scheduler

IdentityAccess now owns invalidated permission-count cache cleanup through
`CleanInvalidatedRowCache` and its `InvalidatedRowCache` port. Domain and
application code have no Symfony, PDO or global dependencies. Symfony Scheduler
and Messenger are infrastructure adapters; the installation adapter reads the
primary collector database. This does not schedule polling, reports, RRD work,
log rotation or authentication-token expiry.

The default remains legacy `poller_maintenance.php`. To transfer only this cleanup:

1. Deploy Composer dependencies, run the database upgrade and clear the production
   Symfony container. Fresh schemas and the 1.2.31 upgrade create
   `user_auth_row_cache.class_time (class, time)`. Installations already stamped
   1.2.31 must add this index once before enabling the worker; check `SHOW INDEX
   FROM user_auth_row_cache` first. The worker refuses cleanup if it is absent.
   The additive index is safe to retain when rolling back.
2. Create a writable `var/scheduler` directory for the worker account. Preserve
   that directory across deployments (for example with a local shared-directory
   symlink). It contains schedule checkpoints and locks, not disposable cache.
3. Set `KADUPUL_ROW_CACHE_SCHEDULER=1` in both the primary poller/maintenance
   environment and the supervised worker environment. Only literal `1` enables
   it. Remote collectors always retain legacy cleanup and cannot run this worker.
4. Check the schedule with `php bin/console debug:scheduler row_cache`, then run
   `php bin/console messenger:consume scheduler_row_cache --time-limit=3600 --memory-limit=128M --failure-limit=1` under systemd or another process supervisor configured
   to restart the worker even after a successful time-limit exit. Keep the existing
   poller cron entry; it still owns all other work.

Use one designated host and the same installation/state directory and OS account
for all instances. The filesystem lock excludes concurrent workers sharing that
local directory; it is not a distributed lock across separate hosts or volumes.
The disabled schedule is empty and does not open installation configuration.

The period is five minutes. Persisted checkpoints and
`processOnlyLastMissedRun(true)` avoid replaying every missed interval. Symfony
7.4 may defer a restarted schedule to the next tick, so do not rely on an
immediate catch-up run. Each run deletes at most 1,000 rows per invalidated class;
remaining rows are processed on subsequent runs. It preserves rows at/after the
cutoff, rechecks timestamps before deletion to protect concurrent refreshes, and
is safe to repeat. Failures remain visible to Messenger. `--failure-limit=1` makes the worker exit
on a failed message; its supervisor must restart it so a dropped database
connection is replaced. A later tick retries against current database state. It does not promise exactly-once work.

Monitor supervisor restarts, Messenger failures, and backlog size. If the worker
stops, stale cache rows may accumulate, but the existing read path rejects
invalidated rows and recomputes counts. To roll back, disable automatic worker restarts in the supervisor, stop every
worker sharing this installation and wait for any in-flight cleanup to finish.
Remove the switch from both the worker and primary maintenance environments,
then restore/restart primary maintenance. Do not resume legacy cleanup while a
worker can still run with its original environment. Legacy cleanup resumes on its next maintenance run. LTS is unchanged.

See the [Symfony 7.4 Scheduler documentation](https://symfony.com/doc/7.4/scheduler.html)
for worker supervision, stateful schedules and locking.

### Inspect and run row-cache cleanup

`php bin/console kadupul:maintenance:row-cache` reports the stale row backlog
without deleting anything or creating worker state. Add `--json` for structured
output containing the mode, configured scheduler switch, deleted count, total
remaining rows and per-class cutoff/count. Cutoffs are Unix timestamps. The
switch reports configuration, not proof that a worker is healthy. Counts are
live observations and may change while cache writers are active.

To perform one bounded cleanup manually, stop the scheduled worker and use
`php bin/console kadupul:maintenance:row-cache --execute --json`. It shares the
worker's lock, rejects overlapping ownership before database access, and returns
a nonzero exit status on contention or failure. It works with scheduling disabled
on a primary installation with the required index. It does not coordinate with
the legacy maintenance process; cleanup remains idempotent and rechecks cutoffs.

On failure some classes may already have committed deletions. The command reports
this without exposing database exception details; inspect again before retrying.
A successful command reports remaining rows rather than claiming all cleanup is
finished. Restart the scheduled worker afterward if that is the chosen owner.

## Boost queue workers

By default Boost forks its own child processes on every run. Setting Boost
Processing Mode to Message queue workers (`boost_processing_mode=queue`) makes
the master Boost process dispatch one partition per message to the `boost`
Messenger transport instead. Each message carries the run, the partition, the
archive tables the run claimed and the partition's measured rows and data
sources. It runs `bin/legacy-boost-partition.php`, which starts the same
`poller_boost.php --child=N --run=X` process as forked mode, with that archive
set and workload. Workers never delete archive rows; the master drops the
claimed archives once every partition has reported success
([ADR 0013](adr/0013-boost-run-owned-archives.md)).
Queue mode applies to the main collector (`poller_id` 1) only. Remote collectors
keep forked children whatever the setting says.

The transport uses the table `kadupul_messenger_messages`, created by the 1.2.38
upgrade. The transport does not create it (`auto_setup=false`), so run the
upgrade before enabling queue mode. Retries are off (`max_retries: 0`) and there
is no failure transport, so Messenger never replays a failed partition. The next
Boost cycle retries it.

To enable queue mode:

1. Install `service/kadupul-boost-worker.service`, adjust the user, group and
   paths, and start it. It runs `php bin/console messenger:consume boost
   --time-limit=3600 --memory-limit=256M`, and the supervisor must restart it
   after every exit.
2. Set Boost Processing Mode to Message queue workers on the Performance tab of
   Settings.

Start the worker before changing the setting. With queue mode on and no worker
consuming, a Boost run logs `ERROR: no Boost queue worker reported; run
"bin/console messenger:consume boost"`, fails, and keeps its archives for the
next cycle.

### Scaling and timeouts

The number of running workers bounds how many partitions run at once, and
`boost_parallel` sets how many partitions a run is split into. With fewer
workers than partitions, the remainder wait in the queue. Run one worker per
partition (several instances of the unit) if the partitions should run together.

The master waits up to three times `boost_rrd_update_max_runtime` seconds for
every partition to report. If some have not, it logs `ERROR: Boost queue run
timed out: N of M partitions reported; check "bin/console messenger:consume
boost" worker capacity and logs.`, fails the run, and retains the archives. The
next cycle processes them again. A timeout does not stop a partition that is
already running.

The `--time-limit=3600` does not interrupt a partition. Symfony's
`StopWorkerOnTimeLimitListener` checks the limit on `WorkerRunningEvent`, which
the worker dispatches after it has handled a message, so the consumer finishes
its current message and then exits. The supervisor starts it again.

### Redelivery and other transports

The default DSN is
`doctrine://local?queue_name=boost&table_name=kadupul_messenger_messages&auto_setup=false&redeliver_timeout=15600`.
The Doctrine transport hands a message to another worker once it has been in
handling for longer than `redeliver_timeout` seconds (the Symfony default is
3600), which would start a second copy of a partition that is still running.
A partition can run for up to `kadupul.boost.partition_timeout`, which is 15000
seconds, so the default DSN uses 15600. If you set `KADUPUL_BOOST_TRANSPORT_DSN`
to a different Doctrine DSN, set `redeliver_timeout` above 15000 yourself.

Redis and AMQP need their Symfony transport packages, which Kadupul does not
ship. Neither is installed or tested here, so this document does not state their
redelivery settings. If you install one, read its documentation and confirm that
an unacknowledged message is not redelivered before 15000 seconds have passed.
An `in-memory://` DSN is only for tests: the worker is a separate process and
cannot see messages held in the master's memory.

### Verify before enabling

Start one worker, set queue mode, and let one Boost cycle finish. Then check
three things:

1. The Boost log has no `ERROR: no Boost queue worker reported`, `ERROR: Boost
   queue run timed out` or `ERROR: Boost could not queue its partitions` line
   for that cycle.
2. The `boost_poller_status` setting starts with `complete - end time:` followed
   by the finish time. The status page does not show this text, so read it with
   `SELECT value FROM settings WHERE name = 'boost_poller_status'`. A plain
   `complete` with no end time means Boost was not due and nothing ran. Run
   `php poller_boost.php --force` from the installation directory, or wait for
   the next interval, then check again.
3. Console > System Utilities > View Boost Status shows Idle in the Boost
   On-demand Updating row.

A failed run stores a value starting with `failed` in the setting and shows
Other on the status page. It is `failed - end time:` followed by the time when
partitions or dispatch failed, and `failed - preparation` when preparation
failed. The archives stay in place for the next cycle.
To roll back, set Boost Processing Mode to Forked processes, then stop the
worker.

### Boost scheduler

By default poller.php launches the Boost master at the end of each polling
cycle. With `KADUPUL_BOOST_SCHEDULER=1` the `scheduler_boost` consumer starts it
instead, through `bin/legacy-boost-master.php`, and poller.php stops launching
it. Only literal `1` enables it. The variable must reach both processes, or
each starts its own master:

- The poller. In its cron file, add the line `KADUPUL_BOOST_SCHEDULER=1` above
  the poller entry, which passes it to every command below it, or put it in
  front of the command, as in
  `*/5 * * * * apache KADUPUL_BOOST_SCHEDULER=1 php /var/www/html/cacti/poller.php > /dev/null 2>&1`.
  With cactid.service, add it to /etc/sysconfig/cactid, which the unit reads
  through `EnvironmentFile=`.
- The consumer. Add `Environment=KADUPUL_BOOST_SCHEDULER=1` to the `[Service]`
  section of its systemd unit.

Kadupul does not load `.env` files. config/bootstrap.php reads only the process
environment and poller.php checks `getenv()`, so the variable set only in a
Symfony `.env.local` file reaches neither the poller nor the consumer.

Run `php bin/console messenger:consume scheduler_boost --time-limit=3600 --memory-limit=128M --failure-limit=1`
under systemd or another process supervisor configured to restart the worker
even after a successful time-limit exit. `--failure-limit=1` makes the worker exit
on a failed message; its supervisor must restart it so a dropped database
connection is replaced. See `service/README.md` for the image cache purge and
for running `bin/console kadupul:boost:run` by hand.

## Site creation through Symfony

`/app.php/inventory/sites/new` now renders a Symfony Form in Twig and dispatches
Inventory's `CreateSite` use case. The Sites list links to it. Creation accepts
name, address lines, city/state/postal code/country, timezone, latitude/longitude,
map zoom, alternate name and notes. Domain validation enforces Unicode/database
bounds, known timezones, coordinate ranges and precision, and zoom 0–23. It uses
the same name/notes rules as the migrated editor. Duplicate names remain allowed,
as in the legacy schema; this is not an idempotency guarantee for repeated POSTs.

Console and realm 3 authorization apply to both form access and submission, and
are rechecked by the persistence adapter inside its transaction. Stateless CSRF,
extra-field rejection and fixed-route navigation protect the form boundary.
The site and both legacy invalidation markers (`time_last_change_site` and
`time_last_change_site_device`) commit together. A marker failure rolls back the
site. The adapter does not bootstrap a legacy page or invoke plugin/poller work.

Successful creation redirects with HTTP 303 to the existing Twig site editor.
Validation failures return 422, revoked access 401/403 and uncertain write results
502 with a message to inspect the list before retrying. Responses are private and
not stored. Labels and errors use the English/French Inventory catalogs. Existing
site address/map editing, duplication and deletion stayed in `sites.php` until the
batch below; LTS is unchanged.


## Completed Sites workflow on main

The [25-item Sites completion batch](migrations/inventory-sites-batch-25.md) extends
the earlier name/notes editor to every standard site field, restores the remaining
list sorts, and adds single/bulk duplication and deletion. Symfony confirmation
forms own POST/CSRF validation. Inventory use cases authorize the operation, and
the persistence port locks and checks every selected revision before any write.
Deletion unassigns active devices; duplication copies site settings without devices.
Both cache markers commit with the operation. A failure rolls back the entire batch.
The full-field revision also rejects concurrent address/timezone/map edits.

`sites.php` now only enters Symfony. Old list/edit links redirect, timezone lookup
uses the framework route, and old POST forms are rejected with 409. The procedural
page functions, raw redirects and page-level global declarations are removed.
The earlier sections describe the initial migration slices; their remaining legacy
Sites operations are superseded by this batch. LTS is unchanged.

Online remote collectors retain Sites administration through their existing
`rdatabase_*` configuration. The Sites-only configuration path verifies initialized
local/primary schemas, an empty local recovery queue and primary connectivity.
No collector-local write fallback is allowed, and non-Sites routes and CLI workers
retain the primary-only restriction. Legacy menu loaders navigate to a full Symfony
document instead of inserting it as an AJAX fragment, retaining unsaved-form prompts.
### Device creation

`/inventory/devices/new` now uses a Symfony Form and Twig page backed by the
Inventory `CreateDevice` use case. `PrepareDeviceCreation` reads non-secret
installation defaults and current template, site and enabled-poller choices
through a Doctrine DBAL adapter on the Inventory read connection.
Domain validation rejects unknown fields, invalid references at the form boundary,
unsupported protocols, out-of-range values and invalid SNMPv3 combinations.
The isolated legacy adapter rechecks the actor, realms and selected references
before calling `api_device_save` with an enforced zero ID. This preserves template
associations, poller/cache behavior, automation and plugin save/create hooks.

Configured community strings and passphrases are resolved only in the CLI worker;
they never populate the HTTP form. Explicit credentials use password fields and
are cleared on validation failures. Clear **Use configured credentials** before
entering device-specific secrets. The default enables polling; operators can
choose Disabled before creating devices that should not be polled yet.

Creation uses stateless CSRF protection, private/no-store responses and a 303
redirect to the permission-filtered device list. Creating a device does not grant
visibility permissions. Worker failures and timeouts have an uncertain outcome:
check the list before retrying. The adapter never retries automatically. A local
transaction protects database work where possible, but plugin, remote-poller,
SNMP and filesystem effects are not a distributed transaction. Duplicate names
and repeated valid submissions retain legacy behavior; creation is not an
idempotent API. Custom plugin form fields and subsequent graph/query management
remain on the legacy pages; the standard creation fields and core hooks are
covered here. Existing legacy URLs and LTS remain unchanged.

Device creation honors the configured `path_php_binary` executable (falling back
to the current PHP installation) and legacy defaults when settings are absent.
The HTTP catalog never reads the stored SNMPv3 username. With configured
credentials selected, a blank username is resolved in the authorized CLI worker
and validated before persistence; an explicitly entered username is retained.
The worker locks the account, authentication/guest policy and whichever direct
or group grants authorize the transaction. Remote collectors must be online:
the worker prepares both connections for full UTF-8 and strict writes and checks
that the collector received the same device fields before confirming creation.
Before commit, required template graph/query associations must exist on the
primary, and collector graph/query associations (including reindex methods) must
match the primary. Verification failures do not report successful creation.
Replication failure remains an uncertain outcome because remote writes cannot
be rolled back with the primary transaction.

The creation-only save guard rejects plugin changes to the device ID or the
authorized template/site/collector before persistence. The worker suppresses raw
SQL debug output and replaces database log payloads with a fixed diagnostic;
the actor/device audit entry remains available. Plugins are trusted server code
and remain responsible for their own direct file or external logging. The default
CLI filename is platform-specific (`php.exe` on Windows).

### Device site reassignment

The Symfony device editor now includes site assignment and explicit Unassigned.
`ListAssignableSites` authorizes the choices query through a dedicated Inventory
port; site administrators can select any current site, while device visibility
still controls which devices they may edit. Its infrastructure adapter uses a
module-owned Doctrine DBAL connection;
the application query and returned site map remain unchanged. The connection
retains the installation's TLS certificate verification, UTF-8 and native
prepare settings. The device-site filter, device details and site catalog reads
share that connection. The device list, which is the remaining
permission-filtered read, moves after its search rewrite; it and all write
transactions keep their existing PDO path until migrated and covered
independently.

An operator can give that connection its own MySQL user with SELECT only, so
the database itself rejects writes through it. Set both
`$database_read_username` and `$database_read_password` in
`include/config.php`. Setting only one of them stops the connection with
`Incomplete read-only database credentials.` rather than guessing. With neither
set, the connection keeps using `$database_username` and `$database_password`
as before; that fallback grants nothing new, and the read-only protection
starts only once the read user is configured. A remote collector ignores both
settings and keeps the `$rdatabase_*` primary credentials on Sites routes.

Grant the read user only the tables the DBAL adapters read, including the
permission tables that device visibility reads. The list grows as more adapters
move to DBAL:

```sql
CREATE USER 'kadupul_read'@'localhost' IDENTIFIED BY 'change-me';
GRANT SELECT ON cacti.sites TO 'kadupul_read'@'localhost';
GRANT SELECT ON cacti.settings TO 'kadupul_read'@'localhost';
GRANT SELECT (id, description, hostname, disabled, status, location, external_id,
    notes, site_id, deleted) ON cacti.host TO 'kadupul_read'@'localhost';
GRANT SELECT ON cacti.host_template TO 'kadupul_read'@'localhost';
GRANT SELECT ON cacti.poller TO 'kadupul_read'@'localhost';
GRANT SELECT ON cacti.graph_local TO 'kadupul_read'@'localhost';
GRANT SELECT (id, policy_graphs, policy_hosts, policy_graph_templates)
    ON cacti.user_auth TO 'kadupul_read'@'localhost';
GRANT SELECT ON cacti.user_auth_perms TO 'kadupul_read'@'localhost';
GRANT SELECT (id, enabled, policy_graphs, policy_hosts, policy_graph_templates)
    ON cacti.user_auth_group TO 'kadupul_read'@'localhost';
GRANT SELECT ON cacti.user_auth_group_members TO 'kadupul_read'@'localhost';
GRANT SELECT ON cacti.user_auth_group_perms TO 'kadupul_read'@'localhost';
```

Replace `cacti` with `$database_default` and the host with the web server's
address.
The column lists keep password hashes, account fields and per-device SNMP
credentials away from the read user. `settings` cannot be limited by row and
still holds the default SNMP credentials, so protect the read user's password
as closely as the primary one. Extend a column list when an adapter selects a
new column.
The domain revision includes site ID,
so an assignment changed in another editor invalidates stale forms. Missing or
invalid submitted choices cannot silently unassign a device.

The isolated worker locks source and target sites in ascending ID order before
the host, rechecks the source association and revision, and preserves the legacy
save/plugin path. A save hook cannot replace the locked target site. Assignment
changes invalidate device and site-device cache markers within the transaction.
A missing historical source site can be repaired by selecting a current site or
Unassigned. Timeouts and remote/plugin effects retain the existing uncertain-save
behavior; the adapter never automatically retries.

This completes site assignment in the editor; template, collector and detailed
polling/credential editing were separate migration slices, described in the
sections that follow. LTS is unchanged.

### Device polling settings

The Symfony device editor includes device threads, SNMP port and timeout, maximum
OID count, bulk-walk size, availability method, and ping method/port/timeout/retries.
`DevicePolling` validates a complete set of settings and is shared by device
creation and editing. All fields participate in the device revision; an external
change rejects stale forms before persistence. Missing or invalid settings do not
silently reset existing values. Legacy ping method `0`, `max_oids=0`, `snmp_port=0` and `ping_timeout=0`
remain selectable and round-trip unchanged. The SNMP sanitizer resolves port zero
to 161; the ping engine resolves timeout zero to 500 ms. OID zero uses the
configured maximum.
NULL ping methods and other unsupported historical values require an explicit
valid choice before saving; they are not silently normalized. The worker repeats validation and retains the
legacy cache/poller/plugin path. SNMP credential and protocol editing, template
and collector assignment were separate slices, described in the sections that
follow. LTS is unchanged.


### Device SNMP editing

The Symfony device editor submits SNMP public settings and an explicit preserve
or replace credential choice through the Inventory EditDevice use case. Domain
validation runs before mutation and again inside the isolated legacy worker.
Stored community, username and passphrases are read only inside that worker;
the HTTP adapter never selects them. Password fields remain empty on errors.
Database diagnostics are redacted before the worker bootstraps legacy code.

Public SNMP configuration participates in stale-form detection. Credential-only
rotation does not: preserving credentials resolves the latest stored values
under the host lock; explicit replacement intentionally replaces them. Two
explicit credential replacements use last-write-wins semantics. No secret or
secret-derived fingerprint is exposed through the revision token.

Leaving SNMPv3 clears v3 credentials, protocols, context and engine ID through
the existing legacy API. Stored credentials incompatible with selected v3
protocols produce a validation error and roll back the entire edit.


### Device template assignment

The device editor links to a dedicated Symfony Form/Twig workflow backed by
AssignDeviceTemplate, a template-assignment aggregate, and a persistence port.
Template and collector identities participate in stale-form detection. Choices
are loaded through an authorized query; the worker locks policy/grants and
rechecks visibility, references and the revision before writing. Creation shares
the same authorization-lock helper. Template writes use a repeatable-read
transaction and current locking reads for visibility mode, user/group policies,
memberships, and permission exceptions, including gaps where new exceptions could
revoke access. The final device/graph visibility query is also a locking read.
The isolated worker uses the configured PHP executable, with a platform-correct
fallback on Windows.

Changing a template delegates graph/query attachment and unused graph-association
cleanup to the legacy API. Existing graphs and data remain intact. Unassignment
keeps existing associations. Unchanged selections do not resynchronize templates.
Required associations and final template identities are verified before success.

Assigned remote collectors must be available for a change. Remote writes are not
a distributed transaction: a collector can receive changes before a later failure
rolls back the primary. Such failures return an uncertain-outcome error; operators
must reload and verify before retrying. Collector reassignment is a separate
workflow and is not accepted by this form.

### Device collector assignment

The device editor links to a dedicated Symfony Form/Twig collector page backed by
AssignDeviceCollector, a collector-assignment aggregate and a persistence port.
Collector and template identity participate in stale-form detection. The worker
rechecks account/realm and visibility permissions with current locked reads,
locks the device and referenced collectors, and only accepts an enabled target.
Both remote collectors must be online for a move; unchanged selections are no-ops.

The worker uses legacy replication and purge hooks, verifies the target's device,
polling, graph and data-source configuration before cleaning the source, and
checks source cleanup before reporting success. It includes host-graph
associations omitted by the legacy bulk transfer helper. Returning a device to a
collector cancels obsolete queued purge commands for that target. Polling item
ownership, collector statistics and both device-cache markers are updated.
Existing graph/data identities and collected data files are retained.

This is not a distributed transaction or a durable transfer/recovery scheduler.
A failure can leave changes on a remote collector while the primary transaction
rolls back. The UI reports an uncertain outcome and requires reload/verification
before retrying; a successful response is only sent after verification and
primary commit. Offline/deferred moves and collector administration remain
outside this workflow.


### Bulk device enable/disable

The Inventory list now selects up to 100 devices for a Symfony Form/Twig
confirmation at `/inventory/devices/enable` or `/inventory/devices/disable`.
`PrepareDeviceStateChange` and `SetDevicesEnabled` use the `DeviceStates` port;
`DeviceSelection` and `DeviceState` keep selection and revision rules independent
of Symfony and the legacy database. GET is read-only, POST requires stateless
CSRF, and list filters survive confirmation and redirect.

The isolated adapter worker locks authorization, sites, hosts and collectors,
checks current visibility and every expected revision before any writes, and
preflights online remote collectors. Primary writes share one transaction.
Disabling resets primary status; enabling retains populated poller caches and
uses the legacy rebuild/reindex functions for empty caches. The legacy
`device_action_bottom` hook receives the action and full selection. Already
matching states are no-ops and do not rebuild caches or invoke the hook.

During writes the worker opts into immediate exceptions from the legacy SQL
helper, so swallowed cache errors or a deadlock cannot continue later statements
outside the authorization transaction. Other legacy callers retain their error
return behavior. Final primary and remote states are verified before success;
remote effects are not a distributed transaction and may survive primary
rollback. HTTP 502 explicitly asks operators to inspect every selected device
before retrying. Logs contain actor, requested state and IDs, never credentials.


### Device removal and retention

`/inventory/devices/remove` uses a Symfony Form/Twig confirmation backed by
`PrepareDeviceRemoval`, `RemoveDevices` and the `DeviceRemovals` port.
`DeviceRemoval` revisions include graph and data-source IDs as well as device
identity and assignments. The isolated worker rechecks the complete selection,
visibility, authorization, revisions and online collector identities under locks
before writing. GET does not mutate; POST requires CSRF and an explicit policy.

Retain leaves graphs and disabled data sources unassigned. Purge invokes the
legacy graph/data lifecycle and also handles data sources with no graph. It
rejects shared data references and aggregate memberships that would affect
objects outside the selected devices; detach those in their owning modules or
choose retention. Legacy removal and bulk-action plugin hooks are retained.
RRD cleanup follows the existing configured maintenance queue, not the HTTP
request. Remote child configuration is cleaned before its ownership rows vanish.

Primary writes are transactional, with immediate SQL failure handling. Remote
and plugin effects may survive rollback and failures return an explicit uncertain
outcome. Primary local devices disappear; remote devices retain the legacy
cleanup tombstone until maintenance purges it. This is not a restore facility.
LTS is unchanged.


## Command-line tools

`php bin/console kadupul:database:analyze` recalculates index cardinality for
every table. On a remote collector it analyzes the main database unless
`--local` is given. It acts as the account named by `--as`, or the
`admin_user` setting, which must be enabled, unlocked and hold the Console
Access and Settings/Utilities realms. An empty `--as=` is rejected with exit
2. `--json` prints one object with `status`, `database`, `binlog_enabled` and
`tables`. The operator is checked against the database the command analyzes.
Collectors hold a replicated copy of the accounts, so on a remote collector
`--local` works without reaching the main database.

`cli/analyze_database.php` still works with its old flags. It now
forwards to the command and prints a deprecation note on stderr; set
`KADUPUL_CLI_QUIET_DEPRECATION=1` to silence it in cron.

Known differences from the original script:

- It needs an operator: the `--as` account or `admin_user` (user 1 when that
  setting is absent), with the Console Access and Settings/Utilities realms.
  The original ran for anyone who could run it.
- An invalid flag prints the error and help without the version line, because
  the shim rejects the flag before it boots the kernel.
- Any database fault prints the generic `ERROR: Database analysis failed`.
  Only a missing main configuration is named.
- Output is printed after all tables finish, not as each one completes.
- With `include/cacti_version` missing, the original printed
  `ERROR: failed to find cacti version file` and exited 0 on every path. The
  command still analyzes; `--version` and `--help` print
  `ERROR: Database analysis failed` and exit 1.
- On a primary installation, the command opens a separate connection for the
  main database, with the same credentials as the local one.

`php bin/console kadupul:database:convert-tables` converts installation
tables to InnoDB (`--innodb`), to `utf8mb4_unicode_ci` (`--utf8`) or to
latin1 (`--latin1`), with the old `--table`, `--skip-innodb` (space
separated), `--size`, `--rebuild`, `--dynamic`, `--force` and `--local`
options. It needs the Console Access and Installation/Upgrades realms, the
realm the install wizard's table conversion requires. `--dry-run` lists the
statements without running them. `--json` prints `status`, `database`,
`dry_run` and `tables`, each with `name`, `result` (`converted`, `failed`,
`planned`, `skipped` or `too_large`), `rows` and, when one was built,
`statement`. The installer converts the tables it queued in-process, with
no operator, as the web install wizard's own step. Operators who run the
command or `cli/convert_tables.php` from a shell still need realm 26.

Known differences from `cli/convert_tables.php`:

- It needs an operator with the Console Access and Installation/Upgrades
  realms, checked on the database it converts. The original ran for anyone
  who could run it. An admin who has not yet changed the initial password is
  refused from a shell; the installer's in-process conversion needs no
  operator.
- While no user and no enabled group with members holds Installation/Upgrades,
  an operator with a direct Settings/Utilities grant may run it, as
  `include/auth.php` allows on the web. The web path then writes a realm 26
  row for every such user; the command allows only the current run and
  writes no row. It stays stricter than the web path: the operator still
  needs Console Access and must not have a password change pending.
- An invalid flag prints the error and help without the version line.
- `--installer` is rejected as an invalid parameter. The original required a
  path without its separator and died with a PHP fatal error, exit 255.
- `--size` must be a whole number, and `--size=`, `--table=` and
  `--skip-innodb=` with no value are invalid parameters.
- `--size=abc`, or any size that is not a whole number, prints
  `ERROR: Invalid Parameter` and the help and exits 1. The original accepted
  it, exited 0, and compared row counts with the text, which in PHP 8 let
  every table through.
- A table name that does not exactly match (letter case included) a table the
  server lists is reported as `Failed` and logged, without sending `ALTER TABLE`. The original sent the
  statement, logged the server's error and printed PHP warnings.
- Skip-table names must match a table exactly; the original matched them with
  `LIKE`.
- `--dynamic` on a table that needs only the row format change runs
  `ROW_FORMAT=Dynamic`. The original built a statement with a trailing comma,
  which failed.
- With `--innodb`, the command stops with `InnoDB Engine is not enabled` when
  the server reports InnoDB as `NO` or `DISABLED`, or does not list it. The
  original compared against `off`, which no server reports.
- On a remote collector the command reads the main database's own tables. The
  original looked them up under the local database's name.
- A failed statement logs the server's message, and at debug verbosity the
  line with its error number and statement, whose text differs in quoting and
  spacing; there is no backtrace.
- Output is printed after every table is done.
- On a primary installation the main connection is a second connection with
  the same credentials, as for `kadupul:database:analyze`.
- On a remote collector the installer converts the collector's local
  database, the one its queue describes. The original script converted main.

`php bin/console kadupul:database:widen-id-columns` widens the id columns
that `cli/fix_mediumint.php` widened to `int(10) unsigned`. It needs the
Console Access and Installation/Upgrades realms, the realm of the 1.2.17
upgrade step that runs the same change. `--local`, `--debug`, `--as`,
`--dry-run` and `--json` behave as for the convert command; JSON has
`status`, `database`, `dry_run`, `adjusted` and `tables`.

Known differences from `cli/fix_mediumint.php`:

- It needs an operator with the Console Access and Installation/Upgrades
  realms, with the same fallback to direct Settings/Utilities holders while
  nobody holds Installation/Upgrades.
- Every table outside the named list gets its own statement, as in
  `install/upgrades/1_2_17.php`. The original appended those columns to the
  last named table's statement, which then failed, and counted them per
  column; the command counts tables.
  With `--debug` such a table prints one `Updating Table` line, where the
  original printed one per column.
- Only integer columns narrower than `int unsigned` are changed. The original
  also rewrote `bigint` columns, which narrowed them, and non-integer columns.
  MySQL 8's `int unsigned`, printed without a display width, counts as
  already converted.
- A nullable column with a default stays nullable. The original made it
  `NOT NULL`.
- Tables and columns match by exact name, letter case included, as the
  server's `information_schema` lists them; the original used `LIKE` for
  columns. Names are checked again just before each `ALTER TABLE`, and a name
  the server no longer lists fails without a statement being sent.
- Only base tables are read. The original also walked views, whose
  `ALTER TABLE` failed. MariaDB system-versioned tables are not base tables
  either, so this command and `kadupul:database:convert-tables` skip them,
  where both originals included them.
- Generated and invisible columns are skipped (`EXTRA` containing
  `GENERATED` or `INVISIBLE`, which on MySQL 8 includes an expression default
  marked `DEFAULT_GENERATED`); `--debug` reports each one. `MODIFY` cannot
  give a generated column a plain type and would drop `INVISIBLE`. The
  original rewrote both.
- A column is widened only if it is still exactly as the command read it,
  type, nullability, default and `EXTRA` included, just before its
  `ALTER TABLE`; otherwise that table fails without a statement being sent.
- As in the original, a signed column becomes unsigned, and strict SQL mode
  refuses the statement when the column holds a negative value. `MODIFY`
  also drops a column `COMMENT`, as the original's did. On MariaDB an
  expression default is sent as a quoted literal, which the server refuses;
  the table is reported as failed and audited.
- JSON `adjusted` counts every table a statement was sent or planned for,
  failed ones included, as the legacy `Column widths adjusted` line does.
- On a remote collector the command reads the main database's own table list.
- A failed statement logs the server's message, and at debug verbosity the
  line with its error number and statement; there is no backtrace.
- An invalid flag prints the error and help without the version line.

`php bin/console kadupul:database:audit` compares the schema with
`docs/audit_schema.sql` (`--report`), prints the statements that would make
them match (`--alters`), runs them (`--repair`), reloads the audit tables
(`--create`), or rewrites the file from this database for developers
(`--load`). `--repair` changes the schema only with `--force`; without it
the run plans, and on a terminal it then asks before it runs the plan.
`--upgrade` is deprecated: run `php cli/upgrade_database.php` separately
before auditing. The flag remains accepted for compatibility and prints a
deprecation warning to stderr; while the database is behind, it still runs the
core and plugin upgrades. It needs the Console
Access and Installation/Upgrades realms, the realm of the install wizard,
which is the only place the web UI changes the core schema
(`include/global_arrays.php:1294-1295`). `--dry-run` reads the file and the
schema and changes nothing, not even the two audit tables. `--json` prints
`status`, `database`, `dry_run`, `mode`, `upgrade`, `baseline`, `tables`,
`alters`, `imported` and `exported`.

Known differences from `cli/audit_database.php`:

- It needs an operator with the Console Access and Installation/Upgrades
  realms, with the same Settings/Utilities fallback as convert-tables. The
  original ran for anyone who could run it.
- `docs/audit_schema.sql` is parsed and its rows inserted with bound values.
  The original piped the file into the `mysql` client with the password on
  its command line. `FATAL: mysql or mariadb command not found` no longer
  occurs, and a file with an `INSERT` into any other table, a row with
  several value lists, or a value that is not a string, number or `NULL` is
  refused whole: `FATAL: Failed Load the Audit Schema` is followed by
  `ERROR: docs/audit_schema.sql line <n> does not parse` instead of the
  client's output, and the client's error, which the original let through
  to stderr, is not printed. The two audit tables get the definitions in
  the file, from constants that a test keeps equal to it.
- Only base tables are audited and imported; the original also walked views.
  Table names are quoted in `SHOW FULL COLUMNS` and `SHOW INDEXES` so column
  collations are part of the audit baseline.
- Column defaults compare with strict `NULL`/empty-string/value distinctions;
  `EXTRA`, column collation, index collation, prefix length and index type are
  checked. `utf8mb4_general_ci` is treated as UTF, not Latin. The baseline file
  now stores each column's collation and accepts the old eight-field format
  when reading older installations. Column names use case-insensitive exact
  matching; underscores in names are not SQL `LIKE` wildcards.
- A table in the baseline but missing from the live schema is reported as an
  error. Repair does not recreate it. Compatible local character-column
  collations remain reported for manual review and are preserved when repairing
  other attributes; collation-only drift never schedules a conversion. Integer
  signedness changes require manual range review and block automatic ALTER,
  rather than being classified as local widening. Index drift involving prefix
  lengths, descending columns or an algorithm unsupported by the storage engine
  blocks automatic ALTER. HASH rebuilds require MEMORY; InnoDB/MyISAM cannot
  silently substitute BTREE and repeatedly rebuild a primary key. Supported
  index repairs confirm the actual stored columns, uniqueness and algorithm
  before reporting success; DDL remains committed if confirmation later fails.
  Main's 1.2.35 upgrade also makes the input-field index and aggregate-created
  timestamp repairs reachable for databases already at 1.2.31 through 1.2.34.
  Both 1.2.31 and 1.2.35 share the checked repair: an already correct schema
  performs no DDL, each change is read back on the established connection, and
  failed confirmation keeps the last confirmed version available for retry.
  Unsupported index definitions or timestamp precision/nullability/defaults
  require manual review before either change. Removing ON UPDATE from a
  timestamp with an operator column comment also requires manual review;
  this step does not silently rewrite those attributes. Earlier DDL may remain
  committed after a later failure. Fresh-install SQL and the audit baseline
  already contain the intended definitions and remain unchanged.
- A repair statement is built from typed parts: names quoted, defaults as
  quoted literals, `FIRST` in capitals, one line. `--alters` and a failed
  repair print the original's statement text. A clause with no typed form
  (an `EXTRA` other than `auto_increment` or `on update CURRENT_TIMESTAMP`, a
  type outside the list MariaDB prints, an index with no `USING`, a table
  character set outside the list, a baseline name outside the pattern) makes
  its table `Failed` without a statement being sent; the server refused each
  of these when the original sent it, so only the log differs: no `DBCALL`
  lines.
- A default is written as a literal with its backslashes doubled, as the
  widen command writes it. Under `NO_BACKSLASH_ESCAPES` the server keeps
  both, so a default of `x\` is stored as `x\\`.
- A `plugin_db_changes` table without the `table`, `column` and `method`
  columns makes the audit fail. The original's lookups failed quietly and
  matched nothing, so every plugin table and column counted as unknown.
- Each table is read again just before its `ALTER TABLE`; a table that
  changed since the audit read it, or a statement that modifies or drops a
  column or index the server does not list by that exact name, fails
  without a statement being sent.
- A `MODIFY COLUMN` names the column as the server lists it. The original
  used the audit schema's spelling, which it matched without letter case, so
  a column whose case differs is now named in its live case. MariaDB 11.8
  renames a column to the letter case a `MODIFY COLUMN` spells it in, so the
  original's repair also renamed such a column to the audit schema's case;
  the command keeps the live name and changes only the definition.
- A column the server holds in a wider type than `docs/audit_schema.sql`
  lists is never modified. `kadupul:database:widen-id-columns` leaves such
  columns, for example `rrdcheck.local_data_id` once `local_data_id` needed
  widening elsewhere. The original sent a `MODIFY COLUMN` back to the listed
  type, which narrowed the column and, under a lenient SQL mode, truncated
  larger values without an error. A smaller integer type, a shorter `char` or
  `varchar`, or a `decimal` with fewer digits on either side of the point
  counts as narrower. `--report` prints `WARNING Col: '<column>', widened
  locally.  Audit schema: '<type>', Is: '<type>'.  Not narrowed.` instead of
  the column's `ERROR` lines and counts it as a warning. `--repair` and
  `--alters` print the same line after the table's `Scanning Table` line,
  with `-- ` before it under `--alters`. Under `--json` each table lists
  these columns in `widened`.
- `--load` records column collations with `SHOW FULL COLUMNS`; resetting an
  older audit table adds the nullable `table_collation` metadata column before
  importing. `--load` still rewrites the checked-in baseline file.
- `docs/audit_schema.sql` is the schema contract for the exact Kadupul release
  and fork being audited. A fork that changes its schema must refresh and
  review this file against a pristine database built from that fork's source
  before relying on `--repair`. Run `--report` first. Do not refresh the
  baseline from a production database with unreviewed drift: `--load` would
  bless that drift as expected. `--repair` never drops columns or tables, but
  it can add baseline columns, change supported column definitions, rebuild
  indexes, and normalize table engine/row format.
- A failed import under `--load` makes the run fail. The original printed
  `Importing Table: ... - Done` for every table either way and exited 0.
- `--dry-run --load` lists the two audit tables even when they do not exist
  yet, since an applied run creates them before it lists the schema.
- `--load` reads every table before it imports any, so the rows it records
  for the indexes of `table_columns` and `table_indexes` themselves carry
  the cardinality of the empty tables. The original read each table as it
  reached it, after importing the tables before it, so those two tables'
  cardinality counted rows it had just inserted. Cardinality is the
  server's estimate, and the audit never compares it.
- Using the deprecated `--upgrade` flag prints a warning to stderr that directs
  operators to `php cli/upgrade_database.php`. It remains accepted for
  compatibility and runs `cli/upgrade_database.php` and each plugin's
  `database_upgrade.php` through Symfony Process with an argument array and
  the PHP binary the command runs under, not `php` from `PATH` through a
  shell; a plugin's recorded version reaches its script as one argument. The
  upgrade's stderr is printed after it finishes, and all output appears when
  the run ends.
- An upgrade whose `cli/upgrade_database.php` exits non-zero fails the run.
  The plugin upgrades still run and their output is the original's, but no
  mode runs after them. The shim then prints `FATAL: Kadupul Upgrade Failed.
  The audit was not run.` and exits 1. Under `--json` the status is
  `failed`, with `upgrade: failed`. The original printed the errors and went
  on, so `--upgrade --repair` sent its `ALTER TABLE` statements to a half
  upgraded schema.
- An upgrade that stops before its end, on an exception or a crash, fails
  the run the same way, and the exception's text is not printed. The
  original died there with the PHP error, so no mode ran either.
- `--load` writes `docs/audit_schema.sql` only when the dump program
  succeeds. The original truncated the file first.
- A failed export prints the original's `Finished Creating Audit Schema
  with ERROR` and exits 1 in legacy presentation as well as other modes;
  the frozen original exited 0. Under `--json` it reads `partial`, with
  `exported: false`, and exits 1. A dump program that exits non-zero logs
  the original's `DBCALL ERROR: mysqldump failed with exit code <n> for
  database '<db>'`. The dump is stopped after 300 seconds, where the
  original waited for it, and logs `DBCALL ERROR: mysqldump timed out after
  300 seconds for database '<db>'`. A dump that cannot be written to
  `docs/` logs `DBCALL ERROR: could not write the audit schema dump for
  database '<db>'`. Neither of the last two lines names the command.
- `--load` dumps from the configured database server: the dump program
  gets the host and port from `include/config.php`, and the TLS CA,
  certificate and key when the connection uses TLS. Its environment holds
  only `PATH`, `HOME` and the password, so `MYSQL_HOST`, `MYSQL_TCP_PORT` or
  `MYSQL_UNIX_PORT` cannot point it elsewhere. The original named neither
  host nor port, so the client used its own default.
- A failed statement, such as an `ALTER TABLE` the server refuses or the
  `CREATE TABLE` of an audit table, logs the server's message as the
  original did, but no `CMDPHP SQL Backtrace` line follows it, as with the
  other write commands.
- Any database fault prints the generic `ERROR: Database audit failed`.
- `--dry-run` exists only under `bin/console`; there it runs no statement,
  including the audit tables' reload, which every original mode ran.
- Under `bin/console`, `--repair` without `--force` runs as `--dry-run` does
  and changes nothing. On a terminal the command then shows the plan and
  asks `Run these statements now?`, which defaults to no; a yes runs the
  audit again and repairs. Under `--json`, or with no terminal, it only plans,
  so `dry_run` is `true`. The shim repairs at once, as the original did.
- The shim refuses `--dry-run`, `--json`, `--force`, a bare or empty `--as`,
  and `--as NAME` with a space, before it loads anything: it prints `ERROR:
  Invalid Parameter <flag>`, a blank line and the help, and exits 1. The
  original ignored all of them and ran, so `--repair --dry-run` ran a real
  repair. `--as` takes its value only as `--as=NAME`, as in the other
  shims.
- `--as=NAME` with no mode checks the operator before it prints the help,
  so an unknown or unauthorized name is refused with `ERROR: Unknown or
  unauthorized operator` and exit 1. The original ignored `--as` and printed
  the help.

`php bin/console kadupul:user:copy <template> <new>` copies a local account,
with its permissions, realms, settings and group memberships, to a new
account. It runs the same `user_copy()` the web uses, in a worker, so plugin
hooks and the transaction are unchanged. It needs the Console Access and User
Management realms, the realm `user_admin.php` requires. `--dry-run` checks the
template and the new name and copies nothing. `--json` prints `status`,
`database`, `dry_run`, `result` (`copied`, `planned`, `template-missing`,
`new-user-exists` or `not-copied`), `template` and `new`.

Known differences from `cli/copy_user.php`:

- It needs an operator with the Console Access and User Management realms,
  checked on the database it works on. The original ran for anyone who could
  run it. An admin who has not yet changed the initial password is refused.
- A missing or empty `<new user>` prints the usage and exits 1. The original
  copied to a null or empty username, with a PHP warning in the first case,
  and created an account with no name.
- A missing template and a refused copy print `Error: User not copied!`, as
  before. The original's `Template user does not exist!` check could not fire,
  because `db_fetch_row()` returns an empty array rather than null.
- The copy is audited with the new username's hash, never the name.

`php bin/console kadupul:permission:add` gives a user access to one graph,
tree, device (`host`) or graph template, and
`php bin/console kadupul:permission:list <target>` lists what can be named
(`users`, `trees`, `hosts`, `graphs` with `--host-id`, `graph-templates`).
Both need the Console Access and User Management realms. The grant is the
statement the web's user form sends, through `PermissionMutation::write()`.
`--dry-run` runs every check and grants nothing. `--json` prints `status`,
`database`, `dry_run`, `result`, `user_id`, `item_type` and `item_id` for a
grant, and `rows` keyed by column name for a listing.

Known differences from `cli/add_perms.php`:

- It needs an operator with the Console Access and User Management realms,
  for a listing as well as a grant. The original ran for anyone who could run
  it.
- A grant raises the user's permission epoch and ends their remembered
  logins, as the web does. The original wrote the row directly, so the
  user's cached permissions stayed stale until they were next reset.
- `Invalid Userid` names the id that was given. The original printed the value
  of the last argument on the command line.
- The ids are bound, not interpolated into SQL. A value that is not a whole
  number is reported as an invalid id; the original sent it to the server, where
  it was a syntax error or a comparison on text.
- A write the server refuses prints `ERROR: Permission not granted` and exits
  1. The original ignored the result and exited 0.
- An invalid flag prints the error and help without the version line.
- `--quiet` is `--no-headings` under `bin/console`, because Symfony reserves
  `--quiet`. The shim accepts `--quiet`.
- Under `bin/console` a grant needs `--user-id`. The shim keeps the original,
  which checked the item and granted nothing when no user was named.
- Tree sort methods are listed with their English names. The original
  translated them with the installation's default language.
- `--list-groups` still prints `This option has not yet been implemented` and
  lists nothing; under `bin/console` it fails with exit 1.

`php bin/console kadupul:user:legacy-passwords` lists the local (realm 0)
accounts whose `user_auth.password` is still an unsalted MD5 digest: 32
lowercase hex digits, the only stored form that the MD5 fallback in
`compat_password_verify()` can match. LDAP, Web Basic and domain accounts are
not listed, because local login never checks their stored value. Disabled,
template and guest accounts are listed with their enabled state. Each row gives
the id, username, enabled state and the latest successful password or token
login in `user_log`, or none when the log holds none. The
stored value and any part of it are never printed. The command changes nothing:
such a password keeps working and is rehashed on its next successful login.
It needs the Console Access and User Management realms, like the other user
tools, and takes `--local` and `--as`. `--json` prints `status`, `database`,
`count` and `accounts`. This is a new report with no `cli/` original.

`php bin/console kadupul:graph:reapply-titles --host-id=<all|0|id,id,...>`
reapplies the suggested graph titles to existing graphs and refreshes their
cached titles. It runs the same `api_reapply_suggested_graph_title()` and
`update_graph_title_cache()` the web uses, in a worker that takes up to 500
graphs a time, so plugin hooks are unchanged. `--filter=<text>` keeps graphs
whose title or graph template name contains it. It needs the Console Access
and Graphs realms, the realm `graphs.php` requires. `--dry-run` lists the
graphs and renames none. `--json` prints `status`, `database`, `dry_run`,
`selected`, `reapplied` and `graphs`, the local graph ids.

Known differences from `cli/poller_graphs_reapply_names.php`:

- It needs an operator with the Console Access and Graphs realms, checked on
  the database it works on, and the run is audited. The original ran for anyone
  who could run it.
- The filter is bound as a parameter. The original put it inside the SQL text,
  so a quote broke the query. `%` and `_` in the filter are still wildcards.
- Graphs are taken in local graph id order. The original had no ordering.
- With `--debug`, the lines for each graph print after its batch has run, not
  around each rename. The text of the lines is unchanged.
- An invalid flag prints the error and help without the version line.
- The selector error `Specify --host-id=all ...` still goes to standard error
  and exits 1. Under `bin/console` an invalid `--host-id` exits 2.

`php bin/console kadupul:data-source:reapply-titles --host-id=<all|0|id,id,...>`
reapplies the suggested names to existing data sources and refreshes their
cached titles. It runs the same `api_reapply_suggested_data_source_data()` and
`update_data_source_title_cache()` the web uses, in a worker that takes up to
500 data sources a time, so plugin hooks are unchanged. `--filter=<text>` keeps
data sources whose title, data id, data template name or data input method name
contains it. It needs the Console Access and Devices realms, the realm
`data_sources.php` requires. `--dry-run` lists the data sources and renames
none. `--json` prints `status`, `database`, `dry_run`, `selected`, `reapplied`
and `data_sources`, the local data ids.

Known differences from `cli/poller_data_sources_reapply_names.php`:

- It needs an operator with the Console Access and Devices realms, checked on
  the database it works on, and the run is audited. The original ran for anyone
  who could run it.
- The filter is bound as a parameter. The original put it inside the SQL text,
  so a quote broke the query. `%` and `_` in the filter are still wildcards.
- Data sources are taken in local data id order. The original had no ordering.
- With `--debug` and nothing selected, the selection SQL is not printed; the
  warning line is unchanged.
- With `--debug`, the lines for each data source print after its batch has
  run, not around each rename. The text of the lines is unchanged.
- An invalid flag prints the error and help without the version line.
- The selector error `Specify --host-id=all ...` still goes to standard error
  and exits 1. Under `bin/console` an invalid `--host-id` exits 2.

`php bin/console kadupul:data-query:reorder --host-id=<id|all> --qid=<id|all>`
rewrites the stored index of the data sources of a data query: for each one it
refreshes the device's sort field from the data query definition, picks the
best index type, and stores the index field and its cached value. It runs the
same `update_data_query_sort_cache()`, `get_best_data_query_index_type()` and
`update_snmp_index_order()` the web uses, in a worker, so plugin hooks are
unchanged. `--host-id` defaults to `all`; `--qid` is required. A data source
whose device has no usable sort field stops the run, as the script did, and the
items before it stay reordered. It runs on the main data collector only, needs
the Console Access and Devices realms (the realm `host.php` requires), and an
applied run is audited. `--dry-run` lists the items and reorders none. `--json`
prints `status`, `database`, `dry_run`, `selected`, `reordered` and, when a run
stopped, `stopped_at` with the device and data query.

Known differences from `cli/reorder_data_query.php`:

- It needs an operator with the Console Access and Devices realms, checked on
  the database it works on, and the run is audited. The original ran for anyone
  who could run it.
- The device and query ids are bound as parameters. The original cast them,
  which gave the same values.
- Items are taken in local data id order. The original had no ordering.
- A run that stops at an item with no sort field still prints that item's dot
  and the error on standard error and exits 1, but the lines for a debug run
  print after the worker has finished.
- An invalid flag prints the error and help without the version line.
- The selector errors still go to standard error and exit 1. Under
  `bin/console` an invalid `--host-id` or `--qid` exits 2.

`php bin/console kadupul:graph:repair-items --graph-template-id=<id> --data-template-id=<id>`
points graph items back at the RRD item of their device's data source: for
each graph of the template, the items that follow the data template but name
another RRD item. `--host-id=<id>` limits it to one device. Without `--execute`
it only reports; `--show-sql` prints the `UPDATE` for each graph. It needs the
Console Access and Graphs realms, and an executed run is audited. `--json`
prints `status`, `database`, `executed`, `checked`, `repointed` and `entries`.

Known differences from `cli/repair_graphs.php`:

- It needs an operator with the Console Access and Graphs realms, checked on
  the database it works on. The original ran for anyone who could run it.
- The ids are bound and must be whole numbers; spaces around one are trimmed.
  The original accepted anything `is_numeric()` did, so `1.5` or `1e3` ran and
  matched nothing. Those now print the same error as any other bad id.
- A data template with several RRD items makes the server refuse the
  original's scalar subquery. The original treated that as no wrong items and
  went on; the command stops with `Graph repair failed` and exit 1.
- A device's data source is looked up once, and the first data source and RRD
  item are the lowest ids. The original took whichever the server returned first.
- An invalid flag prints the error and help without the version line. `--help`
  and a run with no mode print the help without it, as the original did.
- Under `bin/console` a run without `--execute` reports and exits 0. The shim
  keeps the original, which printed the help when neither `--execute` nor
  `--show-sql` was given.

`php bin/console kadupul:graph:remove-broken` reports the graphs that have an
item pointing at a missing data source, by graph template, and with `--remove`
removes them through `api_delete_graphs()` in a worker, with the delete-data-
sources option the original used, so the data sources those graphs still
reference are deleted too. It needs the Console Access and Graphs realms, and a
removal is audited. `--json` prints `status`, `database`, `removing`, `broken`,
`removed` and `templates`.

Known differences from `cli/remove_broken_graphs.php`:

- It needs an operator with the Console Access and Graphs realms. The original
  ran for anyone who could run it.
- Every broken graph is listed, in id order. The original read `GROUP_CONCAT`,
  which the server cuts off at `group_concat_max_len`, so a template with many
  broken graphs listed and removed only some of them.
- The graphs of a template go to the worker in batches of 500, not one process
  call each. The `Removing Graph` lines print before their batch runs.
- Without a terminal the original wrote `stty: stdin isn't a terminal` to
  standard error and, on PHP 8.1 and later, a deprecation notice. Neither is
  printed. The report width comes from the terminal, or 80 columns.
- An invalid flag prints the error and help without the version line.
- Under `bin/console`, `--report` with `--remove` exits 2. The shim keeps the
  original's error and help and exits 1.

`php bin/console kadupul:graph:remove` counts, lists or removes the graphs that
the selectors pick, as `cli/remove_graphs.php` did: `--host-id`,
`--host-template-id`, `--graph-template-id` and `--graph-regex`, each repeatable
and narrowing together, or `--all`. With no selector it refuses, except for
`--list`. A removal runs `api_delete_graphs()` in a worker in batches of 500, and
removes the data sources the graphs reference where possible unless `--preserve`
is given. `--list-hosts`, `--list-host-templates` and `--list-graph-templates`
print the ids the selectors take. It needs the Console Access and Graphs realms,
and a removal is audited. `--json` prints `status`, `database`, `mode`,
`matched`, `removed`, `data_sources` and `graphs`.

Known differences from `cli/remove_graphs.php`:

- It needs an operator with the Console Access and Graphs realms. The original
  ran for anyone who could run it.
- The regular expression is checked as `validate_is_regex()` meant it to be: more
  than 50 bytes or a `;` is refused with the original's error. The original
  tested for `false`, which that function never returns, so it accepted both.
  An expression that is empty once `|`, `{`, `}` and NUL are dropped, which
  matches every title, is refused too; a bare `--graph-regex` could remove every
  graph with a device. `--graph-regex=` with nothing after the `=` is not seen,
  as before.
- Graphs are listed in id order. The original had no `ORDER BY`. A graph on no
  device is never selected, not even by `--all`, as before.
- Ids are bound instead of concatenated into SQL, so `--list-hosts` with
  `--host-template-id=1.5` reads template 1, as the removal always did.
- `--quiet` and `--graph-type` are named as invalid and ignored, as before. Any
  other unknown flag prints the error and help, where `getopt()` skipped it.
- The deletion runs in batches of 500 graphs, and a worker that cannot confirm
  its result fails the run instead of printing `Delete Operation Completed`.
- Under `bin/console`, `--list` with `--force` exits 2. The shim keeps the
  original's message and exits 1.

`php bin/console kadupul:device:add-graph-template --host-id=ID --graph-template-id=ID`
associates a graph template with a device. A worker writes the `host_graph` row,
runs `automation_hook_graph_template()` and the `add_graph_template_to_host`
plugin hook, as the original did. `--list-hosts` and `--list-graph-templates`
print the ids. It needs the Console Access and Devices realms (realm 3, the one
`host.php` needs), and an association is audited. `--json` prints `status`,
`database`, `device` and `graph_template`.

Known differences from `cli/add_graph_template.php`:

- It needs an operator with the Console Access and Devices realms. The original
  ran for anyone who could run it.
- An unknown device or graph template is refused with the original's
  `Unknown Host Id` or `Unknown Graph Template Id` line. The original tested the
  result of `db_fetch_cell()`, which is `false` for no row, with `isset()`, so it
  accepted any id and wrote an orphan `host_graph` row.
- Ids are bound instead of concatenated into SQL. A numeric id written as `7e0`
  still finds device 7, and `1.5` still finds none.
- An argument error prints the error and help without the version line.
- `--quiet` reaches `bin/console` as `--no-headers`, because the console already
  defines `--quiet`. Under `bin/console` a bad id exits 2; the shim keeps the
  original's message and exits 1.

`php bin/console kadupul:device:add-data-query --host-id=ID --data-query-id=ID --reindex-method=METHOD`
associates a data query with a device and runs it once to fill the cache. A
worker replaces the `host_snmp_query` row and calls `run_data_query()`, as the
original did, so the plugin hooks and the data query run are unchanged. The
method is `0|none`, `1|uptime`, `2|index` or `3|fields`; the names are not case
sensitive. Adding a query that is already associated with the same method is
refused, and with another method it replaces the row and reindexes.
`--list-hosts` and `--list-data-queries` print the ids. It needs the Console
Access and Devices realms (realm 3, the one `host.php` needs), and an
association is audited. `--json` prints `status`, `database`, `device`,
`data_query` and `reindex_method`.

Known differences from `cli/add_data_query.php`:

- It needs an operator with the Console Access and Devices realms. The original
  ran for anyone who could run it.
- An unknown device or data query is refused with the original's
  `Unknown Host Id` or `Unknown Data Query Id` line. The original tested the
  result of `db_fetch_cell()`, which is `false` for no row, with `isset()`, so it
  accepted any id, wrote an orphan `host_snmp_query` row and printed `Success`.
- Ids are bound instead of concatenated into SQL. A numeric id written as `7e0`
  still finds device 7, and `1.5` still finds none.
- A numeric method such as `1.5` or `01` is still accepted, stored as the
  database converts it and printed as typed with an empty name, as the original
  did. The original also raised a PHP warning for that name lookup; the command
  does not.
- The method names (`None`, `Uptime`, `Index Count`, `Verify All`) are printed in
  English. The original translated them with the installation's language.
- An argument error prints the error and help without the version line.
- `--quiet` reaches `bin/console` as `--no-headers`, because the console already
  defines `--quiet`. Under `bin/console` a bad value exits 2; the shim keeps the
  original's message and exits 1.

`php bin/console kadupul:data-source:add --host-id=ID --data-template-id=ID`
adds a data source from a data template, on a device, or on none with
`--host-id=0`. A worker saves the `data_local` row, applies the template with
`change_data_template()`, refreshes the title cache and pushes the device's
fields out with `push_out_host()`, as the original did, so the plugin hooks and
the poller cache rows are unchanged. It needs the Console Access and Devices
realms (realm 3, the one `host.php` and `data_sources.php` need), and each data
source is audited. `--json` prints `status`, `database`, `data_source_id`,
`device` and `data_template`.

Known differences from `cli/add_datasource.php`:

- It needs an operator with the Console Access and Devices realms. The original
  ran for anyone who could run it.
- An unknown device or data template is refused with `ERROR: Unknown Host Id
  (ID)` or `ERROR: Unknown Data Template Id (ID)` and exit 1, before anything is
  written. The original checked neither: the database clamped or rounded the id
  (device `-1` became no device, `99999999` became 16777215, `7.5` became 8), it
  wrote a data source on that device or template, and an unknown device with an
  SNMP template ended in a fatal error and exit 255 after the row was written.
  A negative or fractional template is refused the same way.
- Ids that name an existing record in another numeric spelling (`7e0`, `7.0`, a
  padded ` 7`) are accepted as before. A device of zero in any spelling (`0.0`,
  `-0`) is a data source on no device; as in the original, only the text `0`
  skips the `push_out_host()` call.
- A worker failure prints `ERROR: Failed to add the data source for host (ID)
  data template (ID)` and exits 1. The original had no such message.
- An argument error prints the error and help without the version line.
- `-d`, `--quiet` and the other flags of the sibling scripts are unknown here,
  as in the original. Under `bin/console` a bad value exits 2; the shim keeps
  the original's message and exits 1.

`php bin/console kadupul:poller-output:empty` writes every queued
`poller_output` sample to its RRD file and exits when the queue is empty. A
worker runs the loop of the original: it opens the RRDtool pipe, calls
`process_poller_output()` until the queue is empty and closes the pipe, so the
poller hooks, boost, dsstats and the dead-lettering of refused samples are
unchanged, and what the libraries print (RRDtool's `OK` lines) still reaches the
shim's stdout as it is printed. It needs the Console Access and Devices realms
(realm 3, the one `data_sources.php` needs; no web page empties this queue), and
each pass is audited as `poller-output.empty`. `--json` prints `status`,
`database` and `updates`.

Known differences from `cli/poller_output_empty.php`:

- It needs an operator with the Console Access and Devices realms. The original
  ran for anyone who could run it. The operator is read from this installation's
  own database, also on a remote collector: the original never left its local
  database, so the command has no `--local` option and never switches to the main
  database.
- A pass whose worker cannot report an outcome (it crashed, or its answer cannot
  be read) prints `ERROR: Poller output could not be processed; unprocessed
  samples remain queued.` on stderr and exits 1. The original ended in a PHP
  fatal error and exit 255, as it also did when `path_rrdtool` is empty. The
  other three endings (RRDtool cannot start, the queue cannot be counted, a pass
  makes no progress) keep the original's stderr line and exit 1.
- An argument error prints the error and help without the version line.
- The command has no `--dry-run`: the pass cannot be previewed without writing,
  and the original had none.
- Under `bin/console` and with `--json` the lines the libraries print are not
  shown; only the shim passes them through.

`php bin/console kadupul:poller-cache:rebuild [--host-id=ID] [--host-template-id=ID] [--data-template-id=ID] [--threads=N]`
rebuilds the poller cache as `cli/rebuild_poller_cache.php` did. A worker runs
the script's body: it registers the master in `processes`, counts the enabled
devices, starts one child per slice through `cli/push_out_hosts.php` (which
comes back through the shim with `--type=child`), and waits until no child is
registered; each child calls `push_out_host()` for its devices, or deletes the
poller items of a device without data sources. The output is streamed as the
script printed it. A SIGTERM or SIGINT the command receives is passed to the
worker, whose handler is the script's: it stops the children, unregisters the
master and exits 1. It needs the Console Access and Utilities realms (realm 15,
the one `utilities.php` needs; its Rebuild Poller Cache action names this
script), and each run, master or child, is audited with the device id or
`all`. `--json` prints `status` (`rebuilt`, `no_hosts`, `already_running`,
`skipped`, `interrupted` or `failed`), `database`, `type` and `hosts`, without
the progress lines.

The command has no `--as` and no `--local`: the master's children are started
through `cli/push_out_hosts.php`, which passes on neither, so every process of
a rebuild acts as the `admin_user` operator and, on a remote collector, on the
main database, as the script did.

Known differences from `cli/rebuild_poller_cache.php`:

- It needs an operator with the Console Access and Utilities realms. The
  original ran for anyone who could run it. A `--threads` value it refuses is
  reported with the Poller Command Concurrent Processes setting, as before,
  but the setting is read only for an authorized operator.
- A run that fails in the worker, for example a `--child` that is not a number
  (a PHP fatal error and exit 255 in the original), prints `ERROR: Rebuilding
  the poller cache failed` and exits 1. Database errors are logged without the
  statement text, as in the other workers.
- The worker reads its arguments as JSON of at most 20000 bytes, so a `--type`
  or `--child` longer than that, or one that is not UTF-8, fails the same way
  instead of being registered.
- A signal that arrives before the worker has started ends the command with
  exit 1 without the `terminated by user` log line.
- An argument error prints the error and help without the version line.
- `--quiet`, `--as`, `--local` and the other flags of the sibling scripts are
  unknown here, as in the original. Under `bin/console` a bad value exits 2;
  the shim keeps the original's message and exits 1.
`php bin/console kadupul:rejected-samples:replay --local-data-id=ID|--all [--dry-run]`
returns the samples RRDtool kept refusing from `poller_output_rejected` to
`poller_output` for the next drain. A worker keeps the original's checks in their
order (an online remote collector is refused, then, unless `--dry-run`, a queue
that is not InnoDB) and calls `poller_replay_rejected()`, so the one transaction
that moves the samples, the `INSERT IGNORE` that keeps a live sample with the same
key and the `POLLER` note in `cacti.log` are unchanged. It needs the Console
Access and Devices realms (realm 3, the one `data_sources.php` needs; no web page
replays these), also for `--dry-run`, and each replay is audited as
`rejected-samples.replay`; a dry run records nothing, and a refused dry run is
recorded as `rejected-samples.replay.dry-run`. `--json` prints `status`,
`database`, `dry_run`, `local_data_id` and `samples`.

Known differences from `cli/replay_rejected_samples.php`:

- It needs an operator with the Console Access and Devices realms. The original
  ran for anyone who could run it. The operator is read from this installation's
  own database, also on a remote collector: the original never left its local
  database, so the command has no `--local` option and never switches to the main
  database. The operator is looked up after the arguments are read, so an
  argument error needs no realm, as it did not before.
- A run whose worker cannot report an outcome (it crashed, or its answer cannot
  be read) prints `ERROR: Unable to replay rejected samples; nothing was moved.`
  on stderr and exits 1. The original ended in a PHP fatal error and exit 255.
  Every other ending keeps the original's output, stderr line and exit code.
- The online remote collector and queue checks run in the worker, after the
  operator has been authorized, so a refusal on such a collector comes after the
  operator lookup, which reads the collector's own replicated accounts.
- An argument error (an unknown argument, or a bad `--local-data-id`) prints the
  error and help without the version line. The missing-scope error keeps it.
- Under `bin/console` and with `--json` the lines the libraries print are not
  shown, and a bad or missing scope exits 2; the shim keeps the original's
  message and exits 1.

`php bin/console kadupul:tree:add --type=tree --name=NAME [--sort-method=METHOD]`
creates a graph tree and `--type=node --node-type=header|graph|host|site --tree-id=ID`
adds a node to one, under `--parent-node=ID` or at the root. A worker saves the
tree or node through `sql_save()` and `api_tree_item_save()` and sorts the branch,
as the original did. `--list-sites`, `--list-hosts`, `--list-trees`,
`--list-nodes --tree-id=ID` and `--list-graphs --host-id=ID` print what the
options name. It needs the Console Access and Trees realms (realm 4, the one
`tree.php` needs), and what it adds is audited. `--json` prints `status`,
`database` and the new `tree_id` or `node_id`.

Known differences from `cli/add_tree.php`:

- It needs an operator with the Console Access and Trees realms. The original
  ran for anyone who could run it.
- Names and ids are bound instead of concatenated into SQL. A name with a quote
  is looked up as written, and a `--graph-id` with SQL after the number is
  refused with the `No such graph-id` line; the original read it as SQL.
- A tree that cannot be saved prints `ERROR: Failed to create the tree.` on
  standard error and exits 1. The original printed `Tree Created` with an empty id.
- An argument error prints the error and help without the version line.
- `--quiet` reaches `bin/console` as `--no-headers`, because the console already
  defines `--quiet`. Under `bin/console` an unknown `--type` exits 2; the shim
  keeps the original's message and exits 1.
- A `--sort-method` that is not one of the four saves a node with inherited
  sorting, as the original did; a tree still refuses it.

`php bin/console kadupul:graph:add --graph-type=cg|ds --graph-template-id=ID --host-id=ID`
creates a graph from a graph template (`cg`), or one graph for each data query
index that `--snmp-field`, with `--snmp-value` or `--snmp-value-regex`, selects
(`ds`, with `--snmp-query-id` and `--snmp-query-type-id`). A data query the
device does not have yet is associated with it and run once, with
`--reindex-method` (0 to 3, or none, uptime, index or fields). `--input-fields`
gives a template graph's custom data, `--graph-title` a title, and `--force`
creates a template graph the device has already. `--list-hosts`,
`--list-graph-templates` (with `--host-template-id`), `--list-input-fields`,
`--list-snmp-queries`, `--list-query-types`, `--list-snmp-fields` and
`--list-snmp-values` print what the options name. A worker creates the graph with
`create_complete_graph_from_template()` and pushes its data sources to the
poller, as the original did; the other steps only read. It needs the Console
Access and Graphs realms (realm 5, the one `graphs_new.php` needs), and what it
creates is audited. `--json` prints `status`, `database` and each graph's result,
id and data sources.

Known differences from `cli/add_graphs.php`:

- It needs an operator with the Console Access and Graphs realms. The original
  ran for anyone who could run it.
- Ids, fields and values are bound instead of concatenated into SQL. They are
  still found as PHP found them: an id must be the canonical spelling of an
  array key (`07` and `7.0` are unknown), a value matches by loose equality
  (`1.0` finds `1`), and `0` or an empty value is not checked.
- An unknown device is refused before a data query is associated with it. The
  original wrote a `host_snmp_query` row for it, ran the query, and only then
  reported the device.
- An option the script does not know prints `ERROR: Invalid Argument` and the
  help, where `getopt()` skipped it. An argument error prints the error and help
  without the version line.
- A write that fails after the script has begun prints what was done, then
  `ERROR: Failed to create the graph.` on standard error and exits 1. The
  original ended with an uncaught exception (exit 255) where the poller cache
  could not be written.
- An empty word in `--input-fields` is reported as an unknown input field; the
  original stopped with a `ValueError` for a template that has input fields.
- When several options are wrong, the order the errors are reported in may
  differ from the order `getopt()` reported the options in.
- `--quiet` reaches `bin/console` as `--no-headers`, because the console already
  defines `--quiet`. Under `bin/console` an unknown `--graph-type` exits 2; the
  shim keeps the original's message and exits 1.

### Package signing

`php bin/console kadupul:package:sign <package> [<output>]` signs an unsigned or
Cacti-signed `.xml.gz` template package: each file over its decoded bytes, then
the package XML as `import_read_package_data()` rebuilds it. It embeds the
signing key's public key and writes gzip output, replacing the input when no
output path is given. A replaced package keeps its file mode with group and
other write and all execute bits removed; a new output file takes its mode from
the signing process's umask but never gets group or other write. The web server
user must be able to read the package for the installer to import it, so sign
with umask 022 or chmod the file afterwards. The private key is read only from
`KADUPUL_PACKAGE_SIGNING_KEY`, as PEM or base64 DER, and is never printed:

```sh
KADUPUL_PACKAGE_SIGNING_KEY="$(security find-generic-password -s kadupul-package-signing -a kadupul -w)" \
  php bin/console kadupul:package:sign install/templates/Apache_Webserver.xml.gz
```

Installations accept the Kadupul key (DER SHA-256
`7a9479b973d128752276d80b903ac2715a96fcab8b2ef2c58ac43bb09f59fc60`) as a
built-in key beside Cacti's, so Cacti-signed packages keep importing. The
command prints the signing key's fingerprint and warns when it is not the
Kadupul key. Keys below 2048 bits are refused, as the importer rejects them.

### Device statistics reset

The Inventory list offers a Clear device statistics confirmation at
`/inventory/devices/clear-statistics`. Its Symfony Form and Twig page dispatch
`ClearDeviceStatistics` through the `DeviceStatistics` port. The legacy adapter
reuses the isolated bulk worker's permission locks, bounded selection and stable
configuration revisions. Live counter changes do not invalidate confirmation.

The reset writes only response-time measurements, poll counts and availability,
using the legacy defaults. It preserves graph/data ownership, historical samples,
device identity and enabled state. Each write checks device and collector identity.
Remote collectors must be online; the primary transaction rolls back on error,
but remote writes can survive a later failure. The UI reports an uncertain outcome
in that case. A poller may immediately record new statistics after a successful
reset; zero counters are not a persistent invariant. Legacy bulk action callbacks
run once for the selection using action 5, followed by normal cache invalidation.


### Device template synchronization

`/inventory/devices/sync-template` confirms a bounded selection through Symfony
Form/Twig and dispatches `SynchronizeDeviceTemplates` through the
`DeviceTemplateSynchronization` port. It reuses the bulk worker's authorization,
visibility, identity revisions and collector preflight. Current template definitions
are locked before legacy synchronization adds missing graph/data-query associations
and removes unused graph associations. Devices without a template are skipped.
Existing graph/data records are retained; legacy automation may create new graphs.
Primary and remote associations are verified before primary commit. Remote changes
may survive a later failure, which returns the existing uncertain-outcome response.
Action 7 and template-change callbacks retain legacy semantics. LTS is unchanged.


### Bulk location and polling options

`/inventory/devices/options` uses explicit field selectors, a Symfony form and
`ChangeDeviceOptions` through the `DeviceOptions` port. `DeviceOptionsChange`
rejects unsupported fields and validates selected polling values with the existing
domain rules. Unchecked values are retained; an explicitly selected empty location
clears it. Confirmation revisions include all supported options. The isolated
worker rechecks authorization, writes the entire primary selection transactionally,
refreshes polling configuration and invokes legacy action 4. Remote outcomes are
verified and failures report uncertainty because remote writes are not distributed
transactions. Bulk site, template and collector assignments and bulk SNMP settings
are described in the sections below.


### Bulk site, template and collector assignments

`/inventory/devices/assign/{kind}` uses a Symfony choice form backed by
`AssignDevices`, `DeviceBulkAssignment` and the `DeviceBulkAssignments` port. The
worker authorizes and revision-checks the complete selection before effects, locks
the target and participating collectors, and keeps primary writes transactional.
Site/template unassignment is explicit. Template changes preserve existing graphs;
collector moves use the same transfer adapter as single-device assignment, including
destination verification and old-collector cleanup. Old collector copies remain
available until primary ownership commits, including when a later device in a batch
fails. Cleanup runs after that commit, reacquires authorization and site/device/collector
locks, confirms ownership has not changed again, and verifies removal before
reporting success.
An unchanged positive template is reapplied to repair missing associations; site
and template assignments preserve the remote enabled state captured at preflight.

Remote writes are not distributed transactions. A failure before primary commit
can leave destination copies while primary ownership and old copies remain intact.
A cleanup failure after commit retains the confirmed destination ownership and may
leave old copies. Both outcomes report failure: inspect every selected device and
use the existing Full Sync/recovery workflow to reconcile collector state before
retrying. Deploy the worker and shared adapter together after draining in-flight
assignment requests. No schema change is required; application rollback restores
the prior worker behavior and does not undo collector effects already delivered.


### Bulk SNMP settings

`/inventory/devices/snmp` uses explicit per-field checkboxes with
`ChangeDevicesSnmp`, `DeviceBulkSnmpChange` and the `DeviceSnmpSettings` port.
An untouched submission is rejected before worker startup. Unchecked settings and
credentials retain each device's stored values, including when the selected SNMP
version changes. This matches legacy bulk field selection; the single-device editor
keeps its distinct complete-form contract. Explicit replacement affects only checked
credential fields. Stored secrets never leave the isolated worker.

Public SNMP settings participate in selection revisions. The worker resolves and
validates the complete selection before writes. It owns remote batch transactions,
checks that the exact primary and collector sessions use persistent InnoDB tables
for every SNMP/cache mutation participant, rejects unsupported engines before writes,
updates all primary host rows before remote effects, rebuilds polling caches through
`push_out_host`, and verifies every copy. A later precommit failure rolls back primary
and active collector transactions. The primary commits first; a later collector
commit failure reports an uncertain outcome and may require Full Sync/recovery.
This is not a distributed transaction. Failure pages retain empty password controls.

Deploy the form, domain command and worker together after draining in-flight bulk
requests; older bulk forms without explicit selections fail validation. No schema or
dependency changes are required. Code rollback cannot undo committed credentials.


### Device graph-template associations

`/inventory/devices/{id}/associations/graph` uses Symfony Form/Twig and the
`ChangeDeviceAssociation` use case through `DeviceAssociationStore`. Revisions cover
the current associations and assignment identity. Only eligible non-query graph
templates can be added. The worker rechecks visibility and locks the device and
association rows, preserves automation/plugin hooks on addition, verifies primary
and remote state and retains existing graphs on removal. Primary rollback cannot
undo remote or automation side effects; failures require inspection before retry.


### Data-query associations and reindex settings

`/inventory/devices/{id}/associations/query` extends the association use case with
query addition, removal and reindex-method changes. Revisions include methods and
SNMP availability; uptime reindex is unavailable when SNMP is disabled. The worker
uses the existing data-query APIs and verifies the stored association/method on
both collectors. Removal confirms query cache and reindex-state cleanup while
retaining graphs. Discovery follows device availability; saving an association is
not evidence that a live discovery completed. Explicit diagnostic actions are a
separate workflow.


### Device maintenance

`/inventory/devices/{id}/maintenance` uses `MaintainDevice` and a `DeviceMaintenance`
port for reindex-all, query reload/diagnostics, polling cache refresh, debug controls
and connectivity. Symfony owns forms, authorization, CSRF and escaped output. The
isolated worker rechecks device/query revisions and collector availability. It
redacts stored credentials from bounded plain-text diagnostics and does not report
false query results or disabled devices as completed reindex operations. Debug
settings are updated with locking and verified on affected collectors. Primary
rollback cannot undo remote effects or external probes.

### Device tree and report placement

Inventory now coordinates bounded device selections through `PlaceDevices`. Destination catalogs and writes belong to Graphing and Reporting contracts. Their legacy adapters enforce ownership and realm permissions, reject another user's tree edit lock and invalid branches, preserve existing placements, and verify additions. The isolated worker rechecks device authorization and revisions under site-before-device locks, invokes legacy action hooks, and commits the primary transaction only after confirmation. Plugin side effects may survive a rollback; failures must be inspected before retrying.

### Legacy device entry and menus

`host.php` now boots the Symfony kernel using the same base-path preserving bridge as Sites. The framework rechecks authentication and realm access. List/edit/create/export links translate to typed routes; old GET association and maintenance links only open fresh forms. Every old POST returns 409 without interpreting serialized selections or executing a mutation. Unsupported legacy actions return 405. Location suggestions now query only authorized devices, with explicit bounded search rather than the global `cur_device_id` session filter.

The list retains collector/template/exact-location filters and the core not-up status filter. Legacy sort columns other than name/hostname are rejected rather than silently ignored. CSV compatibility intentionally uses the bounded public-data export; it never exports SNMP credentials or unrestricted host rows.

Applying already configured device automation rules is available through a Symfony confirmation and `ApplyDeviceRules`, with rule execution owned by the Automation adapter. Device Rules administration is described under Automation template administration; graph and tree rule authoring remain later migrations. Existing mutating hooks remain in the isolated workers. Legacy UI injection hooks (`device_top`, `host_edit_*`, `device_edit_*`, `device_filters`, `device_sql_where`, `device_display_text`, `device_table_*`, `device_change_javascript`) and custom `device_action_array`, `device_action_prepare` and `device_action_execute` hooks no longer run on core device pages. Plugin-owned pages are outside this queue; plugin authors must provide their own routes or a typed Symfony extension before relying on the new core UI. This is a main-only compatibility change and must be reviewed before release.
### Palette CSV spreadsheet safety

Palette downloads mark every operator-controlled name and hex cell as literal
spreadsheet text with a leading apostrophe, following the device exporter.
The downloaded schema is `name,hex,kadupul_literal_v1`; each marker cell must be
`1`, and both text cells must carry that prefix. The importer validates the
complete recognized marker before removing exactly one apostrophe from each
cell, preserving original apostrophes, quotes, newlines and machine values.
Unsupported versions or malformed marked rows fail before any writes.

Ordinary two-column `name,hex` imports remain literal and never lose a leading
apostrophe. Existing external consumers of palette downloads must allow the
new marker column and literal prefixes; plain CSV readers see the prefixes.
The import form accepts both downloaded exports and ordinary legacy files.
### VDEF administration

VDEF listing, create/edit, item create/edit/delete/reorder, and bulk duplicate/delete
now use Symfony routes, Forms and Twig. The catalog preserves graph/template usage
counts and nested VDEF references; the editor preserves item type/value/sequence
and previews nested VDEF expressions. Mutations require console access and the
VDEF realm, recheck account/policy/console and VDEF realm grants inside the write
transaction, and use CSRF tokens plus revision checks to reject stale forms.
Deletion refuses definitions referenced by graphs, graph templates or other VDEFs.
The old `vdef.php` URL redirects safe GET navigation to the Symfony routes and
rejects posted actions; legacy procedural VDEF functions remain available to
graph rendering.

### GPRINT preset administration

The GPRINT preset list, editor and delete confirmation use Symfony routes under
`/graphing/gprint-presets`, Forms and Twig. `gprint_presets.php` forwards to the
legacy route, which redirects safe GET navigation and refuses posted forms.
A request without filters keeps the user's saved list filters, and `clear=1`
resets them. Access and writes need console access and realm 5, rechecked inside
the write transaction, as for Colors. Names and format text keep the legacy
50-character limit and are stored as entered. Edits and deletes carry a revision
and refuse stale forms. A selection holds at most 100 presets.

The legacy page only disabled the checkbox of a preset in use; the server now
refuses to delete a preset that any graph or graph template item references.
That check locks the referencing rows, but there is no native foreign key or
trigger for `graph_templates_item.gprint_id`, so an item inserted by another
writer after the check commits can still reference a deleted preset. The CDEF
reference contract does not cover GPRINT.

### Color template administration

The color template list, editor, color items and the delete, duplicate and
sync actions use Symfony routes, Forms and Twig under
`/graphing/color-templates`. They live in the Graphing module beside the
palette colors the items reference. `color_templates.php` and
`color_templates_items.php` forward to two legacy routes, which redirect safe
GET navigation and answer 409 to posted forms. Every route needs console access
and realm 5, rechecked inside each write transaction. Names keep the
255-character limit, counted in characters, and are stored as entered.

Name edits, item edits and removals, item order and every bulk action carry a
revision and refuse stale forms. A selection holds at most 100 templates, or
10 for sync. A template that an aggregate graph or aggregate template uses
keeps at least one color: `push_out_aggregates()` divides by the color count,
so removing its last item is refused. The
legacy list disabled the checkbox of a template used by an aggregate template,
which also hid duplicate and sync; every row is now selectable, and the server
refuses to delete a template that an aggregate graph or aggregate template
references. That check locks the referencing rows, but neither aggregate item
table has a foreign key, so an aggregate saved by another writer after the
check commits can still reference a deleted template.

Sync calls the legacy `push_out_aggregates()` through
`bin/legacy-color-template-sync.php`, one worker per template, for the
aggregate templates and the non-propagating or untemplated aggregate graphs
the legacy action pushed out. Each worker rechecks the account and realms,
locks the template and its items, refuses a template changed since the
confirmation, and commits all of its aggregates or none. As before, the action
stops at the first failed template; earlier templates stay committed. A worker
may run for 120 seconds, so no new worker starts once a request has spent 180
seconds; the page lists the templates left unsynchronized.

### RRD check

The RRD check list, its search, age and row filters, and the purge action use
Symfony routes and Twig under `/utilities/rrd-check`. Every route requires
console access and the Utilities realm (15). Purging is a confirmation form
posted with a CSRF token; it rechecks the account and both realms with locking
reads and deletes the rows in one transaction. It uses `DELETE`, not the
legacy `TRUNCATE`, because `TRUNCATE` commits implicitly and would release the
authorization locks before removing rows. The old `rrdcheck.php` URL forwards
GET navigation, sends `action=purge` to the confirmation form and answers 409
to posted forms. The poller still writes the table through `lib/rrdcheck.php`.

### CDEF administration

The CDEF list, editor, item editor and the duplicate and delete confirmations
use Symfony routes, Forms and Twig under `/graph-definitions/cdefs`. Every route
requires console access and the Presets realm (14); writes recheck the
account and both realms with locking reads inside their transaction. Each form
carries a revision of the definition and its items, and a stale form is
refused. `cdef.php` forwards GET navigation, maps the old edit, item and item
removal links, and answers 409 to posted forms after authorizing them. A list
visit without filters keeps the user's saved filters, and `clear=1` resets them.

The item type is chosen with a separate GET selector that reloads the value
choices; it is not part of the saved form, because function, operator and CDEF
values share numbers. An item that references another CDEF locks every CDEF
row before checking for a cycle, so two writers cannot close one between them.
Items move one place at a time; drag-and-drop ordering is not available.
Duplication copies all selected definitions in one transaction instead of
leaving a partial copy on failure.

Deletion uses `LegacyCdefDeletion` and the native reference readiness check
from the CDEF reference contract (`docs/cdef-reference-integrity.md`). The store
passes an admission callback that runs first inside the contract's transaction:
it rechecks the actor, the revisions and every graph, template, aggregate and
nested reference under lock. The contract's own checks and triggers remain the
final guard. Writes, including deletion, need the primary collector.

### Permission denied page

`permission_denied.php` forwards to `/app.php/permission-denied`, which renders
in place, so the many pages that redirect there keep working. The route needs a
signed-in account and no realm; an anonymous request is sent to `login.php`.
The `custom_denied` hook, the Referer check and the version line run in the
console's native browser worker (`bin/legacy-permission-denied.php`), so the
hook keeps its name, argument and strict `OPER_MODE_RESKIN` comparison, and
`validate_redirect_url()` still decides the Return link. A reskinned page is
returned as printed, under the native CSP its
nonces match. Otherwise an AJAX request gets the 401 text of
`raise_ajax_permission_denied()` and a page request gets the Twig page, which
uses the existing gettext messages and moves the history-back handler to
`frontend/permission-denied.ts`, built to `include/js/app/`. Status stays 200
for the page.

The page no longer loads the legacy header bundle, so `page_head` and the
`global_session.php` footer hooks do not run there, as on About. Output a
`custom_denied` hook prints without asking to reskin is dropped. A failed
worker answers 503, and a schema mismatch keeps the installer redirect.

### Graph rule settings

The settings of a graph rule (`automation_graph_rules.php?action=edit`: name,
Data Query, Graph Type and Enable Rule) use Symfony routes, Forms and Twig at
`/automation/graph-rules/new` and `/automation/graph-rules/{id}/edit`. The
Device Selection and Graph Creation Criteria items and the matching device and
graph previews stay on the legacy page, which shows the settings read-only and
links to the new editor. The rule list and its bulk actions are Symfony routes
too; see below. Both routes
require console access and the Automation realm (23) through the reviewed
`AutomationTemplateAccess` check before anything is read. Saves recheck the
account and both realms inside their transaction, need the primary collector,
lock the rule row, take shared locks on the Data Query and Graph Type, and are
audited. The form carries a revision of the rule's columns; criteria items are
not part of it and are never written by the new editor.

`lib/api_automation.php` creates graphs from enabled rules using
`graph_type_id` as an `snmp_query_graph` row of the rule's Data Query, so the
store refuses a Graph Type that does not belong to the chosen Data Query.

Differences from legacy:
- A rule is created in one step with its Data Query and Graph Type; legacy
  created it with Graph Type 0 and asked for the type afterwards. A rule must
  name an existing Data Query and one of its Graph Types.
- Changing the Data Query or Graph Type no longer saves immediately through
  `?action=qedit`; the choice is saved with the form. Graph Types are grouped
  by Data Query, so the form needs no script. `qedit` and an old settings form
  posted again answer 409 with `Cache-Control: private, no-store` without
  saving; `automation_change_query_type()` is removed.
- The name must be single-line text of at most 255 characters and is trimmed.
- `automation_graph_rules.php?action=edit` without an ID redirects to the new
  editor, and an unknown ID returns to the list with "Rule not found." instead
  of rendering an empty form.

#### Graph rule criteria

`/automation/graph-rules/{id}/criteria` lists a rule's Device Selection and Graph
Creation criteria in the order the poller evaluates them. Device Selection criteria
are added, edited, moved and deleted there through Symfony forms; Graph Creation
criteria, the matching previews and the single-rule `remove` stay on the legacy
page, which the criteria page links to. The record is
`docs/migrations/automation-rule-criteria.md`; writes are audited
(`automation.rule_criteria.create`, `.edit`, `.move` and `.delete`), scoped to the
rule and kind, refuse stale forms and run in a primary-collector transaction.

#### Graph rule list and bulk actions

The list is the shared administration list at `/automation/graph-rules`
(`AdministrationListController`). For this screen it links Create to the
Symfony editor, links each name to the criteria on
`automation_graph_rules.php?action=edit&id=`, and carries a selection column
inside a GET form. Its buttons open
`/automation/graph-rules/actions/{delete,duplicate,enable,disable}` with
`ids[]`. The confirmation page lists the selected names and posts a Symfony
form with the selection, one revision per rule and a CSRF token; duplication
adds the title format.

`automation_graph_rules.php` without an action now redirects to the list,
carrying bookmarked `filter`, `rows`, `page` and sort values, which the list
validates. A post of the old bulk form (`action=actions`) answers 409 with
`Cache-Control: private, no-store` and writes nothing, like an old settings
form. The criteria editor, item moves, item removal and the single-rule
`remove` action are unchanged.

Authorization: console access and the Automation realm (23) are resolved
before the selection is parsed or any rule is read. The writes run through
`AuditedPrimaryWrite` (`automation.graph_rule.delete`, `.duplicate`,
`.enable` and `.disable`), so the account and realm are rechecked inside the
transaction, the primary collector is required and the audit event names only
the rule IDs. Responses are `private, no-store`. The page had no plugin hooks.

Compared with the legacy page (`automation_graph_rules_form_actions()` and
`duplicate_automation_graph_rules()`):

- Delete removes the rules, their Graph Creation Criteria
  (`automation_graph_rule_items`) and their Device Selection Criteria
  (`automation_match_rule_items` with `rule_type` 1), with a fixed number of
  statements.
- Duplicate copies the name through the title format, the Data Query and the
  Graph Type, starts the copy disabled and copies both kinds of criteria with
  one `INSERT ... SELECT` each, as legacy did. The default format is
  `<rule_name> (1)`.
- Enable and disable set `enabled` to `on` or empty for every selected rule in
  one statement; a rule that already has the value is not an error.
- Each action locks the selected rules, checks every revision and runs in one
  transaction.

Differences from legacy:

- Legacy bulk delete removed `automation_match_rule_items` by rule ID without
  `rule_type`, so a tree rule with the same ID lost its Object Selection
  Criteria. The new action removes only `rule_type` 1 items. The single-rule
  `remove` action already filtered on `rule_type`.
- A selection holds 1 to 100 rules. No selection is a 400 with a message, not
  a silent return to the list. IDs must be plain decimal integers within the
  column range.
- A rule changed or removed after the confirmation page was opened stops the
  whole action with 409 or 404. The revision covers the rule's ID, name, Data
  Query, Graph Type and enabled state, not its criteria.
- The `<rule_name>` token is the same in every language. Legacy translated the
  default format, and a translated token was then never replaced. Every new
  name must be 1 to 255 characters and the format must be single-line text;
  legacy let the database truncate or reject the result.
- After a successful action the browser returns to the list without a notice.
- The list has no Data Query or Status filter and keeps the other differences
  of the shared administration lists: no saved filter preferences, no total
  count, and an ID column. A bookmark with those filters opens the unfiltered
  list.
- On a remote collector the action route is not served, like the editor
  routes; the list itself still is.

`duplicate_automation_graph_rules()` stays in `lib/api_automation.php` for
plugin callers. The `AUTOMATION_ACTION_GRAPH_*` constants are kept.

Verification: `GraphRuleStoreTest` (each action against an SQLite schema with
the real columns, tree rule items kept, statement counts at 2 and 50 rules,
rollback on an unconfirmed delete or insert, refusals before any write, audit
outcomes), `GraphRuleRoutesTest` (401, 403, 400, 404, 409, 422, 502,
subdirectory base path, French, offline collector),
`AdministrationListRoutesTest` (selection form and links) and the
`automation_template_http.py` run (legacy forwarding and the 409 refusal on
MariaDB).

Rollback: reverting the change restores the legacy list and bulk form. The
actions store nothing new, so no data needs restoring.

### Tree rule settings

The settings of a tree rule (`automation_tree_rules.php?action=edit`: name,
tree, sub-tree item, leaf type, graph grouping style and Enable Rule) use
Symfony routes, Forms and Twig at `/automation/tree-rules/new` and
`/automation/tree-rules/{id}/edit`. The Object Selection and Tree Creation
Criteria items and the matching object previews stay on the legacy page, which
shows the settings read-only and links to the new editor. The rule list and its
bulk actions are Symfony routes too; see below. Both routes require console access and the Automation realm (23)
through the reviewed `AutomationTemplateAccess` check before anything is read.
Saves recheck the account and both realms inside their transaction, need the
primary collector, lock the rule row, take shared locks on the tree and the
sub-tree header, and are audited. The form carries a revision of the rule's
columns.

The sub-tree item must be `[root]` or a header (no device, no graph) of the
chosen tree, the items `grow_dropdown_tree()` offered. The form groups the
headers by tree, so it needs no script.

Changing an existing rule's leaf type to Device removes its criteria on graph
(`gtg.`) and graph template (`gt.`) columns, as
`automation_change_tree_rule_leaf_type()` did, in the same audited transaction
as the settings. The form asks for this with a "Remove graph-based criteria"
checkbox; without it a save that would remove criteria is refused with their
count.

Differences from legacy:
- The leaf type was saved immediately through `?action=change_leaf` after a
  browser dialog; it is now saved with the form, and `change_leaf` and an old
  settings form posted again answer 409 with `Cache-Control: private,
  no-store` without saving. `automation_tree_rules_change_leaf()` is removed;
  the shared `automation_change_tree_rule_leaf_type()` in `lib/api_automation.php`
  is kept for plugin callers.
- Legacy removed `automation_match_rule_items` rows by rule ID without their
  `rule_type`, so a graph rule with the same ID lost its graph-based Device
  Selection Criteria too. The new editor removes only the tree rule's own
  (`rule_type` 3) match items. The shared legacy function is unchanged.
- A rule is created in one step with all its settings. The tree and the
  sub-tree header must exist and match, the leaf type must be Graph or Device
  and the grouping style Graph Template or Data Query Index, and the name must
  be single-line text of at most 255 characters and is trimmed.
- `automation_tree_rules.php?action=edit` without an ID redirects to the new
  editor, and an unknown ID returns to the list with "Rule not found." The page
  no longer loads `lib/html_tree.php`.

#### Tree rule list and bulk actions

The list is the shared administration list at `/automation/tree-rules`
(`AdministrationListController`). For this screen it links Create to the
Symfony editor, links each name to the criteria on
`automation_tree_rules.php?action=edit&id=`, and carries a selection column
inside a GET form. Its buttons open
`/automation/tree-rules/actions/{delete,duplicate,enable,disable}` with
`ids[]`. The confirmation page lists the selected names and posts a Symfony
form with the selection, one revision per rule and a CSRF token; duplication
adds the title format.

`automation_tree_rules.php` without an action now redirects to the list,
carrying bookmarked `filter`, `rows`, `page` and sort values, which the list
validates. A post of the old bulk form (`action=actions`) answers 409 with
`Cache-Control: private, no-store` and writes nothing, like an old settings
form. The criteria editor, item moves, item removal and the single-rule
`remove` action are unchanged.

Authorization: console access and the Automation realm (23) are resolved
before the selection is parsed or any rule is read. The writes run through
`AuditedPrimaryWrite` (`automation.tree_rule.delete`, `.duplicate`,
`.enable` and `.disable`), so the account and realm are rechecked inside the
transaction, the primary collector is required and the audit event names only
the rule IDs. Responses are `private, no-store`. The page had no plugin hooks.

Compared with the legacy page (`automation_tree_rules_form_actions()` and
`duplicate_automation_tree_rules()`):

- Delete removes the rules, their Tree Creation Criteria
  (`automation_tree_rule_items`) and their Object Selection Criteria
  (`automation_match_rule_items` with `rule_type` 3), with a fixed number of
  statements.
- Duplicate copies the name through the title format, the tree, the sub-tree
  item, the leaf type and the graph grouping style, starts the copy disabled
  and copies both kinds of criteria with one `INSERT ... SELECT` each. Legacy
  copied the same columns, item by item. The default format is
  `<rule_name> (1)`.
- Enable and disable set `enabled` to `on` or empty for every selected rule in
  one statement; a rule that already has the value is not an error.
- Each action locks the selected rules, checks every revision and runs in one
  transaction.

Differences from legacy:

- Legacy bulk delete removed `automation_match_rule_items` by rule ID without
  `rule_type`, so a graph rule with the same ID lost its Device Selection
  Criteria (#1533). The new action removes only `rule_type` 3 items. The
  single-rule `remove` action already filtered on `rule_type`.
- Legacy duplication passed each copied Tree Creation Criterion's search
  pattern through `form_input_validate()`, which flagged an empty pattern as
  a field error in the session but still saved the copy. The new action copies
  the items unchanged and sets no error.
- A selection holds 1 to 100 rules. No selection is a 400 with a message, not
  a silent return to the list. IDs must be plain decimal integers within the
  column range.
- A rule changed or removed after the confirmation page was opened stops the
  whole action with 409 or 404. The revision covers the rule's ID, name, tree,
  sub-tree item, leaf type, grouping style and enabled state, not its criteria.
- The `<rule_name>` token is the same in every language. Legacy translated the
  default format, and a translated token was then never replaced. Every new
  name must be 1 to 255 characters and the format must be single-line text;
  legacy let the database truncate or reject the result.
- After a successful action the browser returns to the list without a notice.
- The list has no Status filter and keeps the other differences of the shared
  administration lists: no saved filter preferences, no total count, and an
  ID column. A bookmark with that filter opens the unfiltered list.
- On a remote collector the action route is not served, like the editor
  routes; the list itself still is.

`duplicate_automation_tree_rules()` stays in `lib/api_automation.php` for
plugin callers. The `AUTOMATION_ACTION_TREE_*` constants are kept.

Verification: `TreeRuleStoreTest` (each action against an SQLite schema with
the real columns, graph rule match items with the same ID kept, statement
counts at 2 and 50 rules, rollback on an unconfirmed delete or insert,
refusals before any write, audit outcomes), `TreeRuleRoutesTest` (401, 403,
400, 404, 409, 422, 502, subdirectory base path, French, offline collector),
`AdministrationListRoutesTest` (selection form and links) and the
`automation_template_http.py` run (legacy forwarding and the 409 refusal on
MariaDB).

Rollback: reverting the change restores the legacy list and bulk form. The
actions store nothing new, so no data needs restoring.

### Tree settings, lock, order and bulk actions

The tree settings (name, sorting type, Publish) use `/graphing/trees/new` and
`/graphing/trees/{id}/edit`; the editing lock, the list's Up and Down buttons,
Sort Trees Ascending and Descending, and the Delete, Publish, Un-publish and
Un-lock actions use POST routes under `/graphing/trees`. Every route requires
console access, the Trees realm (4) and the account's tree permissions, as
`is_tree_allowed()` computes them, before reading the tree. Writes recheck them
inside an audited primary-collector transaction, lock the tree rows and refuse
a changed tree with 409. A changed sorting type re-sorts inheriting branches
through `bin/legacy-tree-save.php`. `tree.php` forwards its list to
`/graphing/trees`, answers 409 to the moved actions and keeps the item editor,
whose requests now check tree permissions too. See
[the batch record](migrations/trees-batch.md) for the differences from legacy
and the verification.

### Automation template administration

Device Rules (`automation_templates.php`) use Symfony routes, Forms and Twig
under `/automation/templates`: the list, the editor, moves and the delete
confirmation. Every route requires console access and the Automation realm
(23); writes recheck the account and both realms with locking reads inside
their transaction and need the primary collector, which replicates the table to
remote collectors. Edits and deletes carry a revision of the template and a
move carries a revision of the whole match order, so a stale form is refused.
`automation_templates.php` forwards GET navigation and the old edit link,
answers 405 to the old action links and 409 to posted forms after authorizing
them. A list visit without filters keeps the user's saved filters, and
`clear=1` resets them.

Discovery (`automation_find_os()`) uses the first matching template by
`sequence`, and the list shows that order with ties settled by ID. A move swaps
a template with its neighbour in the whole table, not only the filtered page,
and renumbers every template from 1, as the legacy drag and drop did. New
templates keep legacy's sequence 0, so they still match before numbered ones.
The description match is still stored through `FILTER_SANITIZE_FULL_SPECIAL_CHARS`,
because discovery compares the stored text; that filter does not encode
entities twice, so an unchanged form saves the same value. Name and OID matches
are stored as entered.

Differences from legacy: no drag and drop or AJAX filters, and a template moves
one place at a time; at most 100 templates per selection; the device template
must exist (legacy accepted any non-empty value), and a template whose device
template was deleted opens without a preselected choice instead of the first
one; the name match is limited to 255 characters and the OID match to its
60-character column (the legacy form allowed 128 for both and the server did
not check); a match the database cannot compile as a regular expression is
refused, because discovery's query then fails for every template; deleting a
template that no longer exists answers 404 instead of succeeding silently; the
list search treats `%` and `_` literally. The old page's unused graph tree
helpers are not carried over.

### SNMP Option Set editor

The SNMP Option Set editor (`automation_snmp.php?action=edit` and
`action=item_edit`) uses Symfony routes, Forms and Twig under
`/automation/snmp-options`: creating and renaming a set, and adding, editing,
deleting and reordering its entries. Every route requires console access and
the Automation realm (23), checked before any read. Writes run through
`AuditedPrimaryWrite`: they recheck the account and realm inside the
transaction, need the primary collector, lock the set row, and are audited
without credential values. Remote collectors receive the tables through the
existing full replication. Set and entry forms carry a revision, and a move
carries a revision of the set's whole order, so a stale form is refused with
409. A move swaps an entry with its neighbour and renumbers the set from 1.

`automation_snmp.php` is a forwarder to `/automation/snmp-options/legacy`. That
route checks the same access first, then redirects the old list, edit and
entry links (bookmarked `filter`, `rows`, `page` and sort values are validated
and carried to the list), answers 409 to every post and to the old move,
remove and save actions, and 400 to anything else. It reads and writes nothing.

Differences from legacy:

- Stored credentials (community, username, authentication password and
  privacy passphrase) are never sent to the browser. An edit either keeps them
  or replaces all four.
- An SNMPv1 or SNMPv2 entry needs a community, and an SNMPv3 entry needs a
  username. A v3 passphrase in use needs at least 8 bytes, and privacy needs
  authentication. Saving a non-v3 entry clears the v3 username, passphrases,
  protocols, context and engine ID, which the legacy form hid but kept.
- The port must be 1 to 65535, the timeout at most 99999999 ms and the retries
  at most 255. Maximum OIDs and bulk walk size accept only the legacy choices.
- An entry is found only within its own set; legacy did not check the pairing.
- A new entry does not prefill the default community from settings.
- There is no drag and drop; an entry moves one place at a time.

#### List and bulk actions

The list is the shared administration list at `/automation/snmp-options`
(`AdministrationListController`). For this screen it links to the Symfony
editor and carries a selection column inside a GET form, which opens
`/automation/snmp-options/actions/delete` or `.../duplicate` with `ids[]`. The
confirmation page lists the selected names and posts a Symfony form with the
selection, one revision per set and a CSRF token; duplication adds the name
format. The list shows no credentials, and neither does the confirmation.

Authorization: console access and the Automation realm (23) are resolved
before the selection is parsed or any set is read. Deleting and duplicating
run through `AuditedPrimaryWrite` (`automation.snmp_option.delete` and
`automation.snmp_option.duplicate`), so the account and realm are rechecked
inside the transaction, the primary collector is required and the audit event
names only the set IDs. Responses are `private, no-store`.

Deleting locks the selected sets, checks every revision, then removes the
entries and the sets in one transaction with a fixed number of statements.
Duplicating inserts one row per new set and copies all entries with a single
`INSERT ... SELECT`, so stored credentials are copied inside the database and
never loaded into PHP, sent to the browser or audited.

Kept from legacy: deleting a set that discovery networks use is allowed and
leaves their `automation_networks.snmp_id` pointing at the missing set. Saving
such a network in the network editor then asks for an existing set.

Differences from legacy:

- A selection holds 1 to 100 sets. No selection is a 400 with a message, not
  a silent return to the list. IDs must be plain decimal integers.
- A set renamed or removed after the confirmation page was opened stops the
  whole action with 409 or 404. The revision covers a set's ID and name, not
  its entries.
- The `<name>` token is the same in every language. Legacy translated the
  default format, and a translated token was then never replaced.
- Every new name must be 1 to 100 characters, the width of
  `automation_snmp.name`. Legacy accepted any format and let the database
  truncate or reject the result.
- A copy keeps each entry's `bulk_walk_size`; legacy reset it to the column
  default.
- After a successful action the browser returns to the list without a
  notice. Legacy showed a message after duplicating.
- The list keeps the differences of the shared administration lists: no
  saved filter preferences, no total count, and an ID column.
- On a remote collector that is offline the action and legacy routes are not
  served, like the editor routes; the list itself still is.

Verification: `SnmpOptionStoreTest` (deletion and duplication against an
SQLite schema with the real column set, statement counts, rollback, audit
contents), `SnmpOptionRoutesTest` (401, 403, 400, 404, 409, 422, 502,
subdirectory base path, French preference, offline collector, legacy
mapping), `AdministrationListRoutesTest` (selection form) and
`LegacyPageForwarderTest`. Deletion and duplication were also run once by hand
against MariaDB 10.11 with the `cacti.sql` schema; no automated test does that.

Rollback: revert the change. No schema or stored data changes, so the old
`automation_snmp.php` list works again as soon as it is restored; copies made
through the new route are ordinary sets.

### Discovery network editor

The discovery network editor (`automation_networks.php?action=edit`) uses
Symfony routes, Forms and Twig at `/automation/networks/new` and
`/automation/networks/{id}/edit`. Both routes require console access and the
Automation realm (23) through the reviewed `AutomationTemplateAccess` check
before anything is read. Saves recheck the account and both realms inside their
transaction, need the primary collector, lock the network row, take shared locks
on the referenced collector, site and SNMP Option Set, and are audited.

The form carries a revision of the columns it edits. `poller_automation.php`
writes the run state (`next_start`, `last_*`, host counts) while a discovery
runs, so those columns are not part of the revision and a save never writes
them, except that a new start time or schedule type resets `next_start` as
legacy did. `total_ips` is recomputed from the ranges on every save.

`Kadupul\Automation\Domain\DiscoveryRange` counts addresses as
`automation_get_network_info()` does for single addresses, prefixes, dotted
netmasks and wildcards; `DiscoveryRangeTest` runs the legacy function as the
oracle. `automation_networks.php` redirects the old edit links and answers 409
to an old form posted again; the unused `network_edit()` and
`api_networks_save()` are removed.

Differences from legacy:
- IPv6 ranges, `a/b/c`, and prefix lengths written as `24.5`, `2e1` or with
  spaces are refused; legacy turned an IPv6 prefix into `0.0.0.0` and truncated
  or ignored the others. A total above the `total_ips` column's 4294967295 is
  refused.
- An enabled network with an incomplete Weekly, Monthly or Monthly on Day
  schedule is refused; legacy saved it disabled with a warning. A disabled one
  is saved as before.
- The collector, site and SNMP Option Set must exist. Name, DNS servers and the
  notification fields must be single-line text within their column widths
  (legacy offered 250 characters for a 128-character name). DNS servers are IP
  addresses or host names separated by single spaces, the sender address must
  be an email address, and the start must be `YYYY-MM-DD HH:MM[:SS]` (the seeded
  network's zero date is kept). Ping retries are limited to 0–100.
- Ranges may be separated by commas and line breaks; they are stored
  comma-separated without spaces, and multi-selections in ascending order.
- The script that hid fields for the chosen schedule and ping method and the
  date picker are not carried over; every field is shown.


### Discovery network bulk actions

The Network list's Delete, Disable, Enable, Discover Now and Cancel Discovery
actions use `/automation/networks/actions/{operation}`, and
`automation_networks.php` forwards to `/automation/networks/legacy`. The
actions require console access and the Automation realm (23) before any read,
confirm the selection with a CSRF-protected form carrying a revision per
network, and write in one audited primary-collector transaction. Discover Now
runs `bin/legacy-network-discover.php`, which keeps the legacy start and
remote-collector calls, and lists each network's outcome. See
[the batch record](migrations/automation-pages-batch.md) for the differences
from legacy and the verification.

### Discovered Device actions, export and purge

The Discovered Device list's Add Device and Delete Device actions use
`/automation/discovered-devices/actions/{operation}`; Export and Purge use
`/automation/discovered-devices/export` and `/purge`. `automation_devices.php`
forwards to `/automation/discovered-devices/legacy`. Every route requires
console access and the Automation realm (23) before any read. Add Device runs
`bin/legacy-discovered-device-add.php`, which calls `automation_add_device()`;
Purge now asks for confirmation. See
[the batch record](migrations/automation-pages-batch.md).

### Data Source Profile administration

The profile list, editor, RRA editor and the duplicate and delete confirmations
use Symfony routes, Forms and Twig under `/graphing/data-source-profiles`. They
live in the Graphing module, which owns RRD integration: a profile is the step,
heartbeat, X-Files Factor, consolidation functions and archives `lib/rrd.php`
creates each RRDfile with. Every route requires console access and the Data
Source Profiles realm (9); writes recheck the account and both realms with
locking reads inside their transaction, and need the primary collector, InnoDB
tables and the eight intact reference guards from
`docs/data-source-profile-integrity.md`. A missing or modified guard refuses
every write, as it refused the legacy save and delete.

Each form carries a revision of the profile, its functions and archives, or of
the one archive, and a stale form is refused. A profile that local data sources
use keeps its step, factor, functions and archive steps and rows: the editor
shows them disabled, an omitted field keeps the stored value, and a submitted
change refuses the whole save. The legacy page only disabled the archive fields
in the browser and accepted any archive change on the server. The heartbeat
stays editable and is copied to the template and data source RRD rows, with
the warning that existing RRDfiles need `rrdtool tune`. The count of local
data sources is read after the profile row is locked, which every reference
writer's guard trigger waits for.

Deletion locks the selected profiles and the matching `data_template_data`
range and refuses the whole selection when one is in use or is the default;
the legacy action deleted the unused profiles of a mixed selection and could
delete the default. Duplication copies the selection in one transaction under
new hashes, never as the default. Marking a profile the default moves the flag;
clearing the box does not unset it, as before.

`data_source_profiles.php` forwards GET navigation, maps the old edit, RRA edit
and RRA removal links, and answers 409 to posted forms after authorizing them.
It still answers the `ajax_size` and `ajax_span` lookups with the legacy text,
now as `text/plain`, and refuses malformed or out of range numbers with 400
before any arithmetic. The Twig pages compute size and retention on the server
instead of calling them, so they no longer update while a field is edited. A
list visit without filters keeps the user's saved filters, and `clear=1`
resets them.

Other differences from the legacy page: new choices for the polling interval,
heartbeat, aggregation level and default timespan must come from the legacy
lists, while a stored value off a list stays valid; an aggregation level must
be a whole multiple of the polling interval; the X-Files Factor must be a
decimal from 0 up to but not including 1, as RRDtool requires; RRA rows must be
from 1 to 4294967295; names are limited to 255 characters, counted in
characters. A refused read-only change is recorded as a failed
`graphing.data_source_profile.edit` audit event instead of a `cacti.log`
warning. At most 100 profiles may be selected.

### Graph item input administration

The graph item input editor that `graph_templates_inputs.php` rendered uses
Symfony routes, Forms and Twig under `/graphing/graph-templates/{templateId}/inputs`.
It covers create, edit and a confirmed POST removal. The legacy page forwards
GET navigation to them and answers 409 to posted forms. Every route requires
console access and the Graph Templates realm (10) before any template is read.
A save locks the template and input, checks the form revision, confirms that
every item is a template item of the same template, pushes values out to
existing graphs, and rewrites the item set in one audited transaction on the
primary collector. Graph template and graph item editing moved separately and
have their own sections. Scope,
outcome codes, behaviour differences and rollback are in
[graph item inputs](migrations/graph-template-inputs.md).

### Template synchronization discovery boundary

Bulk template synchronization first validates and commits the primary template
associations, after confirming collector identity and required association parity.
It then runs data-query discovery outside the association transaction. Short
current-account and device-scope checks release their locks before each query.
The existing 120-second worker budget remains in force. Discovery failure or
termination can leave committed associations and partial collector effects; the
HTTP response is an uncertain outcome, and the operator must inspect the selected
devices and retry synchronization. Retrying also repairs an association missing
from a device whose discovery cache already exists. Unselected credentials,
graphs, and historical data retain their existing contracts.

Template-change and graph-template hooks remain per-device during association
updates; discovery is deferred until association commit, and the complete-selection
action-7 callback runs only after successful discovery. This ordering intentionally
changes the bulk workflow's discovery timing. Legacy callers that omit the optional
reindex dispatcher retain synchronous discovery and the void helper return contract.
Plugins execute in the trusted legacy process and may have irreversible side effects.
A database rollback cannot undo plugin, discovery, or committed collector effects.

Roll out the worker and helper together. No schema or dependency upgrade is needed.
Application rollback must restore both files together and account for in-flight
workers. It does not restore previously committed associations or collector state.
The new boundary belongs to the main-only Symfony migration; LTS callers do not
opt into it.

### Ten administration list views

The [ten-list administration slice](migrations/administration-lists-batch-10.md)
adds Symfony/Twig browsing for device, graph, data and aggregate templates; data
queries; SNMP option sets; graph and tree rules; discovery networks; and SNMP
notification receivers. The Symfony menu opens the new lists. Each list links to
existing PHP editors and bulk actions, which remain the only write paths. Search,
allowlisted sorting and bounded paging move into the new views; advanced filters,
legacy preferences and mutations are still migration work. The slice documents
count corrections, GET behavior, authorization, verification and rollback. LTS is
unchanged.

### Ten more administration and diagnostic list views

The [second ten-list slice](migrations/administration-lists-batch-20.md) adds native
Symfony/Twig browsing for users, groups, authentication domains, discovered
devices, collectors, trees, recorded RRD cleanup candidates, SNMP agent objects,
SNMP notifications and login history. These readers issue explicit DBAL queries;
they do not run legacy pages or capture their HTML. Editors and operational
actions still use the existing PHP forms. Login identity joins, tree counts,
read-only navigation, collector routing and diagnostic limitations are documented
with the verification evidence. LTS is unchanged.

### Device template editor

The editor of a device template (`host_templates.php?action=edit`: name, class,
Associated Graph Templates and Associated Data Queries) uses Symfony routes,
Forms and Twig at `/templates/devices/new`, `/templates/devices/{id}/edit`,
`/templates/devices/{id}/{graph-templates|data-queries}/add` and
`.../{item}/remove`. The list and its Duplicate, Delete and Sync Devices bulk
actions are in the next section; `host_templates.php` only forwards. Every route requires console access and the
Device Templates realm (12) through `DeviceTemplateEditorAccess`, checked before
a worker starts, and the worker repeats both checks under shared locks inside
its transaction. A request with no session, no realm, a malformed route, a form
the editor did not offer or a bad CSRF token is refused before any write; only
the read that builds the form's choices runs first.

Every read and change runs in `bin/legacy-device-template-editor.php`, the only
writer of these rows. It executes in one primary-database transaction, compares
the form's revision (a hash of the template's id, hash, name and class), saves
through `sql_save()` with the existing `get_hash_host_template()` identity, reads
the row back and commits only when the write is confirmed. Link changes check the
template and the linked record under locks, use `REPLACE`/`DELETE` as before and
verify the resulting row. The gateway starts it with a 60 second timeout,
accepts an answer only when it echoes the request's actor, action, id and nonce
and the process exited 0, and treats anything else as an unknown outcome (502
on a write, 503 with `Retry-After: 30` on a read). Each change attempt is
audited as `device-template.save`, `.link` or `.unlink`. Saving and linking
reach no remote collector, so there is no partial outcome. The bulk actions run
in the same worker and are described below.

Differences from legacy:
- The class must be one of the installation's device classes. Legacy accepted
  any non-empty text; an empty class was already refused.
- Name and class are single-line text of at most 100 and 40 characters (the
  column widths) and are trimmed.
- A graph template or data query that was not offered (already linked, or a
  graph template that belongs to a data query) is refused with 422 before a
  worker starts. Linking an already linked item changes nothing, as before.
- Removing an item that is not linked answers 404 (409 when it is unlinked
  between the page read and the write) instead of silently doing nothing. Removal needs a POST with a Symfony CSRF token; the GET shows a
  confirmation page.
- The `device_template_top` and `device_template_edit` plugin hooks print into
  the legacy page and are not run by the Symfony editor. This follows the
  recorded precedent for migrated editors: the Symfony device editor leaves
  custom plugin form fields on the legacy pages and runs only the core event
  hooks (`host_save` and the like) in its workers, and the permission denied
  and About pages record that `page_head` and footer hooks do not run on Twig
  pages. It is the open plugin-chrome gap of the Twig completion plan's Review
  Focus 1, recorded here as that plan requires. The legacy page still fires
  `device_template_top` before every action it keeps, including the redirects
  to this editor. No hook with data effects is involved: the editor's writes
  (`sql_save()` and the link tables) fire none in legacy either.
- The class labels are the installation's own, as the worker translates them in
  the installation's default language and the editor shows them as sent (a label
  with a catalog entry is translated again); legacy used the viewer's language.
- An old settings, add or remove form answers 409 without writing.

LTS is unchanged.

### Device template list and bulk actions

`host_templates.php` is a `LegacyPageForwarder` shim to
`/templates/devices/legacy`. The list is the existing Symfony list at
`/templates/devices`; its rows now carry a checkbox column and the buttons
Delete selected, Duplicate selected and Sync Devices of selected, which open one
confirmation page, `/templates/devices/actions/{delete|duplicate|sync}?ids[]=...`,
for the whole selection (1 to 100 templates). The confirmation names each
template and, for Delete and Sync, the number of devices that reference it, carries a CSRF token, the selection
and one revision per template, and posts to the same URL. GET never writes.

The list keeps the old page's three filters besides the name search: Class, Graph
Template and Devices in use. They keep the old parameter names (`class`,
`graph_template`, `has_hosts`; `-1` is All) so the old links forward unchanged;
the name search, page size, page and sort are the shared list filters. They are a
page-specific extension of the shared list filters (`ListScreen::extraFilters()`,
empty for every other list, so those keep their parameters, queries and links).
A value outside the old grammar answers 400 before any query. As on the old page
the Devices-in-use switch starts from the `default_has` setting when the link does
not name it, and the form sends an explicit `false` so an unchecked box stays
unchecked. A class matches the stored class key, a graph template matches a
device template that links it directly or through one of its data queries, and
Devices in use hides templates no device references. Two differences: the old
page's graph template choices for a chosen class compared the class with a
template id, so choosing a class emptied them; the choices are now the graph
templates the chosen class's device templates reach. The old table-prefixed sort
names (`ht.class`, `ht.id`) are forwarded to the matching columns. Saved filter
values of the old page lived in the PHP session (`sess_ht_*`) and are not read: a
bookmarked link carries its values, and a visit without them starts from the
defaults, which is the old page after Clear.

The three actions run in `bin/legacy-device-template-editor.php` as `select`,
`delete`, `duplicate` and `sync`, one worker call per action for the whole
selection (the confirmation adds one read), one primary-database transaction, with
the actor's realms rechecked under shared locks and the selected rows locked
`FOR UPDATE` in id order. Every template's revision (id, hash, name, class and the
number of devices referencing it) must still match the confirmation, so a device
attached or a template renamed after the page was shown answers 409 and nothing
is written.

- **Delete** keeps the page's rule, shown as the tip of its old checkbox column:
  "Device Templates in use cannot be Deleted. In use is defined as being
  referenced by a Device." A template is in use when any host row references it,
  including a row already marked deleted that is not purged yet. The rule is
  applied to the whole selection: one template in use keeps all of them, the
  confirmation says so and offers no Continue, and the worker refuses (422) when
  it is posted anyway. Devices are never detached; the old page's hidden
  "undo" update of `host.host_template_id` is not carried over, because the page
  never offered it for a template in use. When nothing is in use, the worker runs
  the page's statements in its order (the template, its data query links, its
  graph template links) and reads back that none of them remains. `host` has no
  index on `host_template_id`, so a device attached between the check and the
  commit cannot be locked out without scanning the table; the revision, which
  includes the device count, narrows that window to the transaction, as in the
  old page. Known race, deferred: a device saved with this template by a
  concurrent request can commit after the delete's check, leaving a host that
  references a deleted template. The legacy page had the same gap. Closing it
  needs an index (or a foreign key) on `host.host_template_id`, a schema change
  that belongs in its own PR and is not part of this migration slice.
- **Duplicate** calls `api_duplicate_device_template()` for each selected
  template, so the copy's hash, columns and links come from the one existing
  implementation. Each new name is computed first (`<template_title>` replaced by
  the source name) and the whole request is refused before any write when a name
  is empty or over 100 characters. Each copy is read back (name, class and link
  counts) before commit.
- **Sync Devices** calls `api_device_template_sync_template()` for each selected
  template: the only push-out, in `lib/api_device.php`, unchanged. The worker
  first checks the revisions in its locked transaction and commits it, then runs
  the push-out in autocommit as the old page did, so the SNMP discovery and
  collector connections it makes do not hold the poller's device rows. The action
  therefore is not atomic: a failure (502, unknown outcome) can leave earlier
  devices synchronized and a collector may already have the change; repeating is
  safe (it is idempotent) and a Full Sync repairs a collector. Its timeout is 600
  seconds (60 for the other actions); the web server's own request limit, which
  the worker does not control, must allow it: set the web server and PHP-FPM
  request limits (for example `max_execution_time`, `request_terminate_timeout`,
  the proxy read timeout) to at least 600 seconds for this route, or Sync may be
  cut off (the outcome is then unknown, and repeating is safe). The old page also ran Sync inside the request. A collector that is down raises the
  library's "poller down" warning; the worker counts the distinct collectors and
  the page shows the number instead of returning to the list.

Every attempt that reaches the worker is audited once per template as
`device-template.delete`, `.duplicate` or `.sync` under one correlation id,
refusals included; a request the controller refuses first (no session, no realm,
bad selection or token) is not, as for the editor. A secondary
collector refuses all of these. The controller refuses a missing session or
realm, a missing, repeated-only, malformed, out-of-range or oversized selection
(400), a bad token, an extra field or a selection that is not the URL's (422)
before any write; an unreachable worker on the read is 503 with `Retry-After`,
and an unknown write outcome is 502.

Differences from legacy:
- Delete, Duplicate and Sync need a confirmation with a CSRF token and the
  revisions; the old serialized `selected_items` form answers 409 on the shim.
- A template that no longer exists is 404 for the whole selection; legacy
  skipped it silently (duplicate) or deleted nothing for it.
- A delete of a template in use is refused on the server. The old page only
  disabled the checkbox of such a row; its back end detached the devices when a
  request named the template anyway.
- The title format must be single-line text of at most 255 characters and give
  names of at most 100 characters; legacy truncated or failed on the column.
- The old filters Class, Graph Template and Devices-in-use are not offered by
  the Symfony list (it filters on name, page size and sort), so the shim drops
  them when it forwards. They are a decision for the list batch.
- The `device_template_top` plugin hook, which printed into the legacy page,
  does not run (the recorded Twig-page precedent above). Hooks inside the
  library functions, such as `add_graph_template_to_host`, still run in the
  worker.
- Selection is limited to 100 templates at a time, as the other native lists.

Rollback: revert restores the PHP page; rows written by either path stay valid.
Rollback does not undo a delete, duplicate or sync that was already made.

### Aggregate template bulk Delete

The aggregate template list at `/templates/aggregates` has a checkbox column and a
Delete selected button that opens one confirmation page,
`/templates/aggregates/actions/delete?ids[]=...`, for the whole selection (1 to 100
templates). The list link "Bulk actions and advanced filters" is replaced by the
native button, and Create and the template names open the Symfony editor (next
sections). The confirmation names each
template with the number of aggregate graphs that use it, carries a CSRF token, the
selection and one revision per template, and posts to the same URL. GET never
writes.

Delete runs in `bin/legacy-aggregate-template-editor.php` as `select` and `delete`:
one worker call per action for the whole selection (the confirmation adds one
read), one primary-database transaction, the actor's console and Aggregate
Templates (realm 5) realms rechecked under shared locks and the selected rows
locked `FOR UPDATE` in id order. Each template's revision (its columns and the
number of `aggregate_graphs` rows that name it) must still match the confirmation,
so a template renamed, or an aggregate graph created from or detached from it,
after the page was shown answers 409 and nothing is written. A template that no
longer exists answers 404.

The worker runs the statements the Delete branch of `aggregate_form_actions()` ran, in their order: the
template row, its `aggregate_graph_templates_item` rows, its
`aggregate_graph_templates_graph` row, then the aggregate graphs that used it are
detached (`aggregate_template_id = 0, template_propogation = ''`), not deleted. It
reads back that none of the four remains and audits every template of the attempt
(`aggregate-template.delete`). Legacy had no in-use rule and no duplicate action,
so neither exists here. Differences from the old page: a selection that names a
template that no longer exists is refused instead of silently skipped; the
confirmation shows how many graphs will stop following a template; Delete with
nothing selected is a 400 instead of message 40. Known race, deferred: an
aggregate graph created from a template by a concurrent request after the check
can commit after the delete, leaving a graph that names a deleted template; the
legacy page had the same gap and the table has no foreign key.

Only the worker deletes aggregate templates. `aggregate_templates.php` is a
`LegacyPageForwarder` shim (see "Aggregate template legacy page"): its Delete
dropdown, confirmation and confirmed submission are gone with the old list, and a
posted form answers 409 without a write.

### Aggregate template editor worker

`bin/legacy-aggregate-template-editor.php` also serves the two actions the
Symfony editor page needs, `find` and `save`; the page that calls them is the
next section.

`find` returns what the editor shows in one snapshot, with the actor's console
and Aggregate Templates (realm 5) realms rechecked under shared locks: the
template (or none for a new one), its revision, the graph templates to choose
from, and, once a graph template is chosen, the items of that graph template
with how the template aggregates each, the color templates, the choices for
Graph Type, Totaling, Total Type and Reorder Type, and the graph configuration
fields. Those fields are the `$struct_graph` definitions of the legacy form
(29 of them: label, description, kind, options, length, default) with the
template's own value where it overrides and the graph template's value where it
does not, so the page keeps no copy of them. The values the template stored as
HTML entities (`aggregate_validate_graph_params()` escapes them) are returned as
the text the old form displayed.

`save` runs the logic of `aggregate_form_save()` for the template, its graph
parameters and its items, with the library validators
(`form_input_validate()`, `aggregate_validate_graph_params()`,
`aggregate_graph_validate_request_items()`) and writers (`sql_save()`,
`aggregate_graph_items_save()`), and then `push_out_aggregates()` for the
template, all in one primary-database transaction. The push-out is the library
function, not a copy. An existing template's revision (its row, its graph
parameter row and its item rows) must match the form's, locked `FOR UPDATE`,
or the answer is 409. Every refusal happens before a write: values outside the
form's choices, a value longer than its column (read from
`information_schema`, so there is no second list of widths), an override the
form does not define, a checkbox given text or a textbox given a flag, an item
the graph template does not have, and another graph template than the
template's own. What was stored is read back before the push-out and the commit.

Intentional differences from the old page, each pinned by a test:

- A changed template that no aggregate graph uses has nothing to regenerate and
  is saved as a success (`graphs` is 0). The old page saved it and then
  reported the regeneration as failed, because `push_out_aggregates()` returns
  false when there is nothing to push out; the worker does not call it then.
- A push-out that fails for an aggregate graph that has the template rolls the
  whole save back and answers `regeneration_failed`. The old page kept the saved
  template and reported the failure, leaving graphs and template out of step.
- Unticking Skip or Total on an item, with nothing else changed, is saved and
  pushed out. The old page compared only the fields the form had posted, and an
  unticked box posts nothing, so the change was lost.
- The first refusal stops the save before any write. The old page could save the
  template row and then refuse its graph parameters.
- An existing template's graph template cannot be changed through the worker;
  the old form disabled that field and a forged post could change it.
- A name must have 1 to 64 characters after trimming (the column is
  `varchar(64)`; the old form allowed 255 and the database truncated it), and a
  prefix at most 64 on one line.

A save audits as `aggregate-template.save` per attempt, including refusals. The
worker reaches no remote collector, so a save has no partial outcome.

### Aggregate template editor page

The editor of `aggregate_templates.php` is served by Symfony and Twig at
`/templates/aggregates/new` (step 1), `/templates/aggregates/new/{graphTemplateId}`
(step 2) and `/templates/aggregates/{id}/edit`. The list's Create link and its
template names open these routes, and an old bookmark of `aggregate_templates.php`
forwards to them.

A new template takes two native steps. Step 1 is a plain GET form with the
graph templates to choose from and a Continue button; it writes nothing, needs
no token and no script (the old page submitted the form from a `change`
handler). Continue redirects to step 2, which is the editor of a template based
on that graph template. An existing template is edited on one page; its graph
template cannot be changed.

Every read and write goes through the worker. The page keeps no copy of what the
worker defines: the graph configuration fields (the 29 `$struct_graph`
definitions with their labels, descriptions, choices and lengths), the items, the
color templates and the choices of Graph Type, Totaling, Total Type and Reorder
Type are rendered from the `find` answer, and `AggregateTemplateEditorState`
refuses an answer that is not the shape the worker defines. The only strings the
page adds are the legacy labels of the template's own settings. Each text from
the worker is translated in the `aggregate_template` domain by its English text;
a test lists every label, description and choice of a real `find` answer and
requires its catalog entry. The catalogs reuse the legacy gettext translation of
a text only when the legacy msgid is identical (`<br>` and entities resolved the
way the worker resolves them), so no translation is borrowed from a different
meaning.

A request is refused before any worker starts when the session is missing (401),
the realm is missing (403), the id is not a decimal id of the column (404, no
worker read for an id beyond `4294967295`), the CSRF token is missing or wrong,
an unoffered or extra field is posted at any depth of the form, or a numeric
override is outside its column. The only worker call before a save is the `find`
that builds the choices a submission is checked against, so a save costs two
worker calls. The numeric graph configuration overrides stored in an integer
column (`height`, `width`, `base_value`: `mediumint`, -8388608 to 8388607) are
checked against the range the worker reads from `information_schema` and
returns with the field; the page refuses a value outside it with a message on
the field, and the worker refuses it again so the page is not the only guard.
A value that is not a whole number stays with the legacy validators.

Outcomes: a changed template, an unchanged one and a changed template that no
aggregate graph uses are all saved (the redirect shows "saved" or "nothing
changed"); 409 for a stale revision; 404 for a missing template or graph
template; 422 with the message on its field for a refused value; 502 when the
worker answers `regeneration_failed` (the push-out failed and the worker rolled
the save back, so the page says nothing was saved) or when the outcome is
unknown; 503 with `Retry-After: 30` when the worker cannot read, for instance on
a collector that cannot reach the main database. Redirects and the forms' actions
stay below the installation directory.

Intentional differences from the old page, each pinned by a test:

- The new-template flow is two pages with a Continue button; no script submits
  the form.
- The editor needs no script: the old page used it to hide the settings until a
  graph template was chosen, to enable the override value of a ticked row, to
  tick Total on a new template, to keep Skip and Total exclusive and to enable
  Save only when an item is totalled. The page shows every row, an override
  value is read only when its box is ticked, a new template starts with Total
  ticked on every item the worker offers, and the server refuses an item that is
  both skipped and totalled and a template with no item totalled.
- An item the old page forced to Skip shows "Skipped" and has no boxes; what is
  saved for it is the worker's snapshot, not the request.
- A numeric override outside its column is refused (the database truncated or
  rejected it before).
- A failed push-out is a 502 that says nothing was saved; nothing to regenerate
  is a success.
- Choosing "None" for an item's color template saves 0, as before; an item
  without a color has no select and keeps the value stored.
- A new template's Total Prefix is not filled in with "Total" or "All Items"
  when the Total Type changes (a script did that); the field is blank until
  typed. Total Type and Total Prefix are always shown, not hidden for "No
  Totals", and the item color is shown as its hex text, without a swatch.
- An item may be neither skipped nor totalled (the old script made one of the
  two follow the other); both ticked, or no item totalled (including a graph
  template with no items), is refused.
- A form opened before an item was added to the graph template does not carry
  that item; the revision covers the template, its parameters and its items, not
  the graph template, so the new item is saved as neither skipped nor totalled.
- The help texts keep the legacy wording; their line breaks are not drawn.

Rollback: revert restores the PHP editor; rows written by either path stay valid.

### Aggregate template legacy page

`aggregate_templates.php` is a `LegacyPageForwarder` shim for
`/templates/aggregates/legacy`; the page no longer contains the list, the editor,
the old Delete dropdown or any statement. The endpoint checks the session (401) and
the Aggregate Templates realm (403) before it looks at the link, answers 503 with
`Retry-After` when the grant cannot be read, never starts a worker and never
replays a form.

Only the named parameters of an old link are forwarded, each validated by the
route it lands on: the list's `filter`, `rows`, `page`, `sort_column` (the old
`pgt.name` and `graphs.graphs` become `name` and `graphs`), `sort_direction` and
`has_graphs`, and the `clear` flag (`true` or `1`, which becomes the list's own
and wins over the other filters); for `action=edit`, `id` (a template to edit, or
none for a new one) and, for a new one, `graph_template_id` (step 2). The old
page's `header=false` flag and anything else is dropped, so a filter the link does
not name is still decided by the user's remembered value or the default. A value
the list or the editor would refuse, an array, an id with a leading zero or beyond
`4294967295`, and a filter outside the list's allowed values answer 400. Any
changing action given in the URL (`save`, `actions`, anything unknown) answers
405 with `Allow: GET, HEAD`, and any posted form 409 ("This Aggregate Template
form has expired").

Differences from the old page: the old Delete dropdown, a selection posted to it
and the editor's posted forms are refused (409) instead of being applied or
confirmed; `action=edit` forwards to the editor routes instead of drawing the old
form, so an id that no longer exists is the editor route's 404 and no longer a
message and a redirect to the list; the old step-1 form, which posted
`action=save` with `id=0` and `graph_template_id_prev=0` when the graph template
changed, is a posted form like any other (409), and an old tab left open on it
must be reopened; an old link's `page` on an edit link and anything the new list
does not take are dropped; the old list's graph-count tooltip text and its
Deletable column are the native list's own.

Rollback: revert restores the old page; the aggregate templates it wrote stay valid.

### Graph template editor worker

`bin/legacy-graph-template-editor.php` reads and changes the graph templates of
`graph_templates.php` on the primary database. Nothing in the application calls
the bulk actions yet; the editor page, which calls `find` and `save`, is the next
section, and the list's bulk actions and the shim follow in later changes. Every
action runs in one transaction that rechecks the actor's console (8) and Graph
Templates (10) realms under shared locks, answers a framed result line and exits 0
only for `ok`; a secondary collector refuses it.

- `find` returns, in one snapshot, the template (none for a new one), the id of
  its own `graph_templates_graph` row, its revision (the template row and that
  row), the number of graphs that use it, the graph configuration fields, the
  template's graph items with the names the old list resolved (graph type,
  consolidation function, data source, GPRINT, CDEF, VDEF, color) and its graph
  item inputs. The fields are the `$struct_graph` definitions (30 of them: label,
  description, kind, options, column width, the range of an integer column and
  default) with the template's value and whether it lets a graph override the
  field (`t_` flag), so the page keeps no copy. A new template starts from the
  definitions' defaults.
- `save` is `form_save()` of the old page: the template row, its graph row and
  then `push_out_graph()`. The page's validation moved into
  `graph_template_validate_graph_params()` in `lib/template.php`, which the old
  page and the worker both call, so the rules of the 30 fields have one
  implementation and the characterization suite
  (`GraphTemplateWriterDatabaseTest`, since removed with the page) passed unchanged. The push-out is the
  library function, run in the same transaction: a failure rolls the save back. An
  unchanged title is pushed out without rebuilding the title caches, and a save
  that changes nothing still pushes the template out, as the page did.
- `select` reads the templates of a bulk confirmation with a revision of each
  (its columns and the number of graphs that use it).
- `delete` runs the statements of the page's Delete branch in its order (the
  template, its data query graphs and their rows, its inputs, its template items,
  its device template links, and the detaching of its graphs and graph items) and
  reads each table back.
- `duplicate` runs `api_duplicate_graph()` for each template and reads back that
  the copy has the new name, the `multiple` flag (the library does not copy
  `test_source`, as before), the same number of items and inputs and one graph row.
- `resize` (the page's Change Settings) runs the page's statement, which resizes
  the template's own row and every graph row of the template.
- `sync` runs `retemplate_graphs()` for each template, fully or, for Quick Sync,
  only for graphs whose item count differs, and returns the repairs of each
  template so the page can word its message.

The bulk actions compare the revision of every selected template under
`FOR UPDATE` and the number of graphs under a shared lock; any difference is a
409, a template that no longer exists a 404, and nothing is written. A selection
is 1 to 100 distinct templates.

Intentional differences from the old page, each pinned by a test:

- A posted `graph_template_graph_id` that is not the template's own
  `graph_templates_graph` row is refused (invalid, field `graph_template_graph_id`);
  a new template must post 0. The old page wrote whatever row it was given, so a
  save of one template could overwrite the graph parameters of another. Row ids
  the client supplies are not trusted anywhere in the worker: a selection is
  checked against the stored templates and their revisions.
- A selection that names a template that no longer exists is refused whole (404);
  the old page ignored it. A posted id that is not a number is no longer read as
  a new template; the request is malformed.
- The first refusal stops the save before any write: a form that leaves out
  any of the 30 fields (the old page saved a missing field as empty), a value
  longer than its column (read from `information_schema`), a whole number beyond
  the integer column that stores it, a choice the installation does not offer (a
  value the template already stores is kept) and a field the form does not have.
  The old page left the database to truncate or reject them.
- The whole operation is one transaction. The old page ran each statement on its
  own, so a failure in the middle of a delete, a duplicate or a sync left a
  partial result. A delete, duplicate, resize or sync of many graphs holds its locks until
  it finishes; the gateway allows an hour for them and for a save.
- Each template of a sync reports its own repairs. The old page kept the count
  left by the template before, so a template could show the repairs of another.
- Change Settings refuses a width or height below one pixel or beyond the
  `mediumint` column, and an image format the installation does not offer.
- A template name is trimmed and must be 1 to 255 characters on one line.

The shared pieces: `bin/worker-graph-parameters.php` holds the reads of the
`$struct_graph` definitions that this worker and the aggregate template worker
use (the field list with the range of each integer column), and
`LegacyTemplateWorker` runs a worker process, verifies its framing and answers
for both gateways. Each attempt is audited as `graph-template.save`,
`graph-template.delete`, `graph-template.duplicate`, `graph-template.resize` or
`graph-template.sync`, per template for the bulk actions, refusals included. The
worker reaches no remote collector, so there is no partial outcome.

### Graph template editor page

The editor of `graph_templates.php` is served by Symfony and Twig at
`/templates/graphs/new` and `/templates/graphs/{id}/edit`. The list's Create link
and its template names open these routes; the list's bulk actions are in the section below. The old page keeps drawing its editor for
an old bookmark until the shim slice that follows, but its save answers 409 and
writes nothing, as the aggregate template page's does; the statements it ran
are removed, and `bin/legacy-graph-template-editor.php` is the only writer.

The editor is one page, new or existing, with no script. The old page did not
submit itself either: it posted only on Save. The page shows the template's name
and its two flags, the graph template's items (each a link to the PHP item editor)
and graph item inputs (links to the native input pages, including Add and
Delete), the number of graphs that use the template, and the graph
configuration: one row per field the worker defines, each a value and the box
that lets a graph override it. The page keeps no copy of the 30 `$struct_graph`
definitions; they, the items and the inputs are rendered from the worker's `find`
answer, and `GraphTemplateEditorState` refuses an answer that is not the shape
the worker defines. The field rows are the same `GraphParametersType` and
`_graph_parameters.html.twig` partial the aggregate template editor renders, so the
two editors have one implementation of a field; the difference is that in a
graph template every value is the template's own and is always read, whereas an
aggregate template reads a value only for a ticked box.

Each text from the worker is translated in the `graph_template` domain by its
English text. A native worker test lists every label, description and choice of
real `find` answers for a new and an existing template and requires its catalog
entry. The catalogs reuse the legacy gettext translation of a text only when the
legacy msgid is identical (`<br>` and entities resolved the way the worker
resolves them) and the translation keeps the RRDtool option of the label whole.

A request is refused before any worker starts when the session is missing (401),
the Graph Templates realm is missing (403), the id is not a decimal id (404), the
CSRF token is missing or wrong, an unoffered or extra field is posted at any
depth, or a whole number is outside the integer column that stores it. An id
beyond the column (`16777215`) is a 404 without a worker call. The only worker
call before a save is the `find` that builds the choices a submission is checked
against, so a save costs two worker calls. `height`, `width` and `base_value` are
checked against the range the worker reads from `information_schema` and returns
with the field, whether or not the box is ticked, because the value is stored
either way; the worker refuses them again so the page is not the only guard.

Outcomes: a saved template redirects to its editor with a "saved" notice (also for
a template no graph uses, which has nothing to push out); 409 for a stale
revision; 404 for a missing template; 422 with the message on its field for a
refused value, including the legacy validators' "Enter a valid value." for a
value that is not a number; 502 when the outcome is unknown (the worker saves and
pushes the change out in one transaction, so the page does not claim nothing was
saved); 503 with `Retry-After: 30` when the worker cannot read, for instance on a
collector that cannot reach the main database. Redirects and the form's action
stay below the installation directory.

Intentional differences from the old page, each pinned by a test:

- A value outside its column is refused with a message on the field (the database
  truncated or rejected it before), and a posted form that lacks a field the page
  offers, or carries one it does not, is refused instead of saved as empty.
- A choice the installation does not offer is refused, but the value the template
  already stores stays selectable.
- A refusal is drawn on the field it concerns, not as a session message of the
  next page, and the saved notice is an `<output>` after the redirect.
- Each override box is labelled "Allow graphs to override" and its accessible name
  adds the field it concerns, so the visible label is part of the name. The old
  page repeated the long sentence "Check this checkbox if you wish to allow the
  user to override the value on the right during Graph creation." for every
  field; its position claim does not hold in this layout, so it is not carried over.
- A form opened before another save changed the template or its graph row is a
  409 (the revision covers both); the old page saved over it.

Items are added, edited, moved and removed on Symfony routes under
`/templates/graphs/{id}/items`. `graph_templates.php` and
`graph_templates_items.php` only forward: old editor links open the new pages, and
an old item move, removal or template save answers 409 and writes nothing.

Rollback: revert restores the PHP editor; rows written by either path stay valid.


### Graph template list and bulk actions

The graph template list at `/templates/graphs` now has the old page's Has Graphs
switch (the old `has_graphs` parameter, starting from the `default_has` setting
until a choice is made) and remembers each user's filters like the aggregate and
device template lists: a bare visit restores them, named parameters override and
are saved, and `?clear=1` forgets them. Its selection form opens one confirmation
page per action at `/templates/graphs/actions/{operation}` (`delete`, `duplicate`,
`resize`, `sync`, `quick-sync`); the old `graph_templates.php` form values 1 to 5
map to these in the shim slice that follows. One confirmation and one worker call
cover the whole selection of up to 100 templates, so a page costs one worker read
and a write costs one more. Every change is the worker action of the editor slice,
which calls `api_duplicate_graph()` and `retemplate_graphs()`; this slice adds no
writer.

The selection and its revisions (the template's columns and its graph count) are
posted back with the CSRF token and checked against the URL's ids before any
write, so a confirmation opened before a graph was created from a template is a
409. Change Settings defaults come from the `default_graph_width`,
`default_graph_height` and `default_image_format` settings, read by the page; a
width or height that is not a whole number in its column is refused on its field
before the worker. A sync answers 303 to `/templates/graphs/actions/sync-result`, a
read-only page that lists the repairs of each template (the old page raised one
message per template), so a refresh repeats the page and never the sync. The
session is not started by Symfony here, so the counts travel in the redirect URL;
the page reads the template names again and shows only counts that are whole numbers.

Intentional differences from the old list:

- The old list left a template that a graph uses unselectable (a disabled
  checkbox), so such a template could not be deleted, duplicated, resized or
  synced. Delete keeps that rule: a selection with a template in use is refused
  with the old tip's text and writes nothing, in the controller (the early refusal)
  and again in the worker, which counts the graphs under the lock that its revision
  check holds, so a stale or forged request and a graph created at the same time
  cannot get past it. This changes the delete contract of the worker slice, which
  detached the graphs; the old form enforced it only by a disabled checkbox. The
  old `graph_templates.php` form (`action=actions`) now answers 409 and writes
  nothing. Duplicate, Change Settings and the two syncs accept a template in use
  (the old list did not offer it for them either), because the syncs are only
  useful for a template that graphs use; this widening is deliberate.
- A selection of more than 100 templates, a repeated id and a malformed id are
  refused (400) before any read; the old form serialized whatever was posted.
- The sync result lists the repairs of each template; the old page reported the
  last count it had seen for every template.

### Graph template items: move and remove

The items table of the graph template editor moves and removes items through two
Symfony routes and the graph template worker; `graph_templates_items.php` keeps only
the item editor (`item_edit` and its save). `POST /templates/graphs/{id}/items/move`
takes the Move Up or Move Down button of one row (one form beside the editor's own,
joined to the buttons by the HTML `form` attribute, because a form cannot sit inside
the editor's form), and `GET|HEAD|POST /templates/graphs/{id}/items/{item}/remove`
confirms and then removes. Both are CSRF protected; the session, the console realm and
the Graph Templates realm are checked, and the form, the item id and the revision are
validated, before any worker starts. A move needs no worker read: the editor's own read
carries the `items_revision`, the digest of every column of every item of the template.

The worker (`item_move_up`, `item_move_down`, `item_remove`) locks the template row, the
graphs that use it (shared) and its items, compares the revision, requires the item to
be one of the template's own, then runs what the old page ran: `get_graph_group()`,
`get_graph_parent()`, `move_graph_group()`, `move_item_up()`/`move_item_down()` and
`resequence_graphs_simple()` for a move, and the page's four statements for a removal
(the item, its copies in the graphs, an input that named it alone, its definitions).
It reads back that no item was lost and every graph's copy has the sequence of the
template's item, or that nothing of the removed item remains, before it commits. The
characterization of the old behavior is in `GraphTemplateWriterDatabaseTest`'s history
(eight moves at the group, boundary and legend-line cases, and the removal with its
inputs), and `GraphTemplateEditorWorkerNativeTest` asserts the same sequences and rows
through the worker. The old `item_moveup`, `item_movedown` and `item_remove` actions now
answer 409 and write nothing, so the worker is the only writer.

Intentional differences from the old page:

- An item that is not one of the template named is refused (404). The old page removed
  whatever item it was given: with another template's id it deleted the item and its
  definitions but removed no input, leaving an input without definitions.
- The items of the template must be unchanged since the editor was read (409); the old
  page moved whatever its link named, so a stale page could swap the wrong groups.
- The buttons are POST with a CSRF token and appear for an item that can move: the first
  item has no Move Up and the last no Move Down (both did nothing before).
- The remaining items keep their sequence after a removal, as before; no gap is closed.

Not verified here: a concurrent graph created while a move runs. The shared lock on the
template's graphs is the control; no test starts two workers at once.

Rollback: revert restores the old page's moves and removal; rows written by either path
stay valid. The old actions and the worker do not both write at any commit.

### graph_templates.php shim

`graph_templates.php` is now a `LegacyPageForwarder` shim for `app.php/templates/graphs/legacy`,
like `aggregate_templates.php`. Old links and bookmarks forward with a 302 to the Symfony routes and
carry only the parameters they name, each validated by the route it lands on:

- the list (no action, or `list`) goes to `/templates/graphs` with `filter`, `rows`, `page`,
  `sort_column`, `sort_direction` and `has_graphs`; the old `gt.id` and `image_format_id` sort names
  become `id` and `image_format`, `clear=true|1` becomes `clear=1`, and `header` and every other
  parameter are dropped;
- `action=template_edit` with an id goes to `/templates/graphs/{id}/edit`, and without one (or `0`) to
  `/templates/graphs/new`;
- `action=input_edit` and `action=input_remove` go to the graph item input shim
  (`graphing/graph-templates/inputs/legacy`) with only `action`, `graph_template_id` and `id`.

A posted form answers 409 and every other action in the URL (`save`, `actions`, an unknown name) 405,
before any worker could start; a missing session or realm answers 401 or 403 first, and an unreachable
database 503. The old list, its Delete, Duplicate, Change Settings and Sync dropdown, the old editor, its
graph item list with the Move and Remove links, and the old input pages are gone with the page's code.
`graph_templates_items.php` is not forwarded: its item editor is still the legacy page, its move and
remove actions answer 409 (they moved to the editor page), and its saves return to
`graph_templates.php?action=template_edit`, which this shim forwards.

This slice and the item move and remove slice before it merge back to back: between them the old item
list's buttons answer 409. Rollback is a revert of the shim; the old actions it restores would write
through the PHP paths again, so revert it together with the item slice.

### Data query settings

The settings of a data query (`data_queries.php?action=edit`: name,
description, XML path and Data Input Method) use Symfony routes, Forms and Twig
at `/data-collection/queries/new` and `/data-collection/queries/{id}/edit`. The
list's bulk actions and the Associated Graph Templates moved later; see
[Data query actions and associations](#data-query-actions-and-associations). Both
routes require console access and the Data Queries realm (13) through
`DataQueryAccess`, which applies the reviewed data input account and realm
rules, before anything is read.

Saving changes more than the `snmp_query` row: when the data query already had
a Data Input Method, `data_query_update_input_method()` moves its data
templates and data sources to the new method and rebuilds their poller cache
through `push_out_data_input_method()`. That logic stays in `lib/`, so the save
runs in `bin/legacy-data-query.php`, a worker that executes the legacy code in
one transaction on the primary database: it rechecks the account and both
realms with shared locks, locks the row, compares the form's revision, checks
the Data Input Method and the XML file, saves, runs the push-out and updates
`poller_replicate_snmp_query_crc`, and commits only when every step succeeded.
The gateway accepts the worker's answer only when it echoes the request's actor,
action, id and nonce, and audits each save as `data-query.save`.

The poller cache rows of a data source on a Remote Data Collector are written
on that collector's own database connection and commit there; a rollback of the
primary does not undo them, which was already the case, and a Full Sync repairs
them. A collector that is down makes the save report as partial with that
advice instead of a plain success.

Differences from legacy:
- The XML path must name a readable file under the `resource` directory after
  `<path_cacti>`, `<path_snmpget>` and `<path_php_binary>` are replaced, which
  is what `get_data_query_array()` accepts. Legacy saved any path and only
  reported later that the file could not be found.
- The Data Input Method must exist and be a Script Query, SNMP Query or Script
  Server Query method, the types the legacy drop-down offered.
- Name and description must be single-line text of at most 100 and 255
  characters and are trimmed; legacy trimmed only the XML path.
- `data_queries.php?action=edit` without an ID redirects to the new editor, and
  an old settings form posted again answers 409 with
  `Cache-Control: private, no-store` without saving.

### Plugin Management

Plugin Management (`plugins.php`) is a set of Symfony routes and Twig templates
under `/plugins`; `plugins.php` forwards there. The list and every action
require console access (realm 8) and realm 101 through `RealmVoter` before
the request is read. Actions are POST
forms with a CSRF token. They run in `bin/legacy-plugin-action.php`, which calls
the same `lib/plugins.php` functions as the old page, so plugin hooks keep their
names, arguments and order. Plugins still run in the same PHP process and are
not isolated. The list runs in `bin/legacy-plugin-list.php`, which keeps the
stored `sess_plugins_*` filters and the old-record cleanup. Routes, outcomes,
differences, verification and rollback are in the
[migration record](migrations/plugin-management.md).

### Data query actions and associations

The rest of `data_queries.php` uses Symfony routes, Forms and Twig under
`/data-collection/queries`: the bulk Delete and Duplicate actions, the
Associated Graph Templates page, the association editor with its data source
mappings, and the graph and data source suggested values. `data_queries.php` is
a `LegacyPageForwarder` shim; old links redirect and a posted legacy form gets
409. Every route requires console realm 8 and the Data Queries realm (13)
through `DataQueryTemplateAccess` before any read. Writes are POST with CSRF,
carry revisions, run in one audited transaction on the primary collector, and
refuse to delete a data query or association that graphs use. The XML output
columns come from the unchanged `get_data_query_array()` through
`bin/legacy-data-query-fields.php`. Scope, outcome codes, behaviour differences
and rollback are in [data query templates](migrations/data-query-templates.md).

## System Utilities diagnostic views

The [ten instance browsing views](migrations/instance-catalogs-batch-10.md) add
native graph/data-source relationships, report contents, tree placements,
collector devices and discovery results. They retain resource visibility and
personal report ownership, reuse the management catalog rendering, and link to
the existing operation pages. Their readers use injected connections and a shared
IdentityAccess visibility contract; legacy writers and globals remain separate.

The [ten-view diagnostics slice](migrations/system-diagnostics-batch-10.md) adds
Symfony/Twig views for System Utilities, six technical-support tabs, Boost status
and the two device caches. These views receive explicit read models and retain
current-account, realm and device permissions. Maintenance actions, detailed
legacy diagnostics and plugin entries keep their existing paths. The slice does
not retire `utilities.php` or claim a reduction in its global statements.

The [System Utilities page slice](migrations/system-utilities-page.md) retires
the rest of `utilities.php`, which now forwards to `app.php/utilities/legacy`.
The menu is a Symfony page at `/utilities`; old action links redirect to the
Symfony views, `clog.php` or the menu. The six maintenance actions run only from
a POST with a Symfony form token, through one legacy-context worker that keeps
their bodies. The `utilities_action`, `utilities_array`, `utilities_list`,
`utilities_tab` and `custom_version_info` hooks run in a read worker with their
legacy order, arguments and return semantics, and their output is rendered as
trusted plugin markup under the legacy policy. Realm 15 is checked before every
read, worker start and write, and again in the workers.

### Data Collector administration

`pollers.php` is a `LegacyPageForwarder` shim. The collector editor, Test
Connection, the time zone lookup and the bulk Delete, Disable, Enable, Full Sync
and Clear Statistics actions are Symfony routes below `/data-collection/collectors`.
They require console access and the Data Collector realm (3), checked before any
read. Saves and bulk changes run through `AuditedPrimaryWrite` with a keyed
revision per collector. On a remote collector, the pages read the online
primary, and posts that would write answer 409 before the form is processed.
Full Sync keeps `replicate_out()` behind `bin/legacy-collector-sync.php` and
reports each collector's outcome separately. Routes, behavior differences and verification are in
[Data Collectors and SNMP notification receivers](migrations/administration-collectors-receivers.md).

### RRD Cleaner and spike removal

The [RRD Cleaner and spike removal slice](migrations/rrd-cleaner-spike-removal.md)
turns `rrdcleaner.php` and `spikekill.php` into forwarding shims. The RRD Cleaner
list, filters and preferences are Twig views. Queueing files and rescanning are
confirmed POSTs with CSRF; the legacy GET actions only open those confirmations.
Spike removal is a POST-only route that the graph page's existing request reaches.
`RealmVoter` and the new `KADUPUL_VIEW_GRAPH` attribute of `ResourceAccessVoter`
decide access behind the native session firewall. Removal of queued files stays
with `poller_maintenance.php`. LTS is unchanged.

### Data Source Troubleshooter

`data_debug.php` uses Symfony routes, a Form and Twig under
`/graphing/data-source-debug`, and is a `LegacyPageForwarder` shim. The routes
are the first to use `#[IsGranted]` with the native session firewall: the route
default `_native_session: console` selects console admission (realm 8), and
`RealmVoter` decides `KADUPUL_REALM_15`. `ManagedObjectVoter` decides the
`KADUPUL_MANAGE_*` attributes for graphs, data sources, Troubleshooter data
sources and devices from the same `ManagementGraphScope` predicate the
management lists use, and refuses a selection unless every id is permitted.
Writes are POST with CSRF, recheck the account, realm and scope inside an
audited primary-collector transaction, and the repair runs in
`bin/legacy-data-source-repair.php`. Opening a check no longer starts one.
See [the migration record](migrations/data-source-troubleshooter.md).

### SNMP notification receiver editor

The General tab of an SNMP notification receiver (`managers.php?action=edit`)
uses Symfony routes, Forms and Twig at `/utilities/notification-receivers/new`
and `/utilities/notification-receivers/{id}/edit`. Both require console access
and the Utilities realm (15), checked before any read through the same reviewed
policy as the RRD check. Saves run through `AuditedPrimaryWrite`: they recheck
the account and realm inside the transaction, need the primary collector, lock
the receiver row, and are audited without credential values. The form carries a
keyed revision of the whole row, credentials included, so an edit made after
another administrator's change is refused with 409. The table is not replicated
to remote collectors; `lib/snmpagent.php` reads it on the primary when it sends
a notification.

`managers.php` is a `LegacyPageForwarder` shim. Its list bulk actions (Delete,
Enable, Disable), the Notifications tab with its forward and stop actions, and
the Logs tab with its purge are Symfony routes too; see
[Data Collectors and SNMP notification receivers](migrations/administration-collectors-receivers.md).
Posts of the old forms answer 409.

Differences from legacy:

- Stored credentials (community, username, authentication password and privacy
  passphrase) are never sent to the browser. An edit either keeps them or
  replaces all four, and a kept value containing a control character must be
  replaced. Legacy stripped control characters on save; the new form rejects
  them.
- The description and hostname must be single-line text. The hostname is
  limited to the 100 characters the column stores; legacy offered 250 and the
  database truncated or refused the rest.
- The maximum log size must be 1 to 31 (legacy did not check it) and the port
  1 to 65535.
- An SNMPv3 receiver needs a username and an engine ID. Each passphrase must be
  set together with its protocol, privacy needs authentication, and a passphrase
  needs at least 8 bytes, because `snmptrap` refuses shorter ones and derives the
  security level from which passphrases are present. A confirmation that does
  not match is refused.
- The legacy script that hid fields for the selected SNMP version is not
  carried over; every field is shown.

### Configuration > Settings

`settings.php` forwards to `/legacy/settings`, which redirects to the Symfony
pages at `/settings` and `/settings/{tab}`. A worker builds the effective
settings after plugin hooks and applies the legacy save rules, with
all-or-nothing saves, no secret echo and a POST test email. See
[the settings record](migrations/settings-page.md) for routes, boundaries and
differences.

## Graph, data-source, report and template relationship catalogs

The [ten management catalogs](migrations/management-catalogs-batch-10.md) add native
Symfony/Twig browsing for six management lists and four scoped relationship lists.
Personal reports preserve the normal-user realm without adding console access.
Graph and device visibility reuse a shared IdentityAccess policy projection while
Inventory's existing helper remains a compatibility delegate. Existing PHP
editors, bulk operations and plugin/report execution retain their write paths.

The [mapping and MIB slice](migrations/mapping-mib-batch-10.md) adds ten Twig
views using the merged management catalog infrastructure. Template ownership,
composite mapping identities and MIB module scope are checked in bounded DBAL
readers. Related confirmation rendering no longer binds three unused VDEF
globals; its HTML and request/query calls remain unchanged.

The [relationship browsing slice](migrations/relationships-batch-10.md) adds ten
parent-scoped Twig views. Existing parent catalogs link to them. Legacy PHP
continues to handle edits and operational actions. This slice does not retire
legacy writers or remove their global state.

The [permission selection input boundary](migrations/permission-selection-input.md)
passes submitted field names from authenticated legacy page handlers to the
association helper. It removes that helper's direct POST dependency while keeping
its existing writer, transaction and permission-cache lifecycle.

The [Twig global-state audit](migrations/twig-global-state-audit.md) covers the
native layers, retained operation pages and shared compatibility adapters. It
removes 71 unused bindings and identifies the session, connection, plugin and
worker ownership work needed before the remaining globals can disappear.

The [identity relationship slice](migrations/identity-relationships-batch-10.md)
adds ten views for recorded memberships and permission exceptions. It reuses the
relationship infrastructure and existing user administration authorization.
These views do not calculate effective permissions or change their enforcement.

The [identity settings slice](migrations/identity-settings-batch-10.md) adds ten
views for stored user/group grants, preferences and login options. It extends
the identity relationship reader without changing preference inheritance,
plugin settings, authorization evaluation or legacy writes.

Eleven further sets of ten read-only views extend the existing catalogs with
stored details: [template details](migrations/template-details-batch-10.md),
[stored configuration](migrations/configuration-details-batch-10.md),
[usage and topology](migrations/usage-topology-batch-10.md),
[report and plugin definitions](migrations/report-plugin-details-batch-10.md),
[discovery and collector status](migrations/operational-status-batch-10.md),
[account and template references](migrations/account-template-references-batch-10.md),
[template dependencies](migrations/template-dependencies-batch-10.md),
[function references](migrations/function-references-batch-10.md),
[collection references](migrations/collection-references-batch-10.md),
[graph presentation settings](migrations/graph-presentation-batch-10.md) and
[polling and queue inspection](migrations/queue-inspection-batch-10.md). Each view
checks console access and every realm its data needs before parsing filters or
reading, uses the shared list filters and configured page size, and links back to
the existing PHP editor, which stays the only write path.

The [RRDtool web-context input boundary](migrations/rrd-web-context-input.md)
passes viewer state explicitly to the local-process adapter. The procedural
caller still owns cookie/configuration integration; session release and timezone
preparation keep their ordering around the existing executable check.

The [permission filter row-context slice](migrations/permission-filter-row-context.md)
passes the existing bootstrap catalog through retained legacy edit pages and
filters. It removes the shared renderer's row-choice global without replacing
the catalog, its input limit or tab-hook customization. The filters and the pages that
used them were later removed with the move of the user and group pages to Symfony.

## Report administration

The [report administration slice](migrations/reports-administration.md) serves
`reports_admin.php` and `reports_user.php` from Symfony behind `ReportGate`.
Rendering, scheduling and mail stay in the legacy report library, which runs
in isolated workers. Report item ids are now checked against the editor's
permissions on save.

### Template export, template import and package import

The [template exchange slice](migrations/template-exchange.md) turns
`templates_export.php`, `templates_import.php` and `package_import.php` into
forwarding shims. The pages are Twig forms behind the native session firewall;
`RealmVoter` decides realm 16 or 17 before any read. Export and import are
POSTs with CSRF. An import is staged per account, previewed and then confirmed.
A package's signature is checked against the built-in keys before it is staged
or parsed. The legacy worker `bin/legacy-template-exchange.php` rechecks the
account and runs the existing `lib/import.php` and `lib/export.php` code. LTS is
unchanged.

## CSP report endpoint

`csp_report.php` forwards to the anonymous `app.php/csp-report` route. The
route keeps the legacy replies (405 for any method but POST, 400 with a
plain-text reason, 204 for an accepted report), the 16 KB body limit and the
30 logged reports per client address and minute, now counted by a Symfony
rate limiter under `var/`. It reads no session, setting or database row. See
[the graph viewing batch record](migrations/graph-viewing-batch.md) for the
behaviour table, the measured kernel cost and why the graph pages of the same
batch wait for the Symfony guest authenticator.

## Automation, template, graph, tree and identity console workflows

All remaining console management, template, tree and identity administration
pages now execute through Symfony controllers and Twig templates, reducing
non-shim root web pages in the entry-point inventory from 27 to 13:

- **Automation rules**: `automation_graph_rules.php` and
  `automation_tree_rules.php` forward to `/automation/graph-rules/legacy` and
  `/automation/tree-rules/legacy`, with Symfony criterion editors, live rule
  previews and bulk confirmations gated by realm 23.
- **Templates and trees**: `data_templates.php`,
  `graph_templates_items.php` and `tree.php` forward to
  `/templates/data-sources/legacy`, `/templates/graphs/items/legacy` and
  `/graphing/trees/legacy`, serving data source template items, graph template
  items, tree branch editors and branch ordering under realms 11, 10 and 4.
- **Graphs, data sources and aggregates**: `aggregate_graphs.php`,
  `data_sources.php`, `graphs.php`, `graphs_items.php` and `graphs_new.php`
  forward to `/management/aggregate-graphs/legacy`,
  `/management/data-sources/legacy`, `/management/graphs/legacy`,
  `/management/graphs/items/legacy` and `/graphing/create/legacy`, serving
  lists, editors, item editors, device graph creation and revision-checked bulk
  actions under realms 5 and 3.
- **Identity administration and account profile**: `user_domains.php`,
  `user_admin.php` and `user_group_admin.php` forward to
  `/administration/domains/legacy`, `/administration/users/legacy` and
  `/administration/user-groups/legacy` behind the native session firewall with
  direct-only `RealmVoter` realm 1 enforcement, masked LDAP bind secrets and
  isolated worker persistence via `bin/legacy-user-admin.php` and
  `bin/legacy-user-group-admin.php`. `auth_profile.php` forwards to
  `/account/profile/legacy` behind non-guest `RealmVoter` realm 20 checks,
  serving profile tabs, per-setting resets and Logout Everywhere while
  preserving `kadupul_page` CSRF-validated `action=update_data` client setting
  writes.

The 13 remaining non-shim root PHP entry points are the ADR 0015 sign-in
bootstrap scripts (`login.php`, `auth_login.php`, `logout.php`,
`auth_changepassword.php`), the guest-capable graph viewing and media entry
points (`graph_view.php`, `graph.php`, `graph_realtime.php`, `graph_image.php`,
`graph_json.php`, `graph_xport.php`), external link content rendering
(`link.php`), collector RPC (`remote_agent.php`) and the schema probe
(`service_check.php`).

### Rendering behind the native entry points

The number of entry points counts scripts that still own request handling.
Login, logout and the password change form use Twig. The native code checks
the session, processes credential changes and runs plugin hooks. The password
template receives labels, policy requirements and the username. It never
receives the account record or a password.

The graph viewer uses Twig for detail and list views, realtime controls and
the HTML export table. CSV downloads, graph images and JSON remain data
responses. The native link viewer renders its iframe and notices through
Twig after its dynamic realm check. Installed content still executes in the
caller's scope after the path check. Collector RPC and the schema probe have
no HTML screen to migrate.
