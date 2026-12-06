// Touch controllers shared by the NES, SNES and shared-game receiver pads.
//
// TouchDPad: one finger steers the whole pad. The direction comes from the angle around the
// pad's centre in eight equal 45° sectors, so diagonals are as easy to hit as the arms. Only a
// small centre dead zone is neutral; once a finger is down it keeps steering after it slides
// off the pad, and a little hysteresis stops a resting thumb flickering between sectors.
const SECTORS=[['right'],['down','right'],['down'],['down','left'],['left'],['up','left'],['up'],['up','right']];
const DEAD_ZONE=.22,KEEP_ZONE=.15,HYSTERESIS=.12;
const NES_DIRECTIONS=Object.freeze({up:4,down:5,left:6,right:7});
const wrap=a=>((a+4)%8+8)%8-4;

export class TouchDPad {
  // tap handles keyboard/assistive activation of one arm; runtimes that sample per frame hold it briefly.
  constructor(element,{press,release,directions=NES_DIRECTIONS,buttons,start=()=>true,tap=(source,b)=>{if(press(source,b))release(source);},signal}={}){
    this.element=element;this.press=press;this.release=release;this.directions=directions;this.start=start;this.pointers=new Map();
    this.buttons=buttons??Array.from(element.querySelectorAll('[data-direction]'));
    const listen=(target,type,fn)=>target.addEventListener(type,fn,{signal});
    listen(element,'pointerdown',e=>{
      if(e.button!==0||element.dataset.enabled!=='true'||this.pointers.has(e.pointerId)||!this.start(e))return;
      e.preventDefault();this.pointers.set(e.pointerId,{held:new Set(),sector:-1});
      try{element.setPointerCapture(e.pointerId);}catch{this.end(e.pointerId);return;}
      this.move(e);
    });
    listen(element,'pointermove',e=>{if(this.pointers.has(e.pointerId)){e.preventDefault();this.move(e);}});
    for(const event of ['pointerup','pointercancel','lostpointercapture'])listen(element,event,e=>this.end(e.pointerId));
    listen(element,'contextmenu',e=>e.preventDefault());
    for(const button of this.buttons)listen(button,'click',e=>{
      if(e.detail!==0||e.pointerType||element.dataset.enabled!=='true')return;
      const direction=Number(button.dataset.direction);tap('touch-activation:'+direction,direction);
    });
  }
  // Sector 0 is right and sectors run clockwise in screen coordinates; -1 is neutral.
  sector(e,current){
    const r=this.element.getBoundingClientRect(),half=Math.min(r.width,r.height)/2;
    const dx=e.clientX-(r.left+r.width/2),dy=e.clientY-(r.top+r.height/2);
    if(!(half>0)||!Number.isFinite(dx)||!Number.isFinite(dy)||Math.hypot(dx,dy)<half*(current<0?DEAD_ZONE:KEEP_ZONE))return -1;
    const angle=Math.atan2(dy,dx)/(Math.PI/4),nearest=(Math.round(angle)%8+8)%8;
    return current>=0&&Math.abs(wrap(angle-current))<=.5+HYSTERESIS?current:nearest;
  }
  move(e){
    const state=this.pointers.get(e.pointerId);if(!state)return;
    state.sector=this.sector(e,state.sector);
    const next=new Set(state.sector<0?[]:SECTORS[state.sector].map(name=>this.directions[name]).filter(b=>b!==undefined));
    for(const b of state.held)if(!next.has(b)){state.held.delete(b);this.release(`d:${e.pointerId}:${b}`);}
    for(const b of next)if(!state.held.has(b)&&this.press(`d:${e.pointerId}:${b}`,b))state.held.add(b);
  }
  end(id){
    const state=this.pointers.get(id);if(!state)return;
    this.pointers.delete(id);
    for(const b of state.held)this.release(`d:${id}:${b}`);
    try{if(this.element.hasPointerCapture(id))this.element.releasePointerCapture(id);}catch{}
  }
  clear(){for(const id of Array.from(this.pointers.keys()))this.end(id);}
  render(enabled,isHeld){
    if(this.element.dataset.enabled!==String(enabled))this.element.dataset.enabled=String(enabled);
    for(const button of this.buttons){
      if(button.disabled!==!enabled)button.disabled=!enabled;const held=String(isHeld(Number(button.dataset.direction)));if(button.getAttribute('aria-pressed')!==held)button.setAttribute('aria-pressed',held);
    }
  }
}

// TouchButtons: the face-button cluster is one surface. A thumb can roll from one button to
// the next without lifting, touching the gap between two buttons holds both (B+A, B+Y), and
// a near miss just outside a button still presses the closest one. Disabled buttons are
// never pressed; the adapter keeps owning their disabled and aria-pressed state.
const SHARED_REACH=1.3,NEAREST_REACH=1.9;
export class TouchButtons {
  constructor(element,{press,release,value,signal}){
    this.element=element;this.press=press;this.release=release;this.value=value;this.pointers=new Map();
    this.buttons=Array.from(element.querySelectorAll('button'));
    const listen=(target,type,fn)=>target.addEventListener(type,fn,{signal});
    listen(element,'pointerdown',e=>{
      if(e.button!==0||this.pointers.has(e.pointerId)||!this.hits(e).length)return;
      e.preventDefault();this.pointers.set(e.pointerId,new Set());
      try{element.setPointerCapture(e.pointerId);}catch{this.end(e.pointerId);return;}
      this.move(e);
    });
    listen(element,'pointermove',e=>{if(this.pointers.has(e.pointerId)){e.preventDefault();this.move(e);}});
    for(const event of ['pointerup','pointercancel','lostpointercapture'])listen(element,event,e=>this.end(e.pointerId));
    listen(element,'contextmenu',e=>e.preventDefault());
  }
  // Distances are measured in button radii from each button's centre.
  hits(e){
    const found=[];let nearest=null,best=Infinity;
    for(const button of this.buttons){
      if(button.disabled)continue;
      const r=button.getBoundingClientRect(),radius=Math.max(r.width,r.height)/2;if(!(radius>0))continue;
      const d=Math.hypot(e.clientX-(r.left+r.width/2),e.clientY-(r.top+r.height/2))/radius;
      if(d<=SHARED_REACH)found.push(button);if(d<best){best=d;nearest=button;}
    }
    if(!found.length&&best<=NEAREST_REACH)found.push(nearest);
    return found.map(this.value);
  }
  move(e){
    const held=this.pointers.get(e.pointerId);if(!held)return;
    const next=new Set(this.hits(e));
    for(const b of held)if(!next.has(b)){held.delete(b);this.release(`t:${e.pointerId}:${b}`);}
    for(const b of next)if(!held.has(b)&&this.press(`t:${e.pointerId}:${b}`,b))held.add(b);
  }
  end(id){
    const held=this.pointers.get(id);if(!held)return;
    this.pointers.delete(id);
    for(const b of held)this.release(`t:${id}:${b}`);
    try{if(this.element.hasPointerCapture(id))this.element.releasePointerCapture(id);}catch{}
  }
  clear(){for(const id of Array.from(this.pointers.keys()))this.end(id);}
}
