// Real browser touch layouts: a phone held sideways puts the controls beside the screen, and
// Make it bigger on a phone held upright becomes a full-screen handheld with the controller
// along the bottom. Every control stays on screen and clear of the game, for NES, SNES and DOS.
// Commander Keen is then played with touch alone, from the title screen into a level.
import assert from 'node:assert/strict';
import {chromium} from '@playwright/test';
import {startArcadeServer} from './arcade-local-server.mjs';

const site=await startArcadeServer(),browser=await chromium.launch({headless:true}),reports=[];
const measure=page=>page.evaluate(()=>{
 const box=s=>{const e=document.querySelector(s),r=e?.getBoundingClientRect();return r?.width?{left:r.left,top:r.top,right:r.right,bottom:r.bottom}:null;};
 return {vw:innerWidth,vh:innerHeight,position:getComputedStyle(document.getElementById('player')).position,
  frame:box('#surface .video-frame'),dpad:box('#surface .touch-dpad'),face:box('#surface .touch-actions'),menu:box('#surface .touch-menu button'),
  buttons:[...document.querySelectorAll('#surface .touch-overlay button')].map(b=>b.getBoundingClientRect()).filter(r=>r.width).map(r=>({left:r.left,top:r.top,right:r.right,bottom:r.bottom}))};
});
const inside=(m,b,what)=>assert(b&&b.left>=-.5&&b.top>=-.5&&b.right<=m.vw+.5&&b.bottom<=m.vh+.5,`${what} must be fully on screen: ${JSON.stringify(b)}`);
const apart=(a,b,what)=>assert(a.right<=b.left+.5||b.right<=a.left+.5||a.bottom<=b.top+.5||b.bottom<=a.top+.5,`${what} overlap`);
async function play(viewport,id,touch=true){
 const context=await browser.newContext({viewport,hasTouch:touch,isMobile:touch}),page=await context.newPage(),errors=[];
 page.on('pageerror',e=>errors.push(e.message));page.setDefaultTimeout(45000);
 await page.goto(site.origin+'/games/arcade/?package='+id);
 await page.waitForFunction(id=>window.wowieGameHost?.getState().package?.id===id&&wowieGameHost.getState().runtime?.ready,id);
 await page.locator('#start-game').click();await page.waitForFunction(()=>wowieGameHost.getState().runtime.running);
 return {context,page,errors};
}
try{
 for(const [vw,vh] of [[844,390],[568,320]])for(const id of ['megaman','super-mario-world','commander-keen']){
  const {context,page,errors}=await play({width:vw,height:vh},id);await page.waitForTimeout(500);const m=await measure(page);
  inside(m,m.frame,`${vw}x${vh} ${id} landscape screen`);for(const b of m.buttons)inside(m,b,`${vw}x${vh} ${id} landscape control`);
  assert(m.dpad.right<=m.frame.left&&m.face.left>=m.frame.right,`${vw}x${vh} ${id}: d-pad and face buttons sit either side of the screen`);
  assert.deepEqual(errors,[]);reports.push({layout:'landscape',size:`${vw}x${vh}`,id,frame:Math.round(m.frame.right-m.frame.left)});await context.close();
 }
 for(const [vw,vh] of [[390,844],[320,568],[820,1180]])for(const id of ['megaman','super-mario-world','commander-keen']){
  const {context,page,errors}=await play({width:vw,height:vh},id);
  await page.locator('#bigger').click();await page.waitForTimeout(500);const m=await measure(page);
  assert.equal(m.position,'fixed',`${vw}x${vh} ${id}: Make it bigger covers the screen`);
  inside(m,m.frame,`${vw}x${vh} ${id} handheld screen`);for(const b of m.buttons){inside(m,b,`${vw}x${vh} ${id} handheld control`);apart(b,m.frame,`${vw}x${vh} ${id}: a control and the screen`);}
  assert(m.dpad.top>=m.frame.bottom&&m.face.top>=m.frame.bottom,`${vw}x${vh} ${id}: the controller sits below the screen`);
  assert(m.vh-Math.max(...m.buttons.map(b=>b.bottom))<48,`${vw}x${vh} ${id}: the controller sits along the bottom edge`);
  apart(m.dpad,m.face,`${vw}x${vh} ${id}: d-pad and face buttons`);
  await page.locator('#bigger').click();await page.waitForTimeout(300);
  assert.notEqual((await measure(page)).position,'fixed',`${vw}x${vh} ${id}: Make it smaller returns to the page`);
  assert.deepEqual(errors,[]);reports.push({layout:'handheld',size:`${vw}x${vh}`,id,frame:Math.round(m.frame.right-m.frame.left)});await context.close();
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
 const {context,page}=await play({width:1280,height:800},'megaman',false);
 await page.locator('#bigger').click();await page.waitForTimeout(300);
 assert.notEqual((await measure(page)).position,'fixed','Make it bigger with a mouse keeps the page layout');await context.close();
 console.log(JSON.stringify({passed:true,reports}));
}finally{await browser.close();await site.close();}
