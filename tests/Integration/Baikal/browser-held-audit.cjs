const { chromium } = require('playwright-core');
const assert = require('node:assert/strict');

(async () => {
    const id = Number(process.argv[2]);
    assert(Number.isSafeInteger(id) && id > 0);
    const browser = await chromium.launch({
        executablePath: process.env.EA_TEST_CHROME || '/usr/bin/google-chrome',
        headless: true,
    });
    try {
        const page = await browser.newPage({ acceptDownloads: true });
        const errors = [];
        const unexpectedWrites = [];
        page.on('pageerror', e => errors.push(e.message));
        page.on('request', r => {
            if (r.method() === 'POST' && /\/caldav\/(sync|connect|disable)/.test(r.url())) unexpectedWrites.push(r.url());
        });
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
        const [inventory] = await Promise.all([
            page.waitForResponse(r => r.url().includes('/held_inventory')),
            page.locator('#held-review-load').click(),
        ]);
        assert.equal(inventory.request().method(), 'GET');
        assert.equal(inventory.status(), 200);
        const data = await inventory.json();
        assert.equal(data.total, 3);
        assert.equal(data.current, 2);
        const button = page.locator('.held-check[data-journal-id="' + id + '"]');
        await button.waitFor({state:'visible'});
        const [check] = await Promise.all([
            page.waitForResponse(r => r.url().includes('/held_check')),
            button.click(),
        ]);
        assert.equal(check.request().method(), 'POST');
        assert.equal(check.status(), 200);
        assert.equal((await check.json()).remote.state, 'same_revision');
        await page.waitForFunction(() => /Same known revision|Même révision connue/.test(document.querySelector('#held-review-rows').textContent));
        const [download] = await Promise.all([
            page.waitForEvent('download'),
            page.locator('#held-review-export').click(),
        ]);
        const chunks = [];
        for await (const chunk of await download.createReadStream()) chunks.push(chunk);
        const exported = Buffer.concat(chunks).toString('utf8');
        const report = JSON.parse(exported);
        assert.equal(report.rows.find(r => r.id === id).remote_check, 'same_revision');
        assert(!/local_start|remote_etag|calendar\.ics|disposable-password|start_datetime|remote_start|source_key/.test(exported));
        assert.deepEqual(unexpectedWrites, []);
        assert.deepEqual(errors, []);
        console.log('PASS: Chrome held-audit inventory, explicit comparison and privacy-preserving JSON export');
    } finally {
        await browser.close();
    }
})().catch(err => { console.error(err); process.exit(1); });
