// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later
const { test, expect } = require('@playwright/test');

// The frame templates/identity_access/account_profile.html.twig renders around
// a plugin's own tab (AccountProfileRoutesTest pins its parts), with the
// shipped scripts and theme style sheets.
const escape = text => text.replaceAll('&', '&amp;').replaceAll('"', '&quot;');
const profile = (theme, markup) => {
  const tab = `<!DOCTYPE html><html lang="en" dir="ltr"><head><meta charset="UTF-8"><base href="/" target="_top">
<meta name="csrf-token" content="page-token"><link rel="stylesheet" href="/include/themes/${theme}/main.css">
<script src="/include/csrf.js"></script></head><body>${markup}</body></html>`;
  return `<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Edit Profile</title>
<script src="/include/js/account-profile.js" defer></script></head>
<body><iframe id="profile-plugin-tab" title="Plugin" width="100%" height="600" srcdoc="${escape(tab)}"></iframe></body></html>`;
};

async function open(page, theme, markup) {
  await page.route('**/account/profile?tab=plugin', route => route.request().method() === 'GET'
    ? route.fulfill({ contentType: 'text/html', body: profile(theme, markup) })
    : route.fulfill({ contentType: 'text/html', body: '<title>Received</title>' }));
  await page.goto('/account/profile?tab=plugin');
  return page.frameLocator('#profile-plugin-tab');
}

for (const theme of ['classic', 'dark', 'midwinter', 'modern', 'paper-plane', 'paw', 'sunrise']) {
  test(`${theme}: the frame shows plugin content and follows it as it grows and shrinks`, async ({ page }) => {
    const tab = await open(page, theme, '<details><summary>More</summary><div style="height: 1500px">Long</div></details><p>End</p>');
    const height = () => page.locator('#profile-plugin-tab').evaluate(frame => frame.offsetHeight);
    await expect.poll(height).toBeLessThan(400);
    await expect(tab.locator('body')).toHaveCSS('opacity', '1');
    await tab.getByText('More').click();
    await expect.poll(height).toBeGreaterThan(1500);
    await tab.getByText('End').scrollIntoViewIfNeeded();
    await expect(tab.getByText('End')).toBeInViewport();
    await tab.getByText('More').click();
    await expect.poll(height).toBeLessThan(400);
  });
}

for (const [name, added] of [['Save', false], ['Added later', true]]) {
  test(`a plugin form without an action submits to the profile tab with the page token: ${name}`, async ({ page }) => {
    const form = `<form method="post"><input name="action" value="save"><button>${name}</button></form>`;
    const tab = await open(page, 'modern', added ? '<p>Empty</p>' : form);
    if (added) {
      await expect(tab.getByText('Empty')).toBeVisible();
      await page.waitForFunction(() => document.getElementById('profile-plugin-tab').style.height !== '');
      await tab.locator('body').evaluate((body, html) => body.insertAdjacentHTML('beforeend', html), form);
    }
    const posted = page.waitForRequest(request => request.method() === 'POST');
    await tab.getByRole('button', { name }).click();
    const request = await posted;
    expect(request.url()).toMatch(/\/account\/profile\?tab=plugin$/);
    expect(new URLSearchParams(request.postData()).get('_csrf_token')).toBe('page-token');
    await expect(page).toHaveTitle('Received');
  });
}

test('a plugin form for another site keeps its address and gets no token', async ({ page }) => {
  const tab = await open(page, 'modern', '<form method="post" action="https://example.test/save"><input name="a" value="1"><button>Send</button></form>');
  await page.route('https://example.test/**', route => route.fulfill({ contentType: 'text/html', body: '<title>Elsewhere</title>' }));
  const posted = page.waitForRequest(request => request.method() === 'POST');
  await tab.getByRole('button', { name: 'Send' }).click();
  const request = await posted;
  expect(request.url()).toBe('https://example.test/save');
  expect(request.postData()).toBe('a=1');
});
