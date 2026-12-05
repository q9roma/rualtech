import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowRight, ChevronDown, LoaderCircle, History, Image, Package, Pencil, RefreshCw } from 'lucide-react';
import AdminLayout from '@/layouts/admin-layout';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Empty, EmptyHeader, EmptyMedia, EmptyTitle, EmptyDescription } from '@/components/ui/empty';
import { historyDate, sourceLabel } from '@/components/admin/product-price-sources';

type Change = {before:unknown;after:unknown};
type Event = {id:number;kind:string;actor:string|null;source:string|null;created_at:string;changes:Record<string,Change>;context:{selected_match?:{product_id:number}|null};upload:{id:string;name:string;canOpen:boolean}|null;photoPreviews:Partial<Record<'before'|'after',string[]>>};
const fields:Record<string,string>={name:'Название',sku:'Артикул',brand:'Бренд',price:'Цена',currency:'Валюта',availability:'Наличие',stock_free:'Свободный остаток',stock_transit:'Ожидается',photos:'Фотографии',description:'Описание',specifications:'Характеристики',is_active:'Публикация',catalog_category_id:'Категория',category:'Исходная категория',source_category:'Категория поставщика',slug:'Адрес страницы'};
const titles:Record<string,string>={created:'Карточка создана',edited:'Изменены данные карточки',source_linked:'Товар связан с прайсом',price_updated:'Обновлены цена и наличие',missing:'Товар исчез из прайса',returned:'Товар вернулся в прайс',stock_cleared:'Остатки обнулены',photos_assigned:'Назначены фотографии'};
const filters=[['all','Все'],['price','Цена и наличие'],['content','Содержание'],['photos','Фото'],['publication','Публикация']];
function decode(value:unknown):unknown { if (typeof value==='string' && /^[\[{]/.test(value)) {try{return JSON.parse(value);}catch{}} return value; }
function display(field:string,value:unknown,categories:Record<string,string>):string {
    if(value===null || value===undefined || value==='') return 'Не указано';
    if(field==='is_active') return value===true || value===1 || value==='1' ? 'Опубликован' : 'Скрыт';
    if(field==='catalog_category_id') return categories[String(value)] || 'Категория недоступна';
    if(field==='price' && Number.isFinite(Number(value))) return Number(value).toLocaleString('ru-RU',{minimumFractionDigits:2,maximumFractionDigits:2});
    const parsed=decode(value);
    if(field==='photos') return Array.isArray(parsed) ? `${parsed.length} фото` : 'Галерея поставщика';
    if(field==='specifications' && Array.isArray(parsed)) return parsed.map(item=>`${item.name || 'Характеристика'}: ${item.value ?? '—'}`).join('\n') || 'Не указаны';
    if(typeof parsed==='object') return 'Значение изменено';
    return String(value);
}
function HistoryValue({field,value,categories}:{field:string;value:unknown;categories:Record<string,string>}) {
    const text=display(field,value,categories);
    return field==='is_active'&&value!==null&&value!==undefined&&value!==''?<Badge variant="outline" data-history-publication={text==='Опубликован'?'published':'hidden'}>{text}</Badge>:<>{text}</>;
}
function EventRow({event,categories}:{event:Event;categories:Record<string,string>}) {
    const [open,setOpen]=useState(false);
    const changes=Object.entries(event.changes).filter(([field])=>field in fields);
    const title=changes.length===1 && event.kind==='edited' ? (changes[0][0]==='is_active' ? 'Изменена публикация' : `Изменено: ${fields[changes[0][0]].toLowerCase()}`) : titles[event.kind] || 'Изменение карточки';
    const Icon=event.kind==='photos_assigned' || changes.some(([key])=>key==='photos') ? Image : event.source ? RefreshCw : event.kind==='created' ? Package : Pencil;
    const details=changes.length>0 || !!event.context.selected_match || !!event.photoPreviews.after?.length;
    const highlights=changes.filter(([key])=>['price','availability','is_active'].includes(key));
    return <Collapsible open={open} onOpenChange={setOpen} className="history-event group relative py-5 pl-11 sm:pl-12">
        <span className="history-event-icon absolute left-0 top-5 flex size-8 items-center justify-center rounded-full border bg-background text-muted-foreground"><Icon className="size-4" aria-hidden="true"/></span>
        <div className="history-event-heading"><div className="min-w-0"><h3 className="text-sm font-medium">{title}</h3><time className="history-event-date text-xs text-muted-foreground" dateTime={event.created_at}>{historyDate(event.created_at)}</time></div>{details&&<CollapsibleTrigger asChild><Button type="button" variant="ghost" aria-label={(open?'Скрыть':'Подробнее')+': '+title}>{open?'Скрыть':'Подробнее'}<ChevronDown className={'size-4 transition-transform '+(open?'rotate-180':'')}/></Button></CollapsibleTrigger>}</div>
        <p className="history-event-meta text-xs text-muted-foreground"><span>{event.actor||'Автоматически'}</span>{event.source&&<span>{sourceLabel(event.source)}</span>}</p>
        {!open&&highlights.length>0&&<dl className="history-event-summary">{highlights.map(([key,change])=><div key={key} data-field={key}><dt>{fields[key]}</dt><dd><span className="text-muted-foreground"><HistoryValue field={key} value={change.before} categories={categories}/></span><ArrowRight className="size-3 shrink-0 text-muted-foreground" aria-label="изменено на"/><span><HistoryValue field={key} value={change.after} categories={categories}/></span></dd></div>)}</dl>}
        {!open&&!highlights.length&&changes.length>0&&<p className="history-event-fields text-sm text-muted-foreground">{changes.map(([key])=>fields[key]).join(' · ')}</p>}
        {event.upload&&<p className="history-event-file text-xs text-muted-foreground">{event.upload.canOpen?<Link className="underline underline-offset-4 hover:text-foreground" href={'/admin/catalog-prices/'+event.upload.id}>{event.upload.name}</Link>:event.upload.name}</p>}
        <CollapsibleContent><div className="history-event-details mt-4 space-y-4 border-t pt-4">
            {changes.map(([field,change])=><section key={field} aria-label={fields[field]}><h4 className="mb-2 text-xs font-medium">{fields[field]}</h4><div className="history-change-values" data-long={['description','specifications','photos','name'].includes(field)}>{(['before','after'] as const).map(side=><div key={side} className="history-change-value" data-side={side}><p className="mb-1 text-xs text-muted-foreground">{side==='before'?'Было':'Стало'}</p>{field==='photos'&&event.photoPreviews[side]?.length?<div className="history-event-photos">{event.photoPreviews[side]!.map((url,index)=><img key={url} src={url} alt={(side==='before'?'Прежнее':'Новое')+' фото '+(index+1)} loading="lazy" className="size-20 rounded-md border bg-background object-contain"/>)}</div>:<p className="whitespace-pre-wrap break-words text-sm"><HistoryValue field={field} value={change[side]} categories={categories}/></p>}</div>)}</div></section>)}
            {event.kind==='photos_assigned'&&!changes.some(([field])=>field==='photos')&&!!event.photoPreviews.after?.length&&<div className="history-event-photos">{event.photoPreviews.after.map((url,index)=><img key={url} src={url} alt={'Назначенное фото '+(index+1)} loading="lazy" className="size-20 rounded-md border bg-background object-contain"/>)}</div>}
            {event.context.selected_match&&<p className="text-sm">Фото выбрано из <Link className="underline underline-offset-4" href={'/admin/products/'+event.context.selected_match.product_id+'/edit'}>карточки № {event.context.selected_match.product_id}</Link>.</p>}
        </div></CollapsibleContent>
    </Collapsible>;
}
export type HistoryLoadState = {loading:boolean;error:string;filter:string;onRetry:()=>void};
export type ProductHistoryProps = {product:{id:number;name:string};events:{data:Event[];total:number;current_page:number;last_page:number;prev_page_url:string|null;next_page_url:string|null};filter:string;categories:Record<string,string>};
export function ProductHistoryContent({product,events,filter='all',categories,baseUrl=`/admin/products/${product.id}/history`,embedded=false,onNavigate,loadState}:ProductHistoryProps & {baseUrl?:string;embedded?:boolean;onNavigate?:(filter:string,page:number)=>void;loadState?:HistoryLoadState}) {
    return <div className="admin-surface">
        <div className="product-history-filters mb-2 overflow-x-auto"><Tabs value={loadState?.filter??filter} onValueChange={value=>onNavigate?onNavigate(value,1):router.get(baseUrl,{filter:value,...(embedded?{tab:'history'}:{})},{preserveScroll:true})}><TabsList aria-label="Тип изменений">{filters.map(([key,label])=><TabsTrigger key={key} value={key}>{label}</TabsTrigger>)}</TabsList></Tabs></div>
        <div className="product-history-results" aria-busy={loadState?.loading}><div style={loadState?.loading||loadState?.error?{visibility:'hidden'}:undefined}>
            {!events.data.length?<Empty className="mt-4 border-solid"><EmptyHeader><EmptyMedia><History/></EmptyMedia><EmptyTitle>{filter==='all'?'История изменений пока не накоплена':'Таких изменений пока нет'}</EmptyTitle><EmptyDescription>{filter==='all'?'Здесь появятся обновления из прайсов и правки сотрудников.':'Выберите другой тип изменений или вернитесь ко всей истории.'}</EmptyDescription></EmptyHeader>{filter!=='all'&&<Button variant="outline" asChild><Link href={baseUrl+(embedded?'?tab=history':'')} onClick={event=>{if(onNavigate){event.preventDefault();onNavigate('all',1);}}}>Все изменения</Link></Button>}</Empty>:<><p className="history-event-count mt-4 text-xs text-muted-foreground">Событий: {events.total}</p><div className="history-events divide-y">{events.data.map(event=><EventRow key={event.id} event={event} categories={categories}/>)}</div></>}
            {events.last_page>1&&<nav aria-label="Страницы истории" className="mt-4 flex items-center justify-between border-t pt-4"><Button variant="outline" disabled={!events.prev_page_url} asChild={!!events.prev_page_url}>{events.prev_page_url?<Link href={events.prev_page_url} onClick={event=>{if(onNavigate){event.preventDefault();onNavigate(filter,events.current_page-1);}}}>Назад</Link>:'Назад'}</Button><span className="text-xs text-muted-foreground">{events.current_page} из {events.last_page}</span><Button variant="outline" disabled={!events.next_page_url} asChild={!!events.next_page_url}>{events.next_page_url?<Link href={events.next_page_url} onClick={event=>{if(onNavigate){event.preventDefault();onNavigate(filter,events.current_page+1);}}}>Далее</Link>:'Далее'}</Button></nav>}
        </div>{loadState?.loading&&<div role="status" className="catalog-history-load-state"><LoaderCircle aria-hidden="true" className="size-5 motion-safe:animate-spin"/><span>Обновляю историю…</span></div>}{loadState?.error&&!loadState.loading&&<div role="alert" className="catalog-history-load-state"><p>{loadState.error}</p><Button variant="outline" onClick={loadState.onRetry}>Повторить загрузку</Button></div>}</div>
    </div>;
}
export default function ProductHistory(props:ProductHistoryProps) {
    return <AdminLayout title="История изменений" description={`${props.product.name} · № ${props.product.id}`} back={{href:`/admin/products/${props.product.id}/edit`,label:'К карточке'}}><ProductHistoryContent {...props}/></AdminLayout>;
}
