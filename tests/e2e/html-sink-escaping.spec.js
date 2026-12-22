// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later
const { execFileSync } = require('node:child_process');
const path = require('path');
const { test, expect } = require('@playwright/test');
require('./browser-coverage').collectThemeCoverage(test);

const root = path.join(__dirname, '..', '..');

// Renders the Graph Perms tab of a user or group, or the tree items editor,
// through its real route and Twig template with these stored names.
function renderPage(page, names) {
  return execFileSync(process.env.PHP_BINARY || 'php',
    [path.join(root, 'tests/Fixtures/permission-tree-pages-render.php'), page, JSON.stringify(names)], { encoding: 'utf8' });
}

async function loadLayout(page) {
  await page.goto('/tests/e2e/theme-smoke.html?theme=modern');
  await page.waitForFunction(() => window.__themeSmokeReady);
  await page.addScriptTag({ url: '/include/js/jquery.tablesorter.js' });
  // Skip the application-ready bootstrap; this fixture supplies its own page.
  await page.evaluate(() => { window.savedReady = $.fn.ready; $.fn.ready = function () { return this; }; });
  await page.addScriptTag({ url: '/include/layout.js' });
  await page.evaluate(() => { $.fn.ready = window.savedReady; });
}

test('a color name with markup stays inside the color dropdown input', async ({ page }) => {
  const names = [
    'Evil" autofocus onfocus=window.pwn=1 x="',
    '"><img src=x onerror=window.pwn=1>',
  ];

  await loadLayout(page);

  for (const name of names) {
    await page.evaluate((text) => {
      window.pwn = 0;
      const select = $('<select class="colordropdown"><option value="">None</option><option value="7" selected></option></select>');
      select.find('option[value="7"]').text(text);
      $('#sandbox').empty().append(select);
      select.dropcolor();
    }, name);
    await page.waitForTimeout(50);

    const state = await page.evaluate(() => ({
      inputs: $('#sandbox input').length,
      value: $('#sandbox input').val(),
      images: $('#sandbox img').length,
      handlers: $('#sandbox [onfocus], #sandbox [onerror]').length,
      pwn: window.pwn,
    }));

    expect(state).toEqual({ inputs: 1, value: name, images: 0, handlers: 0, pwn: 0 });
  }
});

test('an ordinary color name is shown in the color dropdown input', async ({ page }) => {
  await loadLayout(page);
  await page.evaluate(() => {
    $('#sandbox').empty().append('<select class="colordropdown"><option value="">None</option><option value="7" selected>Red (FF0000)</option></select>');
    $('#sandbox select').dropcolor();
  });

  await expect(page.locator('#sandbox input')).toHaveValue('Red (FF0000)');
});

// The Graph Perms tabs show the reason in a <details> element, which replaced
// the hover tooltip. Insert it the way an AJAX page load does, and open it.
for (const [file, kind] of [['user_admin.php', 'user'], ['user_group_admin.php', 'group']]) {
  test(`${file} shows permission reasons with markup as text`, async ({ page }) => {
    const graph = names => names.map(name => `Graph:(Group/${name})`).join(', ');
    const template = names => names.map(name => `Template:(Group/${name})`).join(', ');
    // The first two group names only form a tag once the reason joins them.
    const cases = [['<img src=x a="', '" onerror=window.pwn=1>'], ['<img src=x onerror=window.pwn=1>'], ['Operators']];

    await loadLayout(page);

    for (const names of cases) {
      const reason = `Granted By: ${graph(names)}, Restricted By: ${template(names)}`;
      const table = renderPage(kind, names).match(/<table class="cactiTable">[\s\S]*?<\/table>/);
      if (!table) throw new Error(`${file} rendered no permission table`);
      await page.evaluate((markup) => { window.pwn = 0; $('#sandbox').empty().html(markup); }, table[0]);

      const details = page.locator('#sandbox td details');
      await expect(details).toHaveCount(1);
      await details.locator('summary').click();
      await expect(details).toHaveAttribute('open', '');
      await page.waitForTimeout(100);

      const state = await page.evaluate(() => ({
        summary: $('#sandbox details summary').text(),
        reason: [...document.querySelector('#sandbox details').childNodes].filter(node => node.nodeName !== 'SUMMARY').map(node => node.textContent).join(''),
        name: $('#sandbox tbody td').eq(1).text(),
        detail: $('#sandbox tbody td').eq(3).text(),
        images: $('#sandbox img').length,
        handlers: $('#sandbox [onerror]').length,
        pwn: window.pwn,
      }));

      expect(state).toEqual({ summary: 'Granted', reason, name: names[0], detail: names[0], images: 0, handlers: 0, pwn: 0 });
    }
  });
}

// tree.php rebuilt its lists from rendered nodes. The items editor that
// replaced it filters the server-rendered lists in place.
test('filtering the tree item lists keeps escaped names as text', async ({ page }) => {
  const names = [
    '<span style="position:fixed;top:0;left:0;width:100%;height:100%;z-index:99999"><a href="https://example.invalid/">Session expired</a></span>',
    '<img src=x onerror=window.pwn=1>',
    'Traffic - eth0 & lo',
  ];
  const main = renderPage('tree', names).match(/<main id="tree-items-editor"[\s\S]*<\/main>/);
  if (!main) throw new Error('The tree items page has no editor');

  await loadLayout(page);
  await page.evaluate((markup) => { window.pwn = 0; $('#sandbox').empty().append(new DOMParser().parseFromString(markup, 'text/html').querySelector('main')); }, main[0]);
  await page.addScriptTag({ url: '/include/js/tree-items.js' });

  const state = () => page.evaluate(() => ({
    items: $('#sandbox tr[data-node-id]').get().map(row => row.cells[0].textContent),
    branches: $('#new-branch-parent option').slice(1).get().map(option => option.textContent),
    injected: $('#sandbox').find('img, a[href*="example.invalid"], span[style], [onerror]').length,
    pwn: window.pwn,
  }));
  const clean = { items: names, branches: names, injected: 0, pwn: 0 };
  expect(await state()).toEqual(clean);

  for (const [input, panel] of [['sfilter', 'sites'], ['hfilter', 'hosts'], ['gfilter', 'graphs']]) {
    const labels = page.locator(`[data-available-panel="${panel}"] li:visible > span`);
    await expect(labels).toHaveText(names);
    for (const name of names) {
      // Filtering by the markup itself, then clearing, shows the same rows again.
      await page.locator(`#${input}`).fill(name);
      await expect(labels).toHaveText([name]);
      await page.locator(`#${input}`).fill('');
      await expect(labels).toHaveText(names);
    }
    await page.waitForTimeout(50);
    expect(await state()).toEqual(clean);
  }
});

// The receiver Logs tab replaced the managers.php hover tooltip with a
// <details> element. Render it through the real route and Twig, insert it the
// way an AJAX page load does, and open it.
test('SNMP notification names and descriptions on receiver logs show as text', async ({ page }) => {
  const notification = '<img src=x onerror=window.pwn=1>';
  const description = 'Line one\n</pre><img src=x onerror=window.pwn=1>';
  const rendered = execFileSync(process.env.PHP_BINARY || 'php',
    [path.join(root, 'tests/Fixtures/notification-receiver-logs-render.php'), notification, description], { encoding: 'utf8' });
  const table = rendered.match(/<table class="cactiTable" id="notification-receiver-logs">[\s\S]*?<\/table>/);
  if (!table) throw new Error('The rendered Logs tab has no log table');

  await loadLayout(page);
  await page.evaluate((markup) => { window.pwn = 0; $('#sandbox').empty().html(markup); }, table[0]);
  const state = () => page.evaluate(() => ({
    title: $('#notification-receiver-logs summary').text(),
    description: $('#notification-receiver-logs pre').text(),
    images: $('#notification-receiver-logs img').length,
    pwn: window.pwn,
  }));

  await expect(page.locator('#notification-receiver-logs pre')).toBeHidden();
  expect(await state()).toEqual({ title: notification, description, images: 0, pwn: 0 });
  await page.locator('#notification-receiver-logs summary').click();
  await expect(page.locator('#notification-receiver-logs pre')).toBeVisible();
  await page.waitForTimeout(100);
  expect(await state()).toEqual({ title: notification, description, images: 0, pwn: 0 });
});
