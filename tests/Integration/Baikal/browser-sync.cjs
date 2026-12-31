const { chromium } = require('playwright-core');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');

(async () => {
    const browser = await chromium.launch({
        executablePath: process.env.EA_TEST_CHROME || '/usr/bin/google-chrome',
        headless: true,
    });
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        const base = 'http://127.0.0.1:8082/index.php/';
        await page.goto(base + 'login');
        await page.locator('#username').fill('administrator');
        await page.locator('#password').fill('administrator');
        await Promise.all([
            page.waitForResponse(r => r.url().includes('/login/validate') && r.request().method() === 'POST' && r.ok()),
            page.locator('#login').click(),
        ]);
        await page.waitForURL(/calendar/);
        await page.goto(base + 'caldav_settings');
        const asset = page.locator('script[src*="caldav_http_client.min.js"]');
        const src = await asset.getAttribute('src');
        assert(src && src.includes('OWAVI-CALDAV-20261231-'));
        const response = await page.request.get(src);
        assert(response.ok(), 'Built HTTP client asset is unavailable');
        const digest = crypto.createHash('sha256').update(await response.body()).digest('hex').slice(0,20);
        assert(new URL(src).search.endsWith('-' + digest), 'Browser asset URL does not fingerprint the served bytes');
        const sync = page.locator('#baikal-sync');
        await sync.waitFor({state:'visible'});
        const [result] = await Promise.all([
            page.waitForResponse(r => /\/caldav\/sync\/\d+$/.test(r.url())),
            sync.click(),
        ]);
        assert.equal(result.request().method(), 'POST');
        assert.equal(result.status(), 200);
        assert.equal((await result.json()).success, true);
        await page.waitForFunction(() => /Synchronization completed|Synchronisation terminée/.test(document.querySelector('#baikal-feedback').textContent));
        assert.deepEqual(errors, [], 'Browser emitted JS errors');
        console.log('PASS: Chrome real admin login, fingerprinted compiled JS and manual POST synchronization of existing detached records');
    } finally {
        await browser.close();
    }
})().catch(err => { console.error(err); process.exit(1); });
