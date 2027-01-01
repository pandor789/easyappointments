const { chromium } = require('playwright-core');
const assert = require('node:assert/strict');

(async () => {
    const browser = await chromium.launch({executablePath: process.env.EA_TEST_CHROME || '/usr/bin/google-chrome', headless: true});
    try {
        const page = await browser.newPage({viewport: {width: 1440, height: 1000}});
        const errors = [];
        const writes = [];
        page.on('pageerror', e => errors.push(e.message));
        page.on('request', r => {
            if (r.method() === 'POST' && /\/caldav\/(sync|connect|disable)/.test(r.url())) writes.push(r.url());
        });
        const base = 'http://127.0.0.1:8082/index.php/';
        await page.goto(base + 'login');
        await page.locator('#username').fill('administrator');
        await page.locator('#password').fill('administrator');
        await Promise.all([page.waitForURL(/calendar/),page.locator('#login').click()]);
        await page.locator('#calendar-layer-outlook').waitFor();
        await page.waitForFunction(() => window.jQuery && $('#calendar').data('fullCalendar'));
        await page.evaluate(date => {
            const calendar = $('#calendar').data('fullCalendar');
            calendar.changeView('timeGridDay', date);
        }, process.argv[2]);
        await page.locator('.fc-layer-outlook').first().waitFor({state:'visible', timeout:15000});
        await page.locator('.fc-layer-baikal').first().waitFor({state:'visible'});
        await page.locator('.fc-layer-easyappointments').first().waitFor({state:'visible'});
        for (const width of [1440, 820, 390]) {
            await page.setViewportSize({width,height:width===1440?800:900});
            await page.waitForTimeout(380);
            const layout = await page.evaluate(() => {
                const grid = document.querySelector('.fc-timegrid-slots');
                const box = grid.closest('.fc-scroller');
                const rows = [...grid.querySelectorAll('.fc-timegrid-slot-lane')];
                const atTen = rows.find(row => row.dataset.time === '10:00:00').getBoundingClientRect().top;
                const first = Math.min(...[...box.querySelectorAll('.fc-timegrid-event-harness')]
                    .map(event => event.getBoundingClientRect().top));
                const brand = document.getElementById('header-logo').getBoundingClientRect();
                const bounds = grid.getBoundingClientRect();
                return {
                    rows: rows.length, overflow: box.scrollHeight - box.clientHeight,
                    fits: bounds.left >= 0 && bounds.right <= innerWidth + 1 && bounds.bottom <= innerHeight + 1,
                    brandGap: innerWidth - brand.right, tenOffset: Math.abs(first - atTen),
                };
            });
            console.log('Hours fit', width, layout);
            assert.equal(layout.rows, 24);
            assert(layout.overflow <= 4 && layout.fits, '24 hours must fit at ' + width);
            assert(layout.brandGap >= 0 && layout.brandGap < 50, 'Brand out of bounds');
            assert(layout.tenOffset < 3, '10:00 appointment no longer aligned to its time after resize');
        }
        await page.setViewportSize({width:1440,height:1000});
        for (const mode of ['detail','day','all']) {
            await page.selectOption('#calendar-scale',mode);
            await page.waitForTimeout(150);
            assert.equal(await page.locator('.fc-timegrid-slot-lane').count(),{detail:96,day:28,all:24}[mode]);
        }
        const external = await page.evaluate(() => $('#calendar').data('fullCalendar').getEvents()
            .filter(e => e.classNames.includes('fc-calendar-external')).map(e => ({
                title:e.title, data:e.extendedProps.data, editable:e.startEditable,
            })));
        assert(external.length >= 2);
        for (const e of external) {
            assert(!JSON.stringify(e).includes('PRIVATE-BAIKAL-'));
            assert(/Busy|Occupé|Synced appointment|Rendez-vous synchronisé/.test(e.title));
            assert.equal(e.editable, false);
        }
        assert((await page.locator('#calendar-layers-status').innerText()).includes('Europe/Paris'));
        for (const [toggle,kind] of [['outlook','outlook'],['baikal','baikal'],['ea','easyappointments']]) {
            await page.locator('#calendar-layer-' + toggle).uncheck();
            await page.locator('.fc-layer-' + kind).first().waitFor({state:'detached'});
            await page.locator('#calendar-layer-' + toggle).check();
            await page.locator('.fc-layer-' + kind).first().waitFor({state:'visible'});
        }
        assert.deepEqual(errors, []);
        assert.deepEqual(writes, []);
        console.log('PASS real browser: three independent calendar layers, no sync writes');
    } finally { await browser.close(); }
})().catch(err => {console.error(err); process.exitCode = 1;});
