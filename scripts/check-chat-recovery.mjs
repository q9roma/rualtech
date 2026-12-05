import assert from 'node:assert/strict';
import {CatalogExecutionClient} from '../resources/js/lib/catalog-execution.ts';
import {acceptHistorySnapshot} from '../resources/js/lib/catalog-history.ts';
import {submissionPersisted,readPending,writePending} from '../resources/js/lib/catalog-pending.ts';
import {pluralRu} from '../resources/js/lib/russian-plural.ts';
import {difference} from '../resources/js/lib/catalog-price-difference.ts';
import {ChatNavigation,readChatDraft,writeChatDraft} from '../resources/js/lib/catalog-chat-session.ts';
const cache=new Map();
acceptHistorySnapshot(cache,'a',[{user:'one'},{user:'two'}],2);
assert.equal(acceptHistorySnapshot(cache,'a',[{user:'one'}],3).length,2);
assert.equal(acceptHistorySnapshot(cache,'a',[{user:'old'},{user:'old'}],1)[1].user,'two');
assert.equal(acceptHistorySnapshot(cache,'a',[{user:'one'},{user:'two'},{user:'three'}],4).length,3);
const record={id:'run',conversation:'a',user:'same request',base:1,attachments:[]};
assert.equal(submissionPersisted([{user:'same request'}],record),false);
assert.equal(submissionPersisted([{user:'same request'},{user:'same request'}],record),true);
assert.equal(submissionPersisted([{user:'same request',execution_id:'another'}],{...record,base:0}),false);
assert.equal(submissionPersisted([{user:'changed display text',execution_id:'run'}],record),true);
const storage=new Map();globalThis.sessionStorage={getItem:k=>storage.get(k)??null,setItem:(k,v)=>storage.set(k,v),removeItem:k=>storage.delete(k)};
writePending('a',[record]);assert.deepEqual(readPending('a'),[record]);assert.deepEqual(readPending('b'),[]);writePending('a',[]);assert.deepEqual(readPending('a'),[]);
writeChatDraft('a',{message:'Draft A',attachments:[{id:42}],quote:{text:'quote'}});
assert.equal(readChatDraft('a').message,'Draft A');assert.equal(readChatDraft('b').message,'');
writeChatDraft('a',{message:'',attachments:[],quote:null});assert.equal(readChatDraft('a').message,'');
const navigation=new ChatNavigation(),first=navigation.begin(),second=navigation.begin();
assert.equal(first.signal.aborted,true);assert.equal(navigation.owns(first),false);assert.equal(navigation.owns(second),true);
navigation.finish(first);assert.equal(navigation.owns(second),true);navigation.dispose();assert.equal(second.signal.aborted,true);
let attempts=0,pauses=0;const recovery=new CatalogExecutionClient('run','a',async()=>{throw new Error('No HTTP should occur');},()=>{},async()=>{pauses++;});
assert.equal(await recovery.recover(async()=>{if(++attempts<3)throw new Error('Offline');return 'history';}),'history');assert.equal(pauses,2);
await assert.rejects(()=>recovery.recover(async()=>{throw {response:{status:403}};}));assert.equal(pauses,2);
recovery.controller.abort();await assert.rejects(()=>recovery.recover(async()=>{throw new Error('Must not read');}));
// Reservation response lost: reconcile and cancel the unused reservation, never enqueue.
const uncertainMethods=[];let uncertainStep=0;
const uncertain=new CatalogExecutionClient('uncertain','a',async(method,url)=>{
 uncertainMethods.push([method,url]);if(uncertainStep++===0)throw new Error('Lost response');
 return {execution:{id:'uncertain',conversation_id:'a',status:url.endsWith('/cancel')?'cancelled':'reserved',terminal:url.endsWith('/cancel')}};
},()=>{},async()=>{});
await assert.rejects(()=>uncertain.run({message:'Test'}));assert.equal(uncertainMethods.some(([,url])=>url.endsWith('/run')),false);
assert.equal(uncertainMethods.filter(([method])=>method==='get').length,1);
for(const states of [['running','completed'],['reserved','queued','completed']]){
 const methods=[];let cursor=0;const client=new CatalogExecutionClient('run','a',async(method)=>{methods.push(method);const status=states[cursor++];return {execution:{id:'run',conversation_id:'a',status,terminal:status==='completed'}};},()=>{},async()=>{});
 assert.equal((await client.resume()).status,'completed');assert.ok(methods.every(method=>method==='get'),'Reload must never reserve, enqueue or cancel automatically');
}
const missingCalls=[];const missing=new CatalogExecutionClient('missing','a',async(method)=>{missingCalls.push(method);throw {response:{status:404}};},()=>{},async()=>{});
await assert.rejects(()=>missing.resume());assert.deepEqual(missingCalls,['get']);
for(const [n,want] of [[0,'брендов'],[1,'бренд'],[2,'бренда'],[5,'брендов'],[11,'брендов'],[14,'брендов'],[21,'бренд'],[22,'бренда'],[25,'брендов']])assert.equal(pluralRu(n,['бренд','бренда','брендов']),want);
assert.equal(difference('price','100','120').kind,'up');assert.equal(difference('price','120','100').kind,'down');assert.equal(difference('price','100','100').kind,'same');assert.equal(difference('price',null,'100').kind,'changed');
console.log('Chat recovery, history ordering, plural forms and price direction passed.');
