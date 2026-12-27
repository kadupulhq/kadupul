// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

const { test, expect } = require('@playwright/test');

for (const theme of ['classic', 'dark', 'midwinter', 'modern', 'paper-plane', 'paw', 'sunrise']) {
  test(`detail graphs fit the printed page in ${theme}`, async ({ page, baseURL }) => {
    await page.setViewportSize({ width: 720, height: 900 });
    await page.setContent(`
      <link rel="stylesheet" href="${baseURL}/include/themes/${theme}/main.css">
      <link rel="stylesheet" media="print" href="${baseURL}/include/graph-print.css">
      <div id="cactiContent" class="cactiContent" style="height: 400px">
      <div id="navigation_right" class="cactiGraphContentArea" style="display:block;height: 400px">
      <main id="main" style="position:relative;display:block">
      <table class="cactiTable graphDetailView">
        <tr class="tableHeader"><td>Traffic</td></tr>
        <tr class="tableRowGraph"><td class="center">
          <table class="graphWrapperOuter"><tr><td>
            <div class="graphWrapper" style="width: 1440px">
              <img class="graphimage" width="1440" height="480" alt="Traffic"
                src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='1440' height='480'/%3E">
            </div>
          </td><td class="graphDrillDown noprint">Tools</td></tr></table>
        </td></tr>
      </table></main></div></div>`);
    await page.evaluate(() => {
      const row = document.querySelector('.tableRowGraph');
      for (let n = 0; n < 5; n++) row.after(row.cloneNode(true));
    });
    const image = page.locator('.graphimage').first();
    const tools = page.locator('.graphDrillDown').first();
    const screenHeight = await page.locator('#navigation_right').evaluate(node => node.clientHeight);
    await expect(tools).toBeVisible();
    await page.emulateMedia({ media: 'print' });
    await expect(tools).toBeHidden();
    await expect(page.locator('.tableRowGraph').first()).toHaveCSS('break-inside', 'avoid');
    await expect(image).toHaveCSS('print-color-adjust', 'exact');
    const panel = page.locator('#navigation_right');
    expect(await panel.evaluate(node => node.clientHeight)).toBeGreaterThan(900);
    expect(await panel.evaluate(node => node.scrollHeight <= node.clientHeight + 1)).toBe(true);
    const box = await image.boundingBox();
    expect(box.width).toBeGreaterThan(500);
    expect(box.x + box.width).toBeLessThanOrEqual(720);
    expect(Math.abs(box.height - box.width / 3)).toBeLessThan(1);
    if (theme === 'sunrise') {
      await expect(image).toHaveCSS('background-color', 'rgb(4, 51, 91)');
    }
    await page.emulateMedia({ media: 'screen' });
    expect(await panel.evaluate(node => node.clientHeight)).toBe(screenHeight);
    await expect(tools).toBeVisible();
  });
}
