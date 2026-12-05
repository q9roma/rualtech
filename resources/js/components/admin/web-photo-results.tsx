import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { ReviewPhoto, type Task } from '@/pages/Admin/PhotoQueue';
import { pluralRu } from '@/lib/russian-plural';
type Result={tasks:{data:Task[];current_page:number;last_page:number;total:number};counts:Record<string,number>;total:number;completed:number;found:number;added:number;preserved:number};
export function WebPhotoResults({base,endpoint}:{base:string;endpoint?:string}) {
 const [data,setData]=useState<Result|null>(null),[page,setPage]=useState(1),[firstPage,setFirstPage]=useState(1),[status,setStatus]=useState(''),[search,setSearch]=useState(''),[query,setQuery]=useState(''),[expanded,setExpanded]=useState<number|null>(null),[revision,setRevision]=useState(0),[error,setError]=useState(''),[loadedKey,setLoadedKey]=useState('');
 const resultKey=JSON.stringify([base,firstPage,page,status,query]);
 const sequence=useRef(0);
 useEffect(()=>{const timer=setTimeout(()=>{setQuery(search);setPage(1);setFirstPage(1);setExpanded(null);},300);return()=>clearTimeout(timer);},[search]);
 useEffect(()=>{const controller=new AbortController();let timer:ReturnType<typeof setTimeout>;const version=++sequence.current;
  async function refresh(){try{const responses=await Promise.all(Array.from({length:page-firstPage+1},(_,offset)=>axios.get<Result>(endpoint??`${base}/photos/results`,{params:{page:firstPage+offset,status,search:query},signal:controller.signal,timeout:15000})));const response=responses[responses.length-1];const rows=responses.flatMap(result=>result.data.tasks.data);response.data={...response.data,tasks:{...response.data.tasks,data:rows}};if(controller.signal.aborted||version!==sequence.current)return;setData(response.data);setLoadedKey(resultKey);setError('');timer=setTimeout(refresh,5000);}catch(e){if(!controller.signal.aborted){setError('Не удалось обновить результаты поиска.');timer=setTimeout(refresh,5000);}}}
  void refresh();return()=>{controller.abort();clearTimeout(timer);};
 },[base,endpoint,firstPage,page,status,query,revision]);
 if(!data)return <div><p role={error?'alert':'status'}>{error||'Проверяю ход поиска фотографий…'}</p>{error&&<Button type="button" variant="outline" onClick={()=>setRevision(value=>value+1)}>Повторить</Button>}</div>;
 const changing=loadedKey!==resultKey;
 const loaded=loadedKey?JSON.parse(loadedKey):[];
 const replacing=loaded[0]!==base||loaded[1]!==firstPage||loaded[3]!==status||loaded[4]!==query;
 const pending=(data.counts.queued??0)+(data.counts.processing??0)+(data.counts.retry??0);
 const needsReview=data.counts.review??0;
 return <section className="space-y-3" aria-label="Результаты веб-поиска фотографий"><div aria-live="polite"><p className="font-medium">{pending?`Ищем фотографии для ${data.total.toLocaleString('ru-RU')} ${pluralRu(data.total,['товара','товаров','товаров'])}… Проверено ${data.completed.toLocaleString('ru-RU')} из ${data.total.toLocaleString('ru-RU')}.`:`Фотографии найдены для ${data.found.toLocaleString('ru-RU')} из ${data.total.toLocaleString('ru-RU')} товаров.`}</p><p className="text-muted-foreground">Добавлено к товарам: {data.added??0}. Уже имели фото: {data.preserved??0}. {needsReview>0?`Требуют проверки: ${needsReview}. `:''}{(data.counts.not_found??0)>0?`Не найдены: ${data.counts.not_found}. `:''}{(data.counts.failed??0)+(data.counts.restricted??0)>0?`Не удалось проверить: ${(data.counts.failed??0)+(data.counts.restricted??0)}. `:''}{(data.counts.preserved??0)>0?`Подтверждены: ${data.counts.preserved}.`:''}</p></div>
 <div className="flex flex-wrap gap-2"><Input className="min-w-40 flex-1" aria-label="Найти товар в результатах фото" placeholder="Название или артикул" value={search} onChange={e=>setSearch(e.target.value)}/><Select value={status||'all'} onValueChange={value=>{setStatus(value==='all'?'':value);setPage(1);setFirstPage(1);setExpanded(null);}}><SelectTrigger className="w-auto min-w-40" aria-label="Результаты фотографий"><SelectValue/></SelectTrigger><SelectContent><SelectItem value="all">Все результаты</SelectItem><SelectItem value="review">Нужно проверить</SelectItem><SelectItem value="preserved">Подтверждены</SelectItem><SelectItem value="not_found">Не найдены</SelectItem><SelectItem value="failed">Ошибка поиска</SelectItem></SelectContent></Select></div>
 {error&&<p role="alert" className="text-destructive">{error}</p>}
 {changing&&<p role="status">Обновляю список…</p>}
 <div className="space-y-3" aria-busy={changing}>{!replacing&&data.tasks.data.map(task=><article key={task.id} className="min-w-0 rounded-md border bg-card p-4">
 <div className="flex flex-wrap items-start justify-between gap-3"><div className="min-w-0 flex-1"><h3 className="break-words font-medium">{task.name}</h3><p className="text-xs text-muted-foreground">{task.sku}</p></div><p className="text-xs text-muted-foreground">{task.status==='preserved'?'Фото подтверждены':task.status==='review'?'Нужно проверить':''}</p></div>
 {task.images.length>0&&(expanded!==task.id||task.status!=='review')&&<div className="my-3 flex flex-wrap gap-2">{task.images.slice(0,4).map((photo,index)=><img key={photo.url} loading="lazy" className="h-20 w-24 rounded-md border object-contain p-2" src={photo.url} alt={`Фото ${index+1}: ${task.name}`}/>)}</div>}
 {!task.images.length&&<p className="mt-3 text-muted-foreground">{task.status==='not_found'?'Подходящие фотографии не найдены.':task.status==='review'?'Нужно уточнить данные товара.':['failed','restricted'].includes(task.status)?'Не удалось проверить фотографии.':task.status==='rejected'?'Продолжим без этих фотографий.':'Поиск продолжается…'}</p>}
 {task.status==='review'&&<Button type="button" variant="outline" className="mt-3" aria-expanded={expanded===task.id} aria-controls={`import-photo-review-${task.id}`} onClick={()=>setExpanded(expanded===task.id?null:task.id)}>{expanded===task.id?'Свернуть проверку':task.images.length?`Выбрать и подтвердить фото · ${task.images.length}`:'Проверить товар'}</Button>}
 {expanded===task.id&&task.status==='review'&&<div id={`import-photo-review-${task.id}`} className="mt-4 border-t pt-4"><ReviewPhoto task={task} onUpdated={update=>{sequence.current++;setData(old=>old?{...old,tasks:{...old.tasks,data:old.tasks.data.map(row=>row.id===task.id?{...row,...update}:row)}}:old);setRevision(value=>value+1);}}/></div>}
 </article>)}</div>
 {!replacing&&!data.tasks.data.length&&<p className="text-muted-foreground">По этим условиям результатов нет.</p>}
 <div className="flex flex-wrap items-center gap-3"><p className="text-xs text-muted-foreground">В списке {data.tasks.data.length} из {data.tasks.total.toLocaleString('ru-RU')} товаров{firstPage>1?` · начиная с ${(firstPage-1)*3+1}`:''}</p>
 {page<data.tasks.last_page&&<Button type="button" variant="outline" disabled={changing} onClick={()=>{if(page-firstPage>=3){setFirstPage(page+1);setExpanded(null);}setPage(page+1);}}>{page-firstPage>=3?'Показать следующие товары':'Показать ещё товары'}</Button>}
 {firstPage>1&&<Button type="button" variant="ghost" disabled={changing} onClick={()=>{setFirstPage(1);setPage(1);setExpanded(null);}}>К началу списка</Button>}</div>
 </section>;
}

