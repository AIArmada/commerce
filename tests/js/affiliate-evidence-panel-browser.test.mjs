import assert from 'node:assert/strict';
import { mkdir } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';
import { test } from 'node:test';

const base = process.env.AFFILIATE_EVIDENCE_URL;
const modules = process.env.AFFILIATE_EVIDENCE_NODE_MODULES;
const chrome = process.env.AFFILIATE_EVIDENCE_CHROME;
const screenshots = process.env.AFFILIATE_EVIDENCE_SCREENSHOTS;
const password = process.env.AFFILIATE_EVIDENCE_PASSWORD;

test('authenticated affiliate evidence review preserves owner isolation, review state and mobile layout', async () => {
    assert.ok(base && modules && chrome && screenshots && password, 'isolated browser fixture configuration is required');
    const require = createRequire(resolve(modules, 'package.json'));
    const puppeteer = require('puppeteer');
    const browser = await puppeteer.launch({ executablePath: chrome, headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
    await mkdir(screenshots, { recursive: true });

    try {
        const login = async (page, email) => {
            const response = await page.goto(new URL('/affiliate-evidence-test/login', base).href, { waitUntil: 'networkidle0' });
            assert.ok(response?.ok());
            await page.waitForSelector('input[type="email"]', { visible: true });
            await page.type('input[type="email"]', email);
            await page.type('input[type="password"]', password);
            await page.click('button[type="submit"]');
            await page.waitForFunction(() => !location.pathname.endsWith('/login'));
        };
        const waitForText = (page, value) => page.waitForFunction(text => document.body.innerText.includes(text), {}, value);
        const clickButton = (page, value) => page.evaluate(text => {
            const button = [...document.querySelectorAll('button')].find(item => item.innerText.trim() === text);
            if (!button) throw new Error('Missing button: ' + text);
            button.click();
        }, value);
        const page = await browser.newPage();
        const failures = [];
        page.on('pageerror', error => failures.push(error.message));
        await page.setViewport({ width: 1440, height: 1000 });
        await login(page, 'reviewer@example.test');
        await page.waitForFunction(() => [...document.querySelectorAll('a')].some(link => link.textContent.includes('Conversion Evidence Review')));
        const url = await page.evaluate(() => [...document.querySelectorAll('a')].find(link => link.textContent.includes('Conversion Evidence Review')).href);
        assert.ok((await page.goto(url, { waitUntil: 'networkidle0' }))?.ok());
        const loadClaims = async (target, expected, forbidden) => {
            await target.waitForSelector('#claim-scope', { visible: true });
            await target.type('#claim-scope', 'merchant-1');
            await clickButton(target, 'Load claims');
            await waitForText(target, expected);
            assert.equal(await target.evaluate(text => document.body.innerText.includes(text), forbidden), false);
        };
        const capture = async name => {
            const dimensions = await page.evaluate(() => ({
                width: document.documentElement.clientWidth,
                scrollWidth: document.documentElement.scrollWidth,
            }));
            assert.ok(dimensions.scrollWidth <= dimensions.width + 2, name + ' has page-level horizontal overflow: ' + JSON.stringify(dimensions));
            await page.screenshot({ path: resolve(screenshots, name + '.png'), fullPage: true });
        };

        await loadClaims(page, 'own-invoice', 'foreign-invoice');
        await clickButton(page, 'Review');
        await waitForText(page, 'Immutable claim history');
        await waitForText(page, 'Version 1');
        await capture('desktop-review');

        await page.setViewport({ width: 390, height: 844 });
        await page.select('#review-action', 'reject');
        await page.type('#reason-code', 'invalid_evidence');
        await clickButton(page, 'Submit review');
        await waitForText(page, 'Version 2');
        await waitForText(page, 'invalid_evidence');
        await waitForText(page, 'rejected');
        await capture('mobile-rejected');
        assert.deepEqual(failures, [], 'browser JavaScript errors');

        assert.ok((await page.goto(url, { waitUntil: 'networkidle0' }))?.ok());
        await loadClaims(page, 'own-invoice', 'foreign-invoice');
        await waitForText(page, 'rejected');
        await clickButton(page, 'Review');
        await waitForText(page, 'invalid_evidence');

        const otherContext = await browser.createBrowserContext();
        const other = await otherContext.newPage();
        await login(other, 'other-reviewer@example.test');
        assert.ok((await other.goto(url, { waitUntil: 'networkidle0' }))?.ok());
        await loadClaims(other, 'foreign-invoice', 'own-invoice');
        await waitForText(other, 'pending');

        const deniedContext = await browser.createBrowserContext();
        const denied = await deniedContext.newPage();
        await login(denied, 'denied@example.test');
        const deniedResponse = await denied.goto(url, { waitUntil: 'networkidle0' });
        assert.equal(deniedResponse?.status(), 403);
    } finally {
        await browser.close();
    }
});
