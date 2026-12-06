// Real browser touch layouts: a phone held sideways puts the controls beside the screen, and
// Make it bigger on a phone held upright becomes a full-screen handheld with the controller
// along the bottom. Every control stays on screen and clear of the game.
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
 for(const [vw,vh] of [[844,390],[568,320]])for(const id of ['megaman','super-mario-world']){
  const {context,page,errors}=await play({width:vw,height:vh},id);await page.waitForTimeout(500);const m=await measure(page);
  inside(m,m.frame,`${vw}x${vh} ${id} landscape screen`);for(const b of m.buttons)inside(m,b,`${vw}x${vh} ${id} landscape control`);
  assert(m.dpad.right<=m.frame.left&&m.face.left>=m.frame.right,`${vw}x${vh} ${id}: d-pad and face buttons sit either side of the screen`);
  assert.deepEqual(errors,[]);reports.push({layout:'landscape',size:`${vw}x${vh}`,id,frame:Math.round(m.frame.right-m.frame.left)});await context.close();
 }
 for(const [vw,vh] of [[390,844],[320,568],[820,1180]])for(const id of ['megaman','super-mario-world']){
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
 const {context,page}=await play({width:1280,height:800},'megaman',false);
 await page.locator('#bigger').click();await page.waitForTimeout(300);
 assert.notEqual((await measure(page)).position,'fixed','Make it bigger with a mouse keeps the page layout');await context.close();
 console.log(JSON.stringify({passed:true,reports}));
}finally{await browser.close();await site.close();}
