# Kadupul E2E Tests (Playwright)

Choose the Playwright configuration that matches the server under test.

| Suite | Server and command |
| --- | --- |
| Theme and browser contracts (`*.spec.js`) | From the repository root, run `make test-themes` after the [test setup](../README.md). `playwright.config.js` starts PHP on `127.0.0.1:9088`. |
| Installed application (`tests/*.spec.ts`) | Start the Docker Compose stack below. `playwright.config.ts` targets `E2E_BASE_URL` or `http://localhost:8080` and runs one Chromium worker. |
| CLI and installer integration | Use the [separate Apache and MariaDB harness](docker/README.md). Its installation and asset checks use the browser scripts in this directory. |

Use a disposable checkout. The CSP stack mounts the checkout read-write in
the PHP container and overwrites `include/config.php` at startup. Keep the
test server on a trusted local interface.

## What this directory ships

- `docker-compose.yml` + `Dockerfile` + `entrypoint.sh` + `nginx.conf`:
  a three-service stack (MariaDB 10.11, PHP 8.4-FPM, nginx) that serves
  Kadupul with `content_security_policy_script` preset via
  `CACTI_CSP_MODE` env (default `nonce-report`).
- `docker-compose.enforce.yml`: overlay that flips `CACTI_CSP_MODE` to
  `nonce` (enforcing). Use for asserting the blocking path.
- `playwright.config.ts`: default `baseURL` is `http://localhost:8080`,
  overridable via `E2E_BASE_URL`.
- `tests/csp.spec.ts`: seven tests covering both modes via `E2E_CSP_ENFORCE`.

## Running locally

Use Docker Compose v2 and the Node.js version in [mise.toml](../../mise.toml).
[Build the application](../../README.md#build-from-source) before starting the stack.

### Report-only mode (default, realistic rollout posture)

```bash
cd tests/e2e
export HOST_PORT=127.0.0.1:8080

# First run builds the PHP image (~90s).
docker compose up -d --build

# Wait for the stack; compose has a healthcheck but this is the
# human-readable signal.
until curl -fsS http://localhost:8080/ >/dev/null; do sleep 2; done

# Install Playwright and run the suite from the tracked lockfile.
npm ci
npx playwright install --with-deps chromium   # once per machine
npx playwright test --config=playwright.config.ts tests/csp.spec.ts tests/csp-plugins.spec.ts

docker compose down -v
```

### Enforce mode (blocking)

Stop the report-only stack first, then compose with the overlay:

```bash
docker compose down -v

docker compose -f docker-compose.yml -f docker-compose.enforce.yml up -d --build
until curl -fsS http://localhost:8080/ >/dev/null; do sleep 2; done

E2E_CSP_ENFORCE=1 npx playwright test --config=playwright.config.ts tests/csp.spec.ts tests/csp-plugins.spec.ts
```

The `E2E_CSP_ENFORCE=1` flag tells the spec to look for
`Content-Security-Policy` (enforcing) instead of
`Content-Security-Policy-Report-Only`, and to assert that un-migrated
inline scripts are visibly blocked in the browser console.

## Port collision workaround

If `8080` is already bound locally (OrbStack pre-binds it on macOS,
for instance), override the host port:

```bash
HOST_PORT=127.0.0.1:8090 docker compose up -d
E2E_BASE_URL=http://localhost:8090 npx playwright test --config=playwright.config.ts tests/csp.spec.ts tests/csp-plugins.spec.ts
```

## Real RRDtool proxy journey

The proxy E2E stack adds a real `rrdproxy` container and exercises Kadupul's
administrator settings page, RRDtool transport, and template import/export UI.
It creates throwaway client and proxy RSA keys, uses a private Docker network,
and removes the stack and keys when the run finishes.

```bash
composer install --no-dev --prefer-dist --no-interaction
npm ci --ignore-scripts && npm run build
cd tests/e2e
npm ci --ignore-scripts
npx playwright install --with-deps chromium
./rrd-proxy/run.sh
```

The browser changes storage from local to proxy, writes, reads, and exports
RRD data through Kadupul's configured transport, exports a device template as a
download, then uploads that XML through the import page. The PHP app container
has no local RRDtool executable, so the RRD assertions require the real proxy
to be reached. `KEEP_UP=1 ./rrd-proxy/run.sh` preserves the stack for
inspection; use the Compose files with project name
`kadupul-rrd-proxy-e2e` to inspect logs.

## Theme contrast on real pages

`tests/theme-contrast.spec.ts` logs in, switches the system theme, and measures
every shipped theme (midwinter in both colour modes) on the console, list,
edit, settings, graph and login pages, plus open menus, dialogs and message
boxes. For each page it measures at rest, with rows selected, and while each
kind of link, row, button and control is hovered and keyboard-focused. It
checks text at 4.5:1 (3:1 when large), icon glyphs, focus indicators and the
edges of inputs and switches at 3:1. Colours come from computed style;
backgrounds come from every element painted under the measured point, with
alpha composited and each gradient stop tried. A focused control that stays
outside the viewport fails, since Tab would leave its ring off-screen. Disabled
controls and text over an image are reported but not failed.

```bash
cd tests/e2e
HOST_PORT=127.0.0.1:8090 docker compose up -d --build
docker compose exec -T php bash tests/e2e/theme-contrast/seed.sh
E2E_BASE_URL=http://localhost:8090 npx playwright test --config=playwright.config.ts tests/theme-contrast.spec.ts

# Measure another revision's theme files on the same stack, then list what
# the working tree breaks that the other revision did not.
mkdir -p /tmp/main-themes && git -C ../.. archive origin/main include/themes | tar -x -C /tmp/main-themes
E2E_BASE_URL=http://localhost:8090 THEME_CONTRAST_LABEL=main \
    THEME_CONTRAST_ROOT=/tmp/main-themes npx playwright test --config=playwright.config.ts tests/theme-contrast.spec.ts
node theme-contrast/compare.js main current
```

The spec switches the stack's system theme, so run it on its own. Each theme
writes `theme-contrast-results/theme-contrast-<label>-<theme>.json`;
`THEME_CONTRAST_THEMES=dark,paw` limits a run.

## What the stack does at boot

1. MariaDB seeds `/docker-entrypoint-initdb.d/01-schema.sql` (the repo's
   `cacti.sql`) on first start.
2. The PHP entrypoint waits for MariaDB, writes `include/config.php`
   from the `.dist` template with compose-network credentials and
   `url_path='/'`, marks `version` as installed (the stock dump ships
   `new_install` which otherwise triggers the web wizard), writes
   `settings.content_security_policy_script=<CACTI_CSP_MODE>`, and
   clears the default admin's `must_change_password` flag so
   `admin/admin` works through the login form.
3. nginx proxies `*.php` to `php:9000` and serves static files directly
   from the repo mount with correct MIME types.

The Compose file sets `CACTI_FORCE_CONFIG=1` on the PHP service. To keep
an existing test configuration, set that service variable to `"0"` in a
Compose override before startup. Unsetting it in your shell leaves the
Compose value in effect. The entry point creates a missing file in either mode.

## Environment overrides

| Variable | Scope | Effect |
|---|---|---|
| `E2E_BASE_URL` | Playwright | Where tests point. Default `http://localhost:8080`. |
| `E2E_CSP_ENFORCE` | Playwright | `1` tells tests to expect the enforcing header. |
| `HOST_PORT` | compose | Host port mapped to nginx:80. Default `8080`. |
| `CACTI_CSP_MODE` | php env | Value written to `content_security_policy_script`. |
| `CACTI_FORCE_CONFIG` | php env | `1` overwrites an existing `include/config.php`. |

## CI

The [CSP workflow](../../.github/workflows/csp-e2e.yml) runs the CSP, plugin
and classic tab specs against the report-only stack. Use the overlay above
to check enforcement locally.
