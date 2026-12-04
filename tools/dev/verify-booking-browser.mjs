import assert from 'node:assert/strict';
import { mkdirSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

// Run on the disposable Windows WordPress fixture after building the frontend.
// The opt-in flag and provisioned local browser capabilities are required.
if (process.env.APPOINTBRIDGE_ALLOW_FIXTURES !== '1') {
    console.error('Use APPOINTBRIDGE_ALLOW_FIXTURES=1 with the isolated WordPress fixture.');
    process.exit(2);
}
const root = fileURLToPath(new URL('../../', import.meta.url));
const local = (...parts) => resolve(root, '.appointbridge-dev', ...parts);
const screenshotDir = process.argv.includes('--screenshots')
    ? resolve(root, '..', 'appointbridge-internal', 'reviews', 'phase-3b', 'screenshots')
    : null;
if (screenshotDir) mkdirSync(screenshotDir, { recursive: true });
const terminalIds = process.argv.includes('--terminal-fixtures')
    ? JSON.parse(readFileSync(local('browser-terminal-fixtures.json'), 'utf8').replace(/^\uFEFF/, ''))
    : null;
const { chromium } = await import(pathToFileURL(local('browser-tools', 'node_modules', 'playwright-core', 'index.mjs')).href);
const browser=await chromium.launch({executablePath:process.env.APPOINTBRIDGE_BROWSER_EXECUTABLE ?? 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',headless:true});
const ctx=await browser.newContext({viewport:{width:1140,height:860}});
const cookieFile=readFileSync(local('browser-review-cookies.json'),'utf8').replace(/^\uFEFF/,'');
await ctx.addCookies(JSON.parse(cookieFile));
const page=await ctx.newPage();
page.setDefaultTimeout(10000);
const errors=[];
page.on('pageerror',err=>errors.push(err.name));
const rest=(input)=>{const url=new URL(input);return url.searchParams.get('rest_route') ?? url.pathname.slice(url.pathname.indexOf('/wp-json/')+8);};
const path='/appointbridge/v1';
const response=(suffix,method='GET')=>page.waitForResponse(res=>rest(res.url())===path+suffix&&res.request().method()===method);
const bookingPage='http://127.0.0.1:18432/wp-admin/admin.php?page=appointbridge#bookings';
let fixtureBookingId;
// Verify request/response behavior without returning any cookie, nonce, or contact values.
async function fixtureApi(suffix, method = 'GET', body) {
 return page.evaluate(async ([suffix, method, body]) => {
   const mount = document.getElementById('appointbridge-admin');
   if (!mount?.dataset.apiRoot || !mount?.dataset.nonce) return {http:0};
   const url = new URL(mount.dataset.apiRoot, location.href);
   const plain = url.searchParams.get('rest_route');
   if (plain) url.searchParams.set('rest_route', plain.replace(/\/$/, '') + suffix);
   else url.pathname = url.pathname.replace(/\/$/, '') + suffix;
   const result = await fetch(url, {method, headers:{'Content-Type':'application/json','X-WP-Nonce':mount.dataset.nonce},body:JSON.stringify(body)});
   const data = await result.json();
   return {http:result.status,version:data.version,status:data.status};
 }, [suffix, method, body]);
}
try {
 await page.goto(bookingPage);
 await page.getByRole('heading',{name:'Bookings',exact:true}).waitFor();
 const filter=page.getByRole('combobox',{name:'Pending requests'});
 await filter.selectOption('stale');
 let reply=page.waitForResponse(res=>rest(res.url())===path+'/admin/bookings'&&new URL(res.url()).searchParams.get('pending')==='stale');
 await page.getByRole('button',{name:'Apply filters',exact:true}).click();
 const filtered=await reply;
 assert.equal(filtered.status(),200);
 assert.equal(new URL(filtered.url()).searchParams.get('pending'),'stale');
 await page.getByRole('button',{name:'Clear filters',exact:true}).click();
 const firstTrigger=page.getByRole('button',{name:'New booking',exact:true});
 await firstTrigger.click();
 const create=page.getByRole('dialog',{name:'New booking',exact:true});
 await create.waitFor();
 assert.equal(await create.evaluate(el=>el.getAttribute('aria-labelledby')===document.activeElement?.id),true);
 await page.keyboard.press('Escape');
 await create.waitFor({state:'hidden'});
 assert.equal(await firstTrigger.evaluate(el=>el===document.activeElement),true);
 await firstTrigger.click();
 await create.getByRole('link',{name:/privacy notice/}).waitFor();
 const service=create.getByRole('combobox',{name:'Service',exact:true});
 await service.locator('option:not([value=""])').first().waitFor({state:'attached'});
 await service.selectOption({index:1});
 const staff=create.getByRole('combobox',{name:'Staff member',exact:true});
 await staff.locator('option:not([value=""])').first().waitFor({state:'attached'});
 await staff.selectOption({index:1});
 const date=create.getByLabel('Appointment date',{exact:true});
 const min=await date.getAttribute('min');
 let chosen, createDate;
 for(let i=1;i<=7;i++) {
  createDate=new Date(Date.parse(min)+i*86400000).toISOString().slice(0,10);
  reply=response('/availability');
  await date.fill(createDate);
  const available=await reply;
  assert.equal(available.status(),200);
  const {slots}=await available.json();
  if(slots.length>=2){chosen=slots[slots.length-1].start_utc;await create.locator('.ab-booking-slot-grid button').last().click();break;}
 }
 assert.ok(chosen,'Synthetic schedule needed at least two slots.');
 await create.getByLabel('Name',{exact:true}).fill('Fictional Booking UI Review');
 await create.getByLabel('Email',{exact:true}).fill('booking-ui-'+Date.now()+'@example.test');
 await create.getByRole('checkbox',{name:/acknowledged/}).check();
 let originals=[]; let committedStatus;
 await page.route(url=>rest(url.href)===path+'/admin/bookings',async route=>{
  if(route.request().method()!=='POST'){await route.continue();return;}
  originals.push({key:await route.request().headerValue('idempotency-key'),body:route.request().postData()});
  if(originals.length===1){const committed=await route.fetch();committedStatus=committed.status();await route.abort('connectionreset');return;}
  await route.continue();
 });
 await create.getByRole('button',{name:'Create booking',exact:true}).click();
 await create.getByRole('heading',{name:'Booking result not confirmed',exact:true}).waitFor();
 assert.equal(committedStatus,201,'First POST must commit before the artificial browser response loss.');
 reply=response('/admin/bookings','POST');
 await create.getByRole('button',{name:'Retry the same request',exact:true}).click();
 const replay=await reply;
 assert.equal(replay.status(),200);
 assert.equal(originals[0]?.key===originals[1]?.key&&originals[0]?.body===originals[1]?.body,true,'The original key and body must be replayed unchanged.');
 await create.getByRole('heading',{name:'Booking request recorded',exact:true}).waitFor();
 const ref=(await create.locator('.ab-booking-reference').textContent()).trim();
 await create.getByRole('button',{name:'Close',exact:true}).click();
 await page.getByLabel('Exact booking reference').fill(ref);
 reply=page.waitForResponse(res=>rest(res.url())===path+'/admin/bookings'&&new URL(res.url()).searchParams.get('reference')===ref);
 await page.getByRole('button',{name:'Apply filters',exact:true}).click();
 const one=await (await reply).json();
 assert.equal(one.items.length,1);
 const booking=one.items[0];
 fixtureBookingId=booking.id;
 await page.getByRole('button',{name:`View booking ${ref}`,exact:true}).click();
 const detail=page.getByRole('dialog',{name:'Booking details',exact:true});
 await detail.getByRole('heading',{name:'Booking contact',exact:true}).waitFor();
 if (screenshotDir) {
   await detail.screenshot({
     path: resolve(screenshotDir, 'admin-booking-detail.png'),
     mask: [detail.getByRole('heading',{name:'Booking contact',exact:true}).locator('..')],
   });
 }
 const competing = await fixtureApi('/admin/bookings/'+booking.id+'/transition', 'POST', {expected_version:1,status:'confirmed'});
 assert.deepEqual(competing,{http:200,version:2,status:'confirmed'});
 await detail.getByRole('button',{name:'Confirm booking',exact:true}).click();
 reply=response('/admin/bookings/'+booking.id+'/transition','POST');
 await detail.locator('form').getByRole('button',{name:'Confirm booking',exact:true}).click();
 const stale = await reply;
 assert.equal(stale.status(),409);
 assert.equal((await stale.json()).code,'appointbridge_stale_version');
 const compare=detail.getByRole('complementary',{name:'Compare booking versions'});
 await compare.getByText(/Version 1/).waitFor();
 await compare.getByText(/Version 2/).waitFor();
 if (screenshotDir) {
   await detail.screenshot({
     path: resolve(screenshotDir, 'admin-booking-conflict.png'),
     mask: [detail.getByRole('heading',{name:'Booking contact',exact:true}).locator('..')],
   });
 }
 await page.setViewportSize({width:390,height:830});
 const responsive=await detail.evaluate(el=>{const g=el.getBoundingClientRect();return g.width<=innerWidth&&g.left>=0&&g.right<=innerWidth;});
 assert.equal(responsive,true,'Drawer content area must stay within the mobile viewport.');
 await detail.getByRole('button',{name:'Reschedule',exact:true}).waitFor();
 reply=response('/admin/bookings/'+booking.id+'/availability');
 await detail.getByRole('button',{name:'Reschedule',exact:true}).click();
 const rescheduleOptions=await reply;
 assert.equal(rescheduleOptions.status(),200);
 const {slots}=await rescheduleOptions.json();
 assert.ok(slots.some(slot=>slot.start_utc===chosen),'Reschedule must expose the booking’s own reusable time.');
 const newIndex=slots.findIndex(slot=>slot.start_utc!==chosen);
 assert.ok(newIndex>=0);
 await detail.locator('.ab-booking-slot-grid button').nth(newIndex).click();
 reply=response('/admin/bookings/'+booking.id+'/reschedule','POST');
 await detail.getByRole('button',{name:'Confirm new appointment',exact:true}).click();
 assert.equal((await (await reply).json()).version,3);
 await detail.getByRole('button',{name:'Cancel booking',exact:true}).click();
 await detail.getByLabel('Cancellation reason').selectOption('1');
 reply=response('/admin/bookings/'+booking.id+'/transition','POST');
 await detail.locator('form').getByRole('button',{name:'Cancel booking',exact:true}).click();
 const cancelled=await (await reply).json();
 assert.equal(cancelled.status,'cancelled');
 assert.equal(cancelled.version,4);
 fixtureBookingId=undefined;
 await detail.getByText('Cancelled',{exact:true}).first().waitFor();
 await detail.getByRole('button',{name:'Close',exact:true}).click();
 reply=response('/admin/dashboard');
 await page.getByRole('link',{name:'Overview',exact:true}).click();
 const overview=await (await reply).json();
 await page.getByRole('heading',{name:'Bookings by status',exact:true}).waitFor();
 assert.equal(await page.locator('.ab-overview-stat dd').count(),5);
 assert.equal(await page.locator('.ab-overview-stat dd').nth(2).textContent(),overview.counts.cancelled.toLocaleString());
 if (terminalIds) {
   assert.ok(/^[1-9][0-9]{0,19}$/.test(terminalIds.completed) && /^[1-9][0-9]{0,19}$/.test(terminalIds.no_show));
   for (const [status, label, result] of [
     ['completed', 'Mark completed', 'Completed'], ['no_show', 'Mark no-show', 'No-show'],
   ]) {
     const id = terminalIds[status];
     await page.goto(bookingPage+'/'+id);
     const drawer = page.getByRole('dialog',{ name: 'Booking details', exact: true });
     await drawer.getByRole('button',{ name: label, exact: true }).click();
     reply = response('/admin/bookings/'+id+'/transition','POST');
     await drawer.locator('form').getByRole('button',{ name: label, exact: true }).click();
     assert.equal((await (await reply).json()).status,status);
     await drawer.getByText(result,{ exact: true }).first().waitFor();
     console.log('PASS real ended confirmed booking transition to '+status);
   }
 }
 assert.deepEqual(errors,[]);
 console.log('PASS live WordPress admin stale filter, drawer keyboard focus, booking create, committed response-loss recovery (same key/body + HTTP 200 replay), contact detail, real stale-version 409 / comparison, mobile drawer, authoritative reschedule v3, cancel v4, dashboard totals');
} finally {
 if (fixtureBookingId) {
   try {
     const current = await fixtureApi('/admin/bookings/'+fixtureBookingId);
     if (current.http===200 && ['pending','confirmed'].includes(current.status)) {
       const cleanup = await fixtureApi('/admin/bookings/'+fixtureBookingId+'/transition','POST',{
         expected_version:current.version, status:'cancelled', reason_code:4,
       });
       if (cleanup.http!==200) console.error('The test booking could not be cancelled during cleanup.');
     }
   } catch {
     console.error('Refresh the isolated fixture before reusing this script.');
   }
 }
 await ctx.close();
 await browser.close();
}
