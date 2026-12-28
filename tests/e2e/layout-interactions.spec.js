// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later
const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
require('./browser-coverage').collectThemeCoverage(test);

// html_common_header() prints this map before layout.js loads.
const icons = JSON.parse(fs.readFileSync(path.resolve(__dirname, '../../config/icons.json'), 'utf8')).icons;

async function loadLayout(page) {
  await page.goto('/tests/e2e/theme-smoke.html');
  await page.waitForFunction(() => window.__themeSmokeReady);
  await page.addScriptTag({ url: '/include/js/jquery.tablesorter.js' });
  // Skip the application-ready bootstrap; this fixture supplies its own page.
  await page.evaluate(() => { window.savedReady = $.fn.ready; $.fn.ready = function () { return this; }; });
  await page.evaluate(map => { window.kadupulIcons = map; }, icons);
  await page.addScriptTag({ url: '/include/layout.js' });
  await page.evaluate(() => { $.fn.ready = window.savedReady; });
  await page.setContent('<div class="cactiConsoleContentArea" style="height:250px;overflow:auto"><div style="height:1800px"></div><select id="storage_location"><option value="0">Local</option><option value="1">RRDtool Proxy Server</option></select><div style="height:200px"></div></div>');
  await page.evaluate(() => { $('#storage_location').selectmenu(); setupSelectmenuScrollClose(); });
}

// include/csrf.js is loaded by html_common_header() before jQuery; it sends the page token
// as an X-CSRF-Token header on unsafe same-origin XMLHttpRequests, never in the body.
async function installCsrf(page, token) {
  await page.evaluate(value => { window.csrfToken = value; }, token);
  await page.addScriptTag({ url: '/include/csrf.js' });
}

for (const theme of ['classic', 'modern']) {
  for (const visible of [true, false]) {
    test(`resize layout ${theme} with chrome ${visible ? 'visible' : 'hidden'} preserves dimensions and local state`, async ({ page }) => {
      await loadLayout(page);
      await page.setContent('<style>body{margin:0} #content{position:absolute;top:0} #navigation{width:300px}</style>'
        + '<div id="cactiPageHead" style="height:30px"></div><div id="breadCrumbBar" style="height:20px"></div>'
        + '<div id="cactiPageBottom" style="height:10px"></div><div id="cactiContent"></div>'
        + '<div id="navigation"><input id="searcher"></div><div id="navigation_right"></div><div id="content"></div>'
        + '<div class="cactiGraphContentArea" style="display:none;height:10px"></div>'
        + '<div id="tabs"><div class="maintabs"><nav><ul><li><a id="first" class="lefttab"></a></li>'
        + '<li><a id="second" class="lefttab"></a></li><li><a id="third" class="lefttab"></a></li></ul></nav></div></div>'
        + '<div class="dropdownMenu"><ul><li>Menu</li></ul></div><ul id="submenu-ellipsis"></ul><div class="ellipsis"></div>');
      const result = await page.evaluate(async ({ theme, visible }) => {
        window.theme = theme;
        if (!visible) $('#cactiPageHead, #breadCrumbBar, #cactiPageBottom').hide();
        const localNames = ['heightPage', 'heightPageHead', 'heightBreadCrumbBar', 'heightPageBottom',
          'heightPageContent', 'mainTabHeight', 'userTabPos'];
        for (const name of localNames) window[name] = `owned elsewhere: ${name}`;
        const calls = { shown: [], hidden: [], responsive: 0, graphs: 0, foreign: 0 };
        let wrappingChecks = 0;
        let finishResize;
        const completed = new Promise(resolve => { finishResize = resolve; });
        window.showCurrentTab = id => calls.shown.push(id);
        window.hideCurrentTab = (id, shrinking) => calls.hidden.push([id, shrinking]);
        window.tabsWrapping = () => ++wrappingChecks === 1;
        window.responsiveUI = () => { calls.responsive++; finishResize(); };
        window.responsiveResizeGraphs = () => calls.graphs++;
        $(window).on('resize.foreignPage', () => calls.foreign++);
        window.resizeDelta = 1;
        for (let index = 0; index < 3; index++) keepWindowSize();
        await completed;
        return { calls, wrappingChecks, locals: localNames.map(name => window[name]),
          pageWidth, bodyWidth: $('body').width(), height: $('#content').height(),
          expectedHeight: theme === 'classic' ? $(document).height() : $(window).height() - (visible ? 60 : 0) - 4,
          searchWidth: $('#searcher').outerWidth(), graphVisible: $('.cactiGraphContentArea').is(':visible'),
          menuVisible: $('.dropdownMenu > ul').is(':visible'), ellipsisVisible: $('.ellipsis').is(':visible') };
      }, { theme, visible });
      expect(result.height).toBe(result.expectedHeight);
      expect(result.pageWidth).toBe(result.bodyWidth);
      expect(result.searchWidth).toBe(230);
      expect(result.graphVisible).toBe(true);
      expect(result.menuVisible).toBe(false);
      expect(result.ellipsisVisible).toBe(false);
      expect(result.calls).toEqual({ shown: ['first', 'second', 'third'], hidden: [['third', true]],
        responsive: 1, graphs: 1, foreign: 3 });
      expect(result.wrappingChecks).toBe(2);
      expect(result.locals).toEqual(['heightPage', 'heightPageHead', 'heightBreadCrumbBar', 'heightPageBottom',
        'heightPageContent', 'mainTabHeight', 'userTabPos'].map(name => `owned elsewhere: ${name}`));
    });
  }
}

test('native tab wrapping preserves width boundaries and row and height overflow', async ({ page }) => {
  await loadLayout(page);
  const cases = [
    { name: 'no optional tabs at width limit', main: 900, expected: false },
    { name: 'one pixel over width limit', main: 901, expected: true },
    { name: 'graph tabs at width limit', main: 800, graph: 100, expected: false },
    { name: 'graph tabs push width over limit', main: 800, graph: 101, expected: true },
    { name: 'user and graph tabs at width limit', main: 700, graph: 100, user: 100, expected: false },
    { name: 'user tabs move to another row', main: 700, graph: 100, user: 100, top: 1, expected: true },
    { name: 'main navigation exceeds available height', main: 900, navHeight: 31, expected: true },
    { name: 'user tabs use the tab bar height', main: 700, graph: 100, user: 100, navHeight: 31, expected: false },
    { name: 'hidden auxiliary controls do not consume width', main: 930, hidden: true, expected: false },
  ];
  for (const scenario of cases) {
    await page.setContent('<style>body{margin:0;width:1000px} #tabs{position:relative;height:30px}'
      + '.maintabs{position:absolute;left:0;top:0}.maintabs-submenu-ellipsis{width:30px;height:10px;padding:0;border:0}</style>'
      + `<div id="tabs"><div class="maintabs" style="width:${scenario.main}px"><nav style="height:${scenario.navHeight || 30}px"></nav></div>`
      + (scenario.user ? `<div class="maintabs usertabs" style="width:${scenario.user}px;height:10px;top:${scenario.top || 0}px"></div>` : '')
      + `<div style="width:50px;height:10px;${scenario.hidden ? 'display:none' : ''}"></div>`
      + '<button class="maintabs-submenu-ellipsis"></button></div>'
      + (scenario.graph ? `<div id="gtabs"><div class="tabs" style="width:${scenario.graph}px;height:10px"></div></div>` : ''));
    expect(await page.evaluate(() => tabsWrapping()), scenario.name).toBe(scenario.expected);
  }
});

test('select menu remains usable after the browser scrolls its button into view', async ({ page }) => {
  await loadLayout(page);
  await page.locator('#storage_location-button').click();
  await page.getByRole('option', { name: 'RRDtool Proxy Server' }).click();
  await expect(page.locator('#storage_location')).toHaveValue('1');
});

test('scrolling a panel after opening a select menu closes it', async ({ page }) => {
  await loadLayout(page);
  await page.locator('#storage_location-button').scrollIntoViewIfNeeded();
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  await page.locator('#storage_location-button').click();
  await expect(page.locator('.ui-selectmenu-open')).toHaveCount(1);
  await page.evaluate(() => { document.querySelector('.cactiConsoleContentArea').scrollTop -= 10; });
  await expect(page.locator('.ui-selectmenu-open')).toHaveCount(0);
});

test('a scroll queued before the menu opens does not immediately close it', async ({ page }) => {
  await loadLayout(page);
  await page.evaluate(() => {
    document.querySelector('.cactiConsoleContentArea').scrollTop = 1800;
    $('#storage_location').selectmenu('open');
  });
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  await expect(page.locator('.ui-selectmenu-open')).toHaveCount(1);
  await page.getByRole('option', { name: 'RRDtool Proxy Server' }).click();
  await expect(page.locator('#storage_location')).toHaveValue('1');
});

test('shared theme controls preserve filter icons, select widget sizing and both logos', async ({ page }) => {
  await loadLayout(page);
  await page.setContent('<input id="filter"><input id="filterd"><input id="rfilter"><select id="plugin.field:select"><option>One</option><option>Two</option></select><select id="multiple" multiple><option>Three</option></select><div class="cactiLoginLogo"></div><div class="cactiLogoutLogo"></div>');
  await page.addStyleTag({ url: '/include/fa/css/all.css' });
  await page.evaluate(() => {
    window.searchFilter = 'Search'; window.searchRFilter = 'Filter';
    for (let i = 0; i < 2; i++) { setupThemeSearchIcons(); setupThemeSelectmenus(); setupThemeLogos('paw'); }
  });
  await expect(page.locator('input + i.fa-search')).toHaveCount(3);
  await expect(page.locator('#rfilter')).toHaveAttribute('placeholder', 'Filter');
  const widgets = await page.evaluate(() => {
    const select = document.getElementById('plugin.field:select');
    return { maxHeight: $(select).selectmenu('menuWidget').css('max-height'), multiple: $('#multiple').selectmenu('instance') !== undefined };
  });
  expect(widgets).toEqual({ maxHeight: '250px', multiple: false });
  await expect(page.locator('.cactiLoginLogo i.fa-paw, .cactiLogoutLogo i.fa-paw')).toHaveCount(2);
  await page.evaluate(() => setupThemeLogos('sun'));
  await expect(page.locator('.cactiLoginLogo i.fa-sun, .cactiLogoutLogo i.fa-sun')).toHaveCount(2);
  for (const logo of await page.locator('.cactiLoginLogo i, .cactiLogoutLogo i').all()) {
    expect(await logo.evaluate(node => getComputedStyle(node, '::before').content)).not.toMatch(/^(none|normal|"")$/);
  }
});


test('shared form controls retain import labels and theme widths', async ({ page }) => {
  await loadLayout(page);
  await page.setContent('<input id="filter"><input type="password"><textarea></textarea><div class="checkboxgroup"><br><input type="checkbox" id="check"><label for="check">Check</label></div><button class="import_label">Import</button><input class="import_button"><span class="import_text"></span><select><option>One</option></select>');
  await page.evaluate(() => { window.searchFilter = 'Search'; window.searchRFilter = 'Filter'; window.noFileSelected = 'No file'; setupThemeFormControls(480); });
  await expect(page.locator('.import_text')).toHaveText('No file');
  await expect(page.locator('.checkboxgroup br')).toHaveCount(0);
  await page.locator('.import_button').fill('fixture.xml');
  await page.locator('.import_button').dispatchEvent('change');
  await expect(page.locator('.import_text')).toHaveText('fixture.xml');
  expect(await page.evaluate(() => maxWidth)).toBe(480);
  await page.evaluate(() => setupThemeFormControls(300));
  expect(await page.evaluate(() => maxWidth)).toBe(300);
  await expect(page.locator('input#filter + i.fa-search')).toHaveCount(1);
});

test('responsive filters preserve control callbacks and visibility across clicks', async ({ page }) => {
  await loadLayout(page);
  await page.addScriptTag({ url: '/include/js/js.storage.js' });
  await page.setContent('<div id="main"><div class="cactiConsoleContentArea"><div id="deviceFilter" class="cactiTable">'
    + '<div><div class="cactiTableTitle">Device filters</div><div class="cactiTableButton"></div></div>'
    + '<div id="deviceFilter_child"><table class="filterTable"><tr><td><input id="export" value="Export"><input id="import" value="Import"><input id="clear" value="Clear"></td></tr></table></div>'
    + '</div><table id="dataTable" class="cactiTable"><tr><th>Device</th></tr><tr><td>Router</td></tr></table></div></div>');
  await page.addStyleTag({ url: '/include/fa/css/all.css' });
  const posts = [];
  await installCsrf(page, 'owned-token');
  await page.route('**/auth_profile.php?**', async route => {
    posts.push({ fields: new URLSearchParams(route.request().postData()), header: route.request().headers()['x-csrf-token'] });
    await route.fulfill({ status: 200, body: '' });
  });
  await page.evaluate(() => {
    window.urlPath = '/'; window.userSettings = true; window.hScroll = false;
    window.tableConstraints = 'Column constraints'; window.clearFilterTitle = 'Clear filter';
    window.showHideFilter = 'Show or hide filter'; window.clickedControls = [];
    $('#export, #import, #clear').on('click', function () { clickedControls.push(this.id); });
    Storages.localStorage.set('filterVisibility', 'visible');
    makeFiltersResponsive();
  });
  await expect(page.locator('#overflow')).toHaveClass(/fa-expand/);
  await page.locator('.cactiSwitchConstraints').click();
  await expect(page.locator('#overflow')).toHaveClass(/fa-compress/);
  await page.locator('.cactiSwitchConstraints').click();
  await expect(page.locator('#overflow')).toHaveClass(/fa-expand/);
  expect(posts.map(p => [p.fields.get('name'), p.fields.get('value'), p.header])).toEqual([
    ['enable_hscroll', 'on', 'owned-token'], ['enable_hscroll', '', 'owned-token'],
  ]);
  // The token travels in the header only, never in the body.
  expect(posts.every(p => !p.fields.has('__csrf_magic') && !p.fields.has('_csrf_token'))).toBe(true);
  await page.locator('#deviceFilter .cactiTableTitle').click();
  await expect(page.locator('#deviceFilter_child')).toBeHidden();
  for (const name of ['Export', 'Import', 'Clear filter']) await page.locator(`#deviceFilter span[title="${name}"]`).click();
  expect(await page.evaluate(() => clickedControls)).toEqual(['export', 'import', 'clear']);
  await page.locator('#deviceFilter .cactiTableTitle').click();
  await expect(page.locator('#deviceFilter_child')).toBeVisible();
  await page.evaluate(() => {
    $('#deviceFilter .cactiFilterState, .cactiSwitchConstraintWrapper').remove();
    Storages.localStorage.set('filterVisibility', 'hidden'); hScroll = true; makeFiltersResponsive();
  });
  await expect(page.locator('#deviceFilter_child')).toBeHidden();
  await expect(page.locator('#overflow')).toHaveClass(/fa-compress/);
  await expect(page.locator('.cactiFilterState i')).toHaveClass(/fa-angle-double-down/);
});

test('debug table actions and stored collapsible sections retain registry glyphs', async ({ page }) => {
  await loadLayout(page);
  await page.addScriptTag({ url: '/include/js/js.storage.js' });
  await page.setContent('<div id="dqdebug"><div class="cactiTableButton"><a href="#">Remove query</a><a class="cactiTableCopy" href="#">Copy query</a></div></div>'
    + '<div id="section" class="spacer collapsible"><i></i>Device settings</div><div class="formRow" id="fields"><input value="retained"></div><div class="spacer">Next</div>');
  await page.evaluate(() => {
    $.fx.off = true; makeFiltersResponsive();
    Storages.localStorage.set('section_cs', 'hide'); setupCollapsible(); setupCollapsible();
  });
  await expect(page.locator('#dqdebug a:not(.cactiTableCopy)')).toHaveAttribute('title', 'Remove query');
  await expect(page.locator('#dqdebug a:not(.cactiTableCopy)')).toHaveClass(/fa-trash/);
  await expect(page.locator('#dqdebug .cactiTableCopy')).toHaveClass(/fa-copy/);
  await expect(page.locator('#fields')).toBeHidden();
  await page.locator('#section').click();
  await expect(page.locator('#fields')).toBeVisible();
  await page.locator('#section').click();
  await expect(page.locator('#fields')).toBeHidden();
  expect(await page.evaluate(() => Storages.localStorage.get('section_cs'))).toBe('hide');
  await expect(page.locator('#fields input')).toHaveValue('retained');
});

test('SNMP passphrase validation draws real status glyphs for each field state', async ({ page }) => {
  await loadLayout(page);
  await page.setContent('<input type="password" id="snmp_password"><input type="password" id="snmp_password_confirm"><input type="password" id="snmp_priv_passphrase"><input type="password" id="snmp_priv_passphrase_confirm">');
  await page.evaluate(() => {
    Object.assign(window, { passwordTooShort: 'Too short', passwordPass: 'Valid', passwordMatchTooShort: 'Partial match', passwordNotMatchTooShort: 'Short mismatch', passwordNotMatch: 'Mismatch', passwordMatch: 'Match' });
  });
  for (const [type, input, confirm, status] of [['auth', 'snmp_password', 'snmp_password_confirm', 'auth'], ['priv', 'snmp_priv_passphrase', 'snmp_priv_passphrase_confirm', 'priv']]) {
    for (const [pass, confirmation, text] of [['abcd', 'ab', 'Partial match'], ['abcdefgh', 'zz', 'Short mismatch'], ['abcdefgh', 'different', 'Mismatch'], ['abcdefgh', 'abcdefgh', 'Match']]) {
      await page.locator(`#${input}`).fill(pass); await page.locator(`#${confirm}`).fill(confirmation);
      await page.evaluate(t => checkSNMPPassphrase(t), type);
      await expect(page.locator(`#${status}conf`)).toContainText(text);
      await expect(page.locator(`#${status}conf i`)).toHaveClass(text === 'Match' ? /fa-check/ : /fa-times/);
    }
    await page.locator(`#${input}`).fill(''); await page.evaluate(t => checkSNMPPassphrase(t), type);
    await expect(page.locator(`#${status}, #${status}conf`)).toHaveCount(0);
  }
  expect(await page.evaluate(() => [iconClass('unregistered-icon'), iconSelector('unregistered-icon')])).toEqual(['', ':not(*)']);
});

test('realtime graph activation preserves loading glyph response and original image', async ({ page }) => {
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await loadLayout(page);
  await page.setContent('<input id="date1" value="2026-01-01 00:00"><input id="date2" value="2026-01-01 01:00">'
    + '<input id="graph_start" value="60"><input id="ds_step" value="60"><input id="size" value="100"><input id="columns" value="1">'
    + '<div id="timespan">Timespan</div><div id="search">Search</div><div id="device">Device</div><div id="realtime" style="display:none">Realtime</div>'
    + '<div id="wrapper_7"><img id="graph_7" alt="Original graph" src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=="></div>'
    + '<a id="graph_7_realtime" href="#"><img alt="Start realtime" src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=="></a>');
  await page.addStyleTag({ url: '/include/fa/css/all.css' });
  const csrfToken = 'owned-realtime-csrf-token';
  // As in html_common_header(), include/csrf.js loads before pace.js, which
  // replaces window.XMLHttpRequest.
  await installCsrf(page, csrfToken);
  for (const file of ['include/js/js.storage.js', 'include/js/jquery.cookie.js', 'include/js/pace.js', 'include/js/jquery.zoom.js', 'include/realtime.js']) await page.addScriptTag({ url: '/' + file });
  const requests = [];
  const envelopes = [];
  const image = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a6r0AAAAASUVORK5CYII=';
  await page.route('**/graph_realtime.php?**', async route => {
    requests.push(new URL(route.request().url()));
    envelopes.push({ method: route.request().method(), fields: [...new URLSearchParams(route.request().postData() || '')], header: route.request().headers()['x-csrf-token'] });
    await route.fulfill({ status: 200, contentType: 'text/plain', body: JSON.stringify({ local_graph_id: 7, image_format: 'png', data: image }) });
  });
  await page.evaluate(() => {
    Object.assign(window, { urlPath: '/', realtimeClickOn: 'Start realtime', realtimeClickOff: 'Stop realtime', refreshMSeconds: 600000, refreshIsLogout: false, timeOffset: 0 });
    initializeGraphs();
  });
  const before = await page.locator('#wrapper_7').innerHTML();
  await page.locator('#graph_7_realtime').click();
  await expect(page.locator('#graph_7_realtime i')).toHaveClass('drillDown ' + icons.loading);
  await expect(page.locator('#graph_7_realtime i')).toHaveAttribute('title', 'Stop realtime');
  await expect(page.locator('#graph_7')).toHaveAttribute('src', 'data:image/png;base64,' + image);
  await expect(page.locator('#realtime')).toBeVisible();
  expect(requests).toHaveLength(1);
  expect(envelopes).toEqual([{ method: 'POST', fields: [], header: csrfToken }]);
  expect(['local_graph_id', 'graph_start', 'ds_step'].map(key => requests[0].searchParams.get(key))).toEqual(['7', '-60', '60']);
  await page.locator('#graph_7_realtime').click();
  expect(await page.locator('#wrapper_7').innerHTML()).toBe(before);
  expect(errors).toEqual([]);
  await expect(page.locator('#realtime')).toBeHidden();
  await expect(page.locator('#timespan')).toBeVisible();
  expect(await page.evaluate(() => realtimeArray[7])).toBe(false);
});

async function loadDarkGraphMenu(page) {
  await loadLayout(page);
  await page.setContent('<div id="dd1" class="graphDrillDown" style="width:100px;height:80px"><div class="iconWrapper"><button id="graph-one">First graph</button></div></div><div id="dd2" class="graphDrillDown" style="width:100px;height:80px"><div class="iconWrapper"><button id="graph-two">Second graph</button></div></div><button id="outside">Outside graphs</button>');
  await page.addStyleTag({ url: '/include/themes/dark/main.css' });
  await page.evaluate(() => {
    window.searchFilter = 'Search'; window.searchRFilter = 'Filter'; window.noFileSelected = 'No file';
  });
  await page.addScriptTag({ url: '/include/themes/dark/main.js' });
  // Exercise the legitimate pointer-inside state when graph handlers initialize.
  await page.locator('#dd1').hover();
  await page.evaluate(() => {
    // This owned graph-only fixture isolates unrelated navigation/page sizing.
    // Keep the actual themeReady graph handlers and shared layout state intact.
    window.keepWindowSize = () => {};
    window.setMenuVisibility = () => {};
    window.setNavigationScroll = () => {};
    themeReady();
  });
  // A hover within an already-entered cell does not emit another mouseenter.
  // Leave after binding so the test performs a real outside-to-graph transition.
  await page.locator('#outside').hover();
}

test('dark graph hover retains handoff leave reinitialization and keyboard focus', async ({ page }) => {
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await loadDarkGraphMenu(page);
  const first = page.locator('#dd1');
  const second = page.locator('#dd2');
  for (let pass = 0; pass < 2; pass++) {
    if (pass) await page.evaluate(() => themeReady());
    await first.hover();
    await expect(first).toHaveClass(/iconsShown/);
    await expect(first.locator('.iconWrapper')).toHaveCSS('opacity', '1');
    await second.hover();
    await expect(first).not.toHaveClass(/iconsShown/);
    await expect(second).toHaveClass(/iconsShown/);
    expect(await page.evaluate(() => graphMenuElement)).toBe('2');
    await page.locator('#outside').hover();
    await expect(second).not.toHaveClass(/iconsShown/);
    await expect(second.locator('.iconWrapper')).toHaveCSS('opacity', '0');
  }
  await page.locator('body').click({ position: { x: 500, y: 500 } });
  await page.keyboard.press('Tab');
  await expect(page.locator('#graph-one')).toBeFocused();
  await expect(first.locator('.iconWrapper')).toHaveCSS('opacity', '1');
  await expect(first).not.toHaveClass(/iconsShown/);
  expect(errors).toEqual([]);
});

test('dark graph timer snapshots its element before a class hook changes shared state', async ({ page }) => {
  await loadDarkGraphMenu(page);
  await page.evaluate(() => {
    window.savedDarkAddClass = $.fn.addClass;
    $.fn.addClass = function (name) {
      const result = savedDarkAddClass.apply(this, arguments);
      if (name === 'iconsShown') window.element = $('#dd2');
      return result;
    };
  });
  try {
    await page.locator('#dd1').hover();
    await expect(page.locator('#dd1')).toHaveClass(/iconsShown/);
    expect(await page.evaluate(() => graphMenuElement)).toBe('1');
    await expect(page.locator('#dd2')).not.toHaveClass(/iconsShown/);
  } finally {
    await page.evaluate(() => { $.fn.addClass = savedDarkAddClass; delete window.savedDarkAddClass; });
  }
});

for (const nativeApi of [true, false]) {
  test(`native own icon lookup preserves registry semantics with modern API ${nativeApi ? 'available' : 'absent'}`, async ({ page }) => {
    await loadLayout(page);
    const result = await page.evaluate(enabled => {
      const descriptor = Object.getOwnPropertyDescriptor(Object, 'hasOwn');
      try {
        if (!enabled) Object.defineProperty(Object, 'hasOwn', { value: undefined, configurable: true });
        const registry = Object.create(null);
        registry.add = 'fa fa-plus'; registry.hasOwnProperty = 'registry-value';
        window.kadupulIcons = registry;
        const ordinary = [iconClass('add'), iconClass('missing'), iconClass('hasOwnProperty'), iconSelector('add'), iconMarkup('add')];
        window.kadupulIcons = Object.create({ inherited: 'not-an-own-icon' });
        return { ordinary, inherited: iconClass('inherited') };
      } finally {
        Object.defineProperty(Object, 'hasOwn', descriptor);
      }
    }, nativeApi);
    expect(result).toEqual({ ordinary: ['fa fa-plus', '', 'registry-value', '.fa.fa-plus', '<i class="fa fa-plus" aria-hidden="true"></i>'], inherited: '' });
  });
}

for (const [action, marker] of [['disabled', 'cactiLoginSuspend'], ['remote', 'cactiRemoteState']]) {
  test(`automatic ${action} logout submits CSRF by POST under CSP and a foreign base`, async ({ page, baseURL }) => {
    await loadLayout(page);
    await page.route('**/monitoring/logout.php*', route => route.fulfill({ status: 204 }));
    await page.evaluate(() => {
      const policy = document.createElement('meta');
      policy.httpEquiv = 'Content-Security-Policy';
      policy.content = "default-src 'self'; script-src 'self' 'nonce-fixture'; form-action 'self'";
      document.head.appendChild(policy);
      const base = document.createElement('base');
      base.href = 'https://foreign.invalid/';
      document.head.appendChild(base);
      window.urlPath = '/monitoring/';
      window.csrfToken = 'fixture-token';
      $.ajaxQ = { abortAll() {} };
    });
    const request = page.waitForRequest(request => new URL(request.url()).pathname === '/monitoring/logout.php');
    await page.evaluate(marker => checkForRedirects(marker, null), marker);
    const sent = await request;
    expect(sent.method()).toBe('POST');
    expect(Object.fromEntries(new URLSearchParams(sent.postData()))).toEqual({ action, _csrf_token: 'fixture-token' });
    expect(new URL(sent.url()).origin).toBe(new URL(baseURL).origin);
    // An expired session fails CSRF and is redirected to this URL by GET; the reason must survive.
    expect(new URL(sent.url()).searchParams.get('action')).toBe(action);
  });
}

test('the idle timer ends the session by same-origin GET even with a token', async ({ page, baseURL }) => {
  await loadLayout(page);
  await page.route('**/monitoring/logout.php*', route => route.fulfill({ status: 204 }));
  await page.evaluate(() => {
    window.urlPath = '/monitoring/';
    window.csrfToken = 'fixture-token';
    $.ajaxQ = { abortAll() {} };
  });
  const request = page.waitForRequest(request => new URL(request.url()).pathname === '/monitoring/logout.php');
  await page.evaluate(() => {
    window.refreshIsLogout = true;
    window.refreshMSeconds = 1;
    setupPageTimeout();
  });
  const sent = await request;
  // A stale token must not route the logout through the CSRF callback.
  expect(sent.method()).toBe('GET');
  expect(new URL(sent.url()).origin).toBe(new URL(baseURL).origin);
  expect(new URL(sent.url()).searchParams.get('action')).toBe('timeout');
});

test('a user logout submits CSRF by POST without an automatic reason', async ({ page, baseURL }) => {
  await loadLayout(page);
  await page.route('**/monitoring/logout.php*', route => route.fulfill({ status: 204 }));
  const request = page.waitForRequest(request => new URL(request.url()).pathname === '/monitoring/logout.php');
  await page.evaluate(() => { window.urlPath = '/monitoring/'; window.csrfToken = 'fixture-token'; submitLogout(''); });
  const sent = await request;
  expect(sent.method()).toBe('POST');
  expect(new URL(sent.url()).search).toBe('');
  expect(Object.fromEntries(new URLSearchParams(sent.postData()))).toEqual({ action: '', _csrf_token: 'fixture-token' });
  expect(new URL(sent.url()).origin).toBe(new URL(baseURL).origin);
});

test('automatic logout without a CSRF token navigates by GET', async ({ page }) => {
  await loadLayout(page);
  await page.route('**/logout.php?*', route => route.fulfill({ status: 204 }));
  const request = page.waitForRequest(request => new URL(request.url()).pathname === '/monitoring/logout.php');
  await page.evaluate(() => { window.urlPath = '/monitoring/'; delete window.csrfToken; submitLogout('timeout'); });
  const sent = await request;
  expect(sent.method()).toBe('GET');
  expect(new URL(sent.url()).searchParams.get('action')).toBe('timeout');
});

test('logout refuses a foreign destination or unknown reason before creating a form', async ({ page }) => {
  await loadLayout(page);
  const result = await page.evaluate(() => {
    window.urlPath = 'https://foreign.invalid/';
    window.csrfToken = 'fixture-token';
    const foreign = submitLogout('timeout');
    window.urlPath = '/monitoring/';
    return [foreign, submitLogout('unknown'), document.forms.length];
  });
  expect(result).toEqual([false, false, 0]);
});

test('hiding the menu stores its state under the page last set by setGraphTabs', async ({ page }) => {
  await loadLayout(page);
  const result = await page.evaluate(() => {
    window.responsiveResizeGraphs = () => {};
    const errors = [];
    window.addEventListener('error', event => errors.push(event.message));
    const stored = {};
    window.Storages = { localStorage: { set: (key, value) => { stored[key] = value; },
      get: key => stored[key], isSet: key => key in stored } };
    setGraphTabs();
    menuHide(true);
    return { errors, state: stored['menuState_' + window.location.href] };
  });
  expect(result).toEqual({ errors: [], state: 'hidden' });
});

test('tree follows visible labels when a branch closes and the search field shrinks', async ({ page }) => {
  await loadLayout(page);
  await page.setContent('<div id="navigation" class="cactiTreeNavigationArea" style="width:200px">'
    + '<input id="searcher"><div id="jstree"><div><div class="jstree-anchor" style="width:130px">Short</div>'
    + '<div id="wide" class="jstree-anchor" style="width:450px">Wide</div></div></div></div>'
    + '<div class="cactiGraphContentArea"></div>');
  const widths = await page.evaluate(() => {
    Object.assign(window, { theme: 'modern', minTreeWidth: 100, maxTreeWidth: 350 });
    resizeTreePanel();
    const expanded = $('#navigation').width();
    $('#wide').hide();
    resizeTreePanel();
    return [expanded, $('#navigation').width(), $('#searcher').outerWidth(), $('.cactiGraphContentArea').css('margin-left')];
  });
  expect(widths).toEqual([350, 130, 60, '135px']);
});

test('last collapsible section leaves trailing controls alone on restore and click', async ({ page }) => {
  await loadLayout(page);
  await page.addScriptTag({ url: '/include/js/js.storage.js' });
  await page.setContent('<div class="spacer collapsible" id="section"><i class="' + icons['hide-section'] + '"></i></div>'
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

test('zoom stays on the selected archive when a graph ID repeats', async ({ page }) => {
  await loadLayout(page);
  await page.addScriptTag({ url: '/include/js/jquery-migrate.js' });
  await page.addScriptTag({ url: '/include/js/js.storage.js' });
  await page.addScriptTag({ url: '/include/js/jquery.zoom.js' });
  await page.evaluate(async () => {
    const source = await (await fetch('/include/js/jquery.zoom.js')).text();
    for (const key of source.match(/zoom_i18n_\w+/g)) window[key] = key;
    document.body.replaceChildren();
    for (const archive of [5, 0]) {
      const wrapper = $('<div class="graphWrapper" id="wrapper_7" graph_width="400">').appendTo('body');
      const image = buildGraphImage({
        local_graph_id: 7, rra_id: archive, graph_start: 100, graph_end: 500,
        image_width: 460, image_height: 200, graph_top: 10, graph_left: 20,
        graph_width: archive === 5 ? 320 : 400, graph_height: 150,
        type: 'png', image: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a6r0AAAAASUVORK5CYII='
      });
      wrapper.append(image);
      image.zoom({ inputfieldStartTime: 'date1', inputfieldEndTime: 'date2' });
    }
    $('.graphimage').last().trigger('mouseover');
  });
  await expect(page.locator('.graphWrapper').last().locator('#zoom-container')).toHaveCount(1);
  await expect(page.locator('.graphWrapper').first().locator('#zoom-container')).toHaveCount(0);
  const archive = await page.evaluate(() => {
    document.execCommand = () => true;
    $('.zoomContextMenuAction__link').first().trigger('click');
    const link = new URL($('#zoom-textarea').val(), location.href);
    const calls = [];
    Object.assign(window, { pageAction: 'graph', initializeGraph: () => calls.push('archive') });
    $.get = () => calls.push('session');
    $('.zoomContextMenuAction__zoom_out__2').first().trigger('click');
    return [link.searchParams.get('rra_id'), calls,
      $('.graphimage').toArray().map(image => image.getAttribute('graph_start'))];
  });
  expect(archive).toEqual(['0', ['archive', 'session'], ['100', '-100']]);
  await page.evaluate(() => $('.graphimage').first().trigger('mouseover').length);
  await expect(page.locator('.graphWrapper').first().locator('#zoom-container')).toHaveCount(1);
});

test('archive refresh keeps the newest range and isolates zoom details', async ({ page }) => {
  await loadLayout(page);
  const { execFileSync } = require('node:child_process');
  const script = execFileSync('php', ['-r', `
    require 'include/vendor/autoload.php';
    $twig = new Twig\\Environment(new Twig\\Loader\\FilesystemLoader('templates'));
    echo $twig->render('graphing/display/_archive-script.html.twig', ['nonce' => 'archive-test']);`],
  { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8' });
  await page.setContent(script);
  expect(await page.locator('script').evaluate(node => node.nonce)).toBe('archive-test');
  const results = await page.evaluate(() => {
    document.body.replaceChildren();
    $('body').append('<input id="graph_start" value="50"><input id="graph_end" value="80"><input id="thumbnails" value="true">');
    const rows = [0, 5].map(id => $('<div class="graphWrapper" id="wrapper_7" graph_id="7" graph_width="300" graph_height="120">')
      .attr({ rra_id: id, graph_start: 10 + id, graph_end: 40 }).appendTo('body'));
    const pending = [], calls = [];
    Object.assign(window, { urlPath: '/', responsiveResizeGraphs() {}, getPresentHTTPError() { calls.push('error'); } });
    $.fn.zoom = function(options) { calls.push([this.attr('rra_id'), options.serverTimeOffset]); };
    $.getJSON = (url, params) => {
      const request = $.Deferred();
      pending.push({ params, request });
      return request.promise();
    };
    const respond = (index, start) => pending[index].request.resolve({
      ...pending[index].params, graph_start: start, type: 'png', image: ''
    });
    rows.forEach(row => refreshGraphArchive(row, 120));
    refreshGraphArchive(rows[0], 120);
    respond(1, 15);
    respond(2, 25);
    respond(0, 10);
    const ranges = rows.map(row => row.find('img').attr('graph_start'));
    refreshGraphArchive(rows[0], 120);
    refreshGraphArchive(rows[0], 120, () => calls.push($('#graph_start').val()));
    pending[3].request.reject();
    respond(4, 55);
    refreshGraphArchive(rows[1], 120);
    pending[5].request.reject();
    return { ranges, calls, requests: pending.map(({ params }) => [params.rra_id, params.graph_start, params.graph_nolegend]) };
  });
  expect(results.ranges).toEqual(['25', '15']);
  expect(results.calls).toEqual([['5', 120], ['0', 120], ['0', 120], '55', 'error']);
  expect(results.requests).toEqual([['0', '10', true], ['5', '15', true], ['0', '10', true],
    ['0', '25', true], ['0', '50', true], ['5', '15', true]]);
});

test('opening graph utilities retires the overview refresh timer', async ({ page }) => {
  const { execFileSync } = require('node:child_process');
  const pages = JSON.parse(execFileSync('php', ['-r', `
    require 'include/vendor/autoload.php';
    require 'tests/Helpers/GraphZoomNativeHarness.php';
    foreach (['view', 'zoom'] as $action) {
        $result = GraphZoomNativeHarness::run(['actor' => 8, 'realms' => [27],
            'request' => ['action' => $action] + ($action === 'zoom' ? ['rra_id' => 5] : [])]);
        $pages[$action] = $result['html'];
    }
    echo json_encode($pages, JSON_THROW_ON_ERROR);`], { cwd: path.resolve(__dirname, '../..'), encoding: 'utf8' }));
  await loadLayout(page);
  await page.setContent('<div id="main"></div><ul id="breadcrumbs"></ul>');
  await page.evaluate(({ view, zoom }) => {
    Object.assign(window, { urlPath: '/', applySkin() {}, requests: [], timers: new Map() });
    const later = window.setTimeout, cancel = window.clearTimeout;
    window.setTimeout = (fn, ms, ...args) => {
      if (ms !== 30000) return later(fn, ms, ...args);
      const id = Symbol();
      timers.set(id, fn);
      return id;
    };
    window.clearTimeout = id => { if (!timers.delete(id)) cancel(id); };
    $.getJSON = (url, params) => {
      requests.push(params.rra_id);
      return $.Deferred().promise();
    };
    $.get = () => $.Deferred().resolve(zoom).promise();
    $('#main').html(view);
  }, pages);
  await expect.poll(() => page.evaluate(() => requests)).toEqual(['5', '7']);
  await page.evaluate(() => {
    window.oldTick = timers.get(graphTimeout);
    initializeGraph();
  });
  expect(await page.evaluate(() => timers.size)).toBe(1);
  await page.locator('.utils').first().evaluate(node => node.click());
  await expect.poll(() => page.evaluate(() => requests.length)).toBe(5);
  expect(await page.evaluate(() => {
    oldTick();
    return [timers.size, requests];
  })).toEqual([0, ['5', '7', '5', '7', '5']]);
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
