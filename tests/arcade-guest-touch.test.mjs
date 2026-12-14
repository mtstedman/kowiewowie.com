import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const read=path=>readFileSync(new URL('../'+path,import.meta.url),'utf8');

test('play-link guests get touch controls once unless they chose a mode',()=>{
 const ui=read('htdocs/games/arcade/ui.mjs');
 const forced="$('touch-mode').value='on';$('player').dataset.touch='on';";
 assert.match(ui,/if\(session\.role==='guest'&&!guestTouch\)\{guestTouch=true;if\(!touchChanged\)\{\$\('touch-mode'\)\.value='on';\$\('player'\)\.dataset\.touch='on';\}\}else if\(session\.role!=='guest'\)guestTouch=false;/);
 assert.equal(ui.split(forced).length-1,1,'touch mode is forced on only inside the guest branch');
 assert.match(ui,/\$\('touch-mode'\)\.addEventListener\('change',\(\)=>\{touchChanged=true;host\.release\('touch-mode'\);\$\('player'\)\.dataset\.touch=\$\('touch-mode'\)\.value;\}\);/);
});

test('touch controls still default to automatic',()=>{
 const html=read('htdocs/games/arcade/index.html');
 assert.match(html,/<select id="touch-mode"><option value="auto">Automatic<\/option><option value="on">On<\/option><option value="off">Off<\/option><\/select>/);
});
