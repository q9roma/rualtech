import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {build} from 'esbuild';
// Execute the real page's hooks and event handlers with deterministic HTTP promises.
// Presentation components are inert elements; this checks lifecycle, not browser layout.
const source=await readFile('resources/js/components/admin/import-product-photo-search.tsx','utf8');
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
const requests=[];
globalThis.http={isAxiosError:()=>false,async post(url,body){requests.push({url,body});return {data:{card:{url:'/fixture/request'}}};}};
const module={exports:{}};new Function('module','exports',built.outputFiles[0].text)(module,module.exports);
function render(){cursor=0;dirty=false;tree=module.exports.ImportProductPhotoSearch({base:'/admin/assistant/conversations/demo/imports/one',product:{id:42,name:'Монитор конкретной модели',sku:'MON-42'}});const effects=pendingEffects;pendingEffects=[];effects.forEach(fn=>fn());}
async function flush(){for(let i=0;i<40;i++){await Promise.resolve();if(dirty)render();}}
function all(node=tree){return !node||typeof node!=='object'?[]:[node,...(node.props?.children??[]).flatMap(all)];}
function text(node){return node==null?'':typeof node!=='object'?String(node):(node.props?.children??[]).map(text).join('');}
function button(label){const found=all().find(n=>n.type==='Button'&&text(n)===label);assert.ok(found,label);return found;}
render();button('Найти фото в интернете').props.onClick();await flush();assert.equal(requests.length,0);assert.match(text(tree),/Монитор конкретной модели/);assert.match(text(tree),/MON-42/);assert.match(text(tree),/1 товар/);assert.equal(all().filter(n=>n.type==='Checkbox'||n.type==='Input').length,0);
const action=button('Подтвердить поиск').props.onClick;action();action();await flush();assert.equal(requests.length,2);assert.deepEqual(requests[0].body,{product_ids:[42]});assert.deepEqual(requests[1].body,{confirmed:true,product_ids:[42]});assert.equal(requests[0].url,'/admin/assistant/conversations/demo/web-photos');assert.equal(requests[1].url,'/fixture/request/start');assert.match(text(tree),/Результат обновится/);
console.log('Direct photo search: exact product context, no repeated selection, no API before confirmation, one prepare/start despite double-click.');
