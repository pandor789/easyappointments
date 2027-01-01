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
        let groupedReads = 0;
        let grouped = false;
        page.on('pageerror', e => errors.push(e.message));
        page.on('console', message => { if (message.text().includes('Calendar supervision rendering failed')) console.error(message.text()); });
        page.on('request', r => {
            if (grouped && r.method() === 'POST' && /\/held_check(?:[/?]|$)/.test(r.url())) ++groupedReads;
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
        const [diagnosis] = await Promise.all([
            page.waitForResponse(r => r.url().includes('/caldav_settings/supervision')),
            page.locator('#supervision-run').click(),
        ]);
        assert.equal(diagnosis.status(), 200);
        const diagnostic = await diagnosis.json();
        assert.equal(diagnostic.baikal, 'read');
        assert(diagnostic.pair_counts.same_slot > 0);
        try {
            await page.locator('#supervision-findings tr').first().waitFor({state:'visible', timeout:10000});
        } catch (e) {
            console.error('SUPERVISION UI DIAGNOSTIC', await page.evaluate(() => ({
                feedback:document.querySelector('#baikal-feedback')?.textContent,
                feedbackHidden:document.querySelector('#baikal-feedback')?.hidden,
                resultsHidden:document.querySelector('#supervision-results')?.hidden,
                rowCount:document.querySelectorAll('#supervision-findings tr').length,
                scope:document.querySelector('#supervision-scope')?.textContent,
            })), 'pageErrors', errors, 'provider', diagnostic.provider_id, 'findings', diagnostic.findings?.length);
            throw e;
        }
        const [diagnosticDownload] = await Promise.all([
            page.waitForEvent('download'), page.locator('#supervision-export').click(),
        ]);
        const diagnosticChunks = [];
        for await (const chunk of await diagnosticDownload.createReadStream()) diagnosticChunks.push(chunk);
        const diagnosticExport = Buffer.concat(diagnosticChunks).toString('utf8');
        assert(!/distinct-same-slot-ci|start_datetime|remote_etag|calendar\.ics|disposable-password|source_key/.test(diagnosticExport));
        assert.equal(JSON.parse(diagnosticExport).pair_counts.same_slot, diagnostic.pair_counts.same_slot);
        const [inventory] = await Promise.all([
            page.waitForResponse(r => r.url().includes('/held_inventory')),
            page.locator('#held-review-load').click(),
        ]);
        assert.equal(inventory.request().method(), 'GET');
        assert.equal(inventory.status(), 200);
        const data = await inventory.json();
        assert.equal(data.total, 25);
        assert.equal(data.current, 24);
        const original = data.rows.find(r => r.id === id);
        assert.equal(original.duplicates.projection_exact, 1);
        assert.equal(original.duplicates.other_same_slot, 1);
        const button = page.locator('.held-check[data-journal-id="' + id + '"]');
        await button.waitFor({state:'visible'});
        const [check] = await Promise.all([
            page.waitForResponse(r => r.url().includes('/held_check')),
            button.click(),
        ]);
        assert.equal(check.request().method(), 'POST');
        assert.equal(check.status(), 200);
        const firstCheck = (await check.json()).remote;
        assert.equal(firstCheck.state, 'same_revision');
        assert.equal(firstCheck.plan, 'review_duplicate_projection');
        await page.waitForFunction(() => /Same known revision|Même révision connue/.test(document.querySelector('#held-review-rows').textContent));
        // Every eligible row is read from the same authorized provider using
        // a single user action. The 25th, historical row is deliberately skipped.
        grouped = true;
        await page.locator('#held-review-all').click();
        await page.waitForFunction(() => /Grouped read completed|Lecture groupée terminée/.test(document.querySelector('#held-review-progress-text').textContent) &&
            document.querySelector('#held-review-progress-bar').value === 24, null, {timeout: 120000});
        await page.locator('#held-review-export').waitFor({state:'visible'});
        assert.equal(groupedReads, 24);
        assert(/24/.test(await page.locator('#held-review-plan-summary').textContent()));
        const [download] = await Promise.all([
            page.waitForEvent('download'),
            page.locator('#held-review-export').click(),
        ]);
        const chunks = [];
        for await (const chunk of await download.createReadStream()) chunks.push(chunk);
        const exported = Buffer.concat(chunks).toString('utf8');
        const report = JSON.parse(exported);
        const exportedOriginal = report.rows.find(r => r.id === id);
        assert.equal(report.version, 2);
        assert.equal(exportedOriginal.remote_check, 'same_revision');
        assert.equal(exportedOriginal.plan, 'review_duplicate_projection');
        assert.equal(exportedOriginal.duplicates.projection_exact, 1);
        assert.equal(exportedOriginal.duplicates.other_same_slot, 1);
        assert.equal(report.rows.filter(r => r.remote_check === 'not_found').length, 22);
        assert.equal(report.rows.filter(r => r.remote_check === 'unchecked').length, 1);
        assert(!/local_start|remote_etag|calendar\.ics|disposable-password|start_datetime|remote_start|source_key/.test(exported));
        assert.deepEqual(unexpectedWrites, []);
        assert.deepEqual(errors, []);
        console.log('PASS: Chrome grouped audit of 24 eligible rows, historical source skipped, duplicate plan and redacted JSON export');
    } finally {
        await browser.close();
    }
})().catch(err => { console.error(err); process.exit(1); });
