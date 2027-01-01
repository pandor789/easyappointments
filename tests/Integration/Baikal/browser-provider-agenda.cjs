const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');

(async () => {
    const [pid,id,total,future] = process.argv.slice(2).map(Number);
    assert(pid && id && total>100 && future>0);
    const browser = await chromium.launch({executablePath:process.env.EA_TEST_CHROME,headless:true});
    const page = await browser.newPage({viewport:{width:1440,height:940}});
    page.setDefaultTimeout(13000);
    const errors=[], writes=[];
    page.on('pageerror',err=>{errors.push(err.message);console.error(err.stack || err.message);});
    page.on('request',r=>{if(r.url().includes('data_maintenance/execute'))writes.push(r.method());});
    page.on('response',r=>{if(r.status()>=400)console.error('AGENDA_HTTP',r.status(),new URL(r.url()).pathname);});
    try {
        const base='http://127.0.0.1:8082/index.php/';
        const direct=base+'calendar?view=list&provider_id='+pid;
        await page.goto(direct);
        await page.fill('#username','administrator');
        await page.fill('#password','administrator');
        await Promise.all([page.waitForURL(/calendar/),page.click('#login')]);
        await page.waitForSelector('.rdv-upcoming');
        assert.equal(await page.inputValue('#rdv-provider'),String(pid));
        assert.equal(await page.isVisible('#calendar-page'),false);
        assert.equal(await page.isVisible('#rdv-review'),false);
        assert.equal(await page.isVisible('#rdv-clear'),true);
        assert(await page.evaluate(()=>document.querySelector('#rdv-danger').getBoundingClientRect().bottom
            <=document.querySelector('#rdv-results').getBoundingClientRect().top+1));
        await page.reload();
        await page.waitForSelector('.rdv-upcoming');
        assert.equal(await page.inputValue('#rdv-provider'),String(pid));
        await page.click('#rdv-back');
        await page.waitForSelector('#calendar');
        assert.equal(await page.locator('#footer img[alt*="Tselegidis"],#footer a[href*="alextselegidis"]').count(),0);
        assert(!(await page.innerText('#footer')).includes('Software Development'));
        assert((await page.innerText('#footer')).includes('1.6.1~ynh17'));
        await page.click('#rdv-credits');
        await page.waitForSelector('#rdv-credits-page');
        const credits=await page.innerText('#rdv-credits-page');
        for (const word of ['Easy!Appointments','Alex Tselegidis','GPL','Gestionnaire de RDV']) assert(credits.includes(word));
        assert(/intelligence artificielle|artificial intelligence/.test(credits));
        await page.goto(base+'customers');
        assert((await page.getAttribute('#customers-appointments','href')).includes('view=list'));
        await page.click('#archive-customers');
        await page.waitForSelector('#provider-directory');
        const byOwner='[data-provider="'+pid+'"]';
        assert((await page.innerText('#provider-directory '+byOwner)).includes(String(total)));
        await page.click('.maintenance-preview[data-kind=customers]');
        await page.waitForSelector('#maintenance-links '+byOwner);
        assert((await page.innerText('#maintenance-links '+byOwner)).includes(String(total)));
        assert(!(await page.isVisible('#maintenance-confirmation')));
        assert(!(await page.isVisible('#maintenance-execute')));
        assert(!(await page.innerText('#maintenance-plan')).includes('ERASE CUSTOMERS'));
        assert.equal(await page.locator('#maintenance-links a').count(),2);
        await page.click('#maintenance-links '+byOwner);
        await page.waitForSelector('.rdv-upcoming');
        assert.equal(await page.inputValue('#rdv-provider'),String(pid));
        assert.equal(await page.innerText('#rdv-count-all'),String(total));
        assert.deepEqual(writes,[]);
        console.log('PASS: list bookmark after login, refresh, footer, credits and blocked customer preview with two provider links and no erase phrase');
        await page.goto(base+'calendar?view=table');
        await page.waitForSelector('#rdv-open');
        await page.click('#rdv-open');
        await page.selectOption('#rdv-provider',String(pid));
        await page.waitForSelector('.rdv-upcoming');
        await page.goBack();
        await page.waitForSelector('#rdv-open');
        await page.goto(base+'calendar');
        await page.waitForSelector('#rdv-open');
        for (const [width,height] of [[1440,940],[1024,768],[820,1180],[390,844],[320,720]]) {
            await page.setViewportSize({width,height});
            const b=await page.locator('#rdv-open').boundingBox();
            assert(b && b.x>=0 && b.x+b.width<=width+1 && b.y+b.height<=height && b.height>=34, 'Inaccessible list link '+width);
        }
        // No filter option or sync state can disable this link.
        assert.equal(await page.locator('#calendar-actions #rdv-open').count(),0);
        await page.click('#rdv-open');
        await page.selectOption('#rdv-provider',String(pid));
        await page.waitForSelector('.rdv-upcoming');
        assert.equal(new URL(page.url()).searchParams.get('provider_id'),String(pid));
        console.log('PASS: labelled appointment list reachable in grid and table and visible from 320 to 1440 pixels');
        assert.equal(await page.innerText('#rdv-count-all'),String(total));
        assert.equal(await page.locator('.rdv-row').count(),25);
        for (const [width,height] of [[1440,940],[1024,768],[820,1180],[390,844],[320,720]]) {
            await page.setViewportSize({width,height});
            await page.waitForTimeout(100);
            const dims=await page.evaluate(()=>{
                const brand=document.querySelector('#header-logo span');
                const rect=brand.getBoundingClientRect();
                const list=document.querySelector('#rdv-list');
                return [rect.right-innerWidth,rect.left,brand.scrollWidth-brand.clientWidth,list.scrollWidth-list.clientWidth];
            });
            console.log('AGENDA_GEOMETRY',width,dims);
            assert.equal(await page.innerText('#header-logo span'),'Gestionnaire de RDV');
            assert(dims[0]<=1 && dims[1]>=0 && dims[2]<=1 && dims[3]<=1, 'Brand or list clipped at '+width);
        }
        await page.setViewportSize({width:390,height:844});
        await page.click('[data-period=past]');
        await page.waitForSelector('.rdv-row');
        assert.equal(await page.locator('.rdv-upcoming').count(),0);
        await page.click('#rdv-next');
        await page.waitForFunction(()=>document.querySelector('#rdv-position').textContent.startsWith('2 /'));
        await page.click('[data-period=future]');
        await page.waitForSelector('.rdv-upcoming');
        const target='.rdv-row[data-id="'+id+'"]';
        await page.click(target+' .rdv-view');
        await page.waitForSelector(target+' .rdv-extra');
        assert((await page.innerText(target+' .rdv-extra')).includes('@'));
        await page.click(target+' .rdv-edit');
        await page.waitForSelector('#appointments-modal.show');
        assert.equal(await page.inputValue('#appointment-id'),String(id));
        await page.click('#appointments-modal .btn-close');
        await page.waitForSelector('#appointments-modal',{state:'hidden'});
        await page.waitForSelector('.rdv-upcoming');
        await page.click('#rdv-back');
        await page.waitForSelector('#calendar');
        await page.click('#rdv-open');
        await page.waitForSelector('.rdv-row');
        await page.fill('#rdv-search','never-find-this-fixture');
        await page.waitForFunction(()=>document.getElementById('rdv-count-all').textContent==='0');
        await page.click('#rdv-clear');
        await page.waitForSelector('#rdv-review[open]');
        assert.equal(await page.innerText('#rdv-future'),String(future));
        assert.equal(await page.innerText('#rdv-prior'),String(total-future));
        await page.fill('#rdv-confirm','incorrect');
        assert(await page.isDisabled('#rdv-apply'));
        await page.click('#rdv-dismiss');
        assert.deepEqual(writes,[]);
        await page.click('#rdv-clear');
        await page.fill('#rdv-confirm',await page.innerText('#rdv-phrase'));
        await page.click('#rdv-apply');
        await page.waitForSelector('#rdv-review',{state:'hidden'});
        console.log('AGENDA_CLEAR',await page.innerText('#rdv-feedback'));
        await page.waitForFunction(()=>document.getElementById('rdv-count-all').textContent==='0' &&
            !document.querySelector('#rdv-results[aria-busy]') && !document.getElementById('rdv-search').value);
        assert.deepEqual(writes,['POST','POST']);
        await page.goto(base+'mail_center');
        for (const width of [1440,390,820]) {
            await page.setViewportSize({width,height:900});
            await page.waitForSelector('#rdv-mail');
            assert(await page.isVisible('#mail-probe'));
            assert.equal(await page.locator('#rdv-probe input[name=confirm]').isChecked(),false);
            assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth+1));
        }
        console.log('PASS: Admin mail centre at desktop, phone and tablet widths');
        assert.deepEqual(errors,[]);
        console.log('PASS: Chrome agenda, history, paging, details, editor, preview scoped beyond filters and one confirmation for two batches');
    } finally {await browser.close();}
})().catch(err=>{console.error(err);process.exit(1);});
