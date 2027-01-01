const { chromium }=require('playwright-core');
const assert=require('node:assert/strict');
(async()=>{
    const browser=await chromium.launch({executablePath:process.env.EA_TEST_CHROME,headless:true});
    try {
        for(const [width,height] of [[1440,900],[820,1180],[390,844]]){
            const page=await browser.newPage({viewport:{width,height},timezoneId:'Europe/Paris',hasTouch:width<1000});
            page.setDefaultTimeout(16000);
            const errors=[],writes=[];
            page.on('pageerror',e=>{errors.push(e.message);console.error(e.stack || e.message);});
            page.on('response',r=>{if(r.status()>=400)console.error('HTTP',r.status(),new URL(r.url()).pathname);});
            page.on('request',r=>{if(r.method()==='POST'&&r.url().includes('/booking/register'))writes.push(r.url());});
            const fits=async()=>assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Page overflow at '+width);
            await page.goto('http://127.0.0.1:8082/index.php/booking');
            await page.waitForSelector('#three label');
            await fits();
            assert.equal(await page.locator('#three label').count(),3);
            assert(await page.isDisabled('#go'));
            assert(await page.evaluate(()=>document.fonts.ready.then(()=>document.fonts.check('16px OwDM'))));
            await page.check('[name=meeting][value=video]');
            await page.locator('#three label').first().click();
            const value=await page.locator('#three input:checked').inputValue();
            await page.selectOption('#zones','Europe/London');
            await page.waitForSelector('#three input:checked',{state:'attached'});
            assert.equal(await page.locator('#three input:checked').inputValue(),value);
            await page.click('#more');
            await page.locator('#days button:enabled').first().click();
            await page.locator('#times label').first().click();
            await fits();
            await page.click('#go');
            await page.fill('[name=first_name]','Camille');
            await page.fill('[name=last_name]','Fixture');
            await page.fill('[name=email]','owavi-journey@example.org');
            await page.fill('[name=phone_number]','0100000000');
            await page.fill('[name=org]','OWAVI test');
            await page.fill('[name=topic]','Sujet conservé');
            assert.equal(await page.getAttribute('[name=topic]','rows'),'5');
            assert.equal(await page.getAttribute('[name=topic]','maxlength'),'400');
            await fits();
            await page.click('#details [type=submit]');
            await page.click('#changeContact');
            assert.equal(await page.inputValue('[name=topic]'),'Sujet conservé');
            await page.click('#details [type=submit]');
            await page.click('#changeTime');
            await page.click('#go');
            await page.click('#details [type=submit]');
            await fits();
            assert((await page.innerText('#hourFinal')).includes('Londres'));
            assert((await page.innerText('#modalityFinal')).includes('Visioconférence'));
            await page.click('#book');
            assert.equal(writes.length,0);
            if(width===390){
                for (const c of await page.locator('#checks input[type=checkbox]').all())await c.check();
                const req=page.waitForResponse(r=>r.url().includes('booking/register'));
                await page.click('#book');
                const result=await req;
                if(!result.ok())console.error('Booking form error',result.status(),(await result.text()).slice(0,200));
                await page.waitForSelector('#download-appointment-ics');
                await fits();
                assert((await page.innerText('#endTime')).includes('Europe/London'));
                assert((await page.innerText('#farewell')).includes('Les idées prennent forme'));
                assert((await page.getAttribute('#manage-confirmed-appointment','href')).includes('booking/reschedule'));
                const ics = await page.request.get(await page.getAttribute('#download-appointment-ics','href'));
                assert(ics.ok() && ics.headers()['content-type'].includes('text/calendar'));
                const icsText = await ics.text();
                assert.equal((icsText.match(/BEGIN:VEVENT/g) || []).length, 1);
                assert(!icsText.includes('Sujet conservé') && !icsText.includes('owavi-journey@example.org'));
                assert.equal(writes.length,1);
            }
            assert.deepEqual(errors,[]);
            console.log('OWAVI V4 browser pass',width,'submissions',writes.length);
            await page.close();
        }
    } finally {await browser.close();}
})().catch(err=>{console.error(err);process.exit(1);});
