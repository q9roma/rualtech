import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { WebPhotoResults } from './web-photo-results';
type Product={id:number;name:string;sku:string;brand:string;has_photos:boolean};
type State={status:'selection'|'running'|'completed';total:number;products?:{data:Product[];current_page:number;last_page:number;total:number};categories?:{id:number;name:string}[];selected_ids:number[];added?:number;preserved?:number};
export function WebPhotoRequest({url}:{url:string}) {
 const [data,setData]=useState<State|null>(null),[selected,setSelected]=useState<number[]>(()=>{try{const ids=JSON.parse(sessionStorage.getItem('web-photo-selection:'+url)||'[]');return Array.isArray(ids)?ids.filter(id=>Number.isInteger(id)&&id>0):[];}catch{return [];}}),[page,setPage]=useState(1),[search,setSearch]=useState(''),[query,setQuery]=useState(''),[category,setCategory]=useState('all'),[error,setError]=useState(''),[busy,setBusy]=useState(false),[revision,setRevision]=useState(0),[loaded,setLoaded]=useState('');
 const mounted=useRef(true);const key=JSON.stringify([url,page,query,category]);
 useEffect(()=>{mounted.current=true;return()=>{mounted.current=false;};},[]);
 useEffect(()=>{try{sessionStorage.setItem('web-photo-selection:'+url,JSON.stringify(selected));}catch{}},[url,selected]);
 useEffect(()=>{const timer=setTimeout(()=>{setQuery(search);setPage(1);},300);return()=>clearTimeout(timer);},[search]);
 useEffect(()=>{const controller=new AbortController();let timer:ReturnType<typeof setTimeout>;
  const refresh=async()=>{try{const {data}=await axios.get<State>(url,{params:{page,search:query,category:category==='all'?undefined:category},signal:controller.signal,timeout:15000});if(controller.signal.aborted)return;setData(data);setLoaded(key);setError('');if(data.status==='running')timer=setTimeout(refresh,5000);}catch(e){if(!controller.signal.aborted)setError('Не удалось загрузить поиск фотографий. Обновите результаты.');}};
  void refresh();return()=>{controller.abort();clearTimeout(timer);};
 },[url,page,query,category,revision]);
 async function start(){if(busy||!selected.length)return;setBusy(true);setError('');try{await axios.post(url+'/start',{confirmed:true,product_ids:selected},{timeout:15000});if(mounted.current){setData(old=>old?{...old,status:'running'}:old);setRevision(v=>v+1);}}catch(e){if(mounted.current){setError(axios.isAxiosError<{message?:string}>(e)?e.response?.data?.message||'Не удалось подтвердить запуск. Обновите результаты перед повтором.':'Не удалось подтвердить запуск.');setRevision(v=>v+1);}}finally{if(mounted.current)setBusy(false);}}
 if(!data)return <div className="text-sm"><p role={error?'alert':'status'}>{error||'Подготавливаю выбор товаров…'}</p>{error&&<Button variant="outline" onClick={()=>setRevision(v=>v+1)}>Обновить результаты</Button>}</div>;
 if(data.status!=='selection')return <section className="space-y-3 text-sm" aria-label="Веб-поиск фотографий"><WebPhotoResults base={url} endpoint={url}/></section>;
 return <section className="space-y-3 text-sm" aria-label="Выбор товаров для веб-поиска фото"><div><h3 className="font-medium">Для каких товаров найти фотографии?</h3><p className="mt-1 text-muted-foreground">В списке {data.total.toLocaleString('ru-RU')} товаров. Отметьте нужные по одному. Фильтры не меняют выбор.</p></div>
 <div className="flex flex-wrap gap-2"><Input aria-label="Поиск товаров для фотографий" placeholder="Название или артикул" className="min-w-40 flex-1" value={search} onChange={e=>setSearch(e.target.value)}/><Select value={category} onValueChange={v=>{setCategory(v);setPage(1);}}><SelectTrigger className="min-w-40 w-auto" aria-label="Категория товаров"><SelectValue/></SelectTrigger><SelectContent><SelectItem value="all">Все категории</SelectItem>{data.categories?.map(c=><SelectItem key={c.id} value={String(c.id)}>{c.name}</SelectItem>)}</SelectContent></Select></div>
 {loaded!==key?<p role="status">Обновляю список…</p>:<div className="max-h-96 overflow-auto rounded-md border divide-y">{data.products?.data.map(p=><label key={p.id} className="flex items-start gap-3 p-3"><Checkbox className="mt-0.5" checked={selected.includes(p.id)} disabled={busy} onCheckedChange={checked=>setSelected(ids=>checked?[...ids,p.id]:ids.filter(id=>id!==p.id))}/><span className="min-w-0"><span className="block break-words font-medium">{p.name}</span><span className="text-xs text-muted-foreground">{p.sku}{p.has_photos?' · Уже есть фото, они будут сохранены':''}</span></span></label>)}{!data.products?.data.length&&<p className="p-3 text-muted-foreground">По этим условиям товаров нет.</p>}</div>}
 {(data.products?.last_page??1)>1&&<div className="flex flex-wrap items-center gap-3"><Button variant="outline" disabled={page<=1||loaded!==key} onClick={()=>setPage(v=>v-1)}>Предыдущие товары</Button><span className="text-xs text-muted-foreground">{page} / {data.products?.last_page}</span><Button variant="outline" disabled={page>=(data.products?.last_page??1)||loaded!==key} onClick={()=>setPage(v=>v+1)}>Следующие товары</Button></div>}
 <div className="space-y-2 border-t pt-3"><p className="font-medium" aria-live="polite">Выбрано: {selected.length.toLocaleString('ru-RU')}</p><p className="text-muted-foreground">Поиск использует платный сервис. Точные проверенные совпадения добавятся в карточки; спорные фотографии останутся для вашей проверки. Товары не публикуются.</p><Button disabled={busy||!selected.length} onClick={()=>void start()}>{busy?'Подтверждаю запуск…':`Подтвердить поиск · ${selected.length}`}</Button></div>
 {error&&<p role="alert" className="text-destructive">{error}</p>}
 </section>;
}
