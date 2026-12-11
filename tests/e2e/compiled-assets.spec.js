// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('node:child_process');

// Loads the stylesheets html_common_header() emits once asset-map:compile has
// run, through the same <url_path>public/assets/ URLs, and checks that every
// @import, image and Font Awesome font they reference is served.
const root = path.resolve(__dirname, '../..');
const manifestFile = path.join(root, 'public/assets/manifest.json');
const themes = fs.readdirSync(path.join(root, 'include/themes'), { withFileTypes: true })
  .filter(entry => entry.isDirectory() && fs.existsSync(path.join(root, 'include/themes', entry.name, 'main.css')))
  .map(entry => entry.name)
  .sort();

const includes = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php', ['-r', `
  require $argv[1] . '/tests/Helpers/PhpSource.php';
  $source = file_get_contents($argv[1] . '/lib/html.php');
  if ($source === false) { throw new RuntimeException('Cannot read header source'); }
  eval(test_php_function_source($source, 'html_legacy_js_registry'));
  echo json_encode(['header' => test_php_function_source($source, 'html_common_header'),
    'legacy' => html_legacy_js_registry()], JSON_THROW_ON_ERROR);
`, root], { encoding: 'utf8' }));
const stylesheets = theme => [
  ...[...includes.header.matchAll(/get_md5_include_css\('([^']*)'(?:\s*\.\s*\$selectedTheme\s*\.\s*'([^']*)')?/g)]
    .map(([, head, tail]) => (tail === undefined ? head : head + theme + tail)),
  ...Object.values(includes.legacy).filter(entry => entry.css)
    .map(entry => `include/themes/${theme}/${entry.css}`),
]
  .filter(file => file !== 'include/themes/custom.css');

function manifest() {
  if (!fs.existsSync(manifestFile)) {
    throw new Error('public/assets/manifest.json is missing; run php bin/console asset-map:compile first');
  }
  return JSON.parse(fs.readFileSync(manifestFile, 'utf8'));
}

for (const theme of themes) {
  test(`${theme} loads its compiled stylesheets and fonts`, async ({ page }) => {
    const compiled = manifest();
    const hrefs = stylesheets(theme).map(file => (compiled[file] ? `/public${compiled[file]}` : `/${file}`));
    expect(hrefs.filter(href => href.startsWith('/public/assets/')).length).toBeGreaterThan(10);

    const failed = [];
    const served = [];
    page.on('requestfailed', request => failed.push(`${request.url()} ${request.failure()?.errorText}`));
    page.on('response', response => {
      const url = new URL(response.url());
      if (response.status() >= 400) failed.push(`${url.pathname} HTTP ${response.status()}`);
      served.push(url.pathname);
    });

    const links = hrefs.map(href => `<link href='${href}' type='text/css' rel='stylesheet'>`).join('\n');
    await page.route('**/compiled-assets.html', route => route.fulfill({
      contentType: 'text/html',
      body: `<!DOCTYPE html><html><head><meta charset="utf-8">${links}</head><body>
        <i id="solid" class="fas fa-house"></i><i id="regular" class="far fa-circle"></i><i id="brands" class="fab fa-github"></i>
      </body></html>`,
    }));
    await page.goto('/compiled-assets.html', { waitUntil: 'load' });
    await page.evaluate(() => document.fonts.ready);

    expect(failed).toEqual([]);

    const sheets = await page.evaluate(() => [...document.styleSheets].map(sheet => ({ href: sheet.href, rules: sheet.cssRules.length })));
    for (const sheet of sheets) {
      expect(sheet.rules, `${sheet.href} parsed`).toBeGreaterThan(0);
    }

    const fonts = served.filter(file => file.endsWith('.woff2'));
    expect(fonts.length, 'Font Awesome fonts requested').toBeGreaterThanOrEqual(3);
    for (const font of fonts) {
      expect(font).toMatch(/^\/public\/assets\/include\/fa\/webfonts\/fa-[\w-]+-[\w-]{7}\.woff2$/);
    }

    const icons = await page.evaluate(() => ['solid', 'regular', 'brands'].map(id => {
      const icon = document.getElementById(id);
      return { id, content: getComputedStyle(icon, '::before').content, width: icon.getBoundingClientRect().width };
    }));
    for (const icon of icons) {
      expect(icon.content, `${icon.id} glyph`).not.toMatch(/^(none|normal|"")$/);
      expect(icon.width, `${icon.id} width`).toBeGreaterThan(0);
    }
    const families = await page.evaluate(() => [...document.fonts].filter(face => face.status === 'loaded').map(face => face.family.replace(/"/g, '')));
    expect(families).toEqual(expect.arrayContaining(['Font Awesome 7 Free', 'Font Awesome 7 Brands']));

    // Stylesheets reached only through @import must come from the compiled
    // tree too, or midwinter would still depend on hand-kept query hashes.
    const imported = served.filter(file => file.endsWith('.css') && !hrefs.includes(file));
    if (theme === 'midwinter') expect(imported.length).toBeGreaterThanOrEqual(15);
    for (const file of imported) {
      expect(file).toMatch(/^\/public\/assets\/include\/themes\//);
    }
  });
}

// Render through the real kernel and Twig. Controlled admission/data adapters
// isolate presentation; installed authentication is verified by other harnesses.
for (const theme of themes) {
  test(`${theme} keeps all ten diagnostic views visible and keyboard accessible`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/system-diagnostics-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/utilities/system**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing diagnostic fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      const main = page.locator('main');
      await expect(main).toBeVisible();
      await expect(main.locator('h1')).toBeVisible();
      await expect(main.locator('a[aria-current="page"]')).toHaveCount(1);
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      if (uri !== '/utilities/system') {
        await expect(main.locator('tbody script')).toHaveCount(0);
        await expect(main.locator('tbody')).toContainText('<script>window.bad = 1</script>');
        await expect(page.locator('#filter')).toBeVisible();
        await page.locator('#filter').focus();
        await page.keyboard.press('Tab');
        await expect(page.locator('#rows')).toBeFocused();
        await page.locator('#filter').fill('router');
        await Promise.all([
          page.waitForURL(url => url.searchParams.get('filter') === 'router'),
          page.getByRole('button', { name: 'Apply', exact: true }).click(),
        ]);
        expect(new URL(page.url()).searchParams.get('rows')).toBe('25');
      }
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten management catalogs with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/management-catalog-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/management/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#management-catalog')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#catalog-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#catalog-rows')).toBeFocused();
      await page.locator('#catalog-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('25');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten instance catalogs with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/management-catalog-render.php'), theme, 'instances'], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/management/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#management-catalog')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#catalog-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#catalog-rows')).toBeFocused();
      await page.locator('#catalog-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('25');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten mapping and MIB views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/management-catalog-render.php'), theme, 'metadata'], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/management/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#management-catalog')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#catalog-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#catalog-rows')).toBeFocused();
      await page.locator('#catalog-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('25');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten relationship views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/relationship-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/relationships/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#relationship-list')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#relationship-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#relationship-rows')).toBeFocused();
      await page.locator('#relationship-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten identity relationship views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/relationship-render.php'), theme, 'identity'], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/relationships/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#relationship-list')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#relationship-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#relationship-rows')).toBeFocused();
      await page.locator('#relationship-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten identity settings views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/relationship-render.php'), theme, 'settings'], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/relationships/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#relationship-list')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#relationship-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#relationship-rows')).toBeFocused();
      await page.locator('#relationship-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}
for (const theme of themes) {
  test(`${theme} renders ten template detail views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/template-details-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/template-details/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#template-details')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#template-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#template-rows')).toBeFocused();
      await page.locator('#template-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten graph presentation views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/graph-presentation-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/graph-presentation/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#graph-presentation')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#presentation-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#presentation-rows')).toBeFocused();
      await page.locator('#presentation-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten queue inspection views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/queue-inspection-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/queue-inspection/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#queue-inspection')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#queue-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#queue-rows')).toBeFocused();
      await page.locator('#queue-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten collection reference views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/collection-details-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/collection-references/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#collection-details')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#collection-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#collection-rows')).toBeFocused();
      await page.locator('#collection-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten function reference views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/function-references-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/function-references/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#function-references')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#function-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#function-rows')).toBeFocused();
      await page.locator('#function-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten template dependency views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/template-dependencies-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/template-dependencies/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#template-dependencies')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#dependency-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#dependency-rows')).toBeFocused();
      await page.locator('#dependency-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten account and template reference views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/reference-details-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/references/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#reference-details')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#reference-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#reference-rows')).toBeFocused();
      await page.locator('#reference-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten operational status views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/operational-status-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/operations/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#operational-status')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#operational-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#operational-rows')).toBeFocused();
      await page.locator('#operational-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten report and plugin views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/report-plugin-details-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/report-plugin/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#report-plugin-details')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#report-plugin-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#report-plugin-rows')).toBeFocused();
      await page.locator('#report-plugin-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten usage views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/usage-details-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/usage/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#usage-details')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#usage-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#usage-rows')).toBeFocused();
      await page.locator('#usage-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}

for (const theme of themes) {
  test(`${theme} renders ten configuration views with escaped text and native filters`, async ({ page }) => {
    const { execFileSync } = require('node:child_process');
    const pages = JSON.parse(execFileSync(process.env.PHP_BINARY || 'php',
      [path.join(root, 'tests/Fixtures/configuration-details-render.php'), theme], { encoding: 'utf8' }));
    expect(Object.keys(pages)).toHaveLength(10);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/configuration/**', route => {
      const rendered = pages[new URL(route.request().url()).pathname];
      if (!rendered) throw new Error('Missing catalog fixture');
      return route.fulfill({ contentType: 'text/html', ...rendered });
    });
    for (const uri of Object.keys(pages)) {
      const response = await page.goto(uri);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBeTruthy();
      await expect(page.locator('#configuration-details')).toBeVisible();
      await expect(page.locator('main h1')).toBeVisible();
      await expect(page.locator('main tbody img, main tbody script')).toHaveCount(0);
      await expect(page.locator('main tbody')).toContainText('Router <img src=x onerror=alert(1)>');
      expect(await page.evaluate(() => window.bad)).toBeUndefined();
      await page.locator('#configuration-filter').focus();
      await page.keyboard.press('Tab');
      await expect(page.locator('#configuration-rows')).toBeFocused();
      await page.locator('#configuration-filter').fill('router');
      await Promise.all([
        page.waitForURL(url => url.searchParams.get('filter') === 'router'),
        page.getByRole('button', { name: 'Go', exact: true }).click(),
      ]);
      expect(new URL(page.url()).pathname).toBe(uri);
      expect(new URL(page.url()).searchParams.get('rows')).toBe('-1');
    }
    expect(errors).toEqual([]);
  });
}
