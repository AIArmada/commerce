import assert from 'node:assert/strict';
import { mkdir } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';
import { test } from 'node:test';

const base = process.env.SIGNALS_PANEL_URL;
const modules = process.env.SIGNALS_PANEL_NODE_MODULES;
const chrome = process.env.SIGNALS_PANEL_CHROME;
const screenshots = process.env.SIGNALS_PANEL_SCREENSHOTS;
const password = process.env.SIGNALS_PANEL_PASSWORD;

test('authenticated Signals reporting panel supports desktop and mobile decision workflows', async () => {
    assert.ok(base && modules && chrome && screenshots && password, 'browser fixture configuration is required');
    const require = createRequire(resolve(modules, 'package.json'));
    const puppeteer = require('puppeteer');
    const browser = await puppeteer.launch({ executablePath: chrome, headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
    await mkdir(screenshots, { recursive: true });

    try {
        const page = await browser.newPage();
        const failures = [];
        page.on('pageerror', error => failures.push(error.message));
        await page.setViewport({ width: 1440, height: 1000 });
        const visit = async (path, expected) => {
            const response = await page.goto(new URL(path, base).href, { waitUntil: 'networkidle0' });
            assert.ok(response && response.ok(), `HTTP ${response?.status()} for ${path}`);
            await page.waitForFunction(text => document.body.innerText.includes(text), {}, expected);
        };
        await visit('/signals-test/login', 'Sign in');
        await page.waitForSelector('input[type="email"]', { visible: true });
        await page.type('input[type="email"]', 'reporting-operator@example.test');
        await page.type('input[type="password"]', password);
        await page.click('button[type="submit"]');
        await page.waitForFunction(() => !location.pathname.endsWith('/login'));

        const capture = async name => {
            const dimensions = await page.evaluate(() => ({
                width: document.documentElement.clientWidth,
                scrollWidth: document.documentElement.scrollWidth,
            }));
            assert.ok(dimensions.scrollWidth <= dimensions.width + 2, `${name} has page-level horizontal overflow: ${JSON.stringify(dimensions)}`);
            await page.screenshot({ path: resolve(screenshots, `${name}.png`), fullPage: true });
        };

        for (const [size, width, height] of [['desktop', 1440, 1000], ['mobile', 390, 844]]) {
            await page.setViewport({ width, height });
            await visit('/signals-test/signals', 'Signals Dashboard');
            await page.waitForFunction(() => document.body.innerText.includes('Events') && document.body.innerText.includes('Investigate conversion'));
            await page.evaluate(async () => {
                for (const element of document.querySelectorAll('[x-intersect]')) {
                    element.scrollIntoView({ behavior: 'instant', block: 'center' });
                    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                }
                window.scrollTo(0, 0);
            });
            await page.waitForSelector('canvas', { visible: true });
            await capture(`${size}-dashboard`);

            const explorer = await page.evaluate(() => Array.from(document.querySelectorAll('a')).find(link => link.textContent.includes('Explore more metrics'))?.href);
            assert.ok(explorer, 'dashboard should expose actionable report drill-down');
            const url = new URL(explorer);
            url.searchParams.set('preset', 'content');
            await visit(url.href, 'Recorded page-view events by normalized path.');
            await page.waitForFunction(() => document.body.innerText.includes('/decision-evidence'));
            await page.evaluate(() => {
                const button = Array.from(document.querySelectorAll('button')).find(item => item.innerText.trim() === 'Compare previous period');
                if (!button) throw new Error('Missing period comparison action');
                button.click();
            });
            await page.waitForFunction(() => document.body.innerText.includes('Previous equal-length calendar period'));
            assert.ok(await page.evaluate(() => Array.from(document.styleSheets).some(sheet => sheet.href?.includes('signals-reporting.css'))), 'registered package CSS must load under the default theme');
            await capture(`${size}-explorer`);

            await visit('/signals-test/signals/data-health', 'Freshness timestamps');
            await page.waitForFunction(() => document.body.innerText.includes('Pending projection work'));
            await capture(`${size}-data-health`);

            await visit('/signals-test/signals/report-operations', 'Report Exports and Schedules');
            await page.waitForFunction(() => document.body.innerText.includes('Schedule saved report'));
            await capture(`${size}-report-operations`);
        }
        assert.deepEqual(failures, [], 'browser JavaScript errors');
    } finally {
        await browser.close();
    }
});
