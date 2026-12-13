const fs=require('fs'),vm=require('vm'),assert=require('assert/strict');
const view=fs.readFileSync('resources/views/ppb/public/rotation.blade.php','utf8');
const script=view.match(/<script>([\s\S]*?)<\/script>/)[1];
const names=[{textContent:'123456',style:{}},{textContent:'1234567',style:{}}],events={};
const context={document:{querySelectorAll(s){assert.equal(s,'.analyst-name');return names;},addEventListener(k,f){events[k]=f;}},window:{innerWidth:1366,addEventListener(k,f){events[k]=f;}}};
vm.runInNewContext(script,context);events.DOMContentLoaded();assert.equal(names[0].style.fontSize,'14px');assert.equal(names[1].style.fontSize,'11px');
context.window.innerWidth=640;events.resize();assert.equal(names[0].style.fontSize,'12px');assert.equal(names[1].style.fontSize,'11px');assert.equal(typeof events.load,'function');
console.log('Legacy rotation name resize at 6/7 chars and 640px PASS');
