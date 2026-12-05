import assert from 'node:assert/strict';
import {providerProgressText} from '../resources/js/lib/catalog-provider-progress.ts';
import {captureExecutionTiming,acceptExecutionTiming,readExecutionClock} from '../resources/js/lib/catalog-execution-clock.ts';
import {build} from 'esbuild';
// Bundle the existing TS client (constructor parameter properties require transpilation).
const compiled=await build({entryPoints:['resources/js/lib/catalog-execution.ts'],bundle:true,write:false,format:'esm',platform:'node'});
const {CatalogExecutionClient}=await import('data:text/javascript;base64,'+Buffer.from(compiled.outputFiles[0].text).toString('base64'));
assert.equal(providerProgressText(null),null);
assert.equal(providerProgressText({provider:'reg',phase:'unknown'}),null);
for(const phase of ['connecting','waiting_response','receiving','completed','failed'])assert.ok(providerProgressText({provider:'reg',phase}));
assert.match(providerProgressText({provider:'reg',phase:'waiting_response'}).detail,/Соединение подтверждено/);
assert.match(providerProgressText({provider:'reg',phase:'completed'}).detail,/не означает, что черновик готов/);
assert.equal(providerProgressText({provider:'deepseek',phase:'connecting',purpose:'assessment'}).title,'Оцениваем описание…');
assert.match(providerProgressText({provider:'deepseek',phase:'waiting_response'}).title,/DeepSeek/);
for(const error_category of ['dns_error','connect_error','tls_error','connect_timeout','response_timeout','transport_error','access_denied','rate_limit','provider_http_error','completion_limit']){
    const message=providerProgressText({provider:'reg',phase:'failed',error_category});
    assert.notEqual(message.detail,'REG.ru не завершил запрос.');
}
// Reload: polling returns persisted phases, never registers or starts a paid request.
const base={id:'run',conversation_id:'chat',status:'running',terminal:false,started_at:'2026-11-16T10:00:00Z',server_now:'2026-11-16T10:00:45Z'};
const phases=['waiting_response','receiving','completed'];
let timing,requests=0;const visible=[];
const client=new CatalogExecutionClient('run','chat',async method=>{
    assert.equal(method,'get');
    const phase=phases[requests++];assert.ok(phase);
    const execution={...base,status:phase==='completed'?'completed':'running',terminal:phase==='completed',provider_progress:{provider:'reg',phase,purpose:'generation'}};
    timing=acceptExecutionTiming(timing,captureExecutionTiming(execution,null,requests*1000));
    visible.push(providerProgressText(timing.execution.provider_progress).title);
    return {execution};
},()=>{},async()=>{});
const result=await client.resume();
assert.equal(result.status,'completed');assert.equal(requests,3);
assert.deepEqual(visible,['REG.ru: ожидаем ответ…','Получаем ответ REG.ru…','Ответ REG.ru получен']);
assert.equal(readExecutionClock(timing,'chat','run',3000).phase,'terminal');
assert.equal(readExecutionClock(timing,'another-chat','run',3000).seconds,null);
assert.equal(acceptExecutionTiming(timing,captureExecutionTiming(base,null,4000)),timing);
console.log('Provider phases, error categories, reload polling and terminal protection passed');
