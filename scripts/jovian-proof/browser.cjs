// Real browser inputs/navigation only; HTTP reads supplement UI completion checks.
const {chromium, expect} = require('/tools/node_modules/@playwright/test');
const {readFileSync, writeFileSync} = require('node:fs');
const assert = require('node:assert/strict');
const fixture = JSON.parse(readFileSync('/private/setup.json', 'utf8'));
const ip = process.env.STAGING_IP, password = process.env.STAGING_ADMIN_PASSWORD;
const mode = process.argv[2];
assert(ip && password && ['hidden','restore','after-late'].includes(mode));
assert.equal(fixture.customerIsAdmin, false);
const origin = 'http://' + ip + ':8081';
const base = '/api/client/servers/elytra/' + fixture.serverUuid;
const result = {phase:mode, pass:false, screenshots:[], websocket:{authenticated:false,powerSent:[],states:[],errors:0}};
let phase = 'launch', page, browser;
(async()=>{
 const started=Date.now();
 browser=await chromium.launch({headless:true,env:{PATH:process.env.PATH,HOME:'/tmp'}});
 const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1280,height:1000}});
 await context.route('**/*',r=>new URL(r.request().url()).hostname===ip?r.continue():r.abort());
 page=await context.newPage();page.setDefaultTimeout(30000);
 const shot=async name=>{const file=mode+'-'+name+'.png';await page.screenshot({path:'/evidence/'+file,fullPage:true,mask:[page.locator('input[type="password"], .cm-content, .ace_content, .xterm-screen'),page.getByText(ip,{exact:false})]});result.screenshots.push(file);};
 const login=async user=>{
  await page.goto(origin+'/auth/login');
  await page.locator('input[name="user"],input[name="username"],input[autocomplete="username"]').first().fill(user);
  await page.locator('input[type="password"]').fill(password);
  await page.locator('button[type="submit"]').click();
  await page.waitForURL(u=>!u.pathname.startsWith('/auth/login'));
 };
 const read=async path=>{const r=await context.request.get(origin+path);assert(r.ok(),'READ_STATUS');return r.json();};
 if(mode==='hidden'){
  phase='admin-login';await login('staging');await page.goto(origin+'/admin');await page.getByRole('link',{name:/^Nodes$/i}).first().waitFor();result.adminLogin=true;await shot('admin');
  await context.clearCookies();
 }
 phase='customer-login';await login('panel-proof');result.customerLogin=true;
 await page.goto(origin+'/server/'+fixture.serverIdentifier);
 if(mode==='hidden'){
  phase='real-boot-connect';let ready=false;
  page.on('websocket',socket=>{
   socket.on('framesent',({payload})=>{try{const d=JSON.parse(String(payload));if(d.event==='set state'&&['start','stop'].includes(d.args?.[0])&&result.websocket.powerSent.length<8)result.websocket.powerSent.push(d.args[0]);}catch{}});
   socket.on('framereceived',({payload})=>{try{const d=JSON.parse(String(payload));if(d.event==='auth success')result.websocket.authenticated=true;if(d.event==='status'&&['offline','running','starting','stopping'].includes(d.args?.[0])&&result.websocket.states.length<30)result.websocket.states.push(d.args[0]);if(d.event==='daemon error')result.websocket.errors++;if(d.event==='console output'&&(d.args??[]).some(s=>typeof s==='string'&&/Done \([0-9.]+s\)!/.test(s)))ready=true;}catch{}});
  });
  // Reconnect after installing the bounded console observer; never retain auth frames.
  await page.reload();await page.locator('.xterm-screen').waitFor();
  const start=page.getByRole('button',{name:/^Start\b/i}).filter({visible:true}).first();
  const stop=page.getByRole('button',{name:/\bstop\b/i}).filter({visible:true}).first();
  phase='real-boot-stop';if(!(await start.isEnabled())){await stop.click();await expect(start).toBeEnabled({timeout:120000});}
  await shot('stopped');
  // Reconnect after the completed stop; avoid sending start while the daemon finishes that action.
  result.websocket.authenticated=false;await page.reload();await expect.poll(()=>result.websocket.authenticated).toBe(true);await expect(start).toBeEnabled();
  phase='real-boot-start';ready=false;await start.click();await expect(stop).toBeEnabled({timeout:120000});phase='real-boot-ready';await expect.poll(()=>ready,{timeout:180000}).toBe(true);result.realGameReady=true;await shot('console-ready');
  phase='customer-masking';await page.getByRole('link',{name:/^Startup$/i}).click();await page.waitForURL(/\/startup/);
  const client=await read(base);const variables=await read(base+'/startup');
  assert(client.attributes.invocation.includes('-Djovian.hidden.probe=[hidden]'));
  assert(!JSON.stringify(client).includes('jovian-runtime-only-fixture'));
  assert(Array.isArray(variables.data));
  assert(!variables.data.some(v=>v.attributes.env_variable==='JOVIAN_HIDDEN_PROBE'));
  assert(!JSON.stringify(variables).includes('jovian-runtime-only-fixture'));
  assert.equal(await page.locator('input[name="JOVIAN_HIDDEN_PROBE"]').count(),0);
  result.clientInvocationMasked=true;result.hiddenVariableAbsentFromCustomerApi=true;result.hiddenInputAbsent=true;await shot('startup-masked');
 }else if(mode==='restore'){
  const marker='# jovian-proof-before-backup';const changed='# jovian-proof-after-backup';
  const bytes=async()=>{const r=await context.request.get(origin+base+'/files/contents?file=%2Fserver.properties');assert(r.ok(),'FILE_READ_STATUS');return r.text();};
  const file=async action=>{
   await page.goto(origin+'/server/'+fixture.serverIdentifier+'/files');
   await page.getByText('server.properties',{exact:true}).first().click();
   const editor=page.locator('.cm-content, .ace_content').first();await editor.waitFor();
   if(action==='verify'){
    const text=await bytes();assert(text.includes(marker),'ORIGINAL_MARKER_NOT_RESTORED');assert(!text.includes(changed),'POST_BACKUP_MARKER_RETAINED');return;
   }
   await editor.click();await page.keyboard.press('Control+End');await page.keyboard.press('End');await page.keyboard.press('Enter');await page.keyboard.insertText(action==='before'?marker:changed);
   const saved=page.waitForResponse(r=>r.request().method()==='POST'&&new URL(r.url()).pathname.endsWith('/files/write'));
   await page.getByRole('button',{name:/^Save(?: Content| CTRL.*)?$/i}).first().click();assert((await saved).ok());
   await expect.poll(async()=>(await bytes()).includes(action==='before'?marker:changed),{timeout:15000}).toBe(true);await page.reload();await editor.waitFor();
  };
  phase='stop-before-backup';const start=page.getByRole('button',{name:/^Start\b/i}).filter({visible:true}).first();await start.waitFor();
  if(!(await start.isEnabled())){await page.getByRole('button',{name:/\bstop\b/i}).filter({visible:true}).first().click();await expect(start).toBeEnabled({timeout:120000});}
  phase='write-before';await file('before');
  phase='backup-create';await page.goto(origin+'/server/'+fixture.serverIdentifier+'/backups');
  await page.getByRole('button',{name:/^Create backup$/i}).first().click();await page.locator('input[name="name"]').fill('Jovian native proof');
  const created=page.waitForResponse(r=>r.request().method()==='POST'&&new URL(r.url()).pathname.endsWith('/backups'));
  await page.getByRole('button',{name:'Start backup',exact:true}).click();assert((await created).ok());
  await expect.poll(async()=>{const d=await read(base+'/backups');return d.data.some(b=>b.attributes.name==='Jovian native proof'&&b.attributes.is_successful);},{timeout:180000}).toBe(true);
  result.realBackupCompleted=true;await page.reload();await page.getByText('Jovian native proof',{exact:true}).first().waitFor();await shot('backup-completed');
  phase='write-after';await file('after');
  phase='restore-click';await page.goto(origin+'/server/'+fixture.serverIdentifier+'/backups');
  await page.getByText('Jovian native proof',{exact:true}).first().locator('xpath=ancestor::div[.//button[@aria-haspopup="menu"]][1]').locator('button[aria-haspopup="menu"]').first().click();await page.getByRole('menuitem',{name:'Restore',exact:true}).click();
  await page.locator('#restore-password').fill(password);
  const button=page.getByRole('button',{name:'Delete All & Restore Backup',exact:true});await expect(button).toBeEnabled({timeout:30000});await shot('restore-confirm');
  const restored=page.waitForResponse(r=>r.request().method()==='POST'&&new URL(r.url()).pathname.endsWith('/restore'));
  await button.click();const response=await restored;assert(response.ok());const data=await response.json();assert.equal(typeof data.job_id,'string');
  writeFileSync('/private/restore-private.json',JSON.stringify({jobId:data.job_id}));
  phase='restore-completion';const restoreStarted=Date.now();
  await expect.poll(async()=>{const d=await read(base+'/jobs/'+data.job_id);return d.attributes.status;},{timeout:180000,intervals:[1000,2000,5000]}).toBe('completed');
  result.restoreStatus='completed';result.restoreSeconds=(Date.now()-restoreStarted)/1000;
  await page.reload();await page.getByText('Jovian native proof',{exact:true}).first().waitFor();await shot('restore-completed');
  phase='restored-file';await file('verify');result.originalMarkerRestored=true;result.postBackupMarkerAbsent=true;await shot('restored-file');
 }else{
  phase='after-late-read';const d=JSON.parse(readFileSync('/private/restore-private.json','utf8'));
  const job=await read(base+'/jobs/'+d.jobId);assert.equal(job.attributes.status,'completed');result.restoreStatus='completed';result.customerSeesCompletedAfterLateUpdates=true;
  await page.goto(origin+'/server/'+fixture.serverIdentifier+'/backups');await page.getByText('Jovian native proof',{exact:true}).first().waitFor();await shot('still-completed');
 }
 result.pass=true;result.durationSeconds=(Date.now()-started)/1000;console.log('PASS '+mode+' native browser journey');
})().catch(async e=>{
 result.error={phase,kind:e.name,code:e.code??null,probeLine:String(e.stack??'').match(/browser\.cjs:(\d+):\d+/)?.[1]??null};
 console.error('FAIL '+mode+' phase='+phase+' kind='+e.name);
 if(page)await page.screenshot({path:'/evidence/'+mode+'-failed.png',fullPage:true,mask:[page.locator('input,.xterm-screen,.cm-content,.ace_content'),page.getByText(ip,{exact:false})]}).catch(()=>{});
 process.exitCode=1;
}).finally(async()=>{writeFileSync('/evidence/'+mode+'-browser.json',JSON.stringify(result,null,2)+'\n');if(browser)await browser.close();});
