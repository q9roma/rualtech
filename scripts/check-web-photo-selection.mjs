import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {build} from 'esbuild';
// Execute the real page's hooks and event handlers with deterministic HTTP promises.
// Presentation components are inert elements; this checks lifecycle, not browser layout.
const source=await readFile('resources/js/components/admin/web-photo-request.tsx','utf8');
const imports=new Map();
for(const match of source.matchAll(/import\s+([\s\S]*?)\s+from\s+['"]([^'"]+)['"];?/g)){
 const [,clause,path]=match;if(clause.startsWith('type '))continue;
 const names=(clause.match(/\{([\s\S]*?)\}/)?.[1]??'').split(',').map(x=>x.trim()).filter(x=>x&&!x.startsWith('type ')).map(x=>x.split(' as ')[0]);
 imports.set(path,{names,default:!clause.trim().startsWith('{')});
}
const actual=new Set(['@/lib/russian-plural','@/lib/catalog-pending','@/lib/catalog-history','@/lib/catalog-execution','@/lib/catalog-conversation-delete','@/lib/catalog-card-presentation','@/lib/catalog-import-transfer']);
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

const rows=Array.from({length:61},(_,i)=>({id:i+1,name:`Product ${i+1}`,sku:`SKU-${i+1}`,brand:'Fixture',has_photos:false}));let posts=[],started=false;
globalThis.http={isAxiosError:()=>false,async get(_url,{params}){const page=params.page;return {data:started?{status:'completed',selected_ids:posts[0].product_ids,added:1,preserved:0,total:posts[0].product_ids.length}:{status:'selection',total:61,selected_ids:[],categories:[{id:1,name:'Category'}],products:{data:rows.slice((page-1)*20,page*20),current_page:page,last_page:4,total:61}}};},async post(_url,body){posts.push(body);started=true;return {data:{status:'running'}};}};
const module={exports:{}};new Function('module','exports',built.outputFiles[0].text)(module,module.exports);
function render(){cursor=0;dirty=false;tree=module.exports.WebPhotoRequest({url:'/fixture-web-test'});const effects=pendingEffects;pendingEffects=[];effects.forEach(fn=>fn());}
async function flush(){for(let i=0;i<40;i++){await Promise.resolve();if(dirty)render();}}
function all(node=tree){return !node||typeof node!=='object'?[]:[node,...(node.props?.children??[]).flatMap(all)];}
function text(node){return node==null?'':typeof node!=='object'?String(node):(node.props?.children??[]).map(text).join('');}
function button(label){const node=all().find(n=>n.type==='Button'&&text(n)===label);assert.ok(node,label);return node;}
render();await flush();assert.equal(posts.length,0);assert.equal(all().filter(n=>n.type==='Checkbox').length,20);assert.ok(all().filter(n=>n.type==='Checkbox').every(n=>!n.props.checked));assert.ok(button('Подтвердить поиск · 0').props.disabled);
all().find(n=>n.type==='Checkbox').props.onCheckedChange(true);await flush();button('Следующие товары').props.onClick();await flush();all().find(n=>n.type==='Checkbox').props.onCheckedChange(true);await flush();button('Предыдущие товары').props.onClick();await flush();assert.ok(all().find(n=>n.type==='Checkbox').props.checked);assert.equal(posts.length,0);assert.match(text(tree),/Выбрано: 2/);
for(const slot of slots)slot?.cleanup?.();slots=[];pendingEffects=[];render();await flush();assert.match(text(tree),/Выбрано: 2/);assert.equal(posts.length,0,'Reload only reads state');
button('Подтвердить поиск · 2').props.onClick();await flush();assert.deepEqual(posts,[{confirmed:true,product_ids:[1,21]}]);assert.ok(all().some(n=>n.type==='WebPhotoResults'));for(const slot of slots)slot?.cleanup?.();console.log('Manual web-photo selection: zero defaults, 20-row page, cross-page persistence, GET-only reload and explicit scoped confirmation passed.');
