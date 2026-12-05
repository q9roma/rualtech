import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {build} from 'esbuild';
// Execute the real page's hooks and event handlers with deterministic HTTP promises.
// Presentation components are inert elements; this checks lifecycle, not browser layout.
const source=await readFile('resources/js/components/admin/catalog-file-import.tsx','utf8');
const imports=new Map();
for(const match of source.matchAll(/import\s+([\s\S]*?)\s+from\s+['"]([^'"]+)['"];?/g)){
 const [,clause,path]=match;if(clause.startsWith('type '))continue;
 const names=(clause.match(/\{([\s\S]*?)\}/)?.[1]??'').split(',').map(x=>x.trim()).filter(x=>x&&!x.startsWith('type ')).map(x=>x.split(' as ')[0]);
 imports.set(path,{names,default:!clause.trim().startsWith('{')});
}
const actual=new Set(['@/lib/catalog-pending','@/lib/catalog-history','@/lib/catalog-execution','@/lib/catalog-conversation-delete','@/lib/catalog-card-presentation','@/lib/catalog-import-transfer']);
const built=await build({stdin:{contents:source,loader:'tsx',resolveDir:process.cwd(),sourcefile:'CatalogChat.tsx'},bundle:true,write:false,platform:'node',format:'cjs',jsxFactory:'globalThis.element',jsxFragment:'"Fragment"',plugins:[{name:'page-harness',setup(b){
 b.onResolve({filter:/.*/},args=>actual.has(args.path)?{path:process.cwd()+'/resources/js/'+args.path.slice(2)+'.ts'}:args.path.startsWith('.')&&args.importer.endsWith('.ts')?null:{path:args.path,namespace:'stub'});
 b.onLoad({filter:/.*/,namespace:'stub'},args=>{
  const spec=imports.get(args.path)??{names:[],default:true};
  return {contents:(spec.default?'export default '+(args.path==='axios'?'globalThis.http':'"'+args.path+'"')+';':'')+spec.names.map(name=>`export const ${name} = ${args.path==='react'?'globalThis.hooks.'+name:name==='createPortal'?'globalThis.portal':JSON.stringify(name)};`).join('\n'),loader:'js'};
 });
}}]});
globalThis.portal=child=>child;
globalThis.element=(type,props,...children)=>({type,props:{...props,children:children.flat(Infinity)}});
let slots=[],cursor=0,dirty=false,pendingEffects=[],tree;
const same=(a,b)=>a&&b&&a.length===b.length&&a.every((v,i)=>Object.is(v,b[i]));
globalThis.hooks={
 useState(initial){const i=cursor++;if(!(i in slots))slots[i]=typeof initial==='function'?initial():initial;return [slots[i],v=>{const next=typeof v==='function'?v(slots[i]):v;if(!Object.is(next,slots[i])){slots[i]=next;dirty=true;}}];},
 useRef(initial){const i=cursor++;return slots[i]??=( {current:initial});},
 useCallback(fn,deps){const i=cursor++;if(!same(slots[i]?.deps,deps))slots[i]={deps,value:fn};return slots[i].value;},
 useEffect(fn,deps){const i=cursor++;if(!same(slots[i]?.deps,deps)){const previous=slots[i];slots[i]={deps,cleanup:previous?.cleanup};pendingEffects.push(()=>{previous?.cleanup?.();slots[i].cleanup=fn();});}},
 useSyncExternalStore(subscribe,get){const i=cursor++;slots[i]??={cleanup:subscribe(()=>{dirty=true;})};return get();},
 useLayoutEffect(){cursor++;},lazy(){return 'Lazy';},Suspense:'Suspense'
};
const storage=new Map();const storageApi={getItem:k=>storage.get(k)??null,setItem:(k,v)=>storage.set(k,v),removeItem:k=>storage.delete(k)};
globalThis.sessionStorage=storageApi;globalThis.localStorage=storageApi;
globalThis.document={hidden:false,addEventListener(){},removeEventListener(){}};
globalThis.window={location:{href:'http://localhost/admin/assistant',origin:'http://localhost'},history:{state:{},replaceState(_a,_b,url){window.location.href=String(url);}},setInterval(){return 1;},clearInterval(){},innerWidth:1200};
globalThis.ResizeObserver=class {observe(){} disconnect(){}};globalThis.requestAnimationFrame=fn=>fn();

let requests=[],reserveResolve,uploadResolve,uploadReject;
globalThis.http={isAxiosError:error=>!!error.response,isCancel:error=>error?.name==='CanceledError',
 async get(){return {data:{imports:[],import_session:emptySession}};},
 post(url,data,config){requests.push({url,data,config});if(url.endsWith('/reserve'))return new Promise(resolve=>{reserveResolve=resolve;});return new Promise((resolve,reject)=>{uploadResolve=resolve;uploadReject=reject;});}
};
const emptySession={occupied:false,import_id:null,can_retry_upload:false,can_upload_new:true};
const module={exports:{}};new Function('module','exports',built.outputFiles[0].text)(module,module.exports);const Page=module.exports.CatalogFileImport;
const initial={contextTarget:{},triggerTarget:{},contextInComposer:true,panelTarget:null,attachmentTarget:null,initialImports:[],initialSession:emptySession,revision:0,chatBusy:false,fileInputRef:{current:null},onHasImports(){},onLoadState(){},onInteract(){},onOpenPanel(){},onRegistryChange(){}};
let props={...initial,conversationId:'a'};
function render(){cursor=0;dirty=false;tree=Page(props);const effects=pendingEffects;pendingEffects=[];for(const effect of effects)effect();}
async function flush(){for(let i=0;i<30;i++){await Promise.resolve();if(dirty)render();}}
function all(node=tree){return !node||typeof node!=='object'?[]:[node,...(node.props?.children??[]).flatMap(child=>child==null?[]:all(child))];}
function find(predicate){const result=all().find(predicate);assert.ok(result,'Element not found');return result;}
function unmount(){for(const slot of slots)slot?.cleanup?.();slots=[];pendingEffects=[];dirty=false;}
const file=new File(['fixture'],'supplier.xlsx',{lastModified:1234});
const reserved=id=>({id,name:file.name,status:'uploading',price_date:null,categories:[],brands:[],selected:[],selected_brands:[],total:0,taxonomy:[],import_session:{...emptySession,occupied:true,import_id:id,can_retry_upload:true,can_upload_new:false}});
render();await flush();find(n=>n.props['aria-label']==='Выбрать Excel-прайс').props.onChange({target:{files:[file]}});await flush();const id=requests[0].data.import_id;
// Navigate away while reserve is unresolved. A's transfer must continue; B stays empty.
unmount();props={...initial,conversationId:'b'};render();await flush();reserveResolve({data:reserved(id)});await flush();assert.equal(requests.length,2);assert.ok(requests[1].data instanceof FormData);assert.equal(requests[1].data.get('import_id'),id);assert.equal(requests[1].data.get('async'),'1');assert.equal(requests[1].config.signal.aborted,false);
assert.ok(!all().some(n=>n.props['aria-label']==='Текущий прайс'));
// Returning to A sees the original in-flight job and cannot start another upload.
unmount();props={...initial,conversationId:'a',initialImports:[reserved(id)],initialSession:reserved(id).import_session};render();await flush();assert.equal(find(n=>n.props['aria-label']==='Повторно загрузить исходный прайс').props.disabled,true);
uploadResolve({data:{...reserved(id),status:'preparing'}});await flush();assert.equal(requests.length,2);
// A full reload without an in-memory File offers one icon to choose the same source.
unmount();props={...initial,conversationId:'a',initialImports:[reserved(id)],initialSession:reserved(id).import_session};render();await flush();assert.ok(find(n=>n.props['aria-label']==='Выбрать тот же файл и продолжить загрузку'));assert.ok(!all().some(n=>n.type==='LoaderCircle'));
find(n=>n.props['aria-label']==='Повторно загрузить исходный прайс').props.onChange({target:{files:[file]}});await flush();assert.equal(requests.length,3);assert.equal(requests[2].data.get('import_id'),id,'Recovery must reuse the reservation');
uploadReject({response:{status:500,data:{message:'fixture failure'}}});await flush();assert.ok(find(n=>n.props['aria-label']==='Повторить загрузку исходного прайса'));
unmount();props={...initial,panelTarget:{},conversationId:'a',initialImports:[{...reserved(id),status:'completed',preview:{summary:{},details:[]}}]};render();await flush();find(n=>n.props['aria-label']==='Открыть результат импорта').props.onClick();await flush();assert.ok(all().some(n=>typeof n.type==='function'&&n.type.name==='ImportChanges'));assert.ok(!all().some(n=>typeof n.type==='function'&&n.type.name==='ImportBrands'));
unmount();console.log('Actual import component: reserve → navigate → upload, return without duplicate, reload recovery icon, same-ID retry and failure passed.');
