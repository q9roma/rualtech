import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {build} from 'esbuild';
// Execute the real page's hooks and event handlers with deterministic HTTP promises.
// Presentation components are inert elements; this checks lifecycle, not browser layout.
const source=await readFile('resources/js/components/admin/import-photo-results.tsx','utf8');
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
globalThis.portal=child=>({type:'Portal',props:{children:[child]}});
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
const rows=Array.from({length:3000},(_,i)=>({id:i+1,productId:i+1,name:`Товар ${i+1}`,sku:`SKU-${i+1}`,status:'review',assigned:false,assignedImages:[],images:[{url:`/fixture/${i+1}.png`},{url:`/fixture/${i+1}-2.png`}]}));
const reads=[];
globalThis.http={async get(url,{params}){reads.push(params);return {data:{tasks:{data:params.category_id===1?rows.slice(params.offset,params.offset+params.limit):[],total:3000,current_page:1,last_page:1000},categories:[{id:1,name:'Мониторы',total:3000,assigned:0,review:3000,failed:0}],assigned:0,counts:{review:3000},total:3000,completed:3000,found:3000}};}};
const module={exports:{}};new Function('module','exports',built.outputFiles[0].text)(module,module.exports);
let requested=[];const props={base:'/fixture',panelTarget:{},panelActive:false,onOpenPanel(){props.panelActive=true;dirty=true;},onClosePanel(){props.panelActive=false;dirty=true;},onWebPhotos(ids){requested=ids;}};
function render(){cursor=0;dirty=false;tree=module.exports.ImportPhotoResults(props);const effects=pendingEffects;pendingEffects=[];effects.forEach(fn=>fn());}
async function flush(){for(let i=0;i<40;i++){await Promise.resolve();if(dirty)render();}}
function all(node=tree){return !node||typeof node!=='object'?[]:[node,...(node.props?.children??[]).flatMap(all)];}
function text(node){return node==null?'':typeof node!=='object'?String(node):(node.props?.children??[]).map(text).join('');}
function button(label){const found=all().find(n=>n.type==='Button'&&text(n)===label);assert.ok(found,label);return found;}
render();await flush();assert.equal(all().filter(n=>n.type==='article').length,0);all().find(n=>n.type==='button'&&text(n).includes('Мониторы')).props.onClick();await flush();assert.equal(all().filter(n=>n.type==='article').length,3);
button('Выбрать и подтвердить фото · 2').props.onClick();await flush();
assert.equal(all().find(n=>n.type==='ImportProductPhotoSearch').props.product.id,1);
assert.equal(tree.props.children.filter(n=>n?.type==='Portal').length,1,'Products mount in the panel portal');assert.ok(all().some(n=>n.type==='Card'&&text(n).includes('Мониторы')),'Category overview stays mounted');
let article=all().find(n=>n.type==='article');assert.equal(all(article).find(n=>n.type==='ReviewPhoto').props.task.id,1,'Review belongs to the selected product');
for(const count of [6,9,12]){button('Показать ещё товары').props.onClick();await flush();assert.equal(all().filter(n=>n.type==='article').length,count);assert.equal(all().filter(n=>n.type==='ReviewPhoto').length,1,'Loading more preserves review');}
button('Показать следующие товары').props.onClick();await flush();assert.equal(all().filter(n=>n.type==='article').length,3);assert.match(text(tree),/Товар 13/);assert.equal(all().filter(n=>n.type==='ReviewPhoto').length,0);
button('Закрыть категорию').props.onClick();await flush();assert.equal(all().filter(n=>n.type==='article').length,0);all().find(n=>n.type==='button'&&text(n).includes('Мониторы')).props.onClick();await flush();assert.match(text(tree),/Товар 13/);button('К началу списка').props.onClick();await flush();assert.match(text(tree),/Товар 1/);
assert.ok(!all().some(n=>n.type==='Button'&&['Назад','Далее'].includes(text(n))));
for(const slot of slots)slot?.cleanup?.();
console.log('3000 photo results: bounded 12-product overview, incremental loading, review inside selected product, preserved review while loading and return to start passed.');
