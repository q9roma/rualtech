import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {build} from 'esbuild';
// Execute the real page's hooks and event handlers with deterministic HTTP promises.
// Presentation components are inert elements; this checks lifecycle, not browser layout.
const source=await readFile('resources/js/pages/Admin/CatalogChat.tsx','utf8');
const imports=new Map();
for(const match of source.matchAll(/import\s+([\s\S]*?)\s+from\s+['"]([^'"]+)['"];?/g)){
 const [,clause,path]=match;if(clause.startsWith('type '))continue;
 const names=(clause.match(/\{([\s\S]*?)\}/)?.[1]??'').split(',').map(x=>x.trim()).filter(x=>x&&!x.startsWith('type ')).map(x=>x.split(' as ')[0]);
 imports.set(path,{names,default:!clause.trim().startsWith('{')});
}
const actual=new Set(['@/lib/catalog-provider-progress','@/lib/catalog-execution-clock','@/hooks/use-catalog-execution-clock','@/lib/catalog-chat-session','@/lib/catalog-pending','@/lib/catalog-history','@/lib/catalog-execution','@/lib/catalog-conversation-delete','@/lib/catalog-card-presentation']);
const built=await build({stdin:{contents:source,loader:'tsx',resolveDir:process.cwd(),sourcefile:'CatalogChat.tsx'},bundle:true,write:false,platform:'node',format:'cjs',jsxFactory:'globalThis.element',jsxFragment:'"Fragment"',plugins:[{name:'page-harness',setup(b){
 b.onResolve({filter:/.*/},args=>actual.has(args.path)?{path:process.cwd()+'/resources/js/'+args.path.slice(2)+'.ts'}:args.path.startsWith('.')&&args.importer.endsWith('.ts')?null:{path:args.path,namespace:'stub'});
 b.onLoad({filter:/.*/,namespace:'stub'},args=>{
  const spec=imports.get(args.path)??{names:[],default:true};
  return {contents:(spec.default?'export default '+(args.path==='axios'?'globalThis.http':'"'+args.path+'"')+';':'')+spec.names.map(name=>`export const ${name} = ${args.path==='react'?'globalThis.hooks.'+name:JSON.stringify(name)};`).join('\n'),loader:'js'};
 });
}}]});
globalThis.element=(type,props,...children)=>({type,props:{...props,children:children.flat(Infinity)}});
let slots=[],cursor=0,dirty=false,pendingEffects=[],tree;
const same=(a,b)=>a&&b&&a.length===b.length&&a.every((v,i)=>Object.is(v,b[i]));
globalThis.hooks={
 useState(initial){const i=cursor++;if(!(i in slots))slots[i]=typeof initial==='function'?initial():initial;return [slots[i],v=>{const next=typeof v==='function'?v(slots[i]):v;if(!Object.is(next,slots[i])){slots[i]=next;dirty=true;}}];},
 useRef(initial){const i=cursor++;return slots[i]??=( {current:initial});},
 useCallback(fn,deps){const i=cursor++;if(!same(slots[i]?.deps,deps))slots[i]={deps,value:fn};return slots[i].value;},
 useEffect(fn,deps){const i=cursor++;if(!same(slots[i]?.deps,deps)){const previous=slots[i];slots[i]={deps,cleanup:previous?.cleanup};pendingEffects.push(()=>{previous?.cleanup?.();slots[i].cleanup=fn();});}},
 useLayoutEffect(){cursor++;},lazy(){return 'Lazy';},Suspense:'Suspense'
};
const storage=new Map();const storageApi={getItem:k=>storage.get(k)??null,setItem:(k,v)=>storage.set(k,v),removeItem:k=>storage.delete(k)};
globalThis.sessionStorage=storageApi;globalThis.localStorage=storageApi;
globalThis.document={hidden:false,addEventListener(){},removeEventListener(){}};
globalThis.window={addEventListener(){},removeEventListener(){},location:{href:'http://localhost/admin/assistant',origin:'http://localhost'},history:{state:{},replaceState(_a,_b,url){window.location.href=String(url);}},setInterval(){return 1;},clearInterval(){},innerWidth:1200};
globalThis.ResizeObserver=class {observe(){} disconnect(){}};globalThis.requestAnimationFrame=fn=>fn();
let conversations=[{id:'a',title:'A',updated_at:'2026-11-15'},{id:'b',title:'B',updated_at:'2026-11-15'}];
const fixtureProduct={id:42,name:'A attachment',url:'/admin/products/42',brand:null,sku:null,price:null,currency:null,availability:null,stock_free:null,stock_transit:null,has_description:false};
const histories={a:[{user:'A prior',answer:'Old A',cards:[{kind:'product',product:fixtureProduct}]}],b:[{user:'B history',answer:'B answer',cards:[]}]};
const payload=id=>({conversation_api_usage:{conversation_id:id,rows:[],requests:0,failed_requests:0,unpriced_requests:0,known_cost_rub:id==='a'?1:2,estimated_cost_rub:id==='a'?1:2,currency:'RUB'},conversationId:id,conversations:[...conversations],turns:[...histories[id]],imports:[],import_session:{occupied:false}});
let interceptRead=null;
let states=new Map(),waiters=new Map(),calls=[],sessionActive='a',holdHistory=false,releaseHistory,specResolve,moreResolve;
const state=(id,conversation,status)=>({execution:{id,conversation_id:conversation,status,terminal:['completed','failed','cancelled','expired'].includes(status)}});
globalThis.http={async post(url){calls.push({method:'post',url});if(url.endsWith('/specifications'))return new Promise(resolve=>{specResolve=resolve;});throw new Error('Unexpected POST');},async delete(url){const removed=url.split('/').at(-1);conversations=conversations.filter(c=>c.id!==removed);return {data:payload(conversations[0].id)};},isAxiosError:e=>!!e.response,isCancel:()=>false,
 async request({method,url,data}){
  calls.push({method,url,data});const [,conversation,id,action]=url.match(/conversations\/([^/]+)\/executions(?:\/([^/]+))?(?:\/(.*))?$/);
  if(method==='post'&&!id){states.set(data.execution_id,state(data.execution_id,conversation,'reserved'));return {data:states.get(data.execution_id)};}
  if(action==='run'){states.set(id,state(id,conversation,'running'));return {data:states.get(id)};}
  if(action==='cancel'){finish(id,'cancelled');return {data:states.get(id)};}
  if(states.get(id)?.execution.terminal)return {data:states.get(id)};
  return new Promise(resolve=>waiters.set(id,resolve));
 },
 async get(url,config){if(interceptRead){const handler=interceptRead;interceptRead=null;return handler(url,config);}if(url.startsWith('/admin/assistant/products/more?'))return new Promise(resolve=>{moreResolve=resolve;});if(url==='/admin/assistant'&&config.params.read_only&&holdHistory){holdHistory=false;return new Promise(resolve=>{releaseHistory=()=>resolve({data:payload(config.params.conversation_id)});});}calls.push({method:'get',url,params:config?.params});if(url==='/admin/assistant'&&!config.params.read_only)sessionActive=config.params.conversation_id;return {data:url==='/admin/assistant/conversations'?{conversations:[...conversations]}:payload(config.params.conversation_id)};}
};
const requestFixture=globalThis.http.request;
globalThis.http.request=async(...args)=>({headers:{},...await requestFixture(...args)});
const module={exports:{}};new Function('module','exports',built.outputFiles[0].text)(module,module.exports);const Page=module.exports.default;
let props={...payload('a'),available:true,webSearchAvailable:false};
function render(){cursor=0;dirty=false;tree=Page(props);const effects=pendingEffects;pendingEffects=[];for(const effect of effects)effect();}
async function flush(){for(let i=0;i<25;i++){await Promise.resolve();if(dirty)render();}}
function all(node=tree){return !node||typeof node!=='object'?[]:[node,...(node.props?.children??[]).flatMap(child=>child==null?[]:all(child))];}
const find=predicate=>{const value=all().find(predicate);assert.ok(value,'Element not found');return value;};
const chat=id=>find(n=>n.props.className==='catalog-conversation'&&n.props.title===id.toUpperCase());
const input=()=>find(n=>n.props.id==='catalog-chat-message');
const text=node=>typeof node==='string'?node:(node?.props?.text??'')+(node?.props?.children??[]).map(text).join('');
async function navigate(id){assert.equal(chat(id).props.disabled,false);await chat(id).props.onClick();await flush();assert.equal(chat(id).props['aria-current'],'page');}
async function send(message){input().props.onChange({target:{value:message}});await flush();find(n=>n.type==='form').props.onSubmit({preventDefault(){}});await flush();return [...states.keys()].at(-1);}
function finish(id,status='completed'){
 const previous=states.get(id).execution;const next=state(id,previous.conversation_id,status);states.set(id,next);
 if(status==='completed'){histories[previous.conversation_id].push({user:'request '+previous.conversation_id,answer:'answer '+previous.conversation_id,cards:[],execution_id:id});conversations=conversations.map(c=>c.id===previous.conversation_id?{...c,message_version:id,result_event:'description'}:c);}
 waiters.get(id)?.({data:next});waiters.delete(id);
}
function unmount(){for(const slot of slots)slot?.cleanup?.();slots=[];pendingEffects=[];dirty=false;}
render();await flush();
find(n=>n.type?.name==='ToolCard').props.onSelect(fixtureProduct);await flush();
find(n=>n.type==='CatalogFileImport').props.onActiveImportChange('file-a');await flush();
const a=await send('request a');assert.equal(calls.find(c=>c.url.endsWith('/run')).data.active_import_id,'file-a');assert.deepEqual(calls.find(c=>c.url.endsWith('/run')).data.selected_product_ids,[42]);assert.ok(all(chat('a')).some(n=>n.type==='LoaderCircle'));
await navigate('b');assert.equal(input().props.value,'');assert.ok(text(tree).includes('B history'));assert.ok(!text(tree).includes('request a'));
input().props.onChange({target:{value:'B draft'}});await flush();await navigate('a');assert.ok(text(tree).includes('request a'));assert.equal(input().props.disabled,true);
await navigate('b');assert.equal(input().props.value,'B draft');finish(a);await flush();assert.equal(new URL(window.location.href).searchParams.get('conversation_id'),'b','Background completion must not select another conversation');assert.equal(chat('b').props['aria-current'],'page');assert.ok(!text(tree).includes('answer a'));assert.equal(input().props.value,'B draft');assert.ok(!all(chat('a')).some(n=>n.type==='LoaderCircle'));
assert.ok(all().some(n=>n.props.className==='catalog-conversation-result'&&text(n)==='Подготовлено описание'),'Unread completed result has full badge');
await navigate('a');assert.ok(!all().some(n=>n.props.className==='catalog-conversation-result'),'Viewed result badge disappears');assert.ok(text(tree).includes('answer a'));assert.equal(calls.filter(c=>c.url.endsWith('/run')).length,1);
// Reload on B while A runs. Reattachment must only GET the existing execution.
const a2=await send('second a');await navigate('b');unmount();props={...payload('b'),available:true,webSearchAvailable:false};render();await flush();assert.ok(all(chat('a')).some(n=>n.type==='LoaderCircle'));assert.equal(chat('b').props['aria-current'],'page');assert.equal(calls.filter(c=>c.url.endsWith('/run')).length,2);
await navigate('a');find(n=>n.props['aria-label']==='Остановить').props.onClick();await flush();assert.ok(text(tree).includes('Выполнение остановлено'));assert.ok(calls.some(c=>c.url.endsWith('/'+a2+'/cancel')));assert.equal(calls.filter(c=>c.url.endsWith('/run')).length,2);
await navigate('b');const b=await send('request b');assert.equal(calls.find(c=>c.url.endsWith('/'+b+'/run')).data.active_import_id,null,'A import must not leak into B');assert.deepEqual(calls.find(c=>c.url.endsWith('/'+b+'/run')).data.selected_product_ids,[]);await navigate('a');finish(b,'failed');await flush();assert.equal(chat('a').props['aria-current'],'page');await navigate('b');assert.ok(text(tree).includes('Сервер не смог завершить'));
// Two conversations can be monitored independently; stop belongs to the visible one.
await navigate('a');const concurrentA=await send('concurrent a');await navigate('b');const concurrentB=await send('concurrent b');
assert.ok(all(chat('a')).some(n=>n.type==='LoaderCircle'));assert.ok(all(chat('b')).some(n=>n.type==='LoaderCircle'));
find(n=>n.props['aria-label']==='Остановить').props.onClick();await flush();assert.ok(calls.some(c=>c.url.endsWith('/'+concurrentB+'/cancel')));assert.ok(!calls.some(c=>c.url.endsWith('/'+concurrentA+'/cancel')));
finish(concurrentA);await flush();assert.equal(chat('b').props['aria-current'],'page');
// A response already in flight must not replace B after navigation.
await navigate('a');const late=await send('late a');holdHistory=true;finish(late);await flush();await navigate('b');releaseHistory();await flush();assert.equal(chat('b').props['aria-current'],'page');assert.ok(!text(tree).includes('answer a'));assert.ok(text(tree).includes('B history'));assert.equal(find(n=>n.type==='CatalogConversationApiUsage').props.usage.conversation_id,'b');
// The formerly global `more` operation (specifications and pagination) must not lock navigation.
await navigate('a');find(n=>n.type?.name==='ToolCard').props.onSpecifications({product:fixtureProduct,url:'/admin/products/42?conversation_id=a&description_draft=draft'});await flush();
assert.ok(all(chat('a')).some(n=>n.type==='LoaderCircle'));assert.equal(find(n=>n.type?.name==='ToolCard').props.specificationsBusy,true);const beforeDuplicate=calls.filter(c=>c.method==='post').length;find(n=>n.type?.name==='ToolCard').props.onSpecifications({product:fixtureProduct,url:'/admin/products/42?conversation_id=a&description_draft=draft'});await flush();assert.equal(calls.filter(c=>c.method==='post').length,beforeDuplicate);await navigate('b');assert.equal(input().props.disabled,false);assert.equal(find(n=>n.type==='CatalogConversationApiUsage').props.usage.conversation_id,'b');
specResolve({data:{conversation_id:'a',card:{kind:'specification_proposal'}}});await flush();assert.equal(chat('b').props['aria-current'],'page');assert.ok(!all(chat('a')).some(n=>n.type==='LoaderCircle'));
await navigate('a');find(n=>n.type?.name==='ToolCard').props.onMore('/admin/assistant/products/more?conversation_id=a');await flush();await navigate('b');moreResolve({data:payload('a')});await flush();assert.equal(chat('b').props['aria-current'],'page');
// Reload discovers the server's specification activity without repeating its POST.
const postCount=calls.filter(c=>c.method==='post').length;unmount();conversations=conversations.map(c=>c.id==='a'?{...c,activity:{kind:'specifications',status:'running'}}:c);
holdHistory=true;props={...payload('b'),available:true,webSearchAvailable:false};render();await flush();assert.ok(all(chat('a')).some(n=>n.type==='LoaderCircle'));assert.equal(chat('b').props['aria-current'],'page');
conversations=conversations.map(c=>c.id==='a'?{...c,activity:{kind:'specifications',status:'completed'}}:c);releaseHistory();await flush();assert.equal(calls.filter(c=>c.method==='post').length,postCount);assert.ok(!all(chat('a')).some(n=>n.type==='LoaderCircle'));
// Cached navigation is immediate; a failed revalidation retains that chat and its own composer.
await navigate('a');input().props.onChange({target:{value:'Unsent A'}});await flush();
interceptRead=async()=>{throw {response:{status:500}};};await chat('b').props.onClick();await flush();
assert.equal(chat('b').props['aria-current'],'page');assert.ok(text(tree).includes('B history'));assert.notEqual(input().props.value,'Unsent A');
assert.ok(all().some(n=>text(n)==='Проверить ответ'));
// A→B→A may settle in reverse order; the last click owns the selection.
await navigate('a');
let releaseB;interceptRead=()=>new Promise(resolve=>{releaseB=()=>resolve({data:payload('b')});});
const openB=chat('b').props.onClick();await flush();assert.equal(chat('b').props['aria-current'],'page');assert.ok(text(tree).includes('B history'));assert.equal(chat('a').props.disabled,false);
input().props.onChange({target:{value:'Typed during background refresh'}});await flush();
await chat('a').props.onClick();await flush();releaseB();await openB;await flush();
assert.equal(chat('a').props['aria-current'],'page');assert.equal(input().props.value,'Unsent A');
// Invalid cross-conversation payload must never change the active ref or leak messages.
interceptRead=async()=>({data:payload('a')});await chat('b').props.onClick();await flush();
assert.equal(chat('b').props['aria-current'],'page');assert.ok(text(tree).includes('B history'));assert.ok(!text(tree).includes('A prior'));assert.equal(input().props.value,'Typed during background refresh');assert.ok(text(tree).includes('Не удалось открыть диалог'));
// Composer survives a full remount, including the selected product.
await navigate('a');
find(n=>n.type?.name==='ToolCard').props.onSelect(fixtureProduct);await flush();input().props.onChange({target:{value:'Unsent A'}});await flush();unmount();
props={...payload('a'),available:true,webSearchAvailable:false};render();await flush();
assert.equal(input().props.value,'Unsent A');assert.ok(text(tree).includes('A attachment'));
// A new tab with no pending storage discovers server work without a single enqueue.
await navigate('b');unmount();for(const key of [...storage.keys()])if(key.startsWith('catalog-pending:'))storage.delete(key);
states.set('remote-run',state('remote-run','a','running'));conversations=conversations.map(c=>c.id==='a'?{...c,execution:{...states.get('remote-run').execution,message:'Remote request'}}:c);
const beforeDiscovery=calls.filter(c=>c.method==='post').length;props={...payload('b'),available:true,webSearchAvailable:false};render();await flush();
assert.ok(all(chat('a')).some(n=>n.type==='LoaderCircle'));assert.equal(calls.filter(c=>c.method==='post').length,beforeDiscovery);
finish('remote-run');conversations=conversations.map(c=>c.id==='a'?{...c,execution:{...states.get('remote-run').execution,message:'Remote request'}}:c);await flush();
assert.equal(chat('b').props['aria-current'],'page');assert.equal(calls.filter(c=>c.method==='post').length,beforeDiscovery);
await navigate('a');assert.ok(!text(tree).includes('Ответ ещё не подтверждён в истории'));
// Deleting idle B can select running A; its stop control and busy state must recover.
await navigate('a');const afterDelete=await send('a while deleting b');await navigate('b');
const row=find(n=>n.props.className==='catalog-conversation-row'&&n.props['data-active']===true);all(row).find(n=>n.type==='DropdownMenuItem').props.onSelect();await flush();await find(n=>n.props.variant==='destructive'&&n.props.onClick).props.onClick();await flush();
assert.equal(chat('a').props['aria-current'],'page');assert.equal(input().props.disabled,true);assert.ok(find(n=>n.props['aria-label']==='Остановить'));finish(afterDelete);await flush();
unmount();console.log('Real page lifecycle: A→B→A, inactive completion, scoped drafts/pending, reload on B, GET-only resume, targeted stop and inactive failure passed.');

