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
        page.setDefaultTimeout(15000);
        const base = 'http://127.0.0.1:8082/index.php/';
        await page.goto(base+'booking?owavi=0');
        await page.locator('#three label').first().waitFor();
        assert.equal(await page.locator('#three label').count(),3);
        assert.equal(await page.locator('#three input:checked,#wizard-frame-2').count(),0);
        assert(await page.isDisabled('#go'));
        assert.equal(await page.innerText('.overline').then(t=>t.toLowerCase()),'prise de rendez-vous');
        assert.equal(await page.locator('a[href*="owavi=0"],footer a[href*="login"],footer a[href*="calendar"]').count(),0);
        await page.click('#more');
        await page.waitForSelector('#days button:enabled');
        for(let i=0;i<2 && !await page.locator('[data-date="'+date+'"]').count();i++){
            if(await page.isDisabled('#next'))break;
            await page.click('#next');
            await page.waitForSelector('#days button:enabled');
        }
        await page.locator('[data-date="'+date+'"]').click();
        assert(await page.locator('#times label:visible').count()>3);
        await page.locator('#times label').nth(3).click();
        assert.equal(await page.locator('#times input:checked').count(),1);
        await page.click('#go');
        await page.waitForSelector('#details');
        assert.deepEqual(writes,[]);
        assert.deepEqual(errors,[]);
        console.log('PASS: mobile booking, three initial slots, expand, explicit selection and no booking submitted');
    } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exit(1);});
