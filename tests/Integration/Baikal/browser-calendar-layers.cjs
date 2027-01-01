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
            const dims=await page.evaluate(()=>{
                const box=document.querySelector('.fc-timegrid-slots').closest('.fc-scroller');
                return [document.documentElement.scrollWidth,box.scrollHeight-box.clientHeight,
                    document.querySelectorAll('.fc-timegrid-slot-lane').length,
                    document.getElementById('header-logo').getBoundingClientRect().right];
            });
            console.log('Hours fit',width,dims);
            console.log('Metrics', JSON.stringify(await page.evaluate(()=>({
                sizes:['#calendar','#layer-strip','#header','#footer','.fc-timegrid-slot-lane','.fc-timegrid-slot-label-frame','.fc-timegrid-slots','.fc-timegrid-slots tr'].map(q=>{
                    const e=document.querySelector(q);
                    return [q,e?.clientHeight, e?.clientWidth,e?.getBoundingClientRect().top, e && getComputedStyle(e).getPropertyValue('--hour-row')];
                }),wide:[...document.querySelectorAll('body *')].filter(e=>e.getBoundingClientRect().right>innerWidth+2).slice(0,12).map(e=>[e.id || e.className, e.getBoundingClientRect().right])
            }))));
            assert.equal(dims[2],24);
            console.log('Geometry', JSON.stringify(await page.evaluate(()=>{
                const box=document.querySelector('.fc-timegrid-slots').closest('.fc-scroller');
                const top=box.getBoundingClientRect().top;
                const shape=e=>[e.className,e.getBoundingClientRect().top-top,e.getBoundingClientRect().bottom-top,e.style?.cssText?.slice(0,95)];
                return {excess:[...box.querySelectorAll('*')].filter(e=>e.getBoundingClientRect().bottom>top+box.clientHeight+1).slice(0,15).map(shape),
                   dims:[box.clientHeight,box.scrollHeight,box.scrollTop],box:shape(box),
                   row:shape(box.querySelector('.fc-timegrid-body')),evt:[...box.querySelectorAll('.fc-timegrid-event-harness')].slice(0,6).map(shape)};
            })));
            assert(dims[3]>width-50,'Brand out of bounds');
            await page.evaluate(()=>window.calendarBoundsOk = (window.calendarBoundsOk ?? true) &&
                document.querySelector('.fc-timegrid-slots').closest('.fc-scroller').scrollHeight-
                document.querySelector('.fc-timegrid-slots').closest('.fc-scroller').clientHeight<=4);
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
