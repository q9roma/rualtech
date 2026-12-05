import { ChevronRight } from 'lucide-react';
import { ImportProductPhotoSearch } from './import-product-photo-search';
import { createPortal } from 'react-dom';
import { Card } from '@/components/ui/card';
import { ScrollArea } from '@/components/ui/scroll-area';
import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { ReviewPhoto, type Task } from '@/pages/Admin/PhotoQueue';

type PhotoTask=Task & {assigned:boolean;assignedImages:Task['images'];existingImages?:Task['images'];hasExistingPhotos?:boolean};
type Category={id:number;name:string;total:number;assigned:number;existing:number;pending:number;notStarted:number;review:number;failed:number};
type Result={categories:Category[];assigned:number;existing:number;assignedImageCount:number;tasks:{data:PhotoTask[];current_page:number;last_page:number;total:number};counts:Record<string,number>;total:number;completed:number};
type Props={base:string;panelTarget?:HTMLElement|null;panelActive?:boolean;onOpenPanel?:()=>void;onClosePanel?:()=>void;onWebPhotos?:(ids:number[])=>void};
export function ImportPhotoResults(props:Props) { return <ImportPhotoSession key={props.base} {...props}/>; }
function ImportPhotoSession({base,panelTarget,panelActive,onOpenPanel,onClosePanel}:Props) {
 const [data,setData]=useState<Result|null>(null),[page,setPage]=useState(1),[firstPage,setFirstPage]=useState(1),[status,setStatus]=useState(''),[search,setSearch]=useState(''),[query,setQuery]=useState(''),[expanded,setExpanded]=useState<number|null>(null),[revision,setRevision]=useState(0),[error,setError]=useState(''),[loadedKey,setLoadedKey]=useState('');
 const [category,setCategory]=useState<number|null>(null),[assignment,setAssignment]=useState('');
 const resultKey=JSON.stringify([base,firstPage,page,status,query,category,assignment]);
 const sequence=useRef(0);
 useEffect(()=>{const timer=setTimeout(()=>{setQuery(search);setPage(1);setFirstPage(1);setExpanded(null);},300);return()=>clearTimeout(timer);},[search]);
 useEffect(()=>{const controller=new AbortController();let timer:ReturnType<typeof setTimeout>;const version=++sequence.current;
  async function refresh(){try{const response=await axios.get<Result>(`${base}/photos/results`,{params:{category_id:category,assignment,status,search:query,offset:(firstPage-1)*3,limit:(page-firstPage+1)*3},signal:controller.signal,timeout:15000});if(controller.signal.aborted||version!==sequence.current)return;setData(response.data);setLoadedKey(resultKey);setError('');timer=setTimeout(refresh,5000);}catch(e){if(!controller.signal.aborted){setError('Не удалось обновить результаты поиска.');timer=setTimeout(refresh,5000);}}}
  void refresh();return()=>{controller.abort();clearTimeout(timer);};
 },[base,firstPage,page,status,query,category,assignment,revision]);
 if(!data)return <div><p role={error?'alert':'status'}>{error||'Проверяю ход поиска фотографий…'}</p>{error&&<Button type="button" variant="outline" onClick={()=>setRevision(value=>value+1)}>Повторить</Button>}</div>;
 const changing=loadedKey!==resultKey;
 const loaded=loadedKey?JSON.parse(loadedKey):[];
 const replacing=loaded[0]!==base||loaded[1]!==firstPage||loaded[3]!==status||loaded[4]!==query||loaded[5]!==category||loaded[6]!==assignment;
 const pending=(data.counts.queued??0)+(data.counts.processing??0)+(data.counts.retry??0);
 const needsReview=data.counts.review??0;
 const selectedCategory=data.categories.find(group=>group.id===category);
 return <section className="space-y-3" aria-label="Фотографии после импорта"><div aria-live="polite"><p className="font-medium">Назначены в этой сессии: {data.assigned.toLocaleString('ru-RU')} из {data.total.toLocaleString('ru-RU')} товаров.</p><p className="text-muted-foreground">Выбрано для обработки: {data.total-(data.counts.not_started??0)}. Обработано: {data.completed}. В очереди и поиске: {pending}. Не запускался: {data.counts.not_started??0}. {needsReview>0?'Ожидают проверки: '+needsReview+'. ':''}Ошибки: {(data.counts.failed??0)+(data.counts.restricted??0)}. Не найдено: {data.counts.not_found??0}. Готовы к назначению: {data.counts.ready??0}.</p><p className="text-muted-foreground">Существующие фото у {data.existing} товаров. В этой сессии сохранено изображений: {data.assignedImageCount}. Найденные варианты не считаются назначенными фото. Проверка и публикация — отдельные действия.</p></div>
 {error&&<p role="alert" className="text-destructive">{error}</p>}
 <div className="catalog-import-photo-categories" aria-label="Категории товаров">{data.categories.map(group=><Card key={group.id} className="catalog-import-photo-category"><button type="button" aria-label={'Открыть фотографии категории '+group.name} aria-expanded={panelActive&&category===group.id} onClick={()=>{if(category!==group.id){setCategory(group.id);setPage(1);setFirstPage(1);setExpanded(null);}onOpenPanel?.();}}><span className="catalog-import-photo-category-heading"><span className="catalog-import-photo-category-name">{group.name}</span><ChevronRight aria-hidden="true"/></span><span>Назначены в этой сессии: {group.assigned} из {group.total} товаров</span>{(group.review>0||group.failed>0)&&<span className="catalog-import-photo-category-note">{group.review>0?'Ожидают проверки: '+group.review+'. ':''}{group.failed>0?'Ошибки поиска: '+group.failed:''}</span>}</button></Card>)}{!data.categories.length&&<p className="text-muted-foreground">В этом импорте нет доступных товаров.</p>}</div>
 {panelTarget&&panelActive&&category!==null&&createPortal(<section className="catalog-import-release catalog-photo-panel" aria-label="Фотографии выбранной категории"><div className="catalog-photo-panel-controls">
 <div className="flex flex-wrap items-center justify-between gap-3"><div><h3 className="font-medium">{selectedCategory?.name}</h3><p className="text-muted-foreground">Назначены в этой сессии: {selectedCategory?.assigned??0} из {selectedCategory?.total??0} товаров</p></div><Button type="button" variant="ghost" onClick={onClosePanel}>Закрыть категорию</Button></div>
 <div className="flex flex-wrap gap-2" role="group" aria-label="Наличие назначенных фотографий">{[['','Все товары'],['assigned','Назначены в сессии'],['unassigned','Не назначены в сессии']].map(([value,label])=><Button key={value} type="button" variant={assignment===value?'secondary':'outline'} aria-pressed={assignment===value} onClick={()=>{setAssignment(value);setPage(1);setFirstPage(1);setExpanded(null);}}>{label}</Button>)}</div>
 <div className="flex flex-wrap gap-2"><Input className="min-w-40 flex-1" aria-label="Найти товар в результатах фото" placeholder="Название или артикул" value={search} onChange={e=>setSearch(e.target.value)}/><Select value={status||'all'} onValueChange={value=>{setStatus(value==='all'?'':value);setPage(1);setFirstPage(1);setExpanded(null);}}><SelectTrigger className="w-auto min-w-40" aria-label="Результаты фотографий"><SelectValue/></SelectTrigger><SelectContent><SelectItem value="all">Все результаты</SelectItem><SelectItem value="not_started">Не запускался</SelectItem><SelectItem value="queued">В очереди</SelectItem><SelectItem value="processing">Ищем</SelectItem><SelectItem value="retry">Повтор</SelectItem><SelectItem value="ready">Готовы к назначению</SelectItem><SelectItem value="not_found">Не найдены</SelectItem><SelectItem value="preserved">Сохранён результат</SelectItem><SelectItem value="rejected">Отклонены</SelectItem><SelectItem value="review">Нужно проверить</SelectItem><SelectItem value="failed">Ошибка поиска</SelectItem></SelectContent></Select></div>

 </div><ScrollArea className="catalog-import-release-scroll"><div className="catalog-import-release-content">
 {error&&<div role="alert" className="catalog-photo-load-error"><p>{error}</p><Button variant="outline" onClick={()=>setRevision(value=>value+1)}>Повторить</Button></div>}
 {changing&&<p role="status">Обновляю список…</p>}
 <div className="space-y-3" aria-busy={changing}>{!replacing&&data.tasks.data.map(task=><article key={task.id} className="catalog-photo-product">
 <div className="catalog-photo-product-heading"><div className="catalog-photo-product-thumbnail">{(task.assignedImages[0]??task.existingImages?.[0]??task.images[0])?<img loading="lazy" src={(task.assignedImages[0]??task.existingImages?.[0]??task.images[0]).url} alt={task.name}/>:<span>Нет фото</span>}</div><div className="catalog-photo-product-copy"><h3>{task.name}</h3><p className="catalog-photo-meta">{task.sku}</p><p className="catalog-photo-meta">{task.assigned?'Фото назначены в этой сессии':task.hasExistingPhotos?'Фото уже есть в карточке; в этой сессии не назначались':task.status==='review'?'Есть варианты для проверки':['failed','restricted'].includes(task.status)?'Ошибка поиска':task.status==='not_found'?'Фотографии не найдены':['queued','processing','retry'].includes(task.status)?'Поиск продолжается…':'Без назначенных фото'}</p></div></div>
 {(task.status==='review'||task.status==='failed'&&!task.images.length)&&<Button type="button" variant="outline" className="mt-3" aria-expanded={expanded===task.id} aria-controls={`import-photo-review-${task.id}`} onClick={()=>setExpanded(expanded===task.id?null:task.id)}>{expanded===task.id?'Свернуть проверку':task.images.length?`Выбрать и подтвердить фото · ${task.images.length}`:'Проверить товар'}</Button>}
 {expanded===task.id&&(task.status==='review'||task.status==='failed'&&!task.images.length)&&<div id={`import-photo-review-${task.id}`} className="mt-4 border-t pt-4"><ReviewPhoto task={task} onUpdated={update=>{sequence.current++;setData(old=>old?{...old,tasks:{...old.tasks,data:old.tasks.data.map(row=>row.id===task.id?{...row,...update}:row)}}:old);setRevision(value=>value+1);}}/></div>}
 <ImportProductPhotoSearch base={base} product={{id:task.productId,name:task.name,sku:task.sku}}/>
 </article>)}</div>
 {!replacing&&!data.tasks.data.length&&<p className="text-muted-foreground">По этим условиям результатов нет.</p>}
 <div className="flex flex-wrap items-center gap-3"><p className="text-xs text-muted-foreground">В списке {data.tasks.data.length} из {data.tasks.total.toLocaleString('ru-RU')} товаров{firstPage>1?` · начиная с ${(firstPage-1)*3+1}`:''}</p>
 {page<data.tasks.last_page&&<Button type="button" variant="outline" disabled={changing} onClick={()=>{if(page-firstPage>=3){setFirstPage(page+1);setExpanded(null);}setPage(page+1);}}>{page-firstPage>=3?'Показать следующие товары':'Показать ещё товары'}</Button>}
 {firstPage>1&&<Button type="button" variant="ghost" disabled={changing} onClick={()=>{setFirstPage(1);setPage(1);setExpanded(null);}}>К началу списка</Button>}</div>
 </div></ScrollArea></section>,panelTarget)}
 </section>;
}

