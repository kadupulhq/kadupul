// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';

const root = new URL('../../', import.meta.url);
const read = path => readFileSync(new URL(path, root), 'utf8');
const layout = read('include/layout.js');
const icons = JSON.parse(read('config/icons.json'));

// The map html_common_header() prints for a theme.
function iconMap(theme) {
  return { ...icons.icons, ...(icons.themes[theme] || {}) };
}

const iconHelpers = ['iconClass', 'iconSelector', 'iconMarkup'];

function layoutFunction(name) {
  const start = layout.indexOf(`function ${name}(`);
  assert.ok(start >= 0, `${name}() must exist`);
  return layout.slice(start, layout.indexOf('\n}\n', start) + 2);
}

// A small jQuery stand-in. It models the parts of jQuery the theme scripts
// depend on for the behaviour under test (namespaced events, sibling lookup,
// selectmenu widgets) and treats every other method as a chainable no-op.
function fakeJquery(nodes = {}) {
  const selectors = [];
  const calls = [];

  function bind(node, spec, fn) {
    const [type, ns = ''] = spec.split('.');
    (node.events ||= []).push({ type, ns, fn });
  }

  function unbind(node, spec) {
    if (spec === undefined) {
      node.events = [];
      return;
    }
    const [type, ns = ''] = spec.split('.');
    node.events = (node.events || []).filter(e => !((type === '' || e.type === type) && (ns === '' || e.ns === ns)));
  }

  function wrap(list, selector) {
    const self = {
      length: list.length,
      each(fn) { list.forEach((node, i) => fn.call(node, i, node)); return proxy; },
      on(spec, fn) { list.forEach(node => spec.split(' ').forEach(s => bind(node, s, fn))); return proxy; },
      off(spec) { list.forEach(node => unbind(node, spec)); return proxy; },
      unbind(spec) { list.forEach(node => unbind(node, spec)); return proxy; },
      resize(fn) { list.forEach(node => bind(node, 'resize', fn)); return proxy; },
      trigger(type) { list.forEach(node => (node.events || []).filter(e => e.type === type).forEach(e => e.fn.call(node, { target: node }))); return proxy; },
      add(extra) { return wrap(list.concat(extra), selector); },
      next(filter) {
        const found = list.map(node => node.next).filter(sibling => sibling && (!filter || sibling.matches === filter));
        return wrap(found, `${selector} + ${filter}`);
      },
      after(html) { list.forEach(node => { node.inserted = (node.inserted || 0) + 1; node.next = { html, matches: /fa-search/.test(html) ? 'i.fa.fa-search' : '' }; }); return proxy; },
      prop(name) { return list[0]?.props?.[name]; },
      val(value) { if (value === undefined) return list[0]?.value; list.forEach(node => { node.value = value; }); return proxy; },
      html(value) { list.forEach(node => { node.html = value; }); return proxy; },
      css(name, value) {
        calls.push({ selector, method: 'css', args: [name, value] });
        if (value === undefined && typeof name === 'string') return undefined;
        list.forEach(node => { node.style = { ...node.style, ...(typeof name === 'object' ? name : { [name]: value }) }; });
        return proxy;
      },
      selectmenu(arg) {
        const node = list[0];
        if (typeof arg === 'object') { list.forEach(n => { n.selectmenu = arg; }); return proxy; }
        if (arg === 'menuWidget') return wrap([node.menu ||= {}], `${selector} menu`);
        if (arg === 'instance') return node?.selectmenu ? {} : undefined;
        if (arg === 'close') { node.closes = (node.closes || 0) + 1; }
        return proxy;
      },
      autocomplete(arg) { if (typeof arg === 'object') list.forEach(node => { node.autocomplete = arg; }); return proxy; },
      click(fn) { if (fn) list.forEach(node => bind(node, 'click', fn)); return proxy; },
      change(fn) { calls.push({ selector, method: 'change', args: [fn] }); if (fn) list.forEach(node => bind(node, 'change', fn)); else self.trigger('change'); return proxy; },
      hover(enter, leave) { calls.push({ selector, method: 'hover', args: [enter, leave] }); list.forEach(node => { bind(node, 'mouseenter', enter); bind(node, 'mouseleave', leave || enter); }); return proxy; },
      closest() { return wrap(list.map(node => node.closest || node), selector); },
      attr(name, value) { if (value === undefined) return list[0]?.attrs?.[name]; return proxy; },
      addClass(name) { list.forEach(node => { (node.classes ||= new Set()).add(name); }); return proxy; },
      removeClass(name) { list.forEach(node => { node.classes?.delete(name); }); return proxy; },
    };
    const proxy = new Proxy(self, {
      get(target, prop) {
        if (prop in target) return target[prop];
        if (typeof prop === 'symbol' || prop === 'then') return undefined;
        return (...args) => { calls.push({ selector, method: prop, args }); return proxy; };
      },
    });
    return proxy;
  }

  function $(target) {
    if (typeof target === 'string') {
      selectors.push(target);
      return wrap(nodes[target] || [], target);
    }
    return wrap(target && typeof target === 'object' ? [target] : [], String(target));
  }

  return { $, selectors, calls };
}

const pageGlobals = [
  'searchFilter', 'searchRFilter', 'noFileSelected', 'urlPath', 'treeView', 'listView', 'previewView',
  'cactiHome', 'cactiProjectPage', 'cactiCommunityForum', 'cactiDocumentation', 'reportABug', 'aboutCacti',
  'cactiVersion', 'justCacti',
];

function loadTheme(theme, nodes = {}, extra = {}) {
  const jq = fakeJquery(nodes);
  const window = extra.window || {};
  const context = createContext({
    $: jq.$,
    jQuery: jq.$,
    window,
    location: {},
    document: { documentElement: { getAttribute: () => null, setAttribute() {} } },
    Storages: { localStorage: { isSet: () => false, get: () => null, set: () => {} } },
    basename: () => 'host.php',
    keepWindowSize: () => {},
    setNavigationScroll: () => {},
    ajaxAnchors: () => {},
    applyFilter: () => { context.filtered = (context.filtered || 0) + 1; },
    setTimeout: () => 0,
    clearTimeout: () => {},
    ...Object.fromEntries(pageGlobals.map(name => [name, name])),
    kadupulIcons: iconMap(theme),
    ...extra,
  });
  runInContext([...iconHelpers, 'setupThemeSearchIcons', 'setupThemeSelectmenus', 'setupThemeLogos', 'setupThemeFormControls'].map(layoutFunction).join('\n'), context);
  runInContext(read(`include/themes/${theme}/main.js`), context, { filename: new URL(`include/themes/${theme}/main.js`, root).href });
  return { context, ...jq };
}

const jqueryThemes = ['modern', 'dark', 'paper-plane', 'paw', 'sunrise'];

test('keepWindowSize keeps one resize handler however often applySkin runs', () => {
  const win = { events: [] };
  const { $ } = fakeJquery();
  const context = createContext({ $, window: win, waitForFinalEvent: () => {} });
  runInContext(layoutFunction('keepWindowSize'), context);

  $(win).on('resize.page', () => {});
  $(win).on('click', () => {});
  for (let i = 0; i < 5; i++) {
    context.keepWindowSize();
  }

  assert.equal(win.events.filter(e => e.ns === 'keepWindowSize').length, 1);
  assert.equal(win.events.filter(e => e.ns === 'page').length, 1, 'page resize handlers survive');
  assert.equal(win.events.filter(e => e.type === 'click').length, 1, 'other window events survive');
});

test('classic themeReady leaves the window handlers layout.js binds in place', () => {
  const win = { events: [] };
  const waits = [];
  const { context, $ } = loadTheme('classic', {}, {
    window: win,
    keepWindowSize: undefined,
    waitForFinalEvent: callback => waits.push(callback),
  });
  runInContext(layoutFunction('keepWindowSize'), context);
  let outsideClicks = 0;
  $(win).on('click', () => { outsideClicks++; });
  $(win).on('touchstart', () => {});

  for (let i = 0; i < 3; i++) {
    context.themeReady();
    context.keepWindowSize();
  }

  assert.deepEqual(win.events.map(e => `${e.type}.${e.ns}`).sort(), [
    'click.', 'resize.classicTheme', 'resize.keepWindowSize', 'touchstart.',
  ]);
  $(win).trigger('click');
  assert.equal(outsideClicks, 1, 'the menu close handler still fires');
  const queued = waits.length;
  $(win).trigger('resize');
  assert.equal(waits.length - queued, 1, 'one resize queues the debounced layout pass once');
});

for (const theme of jqueryThemes) {
  test(`${theme} adds each filter search icon once across repeated page loads`, () => {
    const filter = { attrs: { id: 'filter' } };
    const rfilter = { attrs: { id: 'rfilter' } };
    const filterd = { attrs: { id: 'filterd' }, next: { matches: 'i.fa.fa-search' } };
    const { context } = loadTheme(theme, {
      'input[id="filter"]': [filter],
      'input[id="rfilter"]': [rfilter],
      'input[id="filterd"]': [filterd],
    });

    context.themeReady();
    context.themeReady();
    context.themeReady();

    assert.equal(filter.inserted, 1);
    assert.equal(rfilter.inserted, 1);
    assert.equal(filterd.inserted, undefined, 'an icon already rendered next to the input is kept');
  });

  test(`${theme} sizes select menus without building a selector from the id`, () => {
    const dotted = { attrs: { id: 'plugin.form:field[1]' }, props: {} };
    const anonymous = { attrs: {}, props: {} };
    const multiple = { attrs: { id: 'multi' }, props: { multiple: true } };
    const { context, selectors } = loadTheme(theme, { select: [dotted, anonymous, multiple] });

    assert.doesNotThrow(() => context.themeReady());

    assert.equal(dotted.menu?.style?.['max-height'], '250px');
    assert.equal(anonymous.menu?.style?.['max-height'], '250px');
    assert.equal(multiple.selectmenu, undefined, 'multi-selects stay native');
    assert.deepEqual(selectors.filter(s => s.endsWith('-menu')), []);
  });
}

test('dark no longer binds a change handler to colour dropdowns', () => {
  const colour = { attrs: { id: 'color_id' } };
  const { context, calls } = loadTheme('dark', { '.colordropdown': [colour], 'select.colordropdown': [colour] });

  context.themeReady();

  assert.deepEqual(colour.events, undefined);
  assert.deepEqual(calls.filter(c => c.selector === '.colordropdown'), []);
  assert.doesNotMatch(read('include/themes/dark/main.js'), /background-color:#'\+color\+',/);
});

test('paw keeps its helpers local, sets both logos and inserts balanced footer markup', () => {
  const host = { attrs: { id: 'host' } };
  const callBack = { value: 'applyFilter()' };
  const menuLink = { closest: { attrs: { id: 'menu_console' } }, next: undefined };
  const otherItem = { attrs: { id: 'menu_graphs' } };
  const loginLogo = {};
  const logoutLogo = {};
  const { context, calls } = loadTheme('paw', {
    '#host': [host],
    '#call_back': [callBack],
    '#nav li:has(ul) a.active': [menuLink],
    'li.menuitem': [otherItem],
    '.cactiLoginLogo': [loginLogo],
    '.cactiLogoutLogo': [logoutLogo],
  });
  const before = new Set(Object.keys(context));

  context.themeReady();
  host.autocomplete.select.call(host, {}, { item: { id: 7 } });
  menuLink.events.find(e => e.type === 'click').fn.call(menuLink, { preventDefault() {} });

  const leaked = Object.keys(context).filter(key => !before.has(key) && key !== 'filtered');
  assert.deepEqual(leaked, []);
  assert.equal(context.filtered, 1, 'the host call back still runs');
  assert.match(loginLogo.html, /fa-paw/);
  assert.match(logoutLogo.html, /fa-paw/);
  assert.deepEqual(calls.filter(c => c.method === 'css' && c.args[1] === undefined && typeof c.args[0] === 'string'), [],
    'no css() getter is called for its side effect');

  const markup = read('include/themes/paw/main.js').match(/\$\('(<div id="cactiPageBottom"[^']*)'\)/)[1];
  assert.equal((markup.match(/<a\b/g) || []).length, (markup.match(/<\/a>/g) || []).length);
});

test('theme scripts only use icon classes the shipped Font Awesome defines', () => {
  let css;
  for (const path of ['include/fa/css/all.css', 'node_modules/@fortawesome/fontawesome-free/css/all.css']) {
    try {
      css = read(path);
      break;
    } catch {
      // try the next location
    }
  }
  assert.ok(css, 'build the browser assets (npm ci && npm run build) before this test');

  const missing = [];
  for (const theme of ['classic', 'modern', 'dark', 'paper-plane', 'paw', 'sunrise']) {
    const names = new Set(read(`include/themes/${theme}/main.js`).match(/\bfa-[a-z0-9-]+/g) || []);
    for (const name of names) {
      if (!new RegExp(`\\.${name}(?![a-z0-9-])`).test(css)) {
        missing.push(`${theme}: ${name}`);
      }
    }
  }
  assert.deepEqual(missing, []);
  assert.doesNotMatch(css, /\.fa-arrow-circle-o-up(?![a-z0-9-])/, 'the Font Awesome 4 names stay undefined');
});

test('midwinter draws its filter icon from a face that has the glyph', () => {
  assert.match(read('include/themes/midwinter/main.js'), /<div class="cactiTableFilter"><span><i class="'\+iconClass\('filter'\)\+'">/);
  const classes = iconMap('midwinter').filter.split(' ');

  // The free regular font has no sliders glyph, so .far draws a missing-glyph box.
  assert.ok(!classes.includes('far') && !classes.includes('fa-regular'), classes.join(' '));
  assert.ok(classes.includes('fa-sliders'), classes.join(' '));
});

test('multiselect link icons in layout.js exist in the shipped Font Awesome', () => {
  let css;
  for (const path of ['include/fa/css/all.css', 'node_modules/@fortawesome/fontawesome-free/css/all.css']) {
    try {
      css = read(path);
      break;
    } catch {
      // try the next location
    }
  }
  assert.ok(css, 'build the browser assets (npm ci && npm run build) before this test');

  const context = createContext({ kadupulIcons: iconMap('modern') });
  runInContext(iconHelpers.map(layoutFunction).join('\n') + '\n' + layout.match(/^var faIcons = \{[\s\S]*?^\};/m)[0], context);
  const icons = runInContext('faIcons', context);
  assert.ok(icons.collapseAll && icons.expandAll, 'jquery.multiselect reads collapseAll and expandAll');

  const missing = [];
  for (const [link, { icon }] of Object.entries(icons)) {
    for (const name of icon.match(/\bfa-[a-z0-9-]+/g) || []) {
      if (!new RegExp(`\\.${name}(?![a-z0-9-])`).test(css)) {
        missing.push(`${link}: ${name}`);
      }
    }
  }
  assert.deepEqual(missing, []);
});

test('dark shows the graph utility icons by class on hover and hides them on leave', () => {
  const first = { attrs: { id: 'dd1' } };
  const second = { attrs: { id: 'dd2' } };
  // layout.js declares these page globals before any theme script runs.
  const { context, calls } = loadTheme('dark', { '.graphDrillDown': [first, second], '#dd1': [first], '#dd2': [second] }, {
    graphMenuElement: 0,
    graphMenuTimer: undefined,
  });

  context.themeReady();
  // Run the 400 ms show and hide timers straight away; only these handlers fire from here on.
  context.setTimeout = fn => { fn(); return 1; };

  const hover = calls.find(call => call.selector === '.graphDrillDown' && call.method === 'hover');
  assert.ok(hover, 'dark binds hover handlers to graph cells');
  const [enter, leave] = hover.args;
  const shown = node => node.classes?.has('iconsShown') === true;

  enter.call(first);
  assert.ok(shown(first));

  enter.call(second);
  assert.ok(!shown(first), 'moving to another graph hides the previous icons');
  assert.ok(shown(second));

  leave.call(second);
  assert.ok(!shown(second));
});


test('midwinter menu storage and highlighting stay local to their calls', () => {
  const keyword = { value: 'router[1]' };
  const { context, calls } = loadTheme('midwinter', { "input[name='keyword']": [keyword] }, {});
  context.setMenuVisibility();
  assert.equal(Object.hasOwn(context, 'storage'), false);
  context.highlight();
  assert.equal(Object.hasOwn(context, 'pattern'), false);
  const unmark = calls.find(call => call.method === 'unmark');
  unmark.args[0].done();
  const mark = calls.find(call => call.method === 'markRegExp');
  assert.equal(mark.args[0].test('router[1]'), true);
  assert.equal(mark.args[0].test('router1'), false);
});

test('midwinter form callbacks keep temporary values out of the global object', () => {
  const button = { value: 'fixture.xml' };
  const select = { attrs: { id: 'fixture_select' }, props: { multiple: false } };
  const host = {};
  const { context, selectors } = loadTheme('midwinter', {
    '#cactiConsoleBackdrop': [{}], '.import_button': [button],
    select: [select], '#host': [host], '#call_back': [{ value: 'applyFilter' }],
  }, {});
  context.setupDefaultElements();
  button.events.find(event => event.type === 'change').fn.call(button);
  host.autocomplete.select.call(host, {}, { item: { id: 7 } });
  for (const name of ['text', 'id', 'callBack']) assert.equal(Object.hasOwn(context, name), false, name);
  assert.ok(selectors.includes('#fixture_select-menu'));
  assert.equal(context.filtered, 1);
});

test('midwinter graph hover retains shared timer state without leaking its element', () => {
  const graph = { attrs: { id: 'dd7' } };
  const timers = [];
  const { context } = loadTheme('midwinter', {
    '#cactiConsoleBackdrop': [{}], '.graphDrillDown': [graph],
  }, { graphMenuTimer: null, graphMenuElement: 0,
       setTimeout(callback) { timers.push(callback); return timers.length; } });
  // Browser globals are also window properties.
  context.window = context;
  context.setupDefaultElements();
  graph.events.find(event => event.type === 'mouseenter').fn.call(graph);
  assert.equal(Object.hasOwn(context, 'element'), false);
  assert.equal(context.graphMenuTimer, 1);
  graph.events.find(event => event.type === 'mouseleave').fn.call(graph);
  assert.equal(Object.hasOwn(context, 'element'), false);
  assert.equal(context.graphMenuTimer, 2);
});


test('midwinter navigation retains its first-match order and skips initialized menus', () => {
  const patterns = [
    '.cactiConsoleNavigationArea a[href$="/app/host.php?id=7"',
    '.cactiConsoleNavigationArea a[href$="/app/host.php"',
    '.cactiConsoleNavigationArea a[href$="/app/host.phpindex.php"',
    '.cactiConsoleNavigationArea a[href^="/app/host.php?action=edit"',
    '.cactiConsoleNavigationArea a[href^="/app/host.php"',
  ];
  for (let first = 0; first <= patterns.length; first++) {
    const nodes = Object.fromEntries(patterns.slice(first).map((pattern, index) => [pattern, [{ attrs: { id: String(first + index) } }]]));
    const { context, selectors } = loadTheme('midwinter', nodes, {
      window: { location: { pathname: '/app/host.php', search: '?id=7' } }, cactiAction: 'edit',
    });
    const selected = [];
    context.midWinterNavigation = element => selected.push(element.attr('id'));
    context.updateNavigation();
    assert.deepEqual(selected, first < patterns.length ? [String(first)] : []);
    assert.deepEqual(selectors.filter(selector => selector.startsWith('.cactiConsoleNavigationArea')), patterns.slice(0, Math.min(first + 1, patterns.length)));
    const count = selectors.length;
    runInContext('themeInitialized = true;', context);
    context.updateNavigation();
    assert.equal(selectors.length, count);
  }
});


test('midwinter theme color refresh preserves missing and existing attribute behavior', () => {
  for (const [current, cookie, desired, refresh] of [
    ['dark', 'dark', 'dark', false], ['light', 'dark', 'dark', true],
    ['dark', 'light', 'dark', true], [undefined, 'dark', 'dark', true],
    [undefined, null, null, false],
  ]) {
    const document = { documentElement: {
      dataset: current === undefined ? {} : { themeColor: current },
      getAttribute(name) { return name === 'data-theme-color' ? current ?? null : null; }, setAttribute() {},
    } };
    const { context } = loadTheme('midwinter', {}, { document });
    const calls = [];
    context.getCookieValue = () => cookie;
    context.setCookieValue = (...args) => calls.push(['cookie', ...args]);
    context.setDocumentAttribute = (...args) => calls.push(['attribute', ...args]);
    context.initializeGraphs = force => calls.push(['graphs', force]);
    context.checkThemeColorSetup(desired);
    assert.deepEqual(calls, refresh ? [['attribute', 'theme-color', desired], ['cookie', 'CactiColorMode', desired], ['graphs', true]] : []);
  }
});

test('manual and automatic Midwinter changes refresh the active archive view only', () => {
  const calls = [];
  const { context } = loadTheme('midwinter', {}, {
    document: { documentElement: { dataset: {}, getAttribute: () => null, setAttribute() {} } },
    pageAction: 'graph', lightColorMode: 'light', darkColorMode: 'dark',
    initializeGraph: () => calls.push('archive'),
    initializeGraphs: force => calls.push(force),
  });
  context.$ = selector => ({ length: selector === '.graphWrapper[rra_id]' ? 1 : 0, text() {} });
  context.getCookieValue = () => null;
  context.setCookieValue = () => {};
  context.toggleColorMode();
  context.checkThemeColorSetup('dark');
  context.pageAction = 'tree';
  context.toggleColorMode();
  assert.deepEqual(calls, ['archive', 'archive', true]);
});

test('midwinter fullscreen retains exit, document and selected-element behavior', () => {
  for (const mode of ['exit', 'document', 'element']) {
    const calls = [];
    const document = {
      fullscreenElement: mode === 'exit' ? {} : null,
      documentElement: { getAttribute() { return null; }, setAttribute() {},
        requestFullscreen() { calls.push('document'); return Promise.resolve(); } },
      exitFullscreen() { calls.push('exit'); return Promise.resolve(); },
      getElementById(id) { return { requestFullscreen() { calls.push(id); return Promise.resolve(); } }; },
    };
    const { context } = loadTheme('midwinter', {}, { document });
    context.toggleFullscreen(mode === 'element' ? 'graph-slot' : false);
    assert.deepEqual(calls, [mode === 'element' ? 'graph-slot' : mode]);
  }
});

test('midwinter form and graph handlers bind once across repeated theme setup', () => {
  const button = { value: 'fixture.xml' };
  const graph = { attrs: { id: 'dd7' } };
  const { context, $, calls } = loadTheme('midwinter', {
    '#cactiConsoleBackdrop': [{}], '.import_button': [button], '.graphDrillDown': [graph],
  });
  $(button).on('change.plugin', () => {});
  $(graph).on('mouseenter.plugin', () => {});
  for (let count = 0; count < 3; count++) context.setupDefaultElements();
  assert.equal(button.events.filter(event => event.type === 'change' && event.ns !== 'plugin').length, 1);
  assert.equal(graph.events.filter(event => event.type === 'mouseenter' && event.ns !== 'plugin').length, 1);
  assert.equal(graph.events.filter(event => event.type === 'mouseleave').length, 1);
  assert.equal(button.events.filter(event => event.ns === 'plugin').length, 1);
  assert.equal(graph.events.filter(event => event.ns === 'plugin').length, 1);
  $(button).trigger('change');
  assert.equal(calls.filter(call => call.method === 'text' && call.args[0] === 'fixture.xml').length, 1);
});

function functionSource(path, name) {
  const source = read(path);
  const start = source.indexOf(`function ${name}(`);
  assert.ok(start >= 0, `${name}() must exist in ${path}`);
  return source.slice(start, source.indexOf('\n}\n', start) + 2);
}

test('classic get_height stores the navigation sizes as whole numbers', () => {
  const sizes = {
    '#navigation': { prop: () => '120.9px', height: () => 80.4 },
    '#navigation_right': { prop: () => '200', height: () => '45.5' },
  };
  const context = createContext({ $: selector => selector === window ? { height: () => 700 } : sizes[selector] });
  const window = {};
  context.window = window;
  runInContext(`${functionSource('include/themes/classic/main.js', 'get_height')}; get_height();`, context);
  assert.deepEqual([context.nsh, context.nrsh, context.nh, context.nrh, context.wht], [120, 200, 80, 45, 700]);
});

test('midwinter themeLoader starts loading unless the theme is ready and no reload is forced', () => {
  for (const [ready, force, loads] of [[false, false, true], [false, true, true], [true, true, true], [true, false, false]]) {
    const written = [];
    const context = createContext({
      getDocumentAttribute: () => (ready ? 'ready' : 'loading'),
      setDocumentAttribute: (name, value) => written.push([name, value]),
    });
    runInContext(`${functionSource('include/themes/midwinter/main.js', 'themeLoader')}; themeLoader('on', ${force});`, context);
    assert.deepEqual(written, loads ? [['theme-state', 'loading']] : [], `ready=${ready} force=${force}`);
  }
  const written = [];
  const context = createContext({ getDocumentAttribute: () => 'loading', setDocumentAttribute: (name, value) => written.push([name, value]) });
  runInContext(`${functionSource('include/themes/midwinter/main.js', 'themeLoader')}; themeLoader();`, context);
  assert.deepEqual(written, [['theme-state', 'ready']]);
});

test('only a forced reload restarts a ready Midwinter theme', () => {
  const attributes = new Map();
  const document = { documentElement: {
    getAttribute: name => attributes.get(name) ?? null,
    setAttribute: (name, value) => attributes.set(name, value),
  } };
  const { context } = loadTheme('midwinter', {}, { document });
  assert.equal(attributes.get('data-theme-state'), 'loading');
  context.themeLoader();
  assert.equal(attributes.get('data-theme-state'), 'ready');
  context.themeLoader('on');
  assert.equal(attributes.get('data-theme-state'), 'ready');
  context.themeLoader('on', true);
  assert.equal(attributes.get('data-theme-state'), 'loading');
});

test('sunrise highlights the scroll-up control unless the menu is at its origin', () => {
  const source = read('include/themes/sunrise/main.js');
  const start = source.indexOf("$('#navigation_right').unbind().scroll(");
  const handler = source.slice(source.indexOf('function', start), source.indexOf('\n    });', start) + '\n    }'.length);
  for (const [x, y, color] of [[0, 0, ''], [5, 0, '#93CEFF'], [0, 5, '#93CEFF'], [3, 4, '#93CEFF']]) {
    const css = [];
    const context = createContext({
      $: selector => (selector === '.bottom_scroll_up' ? { css: value => css.push(value) } : { scrollLeft: () => x, scrollTop: () => y }),
    });
    runInContext(`(${handler})()`, context);
    // Objects built inside the vm context have another realm's prototype, so compare their JSON.
    assert.equal(JSON.stringify(css), JSON.stringify([{ color }]), `x=${x} y=${y}`);
  }
});
