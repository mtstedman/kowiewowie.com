// Real browser touch layouts: a phone held sideways puts the controls beside the screen, and
// Make it bigger on a phone held upright becomes a full-screen handheld with the controller
// along the bottom. Every control stays on screen and clear of the game, for NES, SNES and DOS.
// Commander Keen is then played with touch alone, from the title screen into a level.
import test from 'node:test';
import assert from 'node:assert/strict';
import {chromium} from '@playwright/test';
import {startArcadeServer} from './arcade-local-server.mjs';

test('arcade touch gameplay, rotation and fullscreen exits',async()=>{
const site=await startArcadeServer(),reports=[];
let browser;
const measure=page=>page.evaluate(()=>{
 const box=s=>{const e=document.querySelector(s),r=e?.getBoundingClientRect();return r?.width?{left:r.left,top:r.top,right:r.right,bottom:r.bottom,width:r.width,height:r.height}:null;};
 const boxes=s=>[...document.querySelectorAll(s)].map(e=>e.getBoundingClientRect()).filter(r=>r.width).map(r=>({left:r.left,top:r.top,right:r.right,bottom:r.bottom,width:r.width,height:r.height}));
 const player=document.getElementById('player');
 return {vw:innerWidth,vh:innerHeight,position:getComputedStyle(player).position,windowScroll:{x:scrollX,y:scrollY},playerScroll:{x:player.scrollLeft,y:player.scrollTop},
  frame:box('#surface .video-frame'),dpad:box('#surface .touch-dpad'),face:box('#surface .touch-actions'),overlay:box('#surface .touch-overlay'),menu:box('#surface .touch-menu button'),faces:boxes('#surface .touch-actions button'),
  dash:[...player.querySelectorAll(':scope>.toolbar button')].filter(b=>{const s=getComputedStyle(b),r=b.getBoundingClientRect();return s.display!=='none'&&s.visibility!=='hidden'&&r.width&&r.height;}).map(b=>b.textContent.trim()),buttons:boxes('#surface .touch-overlay button')};
});
const inside=(m,b,what)=>assert(b&&b.left>=-.5&&b.top>=-.5&&b.right<=m.vw+.5&&b.bottom<=m.vh+.5,`${what} must be fully on screen: ${JSON.stringify(b)}`);
const apart=(a,b,what)=>assert(a.right<=b.left+.5||b.right<=a.left+.5||a.bottom<=b.top+.5||b.bottom<=a.top+.5,`${what} overlap`);
const capped=(m,what)=>{assert(m.dpad.width<=180.5,`${what}: d-pad exceeds 11.25rem`);assert(Math.max(...m.faces.map(b=>b.width))<=58,`${what}: face button exceeds 3.6rem`);assert(m.overlay.height<=256.5,`${what}: bottom controls exceed 16rem`);};
const locked=async(page,expected,what)=>{await page.evaluate(()=>{scrollTo(80,800);const p=document.getElementById('player');p.scrollTo(80,800);});await page.waitForTimeout(100);const m=await measure(page);assert.deepEqual(m.windowScroll,expected,`${what}: window scroll is locked`);assert.deepEqual(m.playerScroll,{x:0,y:0},`${what}: player scroll is locked`);};
async function play(viewport,id,touch=true){
 const context=await browser.newContext({viewport,hasTouch:touch,isMobile:touch}),page=await context.newPage(),errors=[];
 page.on('pageerror',e=>errors.push(e.message));page.setDefaultTimeout(45000);
 await page.goto(site.origin+'/games/arcade/?package='+id);
 await page.waitForFunction(id=>window.wowieGameHost?.getState().package?.id===id&&wowieGameHost.getState().runtime?.ready,id);
 await page.locator('#start-game').click();await page.waitForFunction(()=>wowieGameHost.getState().runtime.running);
 return {context,page,errors};
}
try{
 browser=await chromium.launch({headless:true});
 for(const [vw,vh] of [[844,390],[568,320]])for(const id of ['megaman','super-mario-world','commander-keen']){
  const {context,page,errors}=await play({width:vw,height:vh},id);await page.waitForTimeout(500);const m=await measure(page);
  inside(m,m.frame,`${vw}x${vh} ${id} landscape screen`);for(const b of m.buttons)inside(m,b,`${vw}x${vh} ${id} landscape control`);
  assert(m.dpad.right<=m.frame.left&&m.face.left>=m.frame.right,`${vw}x${vh} ${id}: d-pad and face buttons sit either side of the screen`);
  assert.deepEqual(errors,[]);reports.push({layout:'landscape',size:`${vw}x${vh}`,id,frame:Math.round(m.frame.right-m.frame.left)});await context.close();
 }
 for(const [vw,vh] of [[390,844],[320,568],[768,1024]])for(const id of ['megaman','super-mario-world','commander-keen']){
  const {context,page,errors}=await play({width:vw,height:vh},id);await page.evaluate(()=>scrollTo(0,0));const baseline=(await measure(page)).windowScroll;
  await page.locator('#bigger').click();await page.waitForTimeout(500);const m=await measure(page);
  assert.equal(m.position,'fixed',`${vw}x${vh} ${id}: Make it bigger covers the screen`);assert.deepEqual(m.dash,['Exit fullscreen'],`${vw}x${vh} ${id}: handheld dash has one exit action`);
  inside(m,m.frame,`${vw}x${vh} ${id} handheld screen`);for(const b of m.buttons){inside(m,b,`${vw}x${vh} ${id} handheld control`);apart(b,m.frame,`${vw}x${vh} ${id}: a control and the screen`);}
  assert(m.dpad.top>=m.frame.bottom&&m.face.top>=m.frame.bottom,`${vw}x${vh} ${id}: the controller sits below the screen`);
  assert(m.vh-Math.max(...m.buttons.map(b=>b.bottom))<48,`${vw}x${vh} ${id}: the controller sits along the bottom edge`);capped(m,`${vw}x${vh} ${id}`);
  apart(m.dpad,m.face,`${vw}x${vh} ${id}: d-pad and face buttons`);await locked(page,m.windowScroll,`${vw}x${vh} ${id} handheld`);
  await page.locator('#bigger').focus();await page.keyboard.press('Enter');await page.waitForTimeout(300);const restored=await measure(page);
  assert.notEqual(restored.position,'fixed',`${vw}x${vh} ${id}: Exit fullscreen returns to the page`);assert(restored.dash.includes('Make it bigger'),`${vw}x${vh} ${id}: ordinary dash is restored`);assert.deepEqual(restored.windowScroll,baseline,`${vw}x${vh} ${id}: prior scroll position is restored`);
  await page.evaluate(()=>scrollTo(0,100));assert((await measure(page)).windowScroll.y>0,`${vw}x${vh} ${id}: page scrolling is restored`);
  assert.deepEqual(errors,[]);reports.push({layout:'handheld',size:`${vw}x${vh}`,id,frame:Math.round(m.frame.right-m.frame.left),pad:Math.round(m.dpad.width)});await context.close();
 }
 assert(reports.some(r=>r.layout==='handheld'&&r.size==='768x1024'&&r.pad>=179),'tablet layout reaches the d-pad cap');
 assert(reports.some(r=>r.layout==='handheld'&&r.size==='320x568'&&r.pad<179),'small phone controls shrink below the d-pad cap');
 {
  const {context,page,errors}=await play({width:390,height:844},'megaman');await page.evaluate(()=>scrollTo(0,0));await page.locator('#bigger').click();await page.waitForFunction(()=>document.body.dataset.expanded==='true');
  await page.setViewportSize({width:844,height:390});await page.waitForFunction(()=>document.body.dataset.expanded==='false');const m=await measure(page);
  assert(!m.dash.includes('Exit fullscreen'),'portrait-to-landscape resize restores ordinary dash labels');inside(m,m.frame,'resized landscape screen');for(const b of m.buttons)inside(m,b,'resized landscape control');
  assert.deepEqual(errors,[]);reports.push({layout:'portrait resize exit',size:'844x390'});await context.close();
 }
 {
  // Touch-only Keen: Space and Enter through the title and menus, walk the map, Jump enters a level.
  const {context,page,errors}=await play({width:390,height:844},'commander-keen'),cdp=await context.newCDPSession(page);
  const touch=(type,points)=>cdp.send('Input.dispatchTouchEvent',{type,touchPoints:points.map(([x,y,id=0])=>({x,y,id}))});
  const center=selector=>page.evaluate(s=>{const b=document.querySelector(s).getBoundingClientRect();return [b.left+b.width/2,b.top+b.height/2];},selector);
  const pressed=()=>page.evaluate(()=>[...document.querySelectorAll('#surface .touch-overlay button')].filter(b=>b.getAttribute('aria-pressed')==='true').map(b=>b.dataset.slot||b.getAttribute('aria-label')).sort().join('+')||'none');
  const hold=async(selector,ms,dx=0,dy=0)=>{const [x,y]=await center(selector);await touch('touchStart',[[x+dx,y+dy]]);await page.waitForTimeout(ms);const held=await pressed();await touch('touchEnd',[]);return held;};
  const video=()=>page.locator('#surface canvas').screenshot();
  await page.waitForFunction(()=>wowieGameHost.getState().runtime.emulatedMs>=6000);
  assert.equal(await hold('[data-slot=y]',150),'y');await page.waitForTimeout(1000);
  for(let i=0;i<2;i++){assert.equal(await hold('[data-slot=x]',150),'start+x','X and Start both send Enter');await page.waitForTimeout(1000);}
  assert.equal(await hold('#surface .touch-dpad',350,0,50),'Down');const map=await video();
  assert.equal(await hold('#surface .touch-dpad',1800,50,0),'Right');assert(!(await video()).equals(map),'Walking the map moves Keen');
  assert.equal(await hold('[data-slot=a]',150),'a');await page.waitForTimeout(1600);
  const [ax,ay]=await center('[data-slot=a]'),[bx,by]=await center('[data-slot=b]'),[rx,ry]=await center('#surface .touch-dpad'),level=await video();
  await touch('touchStart',[[rx+50,ry,1]]);await page.waitForTimeout(150);await touch('touchStart',[[rx+50,ry,1],[ax,ay,2]]);await page.waitForTimeout(450);
  assert.equal(await pressed(),'Right+a','Two thumbs run and jump');await touch('touchEnd',[]);assert(!(await video()).equals(level),'Gameplay input changes the video');
  await touch('touchStart',[[(ax+bx)/2,(ay+by)/2]]);await page.waitForTimeout(200);assert.equal(await pressed(),'a+b','The gap between Jump and Pogo holds both, which fires');
  await touch('touchEnd',[]);await page.waitForTimeout(200);assert.equal(await pressed(),'none');
  assert.equal(await hold('#surface .touch-dpad',200,40,40),'Down+Right');
  await page.locator('#pause').click();await page.waitForTimeout(200);
  assert(await page.evaluate(()=>[...document.querySelectorAll('#surface .touch-overlay button')].every(b=>b.disabled)),'Pausing turns the controller off');
  assert.deepEqual(errors,[]);reports.push({layout:'touch play',id:'commander-keen',enteredLevel:true});await context.close();
 }
 {
  const {context,page,errors}=await play({width:390,height:844},'megaman');await page.evaluate(()=>scrollTo(0,0));await page.locator('#details>summary').click();const nativeScroll=(await measure(page)).windowScroll;assert(nativeScroll.y>0,'exercise restoration from a scrolled page');
  await page.locator('#fullscreen').click();await page.waitForFunction(()=>document.fullscreenElement?.id==='player');await page.waitForTimeout(300);let m=await measure(page);
  assert.deepEqual(m.dash,['Exit fullscreen'],'native fullscreen dash has one exit action');capped(m,'native fullscreen');await locked(page,m.windowScroll,'native fullscreen');
  await page.locator('#bigger').focus();await page.keyboard.press('Enter');await page.waitForFunction(()=>!document.fullscreenElement&&document.getElementById('bigger').textContent==='Make it bigger');assert.equal((await page.locator('#bigger').textContent()).trim(),'Make it bigger','visible exit restores its label');assert.deepEqual((await measure(page)).windowScroll,nativeScroll,'visible native exit preserves page scroll');
  await page.locator('#fullscreen').click();await page.waitForFunction(()=>document.fullscreenElement?.id==='player');
  // Rotate the emulated device. Chromium rejects resizing the fullscreen window itself.
  await (await context.newCDPSession(page)).send('Emulation.setDeviceMetricsOverride',{width:844,height:390,deviceScaleFactor:1,mobile:true});
  await page.waitForFunction(()=>innerWidth===844&&innerHeight===390);m=await measure(page);
  assert.equal(await page.evaluate(()=>document.fullscreenElement?.id),'player');
  assert.deepEqual(m.dash,['Exit fullscreen'],'native fullscreen resize keeps the exit action synchronized');inside(m,m.frame,'native fullscreen landscape screen');for(const b of m.buttons)inside(m,b,'native fullscreen landscape control');
  // Exit outside the app controls. Synthetic Escape keys never reach the browser chrome.
  await page.evaluate(()=>document.exitFullscreen());await page.waitForFunction(()=>!document.fullscreenElement&&document.getElementById('bigger').textContent==='Make it bigger');m=await measure(page);
  assert(!m.dash.includes('Exit fullscreen'),'browser fullscreen exit restores the ordinary dash');await page.evaluate(()=>scrollTo(0,100));assert((await measure(page)).windowScroll.y>0,'browser fullscreen exit restores page scrolling');
  assert.deepEqual(errors,[]);reports.push({layout:'native fullscreen',size:'390x844'});await context.close();
 }
 const {context,page}=await play({width:1280,height:800},'megaman',false);
 await page.locator('#bigger').click();await page.waitForTimeout(300);
 assert.notEqual((await measure(page)).position,'fixed','Make it bigger with a mouse keeps the page layout');assert.equal((await page.locator('#bigger').textContent()).trim(),'Make it smaller','desktop expanded control is preserved');await context.close();
 console.log(JSON.stringify({passed:true,reports}));
}finally{await browser?.close();await site.close();}
});
