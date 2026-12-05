import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {build} from 'esbuild';
// Execute the real page's hooks and event handlers with deterministic HTTP promises.
// Presentation components are inert elements; this checks lifecycle, not browser layout.
const source=await readFile('resources/js/components/admin/import-publication.tsx','utf8');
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

const rows=Array.from({length:3000},(_,i)=>({id:i+1,name:`Unit ${i+1}`,sku:`SKU-${i+1}`,brand:'Fixture',category:i<1000?'Category A':'Category B',category_id:i<1000?10:20}));
let requests=[],reads=[];
function response(q){
 let chosen=q.selection.all?rows.filter(r=>!q.selection.ids.includes(r.id)).map(r=>r.id):q.selection.ids;
 const matched=rows.filter(r=>(!q.category||String(r.category_id)===String(q.category))&&(!q.search||r.name.includes(q.search)));
 if(q.operation==='deselect_matching')chosen=chosen.filter(id=>!matched.some(r=>r.id===id));
 if(q.operation==='select_matching')chosen=[...new Set([...chosen,...matched.map(r=>r.id)])];
 const selection=q.operation?{all:true,ids:rows.filter(r=>!chosen.includes(r.id)).map(r=>r.id)}:q.selection;
 const filtered=matched.filter(r=>q.view==='selected'?chosen.includes(r.id):q.view==='unselected'?!chosen.includes(r.id):true);
 return {rows:filtered.slice((q.page-1)*40,q.page*40).map(r=>({...r,selected:chosen.includes(r.id)})),page:q.page,pages:Math.ceil(filtered.length/40),total:filtered.length,eligible:3000,unpublished:3000,blocked:0,selected:chosen.length,matched:matched.length,matched_selected:matched.filter(r=>chosen.includes(r.id)).length,selection,token:'a'.repeat(64),categories:[10,20].map(id=>({id,name:id===10?'Category A':'Category B',section:'Section',total:rows.filter(r=>r.category_id===id).length,selected:rows.filter(r=>r.category_id===id&&chosen.includes(r.id)).length}))};
}
let restored=false,operationReads=0;
globalThis.http={isCancel:()=>false,isAxiosError:()=>false,async get(url){
 if(url.includes('/operations/')){operationReads++;const action=url.endsWith('photo-operation')?'photos':'publish';return {data:{id:action+'-operation',status:'completed',action,result:{url:'/admin/catalog-photo-queue?upload=fixture',published_count:3000,unpublished:0}}};}
 return {data:{unpublished:3000,...(restored?{operation:{id:'photo-operation',status:'running',action:'photos'}}:{})}};
},async post(url,data){if(url.endsWith('/selection')){reads.push(data);return {data:response(data)};}requests.push({url,data});return {data:{operation:{id:url.endsWith('/photos')?'photo-operation':'publish-operation',action:url.endsWith('/photos')?'photos':'publish',status:'running'}}};}};
const module={exports:{}};new Function('module','exports',built.outputFiles[0].text)(module,module.exports);const Page=module.exports.ImportPublication;
let opened=0;let props={base:'/fixture',panelTarget:{},panelActive:false,onPanelActive(value){props.panelActive=value;dirty=true;},onOpenPanel(){opened++;}};
function render(){cursor=0;dirty=false;tree=Page(props);const effects=pendingEffects;pendingEffects=[];for(const effect of effects)effect();}
async function flush(){for(let i=0;i<40;i++){await Promise.resolve();if(dirty)render();}}
function all(node=tree){return !node||typeof node!=='object'?[]:[node,...(node.props?.children??[]).flatMap(child=>child==null?[]:all(child))];}
function text(node){if(node==null)return '';if(typeof node!=='object')return String(node);return (node.props?.children??[]).map(text).join('');}
function button(label){const found=all().find(n=>n.type==='Button'&&text(n)===label);assert.ok(found,label);return found;}
function checkbox(label){const found=all().find(n=>n.type==='Checkbox'&&n.props['aria-label']===label);assert.ok(found,label);return found;}
render();await flush();assert.match(text(tree),/Добавим фотографии/);assert.doesNotMatch(text(tree),/VVP|Icecat|партии/);
button('Найти фотографии').props.onClick();await flush();assert.equal(opened,0);assert.equal(props.panelActive,false);assert.equal(all().filter(n=>n.type==='Checkbox').length,0);button('Уточнить выбор').props.onClick();await flush();assert.equal(opened,1);assert.equal(props.panelActive,true);assert.equal(requests.length,0);assert.ok(!all().some(n=>String(n.type).startsWith('Dialog')));
assert.equal(all().filter(n=>n.type==='Checkbox'&&n.props['aria-label']?.startsWith('Выбрать Unit')).length,40,'Only a server page mounts');
checkbox('Выбрать Unit 1').props.onCheckedChange(false);await flush();button('Далее').props.onClick();await flush();assert.equal(reads.at(-1).page,2);assert.deepEqual(reads.at(-1).selection,{all:true,ids:[1]});
checkbox('Выбрать категорию Category B').props.onCheckedChange(false);await flush();assert.equal(reads.at(-1).selection.ids.length,2001,'Whole category, not current page');
assert.equal(requests.length,0);assert.match(text(tree),/Выбрано 999/);
await button('Подтвердить поиск').props.onClick();await flush();assert.equal(requests.length,1);assert.equal(requests[0].url,'/fixture/photos');assert.equal(requests[0].data.selection.ids.length,2001);assert.equal(requests[0].data.confirmed,true);
button('Перейти к публикации').props.onClick();await flush();assert.deepEqual(reads.at(-1).selection,{all:true,ids:[]});assert.equal(props.panelActive,false);assert.equal(requests.length,1);
await button('Опубликовать').props.onClick();await flush();assert.equal(requests.length,2);assert.deepEqual(requests[1].data.selection,{all:true,ids:[]});assert.equal(requests[1].url,'/fixture/publication');
assert.equal(operationReads,2);for(const slot of slots)slot?.cleanup?.();slots=[];pendingEffects=[];restored=true;render();await flush();assert.equal(requests.length,2,'Reload resumes via GET, never another publication/search');assert.equal(operationReads,3);
console.log('3000-product panel: bounded 40-row DOM, all-file preselection, persistent page exclusions, whole-category changes and explicit confirmations passed.');

