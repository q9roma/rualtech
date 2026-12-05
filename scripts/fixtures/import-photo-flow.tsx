import React, {useState} from 'react';
import {createRoot} from 'react-dom/client';
import axios from 'axios';
import {ImportPhotoResults} from '../../resources/js/components/admin/import-photo-results';
import {Button} from '../../resources/js/components/ui/button';
let fail=false;let slow=false;
const categories=[{id:1,name:'Мониторы',total:25,assigned:18,review:3,failed:1},{id:2,name:'Серверы и системы хранения данных',total:1000,assigned:0,review:0,failed:0},{id:3,name:'Ноутбуки',total:12,assigned:12,review:0,failed:0}];
const picture='data:image/svg+xml,'+encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="120" height="100" viewBox="0 0 120 100"><rect x="10" y="10" width="100" height="65" rx="3" fill="#e4e4e7" stroke="#71717a"/><path d="M60 75v12M40 88h40" stroke="#71717a" stroke-width="4"/></svg>');
const rows=Array.from({length:1000},(_,i)=>({id:i+1,productId:i+1,name:['Монитор Dell UltraSharp U2724D, 27 дюймов','Монитор Samsung ViewFinity S6 — длинное название модели для проверки переноса','Монитор LG 27QN600'][i%3],sku:'MON-'+(i+1),assigned:i%3===0,status:i%3===0?'preserved':i%3===1?'not_found':'review',images:i%3===2?[{url:picture,width:800,height:600,flags:[],source:'Тестовый источник'}]:[],assignedImages:i%3===0?[{url:picture}]:[],reviewToken:'fixture',eanConflict:false,identity:null}));
axios.defaults.adapter=async config=>{
 if(slow)await new Promise(r=>setTimeout(r,1800));
 if(fail)throw new Error('Fixture error');
 const p=config.params??{};let data:any;
 if(config.method==='post')data=config.url?.endsWith('/start')?{status:'running'}:{card:{url:'/fixture/request'}};
 else{const group=categories.find(c=>c.id===p.category_id)??categories[0];let filtered=rows.slice(0,group.total).map((row,index)=>({...row,assigned:index<group.assigned,status:index<group.assigned?'preserved':index<group.assigned+group.review?'review':'not_found',assignedImages:index<group.assigned?[{url:picture}]:[],images:index>=group.assigned&&index<group.assigned+group.review?[{url:picture,width:800,height:600,flags:[],source:'Тестовый источник'}]:[]})).filter(row=>(!p.assignment||(p.assignment==='assigned')===row.assigned)&&(!p.status||row.status===p.status)&&(!p.search||(row.name+' '+row.sku).toLowerCase().includes(p.search.toLowerCase())));data={categories,assigned:30,total:1037,completed:1037,counts:{review:3},tasks:{data:p.category_id==null?[]:filtered.slice(p.offset,p.offset+p.limit),total:filtered.length,current_page:1,last_page:Math.ceil(filtered.length/3)}};}
 return {data,status:200,statusText:'OK',headers:{},config};
};
function Preview(){const [target,setTarget]=useState<HTMLDivElement|null>(null),[open,setOpen]=useState(false),[narrow,setNarrow]=useState(false),[revision,setRevision]=useState(0);
 return <div className="admin-app-shell"><header className="preview-toolbar"><strong>Предпросмотр на фикстурах</strong><Button variant="outline" onClick={()=>setNarrow(v=>!v)}>{narrow?'Широкая панель':'Узкая панель'}</Button><Button variant="outline" onClick={()=>{fail=!fail;setRevision(v=>v+1);}}>Ошибка: {fail?'вкл':'выкл'}</Button><Button variant="outline" onClick={()=>{slow=!slow;setRevision(v=>v+1);}}>Медленная загрузка: {slow?'вкл':'выкл'}</Button><span>Все запросы перехвачены локальной фикстурой</span></header>
 <main className={'preview-layout '+(narrow?'preview-narrow':'')}><div className="catalog-chat preview-chat"><div className="catalog-import-message"><h2>Фотографии товаров</h2><ImportPhotoResults key={revision} base="/fixture/imports/demo" panelTarget={target} panelActive={open} onOpenPanel={()=>setOpen(true)} onClosePanel={()=>setOpen(false)}/></div></div><aside className="catalog-import-panel preview-panel" style={{display:open?'flex':'none'}}><div className="catalog-import-panel-body" ref={setTarget}/></aside></main>
 </div>;
}
createRoot(document.getElementById('root')!).render(<Preview/>);
