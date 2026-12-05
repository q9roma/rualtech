import React from 'react';
import {createRoot} from 'react-dom/client';
import axios from 'axios';
import {WebPhotoRequest} from '../resources/js/components/admin/web-photo-request';
import '../resources/css/admin.css';
const products=Array.from({length:61},(_,i)=>({id:i+1,name:`Тестовая оперативная память ${i+1}`,sku:`TEST-RAM-${i+1}`,brand:'Fixture',category_id:i<30?1:2,has_photos:false}));
const state:{ids:number[];started:number;approved:Set<number>;posts:number}={ids:[],started:0,approved:new Set(),posts:0};
const image={url:'/public/images/ram-module.png',width:820,height:820,flags:[],source:'Тестовый источник',matches:[],matchCount:0};
axios.defaults.adapter=async config=>{const url=config.url??'',p=config.params??{},body=typeof config.data==='string'?JSON.parse(config.data):config.data;let data:any;
 if(url.endsWith('/start')){state.ids=body.product_ids;state.started=Date.now();state.posts++;document.getElementById('requests')!.textContent=`Подтверждённых запусков: ${state.posts}`;data={status:'running'};}
 else if(url.includes('/review')){const id=Number(url.split('/').at(-2));state.approved.add(id);data={status:'preserved',images:[image],reviewToken:'b'.repeat(64)};}
 else if(url==='/fixture-web'){
  if(!state.started){const rows=products.filter(row=>(!p.category||row.category_id===Number(p.category))&&(!p.search||row.name.includes(p.search)||row.sku.includes(p.search)));data={status:'selection',total:61,selected_ids:[],categories:[{id:1,name:'Память для ПК'},{id:2,name:'Память для серверов'}],products:{data:rows.slice(((p.page??1)-1)*20,(p.page??1)*20),current_page:p.page??1,last_page:Math.ceil(rows.length/20),total:rows.length}};}
  else {const done=Date.now()-state.started>4000;const rows=products.filter(row=>state.ids.includes(row.id)).map((row,i)=>({id:row.id,productId:row.id,name:row.name,sku:row.sku,brand:row.brand,status:!done?'queued':state.approved.has(row.id)||i===0?'preserved':i===1?'review':'not_found',images:done&&i<2?[image]:[],reviewToken:'a'.repeat(64),eanConflict:false,ean:'',reason:null,identity:null,sources:[],errors:[],attempts:1,updatedAt:'',nextAttempt:null,leaseUntil:null,error:null}));const filtered=rows.filter(row=>(!p.status||p.status===row.status)&&(!p.search||row.name.includes(p.search)));data={status:done?'completed':'running',total:rows.length,completed:done?rows.length:0,found:done?Math.min(rows.length,2):0,added:done?1+state.approved.size:0,preserved:0,selected_ids:state.ids,counts:done?{preserved:1+state.approved.size,review:rows.length>1?1-state.approved.size:0,not_found:Math.max(0,rows.length-2)}:{queued:rows.length},tasks:{data:filtered.slice(((p.page??1)-1)*3,(p.page??1)*3),current_page:p.page??1,last_page:Math.ceil(filtered.length/3),total:filtered.length}};}
 }else throw new Error('Blocked unexpected request '+url);
 return {data,status:200,statusText:'OK',headers:{},config};
};
function Fixture(){return <div className="admin-app-shell min-h-screen bg-muted p-4"><main className="mx-auto max-w-4xl rounded-lg bg-card p-6 text-foreground"><header className="mb-6 border-b pb-4"><h1 className="text-xl font-semibold">Проверка адресного поиска фотографий</h1><p className="mt-2 text-sm text-muted-foreground">Изолированная фикстура: платных запросов и изменений каталога нет.</p><p id="requests" className="mt-2 text-xs text-muted-foreground">Подтверждённых запусков: 0</p></header><WebPhotoRequest url="/fixture-web"/></main></div>};
createRoot(document.getElementById('root')!).render(<Fixture/>);
