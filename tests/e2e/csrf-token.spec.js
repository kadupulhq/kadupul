// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// include/csrf.js in Chromium under the nonce CSP, against the real bootstrap
// check: csrf-token-endpoint.php renders the session's Symfony page token the
// way html_common_header() does and judges each submission with
// kadupul_csrf_request_is_valid(). tests/Unit/csrf-token.test.mjs covers the
// same script in a fake DOM.

const { test, expect } = require('@playwright/test');
require('./browser-coverage').collectThemeCoverage(test);

const origin = 'http://127.0.0.1:9088';
const endpoint = '/tests/e2e/csrf-token-endpoint.php';
const foreign = 'https://other.example';

async function open(page, markup = '', query = {}) {
  const foreignRequests = [];
  await page.route(`${foreign}/**`, route => {
    const request = route.request();
    foreignRequests.push({ url: request.url(), method: request.method(), body: request.postData(), headers: request.headers() });
    return route.fulfill({ contentType: 'text/html', body: '<p>foreign</p>', headers: { 'Access-Control-Allow-Origin': origin } });
  });
  const params = new URLSearchParams({ markup, ...query });
  await page.goto(`${endpoint}?${params}`);
  const token = await page.locator('meta[name="csrf-token"]').getAttribute('content');
  expect(token).toBeTruthy();
  expect(await page.evaluate(() => typeof window.kadupulCsrf === 'object' && typeof window.jQuery === 'function')).toBe(true);
  return { token, foreignRequests };
}

// Browser coverage keeps only the scripts of the document that is open when a
// test ends, so every test ends on the protected page.
async function finish(page) {
  await page.goto(endpoint);
}

async function decision(page) {
  return JSON.parse(await page.locator('body').innerText());
}

test('a same-origin POST form submits the page token and the server accepts it', async ({ page }) => {
  const { token } = await open(page, `<form id="save" method="post" action="${endpoint}"><input name="action" value="save"><button>Save</button></form>`);
  await page.locator('#save button').click();
  await page.waitForURL(url => url.pathname === endpoint);
  const result = await decision(page);
  expect(result).toMatchObject({ method: 'POST', valid: true, field: token, query: '' });
  expect(page.url()).not.toContain(token);
  await finish(page);
});

test('a form without the token, or with a stale one, is refused by the server', async ({ page }) => {
  const { token } = await open(page, '');
  // page.request shares the browser session cookie but not include/csrf.js.
  const post = async (options) => (await page.request.post(endpoint, options)).json();
  expect(await post({ form: { action: 'save' } })).toMatchObject({ valid: false });
  expect(await post({ form: { action: 'save', _csrf_token: 'forged' } })).toMatchObject({ valid: false });
  expect(await post({ form: { action: 'save', _csrf_token: token } })).toMatchObject({ valid: true });
  // A token in the URL never counts.
  expect((await page.request.post(`${endpoint}?_csrf_token=${encodeURIComponent(token)}`, { form: { action: 'save' } }).then(r => r.json())).valid).toBe(false);
  // A new page token makes the earlier one stale.
  await page.goto(`${endpoint}?rotate=1`);
  expect(await post({ headers: { 'X-CSRF-Token': token } })).toMatchObject({ valid: false });
  await finish(page);
});

test('jQuery and fetch requests carry the header only for unsafe same-origin calls', async ({ page }) => {
  const { token, foreignRequests } = await open(page, '', { csp: 'off' });
  const results = await page.evaluate(async ([url, other]) => {
    const ajax = settings => new Promise(resolve => jQuery.ajax(settings).always((data, status, xhr) => resolve(typeof data === 'object' ? data : null)));
    return {
      post: await ajax({ url, type: 'POST', data: { action: 'save' } }),
      lowercase: await ajax({ url, method: 'post', data: 'action=save' }),
      get: await ajax({ url: url + '?probe=1', type: 'GET' }),
      put: await (await fetch(url, { method: 'PUT', body: '{}' })).json(),
      del: await (await fetch(new Request(url, { method: 'DELETE' }))).json(),
      foreign: await ajax({ url: other + '/collect', type: 'POST', data: 'action=save' }),
    };
  }, [endpoint, foreign]);
  for (const name of ['post', 'lowercase', 'put', 'del']) {
    expect(results[name], name).toMatchObject({ valid: true, header: token, field: null });
  }
  expect(results.get).toMatchObject({ method: 'GET', header: null });
  expect(foreignRequests).toHaveLength(1);
  expect(foreignRequests[0].headers['x-csrf-token']).toBeUndefined();
  expect(foreignRequests[0].body).toBe('action=save');
  await finish(page);
});

test('a submitter formaction decides the destination in both directions', async ({ page }) => {
  const markup = `
    <form id="local" method="post" action="${endpoint}">
      <input name="action" value="save">
      <button id="away" formaction="${foreign}/collect">Away</button>
      <button id="stay">Stay</button>
    </form>
    <form id="remote" method="post" action="${foreign}/collect">
      <input name="action" value="save">
      <button id="back" formaction="${endpoint}">Back</button>
      <button id="out">Out</button>
    </form>
    <button id="asget" form="local" formmethod="get">As GET</button>`;
  let { token, foreignRequests } = await open(page, markup, { csp: 'off' });
  await page.locator('#away').click();
  await page.waitForURL(`${foreign}/collect`);
  expect(foreignRequests).toHaveLength(1);
  expect(new URLSearchParams(foreignRequests[0].body).has('_csrf_token')).toBe(false);

  ({ token, foreignRequests } = await open(page, markup, { csp: 'off' }));
  await page.locator('#out').click();
  await page.waitForURL(`${foreign}/collect`);
  expect(new URLSearchParams(foreignRequests[0].body).has('_csrf_token')).toBe(false);

  ({ token } = await open(page, markup));
  await page.locator('#back').click();
  await page.waitForURL(url => url.pathname === endpoint);
  expect(await decision(page)).toMatchObject({ valid: true, field: token });

  ({ token } = await open(page, markup));
  await page.locator('#asget').click();
  await page.waitForURL(url => url.pathname === endpoint && url.searchParams.get('action') === 'save');
  expect(page.url()).not.toContain('_csrf_token');
  expect(page.url()).not.toContain(token);
  await finish(page);
});

test('a <base> pointing elsewhere moves relative targets off-origin, and the token stays home', async ({ page }) => {
  const markup = `<form id="relative" method="post" action="collect"><input name="action" value="save"><button>Go</button></form>`;
  const { token, foreignRequests } = await open(page, markup, { base: `${foreign}/`, csp: 'off' });
  const xhr = await page.evaluate(async () => new Promise(resolve => {
    const request = new XMLHttpRequest();
    request.open('POST', 'collect');
    request.onloadend = () => resolve(request.status);
    request.send('action=save');
  }));
  expect(xhr).toBe(200);
  await page.locator('#relative button').click();
  await page.waitForURL(`${foreign}/collect`);
  expect(foreignRequests).toHaveLength(2);
  for (const request of foreignRequests) {
    expect(request.headers['x-csrf-token']).toBeUndefined();
    expect(request.body).not.toContain(token);
  }
  await finish(page);
});

test('a same-origin <base> keeps relative targets local and tokened', async ({ page }) => {
  const markup = `<form id="relative" method="post" action="csrf-token-endpoint.php"><input name="action" value="save"><button>Go</button></form>`;
  const { token } = await open(page, markup, { base: `${origin}/tests/e2e/` });
  await page.locator('#relative button').click();
  await page.waitForURL(url => url.pathname === endpoint);
  expect(await decision(page)).toMatchObject({ valid: true, field: token });
  await finish(page);
});

test('content replaced by AJAX and a second copy of the script keep one working set of wrappers', async ({ page }) => {
  const { token } = await open(page);
  const state = await page.evaluate(async url => {
    const before = { submit: HTMLFormElement.prototype.submit, open: XMLHttpRequest.prototype.open, fetch: window.fetch };
    await new Promise((resolve, reject) => {
      const script = document.createElement('script');
      script.nonce = document.querySelector('script[nonce]').nonce;
      script.src = '/include/csrf.js?again';
      script.onload = resolve;
      script.onerror = reject;
      document.head.appendChild(script);
    });
    // Replace the page body the way loadPage() does, then submit the new form.
    jQuery('#main').html(`<form id="late" method="post" action="${url}"><input name="action" value="late"><button>Late</button></form>`);
    return {
      same: HTMLFormElement.prototype.submit === before.submit && XMLHttpRequest.prototype.open === before.open && window.fetch === before.fetch,
      fields: document.querySelectorAll('input[name="_csrf_token"]').length,
    };
  }, endpoint);
  expect(state).toEqual({ same: true, fields: 0 });
  await page.locator('#late button').click();
  await page.waitForURL(url => url.pathname === endpoint);
  const result = await decision(page);
  expect(result).toMatchObject({ valid: true, field: token });
  await finish(page);
});

test('under the shipped CSP a foreign <base> is ignored, so relative targets stay local and keep the token', async ({ page }) => {
  const markup = `<form id="relative" method="post" action="csrf-token-endpoint.php"><input name="action" value="save"><button>Go</button></form>`;
  const { token, foreignRequests } = await open(page, markup, { base: `${foreign}/` });
  expect(await page.evaluate(() => document.baseURI)).toBe(`${origin}${endpoint.replace(/[^/]*$/, '')}` + 'csrf-token-endpoint.php?' + new URL(page.url()).search.slice(1));
  await page.locator('#relative button').click();
  await page.waitForURL(url => url.pathname === endpoint);
  expect(await decision(page)).toMatchObject({ valid: true, field: token });
  expect(foreignRequests).toHaveLength(0);
  await finish(page);
});

test('a programmatic submit() is protected and causes no CSP violation', async ({ page }) => {
  const { token } = await open(page, `<form id="auto" method="post" action="${endpoint}"><input name="action" value="auto"></form>`);
  expect(await page.evaluate(() => window.violations)).toEqual([]);
  await page.evaluate(() => document.getElementById('auto').submit());
  await page.waitForURL(url => url.pathname === endpoint);
  expect(await decision(page)).toMatchObject({ valid: true, field: token, query: '' });
  await finish(page);
});
