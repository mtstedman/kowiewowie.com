import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {TouchDPad,TouchButtons} from '../htdocs/games/arcade/nes-touch-dpad.mjs';

class Node extends EventTarget{
 constructor(rect,dataset={}){super();this.rect=rect;this.dataset=dataset;this.disabled=false;this.children=[];this.captures=new Set();this.attrs={};}
 getBoundingClientRect(){return this.rect;}
 querySelectorAll(){return this.children;}
 setPointerCapture(id){this.captures.add(id);}hasPointerCapture(id){return this.captures.has(id);}releasePointerCapture(id){this.captures.delete(id);}
 getAttribute(k){return this.attrs[k]??null;}setAttribute(k,v){this.attrs[k]=v;}
}
const fire=(target,type,props)=>{const e=new Event(type,{cancelable:true});Object.assign(e,{button:0,pointerId:1,...props});target.dispatchEvent(e);return e;};
const NAMES={4:'up',5:'down',6:'left',7:'right'};
function dpadFixture(){
 const element=new Node({left:0,top:0,width:120,height:120},{enabled:'true'}),held=new Set(),log=[];
 const pad=new TouchDPad(element,{press:(source,b)=>{held.add(b);log.push('+'+NAMES[b]);return true;},release:source=>{const b=Number(source.split(':').at(-1));held.delete(b);log.push('-'+NAMES[b]);}});
 const polar=(deg,r)=>({clientX:60+Math.cos(deg*Math.PI/180)*r,clientY:60+Math.sin(deg*Math.PI/180)*r});
 const now=()=>[...held].map(b=>NAMES[b]).sort().join('+')||'none';
 return {element,pad,held,log,polar,now};
}

test('the d-pad splits the circle into eight equal sectors so diagonals are as wide as the arms',()=>{
 const f=dpadFixture();
 const expected={0:'right',45:'down+right',90:'down',135:'down+left',180:'left',225:'left+up',270:'up',315:'right+up'};
 for(const [deg,want] of Object.entries(expected))for(const offset of [-20,0,20])for(const r of [20,45,90]){
  fire(f.element,'pointerdown',f.polar(Number(deg)+offset,r));assert.equal(f.now(),want,`${deg}+${offset}° at ${r}px`);fire(f.element,'pointerup',{});assert.equal(f.now(),'none');
 }
});

test('the d-pad has a small neutral centre, keeps steering off the pad and resists boundary flicker',t=>{
 const f=dpadFixture();
 fire(f.element,'pointerdown',f.polar(0,10));assert.equal(f.now(),'none','A touch in the dead zone is neutral');
 fire(f.element,'pointermove',f.polar(0,30));assert.equal(f.now(),'right');
 fire(f.element,'pointermove',f.polar(45,400));assert.equal(f.now(),'down+right','A finger that slides off the pad keeps steering');
 fire(f.element,'pointermove',f.polar(20,60));assert.equal(f.now(),'down+right','Hysteresis holds the diagonal just past its boundary');
 fire(f.element,'pointermove',f.polar(14,60));assert.equal(f.now(),'right');
 fire(f.element,'pointermove',f.polar(0,11));assert.equal(f.now(),'right','Once held, the neutral zone is smaller');
 fire(f.element,'pointermove',f.polar(0,5));assert.equal(f.now(),'none');
 fire(f.element,'pointermove',f.polar(270,50));assert.equal(f.now(),'up');
 const before=f.log.length;fire(f.element,'pointermove',f.polar(275,50));assert.equal(f.log.length,before,'Moving within a sector sends no edges');
 f.pad.clear();assert.equal(f.now(),'none');assert.equal(f.element.captures.size,0);
 fire(f.element,'pointermove',f.polar(0,50));assert.equal(f.now(),'none','A cleared finger must lift before it steers again');
});

test('a disabled d-pad ignores touches and two fingers own their directions separately',()=>{
 const f=dpadFixture();f.element.dataset.enabled='false';
 assert.equal(fire(f.element,'pointerdown',f.polar(0,50)).defaultPrevented,false);assert.equal(f.now(),'none');
 f.element.dataset.enabled='true';
 fire(f.element,'pointerdown',{...f.polar(0,50),pointerId:1});fire(f.element,'pointerdown',{...f.polar(90,50),pointerId:2});assert.equal(f.now(),'down+right');
 fire(f.element,'pointerup',{pointerId:2});assert.equal(f.now(),'right');fire(f.element,'lostpointercapture',{pointerId:1});assert.equal(f.now(),'none');
});

function buttonsFixture(){
 // B at (32,64) and A at (108,64): 64px buttons with a 12px gap between them.
 const element=new Node({left:0,top:0,width:140,height:96}),b=new Node({left:0,top:32,width:64,height:64},{button:'1'}),a=new Node({left:76,top:32,width:64,height:64},{button:'0'});
 element.children=[b,a];const held=new Set();
 new TouchButtons(element,{press:(source,n)=>{held.add(n);return true;},release:source=>held.delete(Number(source.split(':').at(-1))),value:node=>Number(node.dataset.button)});
 const now=()=>[...held].map(n=>n?'B':'A').sort().join('+')||'none';
 return {element,a,b,now};
}

test('arcade face buttons stay small and close enough for one-thumb chords',()=>{
 const css=readFileSync(new URL('../htdocs/games/arcade/arcade.css',import.meta.url),'utf8');
 const caps=[...css.matchAll(/--face:(?:clamp\([^,]+,[^,]+,([\d.]+)rem\)|min\(([\d.]+)rem,)/g)].map(match=>Number(match[1]??match[2]));
 assert.equal(caps.length,3,'All three arcade face-button layouts expose a cap');
 const oldCaps=[4.25,4.25,4.75];
 caps.forEach((cap,index)=>assert(cap<=oldCaps[index]*.8,`${cap}rem cap is at least 20% below ${oldCaps[index]}rem`));
 const gap=Number(css.match(/\.touch-actions\{[^}]*gap:([\d.]+)rem/)?.[1]);
 const snesGap=Number(css.match(/\.snes-view \.touch-actions\{[^}]*gap:([\d.]+)rem/)?.[1]);
 const dosGap=Number(css.match(/\.dos-view \.touch-actions\{[^}]*gap:([\d.]+)rem/)?.[1]);
 const stagger=Number(css.match(/\.touch-actions \[data-button="0"\]\{margin-bottom:([\d.]+)rem/)?.[1]);
 assert(gap<.7&&snesGap<.6&&dosGap<.6&&stagger<1,'Face-button gaps and the NES stagger are reduced');
 for(const diameter of caps){
  assert(diameter+gap+stagger<=1.3*diameter,`NES midpoint reaches both ${diameter}rem buttons`);
  assert(diameter+snesGap<=1.3*diameter,`SNES midpoint reaches both ${diameter}rem buttons`);
  assert(diameter+dosGap<=1.3*diameter,`DOS midpoint reaches both ${diameter}rem buttons`);
 }
 assert.match(css,/--face:min\(3\.25rem,calc\(\(var\(--side\) - \.4rem\)\/2\)/,'Landscape sizing uses the reduced face-button gap');
});

test('face buttons roll under one thumb, the gap holds both and near misses find the closest button',()=>{
 const f=buttonsFixture();
 fire(f.element,'pointerdown',{clientX:32,clientY:64});assert.equal(f.now(),'B');
 fire(f.element,'pointermove',{clientX:70,clientY:64});assert.equal(f.now(),'A+B','The gap holds both buttons');
 fire(f.element,'pointermove',{clientX:108,clientY:64});assert.equal(f.now(),'A');
 fire(f.element,'pointermove',{clientX:108,clientY:118});assert.equal(f.now(),'A','A near miss just below A still presses A');
 fire(f.element,'pointermove',{clientX:108,clientY:200});assert.equal(f.now(),'none','A finger far from every button presses nothing');
 fire(f.element,'pointerup',{});assert.equal(f.now(),'none');
 assert.equal(fire(f.element,'pointerdown',{clientX:300,clientY:300}).defaultPrevented,false,'Touches far away are left alone');
 f.a.disabled=true;fire(f.element,'pointerdown',{clientX:70,clientY:64,pointerId:5});assert.equal(f.now(),'B','Disabled buttons are never pressed');
 fire(f.element,'pointercancel',{pointerId:5});assert.equal(f.now(),'none');
});
