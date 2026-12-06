// Pinned adapter source is verified before evaluation, including its transitive worker/core bytes.
const pin={"path":"/games/arcade/dos-adapter.mjs","bytes":8786,"sha256":"a1d59cddcf93e0958ae9e4bd2b724f9399ad213a056c2c8e23499210b6f9d121"};
const response=await fetch(pin.path,{cache:'no-store',redirect:'error'});if(!response.ok)throw Error('DOS adapter unavailable');
const bytes=await response.arrayBuffer(),sha=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),v=>v.toString(16).padStart(2,'0')).join('');
if(bytes.byteLength!==pin.bytes||sha!==pin.sha256)throw Error('DOS adapter integrity mismatch');
const url=URL.createObjectURL(new Blob([bytes],{type:'text/javascript'}));let source;try{source=await import(url);}finally{URL.revokeObjectURL(url);}
const config={"data":{"path":"/games/shadowgate/drive.json","bytes":833714,"sha256":"58fbf4b4acafb672456659da52e06bc3015def4884a3d8c7df82a2601de8b229"},"js":{"path":"/games/engines/dos/posse-dosbox.js","bytes":80558,"sha256":"8673dc4bb5be8a14672f59c6fa06b9cab414a459166a3e6e2640b0dc4ee7dda9"},"wasm":{"path":"/games/engines/dos/posse-dosbox.wasm","bytes":2122849,"sha256":"78a72028377b1a239639e4738afcbec930833d530cc850e34d45abdd80bd4bbc"},"worker":{"path":"/games/arcade/dos-worker.js","bytes":1055,"sha256":"10fb7de73fdae65a73225594e8363346774951696f41a1d012503ce9d2f96bd7"},"controls":{"space":{"key":"space","codes":["Space"],"label":"Continue","hint":"Space dismisses the title"}},"pointer":true,"help":"Press Space at the title. Click or tap Click to Continue to read the introduction, then choose a command and an object."};
export const version=1;
export function createAdapter(ctx){return source.createDOSAdapter(ctx,config);}
