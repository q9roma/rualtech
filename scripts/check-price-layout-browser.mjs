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
 const results=[];
 for(const section of ['apply','compare'])for(const width of [2303,1440,1280,1100,1024,900,807,768,630,320]){
  await send('Emulation.setDeviceMetricsOverride',{width,height:1200,deviceScaleFactor:1,mobile:false});
  if(width===2303) await send('Page.navigate',{url:'http://127.0.0.1:5173/scripts/price-layout-fixture.html?section='+section});
  for(let i=0;i<60;i++){if(await evaluate(`!!document.querySelector('[aria-label="Состав файлов прайса"]')`))break;await new Promise(r=>setTimeout(r,250));}
  const result=await evaluate(`(()=>{const el=document.querySelector('[aria-label="Состав файлов прайса"]');if(!el)return {error:document.body.innerText};const s=getComputedStyle(el);const roles=Array.from(el.querySelectorAll('[data-admin-text]')).map(n=>{const c=getComputedStyle(n);return {role:n.dataset.adminText,size:c.fontSize,line:c.lineHeight,weight:c.fontWeight,color:c.color}});return {section:'${section}',width:${width},border:s.borderTopWidth,padding:s.paddingLeft,roles,overflow:el.scrollWidth>el.clientWidth,bodyOverflow:document.documentElement.scrollWidth>innerWidth,links:Array.from(el.querySelectorAll('a')).map(n=>({border:getComputedStyle(n).borderTopWidth,borderColor:getComputedStyle(n).borderTopColor,height:n.getBoundingClientRect().height,text:n.innerText,contained:Array.from(n.children).every(c=>c.getBoundingClientRect().top>=n.getBoundingClientRect().top&&c.getBoundingClientRect().bottom<=n.getBoundingClientRect().bottom)})),text:el.innerText,rect:el.getBoundingClientRect().toJSON()}})()`);
  assert.ok(!result.error,JSON.stringify(result));assert.equal(result.border,'0px');assert.equal(result.padding,'16px');assert.equal(result.overflow,false);assert.equal(result.bodyOverflow,false);assert.match(result.text,/420 строк/);assert.match(result.text,/446 строк/);
  for(const role of result.roles){assert.equal(role.size,role.role==='body'?'14px':'12px');assert.equal(role.weight,'400');assert.equal(role.line,role.role==='body'?'20px':'18px');}
  for(const link of result.links){assert.ok(link.border==='0px'||link.borderColor==='rgba(0, 0, 0, 0)',JSON.stringify(link));assert.ok(link.contained,JSON.stringify(link));}
  result.layout=await evaluate(`(()=>{const main=document.querySelector('#admin-content'),bounds=main.getBoundingClientRect();return {contentWidth:bounds.width,contentLeft:bounds.left,viewportWidth:innerWidth,metrics:Array.from(document.querySelectorAll('.price-outcome-stat')).map(n=>{const r=n.getBoundingClientRect();return {left:r.left,right:r.right,width:r.width,containerRight:n.parentElement.getBoundingClientRect().right,overflow:n.scrollWidth>n.clientWidth,inside:r.left>=bounds.left-1&&r.right<=bounds.right+1}}),fileWidth:document.querySelector('[aria-label="Состав файлов прайса"] dl').getBoundingClientRect().width}})()`);
  for(const metric of result.layout.metrics){assert.ok(metric.inside,JSON.stringify(result.layout));assert.ok(!metric.overflow,JSON.stringify(result.layout));}
  if(section==='apply'){
   const full=await evaluate(`document.querySelector('#admin-content').textContent`);
   assert.equal((full.match(/420/g)||[]).length,1);assert.match(full,/610 товаров/);assert.match(full,/506\s+строк/);assert.match(full,/151 товаров/);assert.match(full,/Ошибки и неоднозначные данные/);assert.ok(!full.includes('Нет в новом прайсе'));
  }
  result.roleAudit=await evaluate(`Array.from(document.querySelectorAll('.price-review-workspace .admin-type [data-admin-text]')).map(n=>{const s=getComputedStyle(n);return {role:n.dataset.adminText,size:s.fontSize,line:s.lineHeight,weight:s.fontWeight,color:s.color}})`);
  for(const role of result.roleAudit){assert.equal(role.size,role.role==='meta'?'12px':'14px');assert.equal(role.line,role.role==='meta'?'18px':'20px');assert.equal(role.weight,['action','heading'].includes(role.role)?'500':'400');}
  const shot=await send('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(dir,section+'-'+width+'.png'),Buffer.from(shot.data,'base64'));results.push(result);
 }
 await send('Emulation.setDeviceMetricsOverride',{width:1440,height:1200,deviceScaleFactor:1,mobile:false});
 const interaction=await evaluate(`(()=>{const a=document.querySelector('.price-file-membership a');a.focus();const s=getComputedStyle(a);return {focus:s.boxShadow,rect:a.getBoundingClientRect().toJSON()}})()`);

 await send('Input.dispatchMouseEvent',{type:'mouseMoved',x:interaction.rect.x+10,y:interaction.rect.y+10});
 await new Promise(r=>setTimeout(r,250));
 interaction.hover=await evaluate(`getComputedStyle(document.querySelector('.price-file-membership a')).backgroundColor`);
 await send('Input.dispatchKeyEvent',{type:'keyDown',key:'Tab',code:'Tab',windowsVirtualKeyCode:9});await send('Input.dispatchKeyEvent',{type:'keyUp',key:'Tab',code:'Tab',windowsVirtualKeyCode:9});
 interaction.tab=await evaluate(`document.activeElement.getAttribute('href')`);assert.match(interaction.tab,/membership=appeared/);
 await new Promise(r=>setTimeout(r,250));
 interaction.keyboardFocus=await evaluate(`(()=>{const s=getComputedStyle(document.activeElement);return {visible:document.activeElement.matches(':focus-visible'),shadow:s.boxShadow,outline:s.outlineStyle,width:s.outlineWidth}})()`);assert.equal(interaction.keyboardFocus.visible,true);assert.ok((interaction.keyboardFocus.shadow!=='none'&&!interaction.keyboardFocus.shadow.includes('/ 0)'))||interaction.keyboardFocus.outline!=='none');
 await evaluate(`document.activeElement.blur();document.documentElement.classList.add('dark')`);
 const dark=await evaluate(`(()=>{const n=document.querySelector('.price-review-workspace [data-admin-text="body"]');return {color:getComputedStyle(n).color,overflow:document.documentElement.scrollWidth>innerWidth}})()`);assert.equal(dark.overflow,false);assert.notEqual(dark.color,results[0].roles.find(r=>r.role==='body').color);
 await evaluate(`document.documentElement.classList.remove('dark')`);
 await send('Page.navigate',{url:'http://127.0.0.1:5173/scripts/price-layout-fixture.html?section=compare&operation=updated'});
 for(let i=0;i<60;i++){if(await evaluate(`!!document.querySelector('.price-outcome-stat[aria-pressed="true"]')`))break;await new Promise(r=>setTimeout(r,250));}
 const selected=await evaluate(`(()=>{const n=document.querySelector('.price-outcome-stat[aria-pressed="true"]'),s=getComputedStyle(n),number=getComputedStyle(n.querySelector('strong'));return {text:n.innerText,background:s.backgroundColor,shadow:s.boxShadow,height:n.getBoundingClientRect().height,fontSize:number.fontSize,lineHeight:number.lineHeight,padding:s.padding}})()`);
 assert.match(selected.text,/С изменениями/);assert.match(selected.text,/506/);assert.notEqual(selected.shadow,'none');assert.equal(selected.fontSize,'24px');assert.equal(selected.lineHeight,'32px');assert.ok(selected.height>=104);
 const selectedShot=await send('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(dir,'compare-selected.png'),Buffer.from(selectedShot.data,'base64'));
 fs.writeFileSync(path.join(dir,'interaction.json'),JSON.stringify({interaction,dark,selected},null,2));
 fs.writeFileSync(path.join(dir,'computed.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results.map(r=>({section:r.section,width:r.width,...r.layout})),null,2));
} finally {socket?.close();child.kill();}
