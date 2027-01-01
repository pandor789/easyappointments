const { chromium } = require('playwright-core');
const assert = require('node:assert/strict');

(async () => {
    const date=process.argv[2];
    assert(/^\d{4}-\d{2}-\d{2}$/.test(date));
    const browser=await chromium.launch({executablePath:process.env.EA_TEST_CHROME || '/usr/bin/google-chrome',headless:true});
    try {
        const page=await browser.newPage({viewport:{width:390,height:844},timezoneId:'Europe/Paris',isMobile:true,hasTouch:true});
        const errors=[];
        const writes=[];
        page.on('pageerror', e=>errors.push(e.message));
        page.on('request', r=>{if(r.method()==='POST' && /\/booking\/register/.test(r.url())) writes.push(r.url());});
        await page.goto('http://127.0.0.1:8082/index.php/booking');
        await page.locator('#wizard-frame-2').waitFor({state:'visible',timeout:30000});
        await page.waitForLoadState('networkidle');
        const result=page.waitForResponse(r=>r.url().includes('/booking/get_available_hours') && r.ok());
        await page.evaluate(date=>{
            App.Utils.UI.setDateTimePickerValue($('#select-date'),moment(date,'YYYY-MM-DD').toDate());
            App.Http.Booking.getAvailableHours(date);
        },date);
        const response=await result;
        const hours=await response.json();
        assert(hours.length>3,'Fixture must have >3 real available slots');
        await page.waitForFunction(()=>document.querySelectorAll('#available-hours .available-hour').length>3 && document.querySelector('#available-hours').getAttribute('aria-busy')==='false');
        assert.equal(await page.locator('#available-hours .available-hour:visible').count(),3);
        assert.equal(await page.locator('#available-hours .selected-hour').count(),0);
        await page.locator('#button-next-2').click();
        await page.locator('#select-hour-prompt').waitFor({state:'visible'});
        await page.locator('#available-hours button[aria-expanded="false"]').click();
        assert(await page.locator('#available-hours .available-hour:visible').count()>3);
        const fourth=page.locator('#available-hours .available-hour').nth(3);
        await fourth.click();
        assert.equal(await fourth.getAttribute('aria-pressed'),'true');
        assert.equal(await page.locator('#available-hours .selected-hour').count(),1);
        await page.locator('#button-next-2').click();
        await page.locator('#wizard-frame-3').waitFor({state:'visible'});
        assert.deepEqual(writes,[]);
        assert.deepEqual(errors,[]);
        console.log('PASS: mobile booking, three initial slots, expand, explicit selection and no booking submitted');
    } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exit(1);});
