import {spawn} from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import assert from 'node:assert/strict';
const dir=path.resolve('storage/framework/price-layout-browser-check');fs.mkdirSync(dir,{recursive:true});
const profile=fs.mkdtempSync(path.join(dir,'profile-'));
const portFile=path.join(profile,'DevToolsActivePort');if(fs.existsSync(portFile))fs.unlinkSync(portFile);
const child=spawn('C:/Program Files/Google/Chrome/Application/chrome.exe',['--headless=new','--disable-gpu','--no-first-run','--no-default-browser-check','--disable-background-networking','--disable-component-update','--disable-sync','--remote-debugging-port=0','--remote-debugging-address=127.0.0.1','--user-data-dir='+profile,'about:blank'],{windowsHide:true,stdio:['ignore','ignore','pipe']});
let browserError='';child.stderr.on('data',chunk=>{browserError+=chunk.toString()});
let socket;
try {
 let tabs;for(let i=0;i<40;i++){try{const port=fs.readFileSync(portFile,'utf8').split('\n')[0];tabs=await(await fetch('http://127.0.0.1:'+port+'/json/list')).json();break;}catch{await new Promise(r=>setTimeout(r,250));}}
 assert.ok(tabs?.length,'Headless browser did not start: '+browserError);
 socket=new WebSocket(tabs.find(t=>t.type==='page').webSocketDebuggerUrl);await new Promise((resolve,reject)=>{socket.onopen=resolve;socket.onerror=reject;});const keepAlive=setInterval(()=>{},1000);socket.onclose=()=>clearInterval(keepAlive);let id=0;const pending=new Map();socket.onmessage=e=>{const m=JSON.parse(e.data);if(m.method==='Page.javascriptDialogOpening')send('Page.handleJavaScriptDialog',{accept:true});if(m.id){const p=pending.get(m.id);pending.delete(m.id);m.error?p.reject(m.error):p.resolve(m.result);}};
 const send=(method,params={})=>new Promise((resolve,reject)=>{const n=++id;const timer=setTimeout(()=>reject(new Error('CDP timeout: '+method+' '+browserError)),15000);pending.set(n,{resolve:value=>{clearTimeout(timer);resolve(value)},reject:error=>{clearTimeout(timer);reject(error)}});socket.send(JSON.stringify({id:n,method,params}));});
 const evaluate=async(expression)=>(await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true})).result.value;
 await send('Page.enable');
 const stage=process.env.PRICE_AUDIT_STAGE || 'after';const results=[];
 await send('Emulation.setDeviceMetricsOverride',{width:2303,height:1200,deviceScaleFactor:1,mobile:false});
 await send('Page.navigate',{url:'http://127.0.0.1:5173/scripts/price-layout-fixture.html?section=apply'});
 for(let i=0;i<60;i++){if(await evaluate(`!!document.querySelector('[aria-label="Требует внимания"] a')`))break;await new Promise(r=>setTimeout(r,250));}
 for(const width of [2303,1440,900,320]){
  await send('Emulation.setDeviceMetricsOverride',{width,height:1200,deviceScaleFactor:1,mobile:false});
  const result=await evaluate(`(()=>{const box=document.querySelector('.price-review-workspace'),b=box.getBoundingClientRect(),main=document.querySelector('#admin-content').getBoundingClientRect();const rows=Array.from(document.querySelectorAll('[aria-label="Требует внимания"] a')).map(a=>{const s=getComputedStyle(a),r=a.getBoundingClientRect(),icon=a.querySelector('svg').getBoundingClientRect(),t=a.querySelector('[data-admin-text]').getBoundingClientRect(),last=a.lastElementChild.getBoundingClientRect();return {padding:[s.paddingTop,s.paddingRight,s.paddingBottom,s.paddingLeft],height:r.height,iconOffset:icon.left-r.left,textOffset:t.left-r.left,counterInset:r.right-last.right,textSize:getComputedStyle(a.querySelector('[data-admin-text]')).fontSize,counterSize:getComputedStyle(a.lastElementChild).fontSize,bg:s.backgroundColor}});return {width:innerWidth,workspaceWidth:b.width,availableWidth:main.width,rows,overflow:document.documentElement.scrollWidth>innerWidth,summary:Array.from(document.querySelectorAll('.price-outcome-summary tbody td')).slice(0,2).map(n=>({padding:getComputedStyle(n).paddingLeft,right:getComputedStyle(n).paddingRight}))}})()`);
  assert.equal(result.overflow,false);
  if(stage==='after')for(const row of result.rows){assert.deepEqual(row.padding,['8px','16px','8px','16px']);assert.equal(row.iconOffset,16);assert.equal(row.counterInset,16);assert.equal(row.textSize,'14px');assert.equal(row.counterSize,'14px');assert.ok(row.height>=44);}
  result.axes=await evaluate(`Array.from(document.querySelectorAll('.price-outcome-summary tbody tr')).map(row=>{const r=row.getBoundingClientRect(),t=row.querySelector('[data-admin-text="action"]').getBoundingClientRect(),v=row.querySelector('td:last-child [data-admin-text]').getBoundingClientRect();return {textOffset:t.left-r.left,counterInset:r.right-v.right}})`);
  if(stage==='after')for(const axis of result.axes){assert.equal(axis.textOffset,40);assert.equal(axis.counterInset,16);}
  results.push(result);
  const shot=await send('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(dir,stage+'-apply-'+width+'.png'),Buffer.from(shot.data,'base64'));
 }
 await send('Emulation.setDeviceMetricsOverride',{width:1440,height:1200,deviceScaleFactor:1,mobile:false});
 await new Promise(r=>setTimeout(r,250));
 await evaluate(`document.querySelector('[aria-label="Требует внимания"] a').scrollIntoView({block:'center'})`);await new Promise(r=>setTimeout(r,250));
 const rect=await evaluate(`document.querySelector('[aria-label="Требует внимания"] a').getBoundingClientRect().toJSON()`);
 await send('Input.dispatchMouseEvent',{type:'mouseMoved',x:rect.x+20,y:rect.y+20});await new Promise(r=>setTimeout(r,250));
 const hover=await evaluate(`(()=>{const a=document.querySelector('[aria-label="Требует внимания"] a');return {matches:a.matches(':hover'),bg:getComputedStyle(a).backgroundColor}})()`);
 const hoverShot=await send('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(dir,stage+'-attention-hover.png'),Buffer.from(hoverShot.data,'base64'));
 await evaluate(`document.querySelector('[aria-label="Требует внимания"] a').focus()`);
 await send('Input.dispatchKeyEvent',{type:'keyDown',key:'Tab',code:'Tab',windowsVirtualKeyCode:9});await send('Input.dispatchKeyEvent',{type:'keyUp',key:'Tab',code:'Tab',windowsVirtualKeyCode:9});await new Promise(r=>setTimeout(r,250));
 const focus=await evaluate(`(()=>{const a=document.activeElement,s=getComputedStyle(a);return {visible:a.matches(':focus-visible'),outline:s.outlineStyle,outlineWidth:s.outlineWidth,shadow:s.boxShadow,href:a.getAttribute('href')}})()`);
 if(stage==='after'){assert.equal(hover.matches,true);assert.notEqual(hover.bg,'rgba(0, 0, 0, 0)');assert.equal(focus.visible,true);assert.ok(focus.outline!=='none'||focus.shadow!=='none');}
 fs.writeFileSync(path.join(dir,stage+'-alignment.json'),JSON.stringify({results,hover,focus},null,2));console.log(JSON.stringify({results,hover,focus},null,2));
}finally{socket?.close();child.kill();}
