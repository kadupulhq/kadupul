// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later
const { test, expect } = require('@playwright/test');

async function loadLayout(page) {
  await page.goto('/tests/e2e/theme-smoke.html?theme=modern');
  await page.waitForFunction(() => window.__themeSmokeReady);
  await page.addScriptTag({ url: '/include/js/jquery.tablesorter.js' });
  // Skip the application-ready bootstrap; this fixture supplies its own page.
  await page.evaluate(() => { window.savedReady = $.fn.ready; $.fn.ready = function () { return this; }; });
  await page.addScriptTag({ url: '/include/layout.js' });
  await page.evaluate(() => { $.fn.ready = window.savedReady; });
}

test('last collapsible section leaves trailing controls alone on restore and click', async ({ page }) => {
  await loadLayout(page);
  await page.addScriptTag({ url: '/include/js/js.storage.js' });
  await page.setContent('<div class="spacer collapsible" id="section"><i class="fa-angle-double-up"></i></div>'
    + '<div class="formRow">Field</div><div id="actions"><input></div>');
  await page.evaluate(() => {
    $.fx.off = true;
    Storages.localStorage.set('section_cs', 'hide');
    window.changes = 0;
    $('#actions input').on('change', () => changes++);
    setupCollapsible();
  });
  await expect(page.locator('.formRow')).toBeHidden();
  expect(await page.locator('#actions').isVisible()).toBe(true);
  await page.evaluate(() => $('#section').trigger('click'));
  await expect(page.locator('.formRow')).toBeVisible();
  expect(await page.evaluate(() => changes)).toBe(0);
  await page.evaluate(() => $('#section').trigger('click'));
  await expect(page.locator('.formRow')).toBeHidden();
  await expect(page.locator('#actions')).toBeVisible();
});

test('column resize handles stop at the final column of each header', async ({ page }) => {
  await loadLayout(page);
  await page.addScriptTag({ url: '/include/js/js.storage.js' });
  await page.setContent('<table><tr class="tableHeader"><th>A</th><th>B</th></tr>'
    + '<tr class="tableHeader"><th>C</th><th>D</th></tr></table>');
  const handles = await page.evaluate(() => {
    $('th:last-child').resizable({ handles: 'e' });
    applyTableSizing();
    applyTableSizing();
    return $('th').map(function () { return $(this).find('.ui-resizable-handle').length; }).get();
  });
  expect(handles).toEqual([1, 0, 1, 0]);
});

test('graph requests keep each archive range and fall back for absent or malformed bounds', async ({ page }) => {
  await loadLayout(page);
  await page.setContent('<input id="columns" value="1">'
    + '<div class="graphWrapper" graph_id="8" rra_id="1" graph_start="-7200" graph_end="0"></div>'
    + '<div class="graphWrapper" graph_id="8" rra_id="2" graph_start="123" graph_end="456"></div>'
    + '<div class="graphWrapper" graph_id="9" graph_start="1&amp;extra=1"></div>');
  const ranges = await page.evaluate(() => {
    const requests = [];
    Object.assign(window, { urlPath: '/', graph_start: 10, graph_end: 20, closeDateFilters() {} });
    $.getJSON = url => {
      const params = new URL(url, location.href).searchParams;
      requests.push(['rra_id', 'graph_start', 'graph_end', 'extra'].map(name => params.get(name)));
      return $.Deferred().promise();
    };
    initializeGraphs();
    return requests;
  });
  expect(ranges).toEqual([['1', '-7200', '0', null], ['2', '123', '456', null], ['0', '10', '20', null]]);
});

test('AJAX navigation decodes title text once for the tab and history', async ({ page }) => {
  await loadLayout(page);
  await page.setContent('<title>Original</title><div id="main"></div>');
  await page.route('**/graphs.php?header=false', route => route.fulfill({ contentType: 'text/html',
    body: '<title>Nodes &amp; ports &#35;1 &lt;test&gt; &amp;amp;</title><div id="main">Updated</div>' }));
  await page.evaluate(() => {
    Object.assign(window, { urlPath: '/', closeDateFilters() {}, clearAllTimeouts() {}, applySkin() {},
      handleConsole() {}, Pace: { stop() {} }, pushState(title) { window.savedTitle = title; } });
    loadPageNoHeader('/graphs.php?header=false', false, true);
  });
  await expect(page.locator('#main')).toHaveText('Updated');
  const expected = 'Nodes & ports #1 <test> &amp;';
  expect(await page.title()).toBe(expected);
  expect(await page.evaluate(() => savedTitle)).toBe(expected);
});

test('table scroll containers only scroll horizontally when the content overflows', async ({ page }) => {
  await loadLayout(page);
  await page.setContent('<div class="cactiConsoleContentArea" style="width:320px"><main id="main" style="width:300px">'
    + '<table style="width:200px"><tr><th>Device</th></tr></table></main></div>');
  const dimensions = await page.evaluate(() => {
    window.hScroll = true;
    tuneTable($('table'), 300);
    const container = document.querySelector('#main');
    const fits = container.scrollWidth === container.clientWidth;
    $('table').width(500);
    container.scrollLeft = 25;
    return [$('.cactiConsoleContentArea').css('overflow-x'), getComputedStyle(container).overflowX, fits, container.scrollLeft];
  });
  expect(dimensions).toEqual(['auto', 'auto', true, 25]);
});
