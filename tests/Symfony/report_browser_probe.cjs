// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later
//
// Drives public/js/reports.js under the served CSP: the details format
// toggle, the item type field sets, the device picker search and the tree
// reload, then saves a text item through the real form.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { publishReportCoverage, browserSourceSnapshot } = require('../e2e/browser-coverage');
const { chromium } = require('../e2e/node_modules/playwright');
const v8ToIstanbul = require('../e2e/node_modules/v8-to-istanbul');
const { createCoverageMap } = require('../e2e/node_modules/istanbul-lib-coverage');

const scriptPath = '/public/js/reports.js';
// Names the step a failure stopped at, without page data or cookies.
let stage = 'start';

async function main(input) {
    const snapshot = process.env.KADUPUL_BROWSER_COVERAGE ? browserSourceSnapshot() : null;
    const origin = new URL(input.base);
    assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(origin.hostname));
    for (const id of [input.reportId, input.treeId, input.deviceId]) {
        assert.match(String(id), /^[1-9][0-9]{0,7}$/);
    }
    assert.equal(typeof input.deviceName, 'string');
    assert.ok(['/app.php', '/public/index.php'].includes(input.front));
    const sourceFile = path.resolve(__dirname, '../../public/js/reports.js');
    const source = fs.readFileSync(sourceFile, 'utf8');
    const navigationLine = source.split('\n').findIndex(line => line.includes('window.location.assign(target)'));
    assert.ok(navigationLine >= 0);
    const browser = await chromium.launch({ headless: true });
    const browserTimeout = setTimeout(() => browser.close().catch(() => {}), 80000);
    try {
        const context = await browser.newContext();
        await context.addCookies(input.cookies);
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const cdp = await context.newCDPSession(page);
        const scriptSources = new Map();
        cdp.on('Debugger.scriptParsed', script => {
            if (/^https?:\/\//.test(script.url) && new URL(script.url).pathname.endsWith(scriptPath)) {
                scriptSources.set(script.scriptId, cdp.send('Debugger.getScriptSource', { scriptId: script.scriptId }));
            }
        });
        await cdp.send('Debugger.enable');
        await cdp.send('Profiler.enable');
        await cdp.send('Profiler.startPreciseCoverage', { callCount: true, detailed: true });
        const scripts = [];
        // A navigation discards the page's script, so its counts are taken first.
        async function captureCoverage() {
            const taken = await cdp.send('Profiler.takePreciseCoverage');
            for (const entry of taken.result) {
                if (!scriptSources.has(entry.scriptId)) continue;
                const captured = await scriptSources.get(entry.scriptId);
                assert.equal(captured.scriptSource, source);
                scripts.push({ ...entry, source: captured.scriptSource });
            }
        }
        const open = async url => {
            const response = await page.goto(url);
            assert.equal(response?.status(), 200, `HTTP ${response?.status() ?? 'no-response'} for ${new URL(url).pathname}`);
            assert.ok(response.headers()['content-security-policy'].includes("default-src 'self'"));
            const asset = await page.locator(`script[src$="${scriptPath}"]`).getAttribute('src');
            assert.equal(asset, scriptPath);
        };
        const hidden = async id => page.locator(`#${id}`).evaluate(element => element.closest('div').hidden);
        const pickerHidden = async name => page.locator(`[data-picker="${name}"]`).evaluate(element => element.hidden);

        stage = 'details';
        // Details: custom format HTML swaps the default font and alignment for a format file.
        await open(`${input.base}${input.front}/reports/admin/${input.reportId}`);
        assert.equal(await page.locator('#report_cformat').isChecked(), false);
        assert.deepEqual([await hidden('report_font_size'), await hidden('report_alignment'), await hidden('report_format_file')], [false, false, true]);
        await page.locator('#report_cformat').check();
        assert.deepEqual([await hidden('report_font_size'), await hidden('report_alignment'), await hidden('report_format_file')], [true, true, false]);
        await captureCoverage();

        stage = 'item types';
        // Item form: each type shows only its fields.
        const itemPath = `${input.front}/reports/admin/${input.reportId}/items/new`;
        await open(`${input.base}${itemPath}`);
        const expected = {
            1: { report_item_tree_id: true, report_item_item_text: true, host_id: false, local_graph_id: false },
            2: { report_item_tree_id: true, report_item_item_text: false, host_id: true, local_graph_id: true },
            3: { report_item_tree_id: false, report_item_item_text: true, host_id: true, local_graph_id: true },
            4: { report_item_tree_id: true, report_item_item_text: true, host_id: true, local_graph_id: true },
            5: { report_item_tree_id: true, report_item_item_text: true, host_id: false, local_graph_id: true },
        };
        for (const [type, fields] of Object.entries(expected)) {
            await page.selectOption('#report_item_item_type', type);
            for (const [field, isHidden] of Object.entries(fields)) {
                const actual = field.startsWith('report_item_') ? await hidden(field) : await pickerHidden(field);
                assert.equal(actual, isHidden, `type ${type}: ${field}`);
            }
        }

        stage = 'device picker';
        // The device picker searches the options route and stores the chosen id.
        const options = page.waitForResponse(response => new URL(response.url()).pathname.endsWith('/reports/admin/options/hosts'));
        await page.locator('#host_id_search').focus();
        assert.equal((await options).status(), 200);
        await page.waitForFunction(name => [...document.querySelectorAll('#host_id_choices option')].some(option => option.value === name), input.deviceName);
        await page.locator('#host_id_search').fill(input.deviceName);
        assert.equal(await page.locator('#report_item_host_id').inputValue(), String(input.deviceId));

        stage = 'tree reload';
        // A new tree reloads the form for that tree's branches, under the same front controller.
        await page.selectOption('#report_item_item_type', '3');
        const breakpoint = await cdp.send('Debugger.setBreakpointByUrl', { lineNumber: navigationLine, urlRegex: '/public/js/reports\\.js$' });
        let paused;
        const navigationRequested = new Promise(resolve => {
            paused = resolve;
        });
        cdp.once('Debugger.paused', paused);
        const treeChanged = page.selectOption('#report_item_tree_id', String(input.treeId));
        treeChanged.catch(() => {});
        let navigationTimeout;
        let pending;
        try {
            pending = await Promise.race([navigationRequested, new Promise((_, reject) => {
                navigationTimeout = setTimeout(() => reject(new Error('The real tree reload was not reached.')), 15000);
            })]);
        } finally {
            clearTimeout(navigationTimeout);
        }
        assert.ok(pending.hitBreakpoints.includes(breakpoint.breakpointId));
        assert.equal(pending.callFrames[0].location.lineNumber, navigationLine);
        await captureCoverage();
        await cdp.send('Debugger.removeBreakpoint', { breakpointId: breakpoint.breakpointId });
        await cdp.send('Debugger.resume');
        await treeChanged;
        await page.waitForURL(url => url.pathname === itemPath && url.searchParams.get('tree_id') === String(input.treeId));
        assert.equal(await page.locator('#report_item_tree_id').inputValue(), String(input.treeId));

        stage = 'save';
        // The form still saves under the CSP once the script has run.
        await page.selectOption('#report_item_item_type', '2');
        await page.fill('#report_item_item_text', 'browser report ☃ 😁');
        await captureCoverage();
        const [submitted] = await Promise.all([
            page.waitForResponse(response => response.request().method() === 'POST'),
            page.locator('#report-item button[type="submit"]').click(),
        ]);
        if (submitted.status() !== 303) {
            await page.waitForLoadState();
            const problems = await page.locator('#report-item li, [role="alert"]').allInnerTexts();
            throw new Error(`item save answered ${submitted.status()}: ${JSON.stringify(problems)}`);
        }
        const itemPrefix = `${input.front}/reports/admin/${input.reportId}/items/`;
        await page.waitForURL(url => url.pathname.startsWith(itemPrefix) && /^[1-9][0-9]*$/.test(url.pathname.slice(itemPrefix.length))
            && url.searchParams.get('saved') === '1');
        assert.equal(await page.locator('output.textInfo').count(), 1);
        assert.equal(await page.locator('#report_item_item_text').inputValue(), 'browser report ☃ 😁');
        assert.deepEqual(errors, []);
        await captureCoverage();

        stage = 'coverage';
        const map = createCoverageMap({});
        assert.ok(scripts.length > 0, 'Browser did not measure the report script.');
        for (const script of scripts) {
            assert.ok(script.functions.some(fn => fn.ranges.some(range => range.count > 0)));
            const converter = v8ToIstanbul(sourceFile, 0, { source: script.source });
            await converter.load();
            converter.applyCoverage(script.functions);
            map.merge(converter.toIstanbul());
        }
        const lines = map.fileCoverageFor(sourceFile).getLineCoverage();
        assert.ok(lines[navigationLine + 1] > 0, 'The tree reload line was not measured.');
        assert.ok(map.getCoverageSummary().lines.pct >= 80,
            `The report script coverage is incomplete: ${JSON.stringify(map.getCoverageSummary().lines)}; lines=${JSON.stringify(lines)}`);
        if (process.env.KADUPUL_BROWSER_COVERAGE) {
            publishReportCoverage(map, snapshot, `${process.env.KADUPUL_BROWSER_COVERAGE_SESSION}:${input.front}`);
        }
        console.log(JSON.stringify({ csp_script_executed: true, item_saved: true, script_measured: true, tree_reload_measured: true }));
    } finally {
        clearTimeout(browserTimeout);
        await browser.close();
    }
}

let input = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', chunk => { input += chunk; });
process.stdin.on('end', () => main(JSON.parse(input)).catch(error => {
    console.error(`${stage}: ${error.message}`);
    process.exitCode = 1;
}));
