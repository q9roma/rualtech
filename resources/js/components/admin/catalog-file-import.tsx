import { ImportPublication } from '@/components/admin/import-publication';
import { getImportTransfer, subscribeImportTransfers, startImportTransfer, updateImportTransfer, finishImportTransfer, cancelImportTransfer } from '@/lib/catalog-import-transfer';
import { pluralRu } from '@/lib/russian-plural';
import { difference } from '@/lib/catalog-price-difference';
import { DropdownMenu, DropdownMenuTrigger, DropdownMenuPortal, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog';
import { Accordion, AccordionItem, AccordionTrigger, AccordionContent } from '@/components/ui/accordion';
import { formatCurrency } from '@/lib/format-currency';
import { Badge } from '@/components/ui/badge';
import { explainImportIssue } from '@/lib/catalog-import-issues';
import { IMPORT_WORKFLOW_LAYOUT } from '@/lib/catalog-import-layout';
import { includedBrands, toggleIncludedBrand } from '@/lib/catalog-brand-selection';
import { createPortal } from 'react-dom';
import { Paperclip, FileSpreadsheet, X, LoaderCircle, ArrowUpRight, Check, Bot, ChevronRight, Search, ListChecks, Ellipsis, Trash2, Archive, ArrowUp, ArrowDown, RefreshCw } from 'lucide-react';
import { useEffect, useState, useRef, useSyncExternalStore, type RefObject } from 'react';
import axios from 'axios';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { InputGroup, InputGroupAddon, InputGroupInput, InputGroupButton } from '@/components/ui/input-group';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/components/ui/tabs';
import { Checkbox } from '@/components/ui/checkbox';
import { Calendar } from '@/components/ui/calendar';
import { ru } from 'react-day-picker/locale';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { ScrollArea, ScrollBar } from '@/components/ui/scroll-area';

export type ImportSession={occupied:boolean;import_id:string|null;can_upload_new:boolean;can_retry_upload:boolean;status:string;legacy_multiple:boolean;new_conversation_required:boolean};
type BrandStatus = {name:string;catalog_status:'existing'|'not_found'|'ambiguous';will_appear_in_catalog?:boolean;planned_new_products?:number};
type Detail = {row:number;name:string;sku:string;operation:string;changes:Record<string,{before:unknown;after:unknown}>;issues:string[]};
export type Import = {mapping_report?:{explanation:string;questions?:string[];retry?:boolean;rows?:number;held?:number;mapping?:Record<string,number|null>};import_session?:ImportSession;id:string;selection_version?:string;name:string;price_date:string|null;pending_brand?:string|null;selection_error?:string|null;error?:string|null;safety?:{blocked:string[];warnings:string[];token:string}|null;date_source?:string;status:string;categories:{name:string;count:number;catalog_status?:'existing'|'new'|'ambiguous';catalog_category_id?:number|null}[];brands:string[];available_brands?:{name:string;count:number}[];category_scope_total?:number;selected_scope_total?:number;selection_notice?:string|null;brand_catalog?:BrandStatus[];selected:string[];selected_brands:string[];total:number;token?:string;warning?:string;preview?:{summary:Record<string,number>;details:Detail[];brands?:BrandStatus[]};inspection?:{sheets:{name:string;sample:string[][];columns:number}[]};suggestion?:{sheet:string;header_row:number;mapping:Record<string,number|null>;explanation:string};taxonomy:{id:number;name:string;section:string}[]};
const labels:Record<string,string>={created_drafts:'Новые черновики',updated:'Обновятся',existing_untouched:'Без изменений',held:'На проверку',excluded:'Исключены',request_only:'Под запрос',stock_cleared_missing:'Обнуление отсутствующих'};
const fields:Record<string,string>={name:'Название',sku:'Артикул',brand:'Бренд',price:'Цена',currency:'Валюта',availability:'Наличие',stock_free:'Свободно',stock_transit:'Транзит',category:'Исходная категория'};

function changeValue(detail:Detail,field:string,value:unknown,side:'before'|'after') {
    // The import validates RUB; a changed currency carries the previous currency explicitly.
    return field==='price'?formatCurrency(value,String(detail.changes.currency?.[side]??'RUB')):String(value??'Нет');
}
function productCount(count:number) {return `${count.toLocaleString('ru-RU')} ${pluralRu(count,['товар','товара','товаров'])}`;}
function PriceDirection({detail}:{detail:Detail}) {
    const price=detail.changes.price;if(!price)return null;
    if(detail.changes.currency&&detail.changes.currency.before!==detail.changes.currency.after)return null;
    const result=difference('price',price.before==null?null:String(price.before),price.after==null?null:String(price.after));
    if(result.kind!=='up'&&result.kind!=='down')return null;
    const Icon=result.kind==='up'?ArrowUp:ArrowDown;
    return <span className={result.kind==='up'?'inline-flex text-emerald-700 dark:text-emerald-400':'inline-flex text-red-700 dark:text-red-400'}><Icon className="size-3.5" aria-hidden="true"/><span className="sr-only">{result.kind==='up'?'Цена выросла':'Цена снизилась'}</span></span>;
}

function ImportDate({item,busy,submit}:{item:Import;busy:boolean;submit:(action:string,body:unknown)=>void}) {
    const parse=(value:string)=>{const [year,month,day]=value.split('-').map(Number);return new Date(year,month-1,day);};
    const [selected,setSelected]=useState(parse(item.price_date??new Date().toISOString().slice(0,10)));
    useEffect(()=>setSelected(parse(item.price_date??new Date().toISOString().slice(0,10))),[item.price_date]);
    const today=parse(new Intl.DateTimeFormat('en-CA',{timeZone:'Europe/Moscow',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date()));
    const value=`${selected.getFullYear()}-${String(selected.getMonth()+1).padStart(2,'0')}-${String(selected.getDate()).padStart(2,'0')}`;
    return <section className="catalog-import-date-panel" aria-label="Выбор даты прайса"><Calendar className="catalog-import-calendar w-full" classNames={{months:"relative flex w-full flex-col gap-4",weekdays:"flex w-full",weekday:"min-w-0 flex-1 text-center text-xs text-muted-foreground",week:"mt-1 flex w-full",day:"relative min-w-0 flex-1 h-10 p-0 text-center text-sm",day_button:"h-10 w-full rounded-md text-sm font-normal hover:bg-accent focus-visible:outline-2 focus-visible:outline-ring disabled:opacity-50"}} mode="single" locale={ru} weekStartsOn={1} selected={selected} defaultMonth={selected} today={today} endMonth={today} disabled={busy||item.status==='completed'?true:{after:today}} required onSelect={setSelected}/><Button type="button" disabled={busy||value===item.price_date||item.status==='completed'||item.status==='mapping'} onClick={()=>submit('selection',{categories:item.selected,brands:item.selected_brands,price_date:value})}>{busy?<LoaderCircle aria-hidden="true" className="motion-safe:animate-spin"/>:<Check aria-hidden="true"/>}Сохранить дату</Button></section>;
}

function ImportSelect({label,value,options,disabled,onChange}:{label:string;value:string;options:{value:string;label:string}[];disabled:boolean;onChange:(value:string)=>void}) {
    return <Select value={value||'__none'} disabled={disabled} onValueChange={value=>onChange(value==='__none'?'':value)}><SelectTrigger aria-label={label} className="catalog-import-select"><SelectValue/></SelectTrigger><SelectContent position="popper" align="start" className="catalog-import-select-menu"><SelectItem value="__none">Не выбрано</SelectItem>{options.map(option=><SelectItem key={option.value} value={option.value}>{option.label}</SelectItem>)}</SelectContent></Select>;
}

export function ImportBrands({item,busy,submit}:{item:Import;busy:boolean;submit:(action:string,body:unknown)=>void}) {
    const [search,setSearch]=useState('');
    const [view,setView]=useState('all');
    const [limit,setLimit]=useState(80);
    const brandViewport=useRef<HTMLDivElement>(null);
    const brandSentinel=useRef<HTMLDivElement>(null);
    const [pendingBrand,setPendingBrand]=useState<string|null>(null);
    useEffect(()=>{if(!busy)setPendingBrand(null);},[busy]);
    useEffect(()=>{setLimit(80);if(brandViewport.current)brandViewport.current.scrollTop=0;},[search,view,item.selected.join('\0')]);
    const available=item.available_brands?.map(brand=>brand.name)??item.brands;
    const selected=new Set(includedBrands(available,item.selected_brands));
    const allIncluded=selected.size===available.length;
    const query=search.trim().toLocaleLowerCase('ru');
    const brands=available.filter(brand=>(view==='all'||!selected.has(brand))&&brand.toLocaleLowerCase('ru').includes(query));
    useEffect(()=>{const target=brandSentinel.current;const root=brandViewport.current;if(!target||!root||brands.length<=limit)return;
        const observer=new IntersectionObserver(entries=>{if(entries.some(entry=>entry.isIntersecting)){observer.disconnect();setLimit(value=>value+80);}}, {root,rootMargin:'160px'});
        observer.observe(target);return()=>observer.disconnect();
    },[limit,brands.length,search,view]);
    const disabled=busy||item.status==='completed';
    function choose(brand:string) {
        if(disabled||(selected.has(brand)&&selected.size===1))return;
        const next=toggleIncludedBrand(available,item.selected_brands,brand);
        if(next===null)return;
        setPendingBrand(brand);
        submit('selection',{categories:item.selected,brands:next});
    }
    return <section className="catalog-import-brands specification-proposal" aria-label="Отбор по брендам"><Tabs value={view} onValueChange={setView} className="catalog-import-brands-tabs-root">
        <div className="catalog-import-brands-controls">
            <div className="catalog-import-brands-heading"><div><h3>Бренды</h3></div><Button type="button" variant="ghost" size="sm" disabled={disabled||allIncluded||!available.length} aria-label="Сбросить выбор и импортировать все бренды" onClick={()=>{setPendingBrand('__reset');submit('selection',{categories:item.selected,brands:[]});}}><span className="catalog-import-control-indicator">{busy&&pendingBrand==='__reset'?<LoaderCircle aria-hidden="true" className="motion-safe:animate-spin"/>:<X aria-hidden="true"/>}</span>Сбросить</Button></div>
            <InputGroup><InputGroupAddon><Search aria-hidden="true"/></InputGroupAddon><InputGroupInput aria-label="Поиск бренда в прайсе" placeholder="Найти бренд…" value={search} onChange={event=>setSearch(event.target.value)}/>{search&&<InputGroupAddon align="inline-end"><InputGroupButton size="icon-xs" aria-label="Очистить поиск брендов" onClick={()=>setSearch('')}><X aria-hidden="true"/></InputGroupButton></InputGroupAddon>}</InputGroup>
            <TabsList className="catalog-import-brands-tabs"><TabsTrigger value="all">Все · {available.length}</TabsTrigger><TabsTrigger value="excluded">Исключённые · {available.length-selected.size}</TabsTrigger></TabsList>
        </div>
        <TabsContent value={view} className="mt-0">{brands.length>0&&<ScrollArea fadeEdges type="auto" className="catalog-import-brands-scroll" viewportRef={brandViewport} viewportProps={{tabIndex:0,"aria-label":"Список брендов прайса"}}><fieldset className="catalog-import-brands-list" disabled={disabled}><legend className="sr-only">Бренды из загруженного прайса</legend>{brands.slice(0,limit).map(brand=><label key={brand} className="specification-proposal-row catalog-import-brand-row" data-selected={selected.has(brand)}><span className="catalog-import-check-control" data-loading={busy&&pendingBrand===brand}><Checkbox checked={selected.has(brand)} disabled={disabled||(selected.has(brand)&&selected.size===1)} aria-label={selected.has(brand)&&selected.size===1?`${brand}. Единственный включённый бренд`:brand} onCheckedChange={()=>choose(brand)}/>{busy&&pendingBrand===brand&&<LoaderCircle aria-label="Сохраняю выбор бренда" className="motion-safe:animate-spin"/>}</span><span className="specification-proposal-name">{brand}</span>{item.brand_catalog?.find(entry=>entry.name===brand)?.catalog_status==='not_found'&&<Badge variant="secondary" className="catalog-import-brand-status" data-brand-status="new" title="Новый для каталога" aria-label="Новый для каталога">Новый</Badge>}{item.brand_catalog?.find(entry=>entry.name===brand)?.catalog_status==='ambiguous'&&<Badge variant="outline" className="catalog-import-brand-status">Требует сопоставления</Badge>}</label>)}</fieldset>{brands.length>limit&&<div ref={brandSentinel} className="catalog-import-brand-sentinel" aria-hidden="true"/>}</ScrollArea>}
        {!brands.length&&<div className="catalog-import-brands-empty"><p>{query?'Бренды не найдены':view==='excluded'?'Исключённых брендов нет':item.selected.length?'В выбранных категориях нет брендов':'Сначала выберите категории'}</p><small>{query?'Попробуйте другое название.':view==='excluded'?'Все бренды включены в импорт.':'Отбор по бренду недоступен.'}</small></div>}
        {(item.status==='completed'||selected.size===1)&&<p className="catalog-import-brands-help">{item.status==='completed'?'Импорт завершён.':'Для импорта нужен хотя бы один бренд.'}</p>}
        </TabsContent></Tabs>
    </section>;
}

function CategoryProducts({url,category}:{url:string;category:string}) {
    type Page={total:number;pages:number;page:number;products:{row:number;name:string;sku:string;brand:string;price:string|null;currency:string}[]};
    const [page,setPage]=useState(1);const [attempt,setAttempt]=useState(0);
    const [data,setData]=useState<Page|null>(null);const [loading,setLoading]=useState(true);const [error,setError]=useState('');
    const sentinel=useRef<HTMLDivElement>(null);
    useEffect(()=>{const root=sentinel.current?.closest<HTMLElement>('[data-slot="scroll-area-viewport"]');if(root)root.scrollTop=0;},[]);
    useEffect(()=>{const controller=new AbortController();setLoading(true);setError('');
        axios.get<Page>(url,{params:{category,page},signal:controller.signal,timeout:15000}).then(({data:next})=>{
            if(controller.signal.aborted)return;
            setData(previous=>({...next,products:page===1?next.products:Array.from(new Map([...(previous?.products??[]),...next.products].map(product=>[product.row,product])).values())}));
        }).catch(error=>{if(!axios.isCancel(error))setError('Не удалось загрузить товары из файла.');}).finally(()=>{if(!controller.signal.aborted)setLoading(false);});return()=>controller.abort();
    },[url,category,page,attempt]);
    useEffect(()=>{const target=sentinel.current;if(!target||loading||error||!data||data.page>=data.pages)return;
        const observer=new IntersectionObserver(entries=>{if(entries.some(entry=>entry.isIntersecting)){observer.disconnect();setLoading(true);setPage(data.page+1);}}, {root:target.closest('[data-slot="scroll-area-viewport"]'),rootMargin:'160px'});
        observer.observe(target);return()=>observer.disconnect();
    },[data,loading,error]);
    return <section className="catalog-import-category-products"><div className="catalog-import-field"><h3>{category}</h3><p className="catalog-import-note">Товары исходного прайса{data?` · ${productCount(data.total)}`:''}</p></div>
        {loading&&!data&&<div role="status" className="catalog-import-panel-loading"><LoaderCircle aria-hidden="true" className="motion-safe:animate-spin"/><span>Загружаю товары…</span></div>}
        {data&&<div className="catalog-import-product-list">{data.products.map(product=><article key={product.row} className="catalog-import-detail catalog-import-product-card"><p>{product.name}</p><p>{[product.brand,product.sku].filter(Boolean).join(' · ')||'Без артикула'}</p><p>{product.price===null?'Цена не указана':formatCurrency(product.price,product.currency)}</p></article>)}</div>}
        <div ref={sentinel} className="catalog-import-load-more" aria-live="polite">{error?<><p role="alert">{error}</p><Button type="button" variant="outline" onClick={()=>setAttempt(value=>value+1)}>Повторить</Button></>:data&&data.page<data.pages?<Button type="button" variant="ghost" disabled={loading} onClick={()=>{setLoading(true);setPage(data.page+1);}}>{loading?<LoaderCircle aria-hidden="true" className="motion-safe:animate-spin"/>:<ChevronRight aria-hidden="true"/>}Ещё товары</Button>:null}</div>
    </section>;
}

function Mapping({item,busy,submit}:{item:Import;busy:boolean;submit:(action:string,body:unknown)=>void}) {
    const [answer,setAnswer]=useState('');
    const report=item.mapping_report;
    return <section className="catalog-import-mapping" aria-label="Разбор прайса с помощью ИИ">
        <div className="catalog-import-field"><h3>Разбираю прайс</h3><p className="catalog-import-note">{report?.explanation??'ИИ определит колонки и подготовит товары к проверке.'}</p></div>
        {!!report?.questions?.length&&<div className="catalog-import-field"><h3>Нужно уточнить</h3><ul className="list-disc pl-5 space-y-2">{report.questions.map((question,index)=><li key={index}>{question}</li>)}</ul><label htmlFor={`mapping-answer-${item.id}`}>Ваш ответ</label><Input id={`mapping-answer-${item.id}`} value={answer} disabled={busy} placeholder="Например: цена с НДС, только склад Москва" onChange={event=>setAnswer(event.target.value)}/></div>}
        <Button type="button" disabled={busy||(!report?.retry&&!!report?.questions?.length&&!answer.trim())} onClick={()=>submit('suggest',{answer})}>{busy?'Разбираю ответ…':report?.questions?.length?'Ответить и продолжить':'Повторить разбор'}</Button>
    </section>;
}

export function ImportCard({item,busy,submit,openBrands,openCategory,openChanges,openDate,operation='',layout=IMPORT_WORKFLOW_LAYOUT}:{item:Import;busy:boolean;submit:(action:string,body:unknown)=>void;openBrands?:()=>void;openCategory?:(category:string)=>void;openChanges?:(group?:string)=>void;openDate?:()=>void;operation?:string;layout?:'vertical'|'horizontal'}) {
    const [pendingControl,setPendingControl]=useState('');
    useEffect(()=>{if(!busy)setPendingControl('');},[busy]);
    const [confirmed,setConfirmed]=useState(false);const [safetyConfirmed,setSafetyConfirmed]=useState(false);const [editing,setEditing]=useState(!item.preview);
    useEffect(()=>{if(item.status==='completed'||item.token)setEditing(false);else if(item.status==='mapping')setEditing(true);},[item.token,item.status]);
    useEffect(()=>{setConfirmed(false);setSafetyConfirmed(false);},[item.token,item.status,item.safety?.token]);
    const selection=(categories:string[],brands:string[])=>{setConfirmed(false);submit('selection',{categories,brands});};
    const availableBrands=item.available_brands?.map(brand=>brand.name)??item.brands;
    const brandCount=includedBrands(availableBrands,item.selected_brands).length;
    const availableBrandCount=availableBrands.length;
    const newBrandCount=availableBrands.filter(name=>item.brand_catalog?.some(brand=>brand.name===name&&brand.catalog_status==='not_found')).length;
    const toggle=(values:string[],value:string)=>values.includes(value)?values.filter(v=>v!==value):[...values,value];
    const done=item.status==='completed';
    const selectionContent=<>{item.mapping_report&&<div className="catalog-import-field"><h3>Отчёт о разборе</h3><p className="catalog-import-note">{item.mapping_report.explanation}</p><p className="catalog-import-note">Прочитано строк: {item.mapping_report.rows??item.total}. Требуют проверки: {item.mapping_report.held??0}.</p></div>}{([{status:'existing',title:'Добавление в текущие категории'},{status:'new',title:'Новые категории'},{status:'ambiguous',title:'Требуют сопоставления'}] as const).map(group=>{const categories=item.categories.filter(category=>(category.catalog_status??'existing')===group.status);return categories.length>0&&<div className="catalog-import-category-step" key={group.status}><div className="catalog-import-field"><h3>{group.title}</h3>{group.status!=='existing'&&<p className="catalog-import-note">Нужно сопоставление с каталогом. Новые категории автоматически не создаются; результат проверки будет показан перед применением.</p>}</div><fieldset disabled={busy||item.status==='completed'} className="catalog-import-categories specification-proposal"><legend className="sr-only">Категории для импорта</legend>{categories.map(category=><div key={category.name} className="catalog-import-category-row" data-selected={item.selected.includes(category.name)}><label className="specification-proposal-row"><span className="catalog-import-check-control" data-loading={busy&&pendingControl===category.name}><Checkbox disabled={busy||item.status==='completed'} checked={item.selected.includes(category.name)} onCheckedChange={()=>{setPendingControl(category.name);selection(toggle(item.selected,category.name),item.selected_brands);}}/>{busy&&pendingControl===category.name&&<LoaderCircle aria-label="Сохраняю выбор" className="motion-safe:animate-spin"/>}</span><span className="specification-proposal-copy"><span className="specification-proposal-name">{category.name}</span><span className="specification-proposal-value">{category.count.toLocaleString('ru-RU')} строк</span></span></label>{openCategory&&<Button type="button" variant="ghost" size="icon" aria-label={`Посмотреть товары категории «${category.name}»`} onClick={()=>openCategory(category.name)}><ArrowUpRight aria-hidden="true"/></Button>}</div>)}</fieldset></div>;})}
            
            
            {openBrands&&<Button className="specification-proposal-sources catalog-import-brand-link catalog-import-navigation" type="button" variant="ghost" disabled={busy||!item.brands.length} onClick={openBrands}><span className="catalog-import-brand-link-copy"><span>{availableBrandCount.toLocaleString('ru-RU')} {pluralRu(availableBrandCount,['бренд','бренда','брендов'])}{newBrandCount>0&&<span className="catalog-import-new-brand-count"> · {newBrandCount.toLocaleString('ru-RU')} {pluralRu(newBrandCount,['новый','новых','новых'])}</span>}</span><small>{typeof item.selected_scope_total==='number'?`${item.selected_scope_total.toLocaleString('ru-RU')} строк в выбранных категориях`:'Товары этих брендов включены в отбор'}</small></span><ChevronRight aria-hidden="true"/></Button>}
            {item.selection_notice&&<p role="status" className="catalog-import-note">Выбор брендов обновлён для выбранных категорий.</p>}
            {item.warning&&<p role="note" className="catalog-import-note catalog-import-notice">{item.warning}</p>}
            {item.status!=='completed'&&<div className="catalog-import-action"><p className="catalog-import-note">Сначала проверим изменения. Каталог пока не изменится.</p><Button type="button" disabled={busy||!item.selected.length||Boolean(item.selection_error)} onClick={()=>submit('preview',{categories:item.selected,brands:item.selected_brands})}>{busy&&operation==='preview'?<LoaderCircle aria-hidden="true" className="motion-safe:animate-spin"/>:<ArrowUpRight aria-hidden="true"/>}Показать изменения</Button></div>}</>;
    const reviewContent=item.preview?<div className="catalog-import-review specification-proposal">
        <p className="catalog-import-review-note">В выбранной области: {item.preview.summary.rows??item.preview.details.length} строк. Каждая строка учитывается один раз: новая, обновлённая, без изменений, на проверке, исключённая или под запрос. Поиск фото отдельно считает уникальные товары.</p><dl className="catalog-import-review-summary">{[{key:'updated',label:done?'Обновлены: строки':'Обновление: строки'},{key:'created_drafts',label:'Новые черновики'},{key:'new_brand_values',label:'Новые бренды'},{key:'stock_cleared_missing',label:'Обнуление остатков'},{key:'held',label:'Требуют внимания'}].filter(row=>(row.key!=='stock_cleared_missing'||Boolean(item.preview!.summary[row.key]))&&(row.key!=='new_brand_values'||typeof item.preview!.summary.new_brand_values==='number')).map(row=><div key={row.key} data-attention={row.key==='held'&&Boolean(item.preview!.summary.held)}><dt>{openChanges&&Boolean(item.preview!.summary[row.key])&&(row.key==='new_brand_values'?Boolean(item.preview!.brands?.some(brand=>brand.will_appear_in_catalog)):item.preview!.details.some(detail=>detail.operation===row.key))?<button type="button" className="catalog-import-summary-link" onClick={()=>openChanges(row.key)}>{row.label}<span className="catalog-import-summary-count">{(item.preview!.summary[row.key]??0).toLocaleString('ru-RU')}<ChevronRight aria-hidden="true"/></span></button>:row.label}</dt>{(!openChanges||!item.preview!.summary[row.key]||!(row.key==='new_brand_values'?Boolean(item.preview!.brands?.some(brand=>brand.will_appear_in_catalog)):item.preview!.details.some(detail=>detail.operation===row.key)))&&<dd>{(item.preview!.summary[row.key]??0).toLocaleString('ru-RU')}</dd>}</div>)}</dl>
        {Boolean(item.preview.summary.existing_untouched||item.preview.summary.excluded||item.preview.summary.request_only)&&<p className="catalog-import-review-note">{[['existing_untouched','Без изменений'],['excluded','Исключены'],['request_only','Под запрос']].filter(([key])=>Boolean(item.preview!.summary[key])).map(([key,label])=>`${label}: ${item.preview!.summary[key]}`).join(' · ')}</p>}
        {item.warning&&!item.safety?.warnings.length&&<p className="catalog-import-review-note" role="note">{item.warning}</p>}
        {openChanges&&<Button type="button" variant="outline" className="specification-proposal-sources catalog-import-review-details catalog-import-navigation" onClick={()=>openChanges()}><span className="catalog-import-navigation-label"><ListChecks aria-hidden="true"/>Подробности изменений</span><ChevronRight aria-hidden="true"/></Button>}
        {item.safety&&<div className="catalog-import-safety">{item.safety.blocked.map(text=><p key={text} role="alert">{text}</p>)}{item.safety.warnings.map(text=><p key={text}>{text}</p>)}</div>}
        {item.status==='ready'&&<div className="catalog-import-review-confirm">{Boolean(item.safety?.warnings.length)&&<label className="catalog-import-confirm"><Checkbox checked={safetyConfirmed} disabled={busy} onCheckedChange={value=>setSafetyConfirmed(value===true)}/><span>Я ознакомился с предупреждениями и подтверждаю применение с их учётом</span></label>}<label className="catalog-import-confirm"><Checkbox checked={confirmed} disabled={busy} onCheckedChange={value=>setConfirmed(value===true)}/><span className="catalog-import-confirm-copy"><span>Я проверил и подтверждаю изменения</span><small>Цены и остатки обновятся. Товары добавятся в каталог. Чтобы они появились на сайте, опубликуйте их отдельно.</small></span></label><Button type="button" disabled={busy||!confirmed||!item.token||Boolean(item.safety?.blocked.length)||Boolean(item.safety?.warnings.length&&!safetyConfirmed)} onClick={()=>submit('apply',{token:item.token,confirmed:true,...(safetyConfirmed&&item.safety?{safety_ack:item.safety.token}:{})})}>{busy&&operation==='apply'?<LoaderCircle aria-hidden="true" className="motion-safe:animate-spin"/>:<Check aria-hidden="true"/>}Применить изменения</Button></div>}
    </div>:null;
    const needsReview=<div className="catalog-import-action"><p className="catalog-import-note">Выбор изменён. Нужно заново проверить изменения.</p><Button type="button" disabled={busy||!item.selected.length||Boolean(item.selection_error)} onClick={()=>submit('preview',{categories:item.selected,brands:item.selected_brands})}>{busy&&operation==='preview'?<LoaderCircle aria-hidden="true" className="motion-safe:animate-spin"/>:<ArrowUpRight aria-hidden="true"/>}Проверить изменения</Button></div>;
    const completeContent=<div role="status" className="catalog-import-complete"><Check aria-hidden="true"/><div><p>{typeof item.preview?.summary.created_drafts==='number'?`Создано ${item.preview.summary.created_drafts.toLocaleString('ru-RU')} ${pluralRu(item.preview.summary.created_drafts,['карточка','карточки','карточек'])}.`:'Импорт завершён'}</p><small>Выбранные товары обработаны. Повторное применение недоступно.</small></div></div>;
    const compactSelection=<p className="catalog-import-note">{item.selected.join(', ')||'Товары не выбраны'} · {brandCount} брендов</p>;
    if(['uploading','preparing','queued','applying','failed','cancel_requested','cancelled'].includes(item.status))return <div className="catalog-import-state" role="status">{['uploading','preparing','queued','applying'].includes(item.status)&&<LoaderCircle className="motion-safe:animate-spin" aria-hidden="true"/>}<p>{({uploading:'Файл зарегистрирован. Ожидаю загрузку.',preparing:'Читаю файл и определяю товары…',queued:'Файл ожидает обработки.',applying:'Применение выполняется…',failed:item.error||'Не удалось обработать файл. Загрузите его повторно.',cancel_requested:'Отменяю обработку файла…',cancelled:'Обработка отменена.'} as Record<string,string>)[item.status]}</p></div>;
    if(layout==='vertical')return <section className="catalog-import-form" data-layout="vertical" aria-busy={busy}><ol className="catalog-import-timeline" aria-label="Этапы импорта">
        <li data-step-state={done||!editing?'complete':'current'}><span className="catalog-import-timeline-marker" aria-hidden="true">{done||!editing?<Check/>:1}</span><div className="catalog-import-timeline-content"><h3>{!done?<button type="button" disabled={busy} aria-expanded={editing} aria-controls={`import-selection-${item.id}`} onClick={()=>{setConfirmed(false);setEditing(value=>!value);}}>Выбор товаров<ChevronRight aria-hidden="true"/></button>:'Выбор товаров'}</h3><div id={`import-selection-${item.id}`} className="catalog-import-timeline-body">{item.status==='mapping'?<Mapping item={item} busy={busy} submit={submit}/>:editing&&!done?selectionContent:compactSelection}</div></div></li>
        <li data-step-state={done?'complete':!editing?'current':'upcoming'}><span className="catalog-import-timeline-marker" aria-hidden="true">{done?<Check/>:2}</span><div className="catalog-import-timeline-content"><h3>{!done?<button type="button" disabled={busy||!item.preview} aria-expanded={!editing} aria-controls={`import-review-${item.id}`} onClick={()=>{setConfirmed(false);setEditing(value=>!value);}}>Проверка<ChevronRight aria-hidden="true"/></button>:'Проверка'}</h3><div id={`import-review-${item.id}`} className="catalog-import-timeline-body">{!editing||done?(reviewContent??needsReview):<p className="catalog-import-note">{item.preview?'Предпросмотр сохранён. Изменение выбора потребует новой проверки.':item.selected.length?'Проверьте изменения после выбора товаров.':'Сначала выберите товары.'}</p>}</div></div></li>
        <li data-step-state={done?'current':'upcoming'}><span className="catalog-import-timeline-marker" aria-hidden="true">{done?<Check/>:3}</span><div className="catalog-import-timeline-content"><h3>Готово</h3><div className="catalog-import-timeline-body">{done?completeContent:<p className="catalog-import-note">После подтверждения и применения изменений.</p>}</div></div></li>
    </ol></section>;
    return <section className="catalog-import-form" data-layout="horizontal" aria-busy={busy}>{item.status==='mapping'?<Mapping item={item} busy={busy} submit={submit}/>:<><ol className="catalog-import-steps" aria-label="Этапы импорта">{['Выбор товаров','Проверка','Готово'].map((label,index)=>{
                const current=item.status==='completed'?2:editing?0:1;
                const reachable=!busy&&item.status!=='completed'&&!!item.preview&&index<2&&index!==current;
                const content=<><span className="catalog-import-step-number">{current>index?<Check aria-hidden="true"/>:index+1}</span><span>{label}</span></>;
                return <li key={label} data-step-state={index<current?'complete':index===current?'current':'upcoming'} aria-current={current===index?'step':undefined}>{reachable?<button type="button" onClick={()=>{setConfirmed(false);setEditing(index===0);}} aria-label={index===0?'Вернуться к выбору товаров':'Вернуться к проверке изменений'}>{content}</button>:<div>{content}</div>}</li>;
            })}</ol>{editing&&selectionContent}{!editing&&<>{reviewContent??needsReview}{done&&completeContent}</>}</>}</section>;
}

function ImportChanges({item,group}:{item:Import;group:string|null}) {
    const filter=group??'all';
    const details=item.preview?.details.filter(detail=>filter==='all'||detail.operation===filter)??[];
    const [limit,setLimit]=useState(50);
    const sentinel=useRef<HTMLDivElement>(null);
    useEffect(()=>{setLimit(50);const viewport=sentinel.current?.closest<HTMLElement>('[data-slot="scroll-area-viewport"]');if(viewport)viewport.scrollTop=0;},[item.preview,filter]);
    useEffect(()=>{const target=sentinel.current;if(!target||limit>=details.length)return;const observer=new IntersectionObserver(entries=>{if(entries.some(entry=>entry.isIntersecting)){observer.disconnect();setLimit(value=>value+50);}}, {root:target.closest('[data-slot="scroll-area-viewport"]'),rootMargin:'160px'});observer.observe(target);return()=>observer.disconnect();},[limit,details.length]);
    const count=filter==='new_brand_values'?(item.preview?.brands??[]).filter(brand=>brand.will_appear_in_catalog).length:details.length;
    const number=count.toLocaleString('ru-RU');
    const heading=filter==='created_drafts'?`${number} ${pluralRu(count,['новый товар','новых товара','новых товаров'])}`:filter==='new_brand_values'?`${number} ${pluralRu(count,['новый бренд','новых бренда','новых брендов'])}`:filter==='held'?`${productCount(count)} ${pluralRu(count,['требует','требуют','требуют'])} внимания`:filter==='updated'?`${number} ${pluralRu(count,['обновление товара','обновления товаров','обновлений товаров'])}`:filter==='stock_cleared_missing'?`Обнуление остатков: ${productCount(count)}`:`Изменения: ${productCount(count)}`;

    return <section className="catalog-import-changes"><h3>{heading}</h3>{!item.preview?<p role="status" className="catalog-import-note">Выбор изменён. Подготовьте новый предпросмотр в чате.</p>:<p className="catalog-import-note">{filter==='created_drafts'?<>{item.status==='completed'?'Товары добавлены в каталог. Для показа на сайте их нужно опубликовать отдельно.':'Каталог пока не изменён. После подтверждения товары добавятся в каталог; для показа на сайте их нужно опубликовать отдельно.'}</>:<>{item.status==='completed'?'Импорт завершён':'Предпросмотр, каталог ещё не изменён'}</>}</p>}
    {filter==='new_brand_values'&&<><div className="catalog-import-detail-list">{item.preview?.brands?.filter(brand=>brand.will_appear_in_catalog).map(brand=><article key={brand.name} className="catalog-import-detail catalog-import-product-card"><p>{brand.name}</p><p>Новых товаров: {brand.planned_new_products??0}</p><Badge variant="secondary" data-import-status="created_drafts" className="catalog-import-product-status">Новый бренд</Badge></article>)}</div></>}
    <div className="catalog-import-detail-list">{details.slice(0,limit).map(detail=>{
        const changes=Object.entries(detail.changes);
        const primary=changes.find(([field])=>field==='price')??changes[0];
        return <article key={detail.row} className="catalog-import-detail catalog-import-product-card"><p>{detail.name}</p><p>{detail.sku||'Без артикула'}</p><Badge variant={detail.operation==='held'?'outline':'secondary'} data-import-status={detail.operation} className="catalog-import-product-status">{detail.operation==='created_drafts'?'Новый товар':detail.operation==='updated'?'Обновление':detail.operation==='held'?'Требует внимания':labels[detail.operation]??detail.operation}</Badge>
            {detail.operation==='held'?<p className="catalog-import-product-key">{detail.issues[0]?explainImportIssue(detail.issues[0]).title:'Нужна проверка строки'}. Строка не будет применена.</p>:primary&&<p className="catalog-import-product-key">{fields[primary[0]]??primary[0]}: {changeValue(detail,primary[0],primary[1].before,'before')} → {changeValue(detail,primary[0],primary[1].after,'after')} {primary[0]==='price'&&<PriceDirection detail={detail}/>}</p>}
            {(changes.length>0||detail.issues.length>0)&&<Accordion type="single" collapsible className="catalog-import-product-disclosure"><AccordionItem value="details"><AccordionTrigger className="catalog-import-disclosure-trigger"><span>{detail.issues.length?'Причины и следующие шаги':'Показать изменения'}</span></AccordionTrigger><AccordionContent className="pb-0">
                {changes.length>0&&<p className="catalog-import-note">Строка {detail.row} исходного файла</p>}
                {changes.length>0&&<dl className="specification-proposal-comparison">{changes.map(([field,value])=><div key={field}><dt>{fields[field]??field}</dt><dd>{changeValue(detail,field,value.before,'before')} → {changeValue(detail,field,value.after,'after')} {field==='price'&&<PriceDirection detail={detail}/>}</dd></div>)}</dl>}
                {detail.issues.length>0&&<div className="catalog-import-issues">{detail.issues.map((code,index)=>{const reason=explainImportIssue(code);return <section key={`${code}/${index}`}><h4>{reason.title}</h4><p>{reason.explanation} {reason.next}</p><p className="catalog-import-diagnostic">Код: <code>{/^[a-z][a-z0-9_:-]{0,100}$/i.test(code)?code:'Неизвестная диагностика; подробности доступны ответственному за импорт.'}</code></p></section>;})}</div>}
            </AccordionContent></AccordionItem></Accordion>}
        </article>;
    })}</div><div ref={sentinel} className="catalog-import-brand-sentinel" aria-hidden="true"/></section>;
}

export function ImportMessage({onWebPhotos,publicationBase,publicationPanelTarget,publicationPanelActive,onPublicationPanelActive,onPublicationOpen,onPublicationClose,item,open,openCategory,openChanges,openDate,busy=false,submit=()=>{},error='',progress='',hideAttachment=false}:{onWebPhotos?:(ids:number[])=>void;publicationPanelTarget?:HTMLElement|null;publicationPanelActive?:boolean;onPublicationPanelActive?:(active:boolean)=>void;onPublicationOpen?:()=>void;onPublicationClose?:()=>void;publicationBase?:string;hideAttachment?:boolean;item:Import;open:()=>void;openCategory?:(category:string)=>void;openChanges?:(group?:string)=>void;openDate?:()=>void;active?:boolean;busy?:boolean;submit?:(action:string,body:unknown)=>void;error?:string;progress?:string}) {
    return <article className="catalog-import-message">
        <div className="catalog-import-message-author"><Bot aria-hidden="true"/>Помощник</div>
        {!hideAttachment&&<div className="catalog-import-attachment"><div className="catalog-file-card"><FileSpreadsheet aria-hidden="true"/><span className="catalog-file-card-copy"><strong>{item.name}</strong><small>{item.status==='mapping'?'Уточнения по прайсу':['uploading','preparing','queued','failed'].includes(item.status)?'Прайс поставщика':`Прайс поставщика · ${productCount(item.total)}`}</small></span></div><Button type="button" variant="ghost" size="sm" className="catalog-import-date-tab" disabled={busy||!openDate||!item.price_date||!['uploaded','ready','completed'].includes(item.status)} aria-label={`Дата прайса ${item.price_date?.split('-').reverse().join('.')??'Дата ещё не определена'}. Открыть календарь`} onClick={openDate}>{item.price_date?.split('-').reverse().join('.')??'Дата ещё не определена'}<ChevronRight aria-hidden="true"/></Button></div>}
        {item.pending_brand&&<p className="catalog-import-note">Ограничение бренда: {item.pending_brand}. {item.selection_error?'Уточните бренд в выборе товаров.':'Проверю после обработки файла.'}</p>}{item.selection_error&&<p role="alert" className="catalog-chat-error">{item.selection_error}</p>}
        <ImportCard item={item} busy={busy} submit={submit} openBrands={open} openCategory={openCategory} openChanges={openChanges} openDate={openDate} operation={progress}/>
        {item.status==='completed'&&publicationBase&&<ImportPublication onWebPhotos={onWebPhotos} base={publicationBase} panelTarget={publicationPanelTarget} panelActive={publicationPanelActive} onPanelActive={onPublicationPanelActive} onOpenPanel={onPublicationOpen} onClosePanel={onPublicationClose}/>}
        {error&&<p role="alert" className="catalog-chat-error">{error}</p>}
    </article>;
}

/** First-paint placeholder occupies the same composer location as the client portal. */
export function ImportContextPlaceholder({item}:{item:Import|undefined}) {
    if(!item)return null;
    return <section className="catalog-import-context" aria-label="Текущий прайс"><div className="catalog-import-context-main"><FileSpreadsheet aria-hidden="true"/><div className="catalog-import-context-copy"><p>{item.name}</p><small>{item.status==='uploading'?'Проверяю загрузку файла…':item.status==='completed'?'Импорт завершён':'Прайс поставщика'}</small></div></div></section>;
}

export function CatalogFileImport({onWebPhotos,fileInputRef,conversationId,revision,chatBusy,attachmentTarget,triggerTarget,initialImports,onHasImports,panelTarget,onOpenPanel,onClosePanel,onLoadState,onInteract,onActiveImportChange,contextTarget,onNewConversation,initialSession,onRegistryChange,contextInComposer=false}:{onWebPhotos?:(ids:number[])=>void;contextInComposer?:boolean;onRegistryChange?:()=>void;initialSession?:ImportSession;contextTarget?:HTMLElement|null;onNewConversation?:()=>void;onActiveImportChange?:(id:string|null)=>void;fileInputRef:RefObject<HTMLInputElement|null>;conversationId:string|null;revision:number;chatBusy:boolean;attachmentTarget:HTMLElement|null;triggerTarget:HTMLElement|null;initialImports?:Import[];onHasImports:(has:boolean)=>void;panelTarget:HTMLElement|null;onOpenPanel:()=>void;onClosePanel?:()=>void;onLoadState:(id:string|null,state:'loading'|'ready'|'error')=>void;onInteract:()=>void}) {
    const [items,setItems]=useState<Import[]>(initialImports??[]);const [file,setFile]=useState<File|null>(null);const [date,setDate]=useState('');const [needsDate,setNeedsDate]=useState(false);const [mutationBusy,setBusy]=useState(false);const [error,setError]=useState('');
    const transfer=useSyncExternalStore(subscribeImportTransfers,()=>getImportTransfer(conversationId),()=>null);
    const busy=mutationBusy||Boolean(transfer);
    const [operation,setOperation]=useState('');
    const [listState,setListState]=useState<'loading'|'ready'|'error'>(initialImports?'ready':'loading');
    const [attempt,setAttempt]=useState(0);
    const [datePanel,setDatePanel]=useState(false);
    const [changesPanel,setChangesPanel]=useState(false);
    const [publicationPanel,setPublicationPanel]=useState(false);
    const [changesGroup,setChangesGroup]=useState<string|null>(null);
    const [categoryPanel,setCategoryPanel]=useState<string|null>(null);
    const [activeImport,setActiveImport]=useState<string|null>(null);
    const [sessionInfo,setSessionInfo]=useState<ImportSession|undefined>(initialSession);
    const [sessionUsed,setSessionUsed]=useState(Boolean(initialSession?.occupied||initialImports?.length));
    useEffect(()=>{if(initialSession){setSessionInfo(initialSession);if(initialSession.occupied)setSessionUsed(true);}},[initialSession]);
    const [removeId,setRemoveId]=useState<string|null>(null);const [removing,setRemoving]=useState(false);
    const uploadRegistration=useRef<{id:string;reserved:boolean}|null>(null);
    const requestAction=useRef('');
    useEffect(()=>{onActiveImportChange?.(activeImport);if(activeImport)try{localStorage.setItem(`catalog-import-active:${conversationId}`,activeImport);}catch{}},[activeImport,onActiveImportChange,conversationId]);
    const requestedHandled=useRef(false);
    useEffect(()=>{if(requestedHandled.current||listState==='loading')return;const params=new URLSearchParams(window.location.search);let requested=params.get('conversation_id')===conversationId?params.get('import_id'):null;try{requested??=localStorage.getItem(`catalog-import-active:${conversationId}`);}catch{}if(requested&&items.some(item=>item.id===requested)){requestedHandled.current=true;setActiveImport(requested);if(params.get('import_id')===requested)onOpenPanel();}else if(!requested){requestedHandled.current=true;if(items.length===1)setActiveImport(items[0].id);}},[items,conversationId,listState]);
    useEffect(()=>{if(activeImport&&!items.some(item=>item.id===activeImport)){setActiveImport(null);}else if(!activeImport&&items.length===1){setActiveImport(items[0].id);}},[items,activeImport]);

    const removalItem=items.find(item=>item.id===removeId);
    const activeItem=items.find(item=>item.id===activeImport);
    const mutationVersion=useRef(0);
    const requestLock=useRef(false);
    const mutationController=useRef<AbortController|null>(null);
    const mounted=useRef(true);
    useEffect(()=>{mounted.current=true;return()=>{mounted.current=false;if(requestAction.current!=='upload')mutationController.current?.abort();};},[]);
    const initialLoad=useRef(true);
    const picker=fileInputRef;
    const retryPicker=useRef<HTMLInputElement>(null);
    const base=`/admin/assistant/conversations/${conversationId}/imports`;
    useEffect(()=>{
        if(initialLoad.current&&initialImports){initialLoad.current=false;onHasImports(initialImports.length>0);onLoadState(conversationId,'ready');return;}
        initialLoad.current=false;
        if(!conversationId){setListState('ready');onLoadState(conversationId,'ready');return;}
        const c=new AbortController();const version=mutationVersion.current;
        axios.get(base,{signal:c.signal,timeout:15000}).then(r=>{
            if(version!==mutationVersion.current||(requestLock.current&&requestAction.current!=='upload'))return;
            if(!Array.isArray(r.data.imports))throw new Error('Invalid imports');
            if(r.data.import_session){setSessionInfo(r.data.import_session);if(r.data.import_session.occupied)setSessionUsed(true);}setItems(r.data.imports);onHasImports(r.data.imports.length>0);setListState('ready');onLoadState(conversationId,'ready');
        }).catch(e=>{if(!axios.isCancel(e)){setListState('error');onLoadState(conversationId,'error');}});
        return()=>c.abort();
    },[base,revision,attempt,onLoadState,initialImports]);
    useEffect(()=>{onHasImports(items.length>0);if(items.length)setSessionUsed(true);},[items.length,onHasImports]);
    useEffect(()=>{if(!items.some(item=>['preparing','queued','applying'].includes(item.status))&&!transfer)return;const timer=window.setInterval(()=>setAttempt(value=>value+1),2500);return()=>window.clearInterval(timer);},[items,transfer]);
    async function remove(item:Import) {
        if(removing||item.status==='applying')return;setActiveImport(item.id);setRemoving(true);setError('');
        try {const {data}=await axios.delete<{status:string}>(`${base}/${item.id}`,{timeout:15000});if(!['deleted','cancel_requested','archived'].includes(data.status))throw new Error('Invalid removal response');mutationVersion.current++;if(conversationId)cancelImportTransfer(conversationId,item.id);
            if(uploadRegistration.current?.id===item.id){mutationController.current?.abort();uploadRegistration.current=null;setFile(null);setNeedsDate(false);}
            setItems(old=>old.filter(entry=>entry.id!==item.id));setSessionUsed(true);setSessionInfo(previous=>previous?{...previous,status:data.status==='archived'?'archived':'removed',can_retry_upload:false}:previous);setAttempt(value=>value+1);setRemoveId(null);if(activeImport===item.id)setActiveImport(null);
        }catch(error){setError(axios.isAxiosError(error)?error.response?.data?.message??'Не удалось удалить файл.':'Не удалось удалить файл.');if(axios.isAxiosError(error)&&error.response?.status===409)setAttempt(value=>value+1);}
        finally{setRemoving(false);}
    }
    async function send(url:string,body:unknown) {
        if(requestLock.current||(url===base&&getImportTransfer(conversationId)))return;
        requestLock.current=true;const requestVersion=++mutationVersion.current;onInteract();
        const controller=new AbortController();mutationController.current=controller;
        const action=url===base?'upload':url.split('/').pop()??'';
        const id=url===base&&body instanceof FormData?String(body.get('import_id')):url.split('/').at(-2);
        requestAction.current=action;
        if(action==='upload'&&conversationId)startImportTransfer(conversationId,{id:String(id),controller,phase:'registering',percent:null});
        if(['selection','mapping'].includes(action))setItems(items=>items.map(item=>item.id===id?{...item,preview:undefined,token:undefined,status:item.status==='mapping'?'mapping':'uploaded'}:item));
        setBusy(true);setOperation(action);setError('');
        try {
            if(action==='upload'&&body instanceof FormData){
                const registration=uploadRegistration.current!;
                if(!registration.reserved){
                    let reserved:Import;
                    try {const response=await axios.post<Import>(`${base}/reserve`,{import_id:registration.id,name:(body.get('file') as File).name},{signal:controller.signal,timeout:15000});reserved=response.data;}
                    catch(error){if(!axios.isAxiosError(error)||error.response?.status!==409)throw error;const response=await axios.get<{imports:Import[]}>(base,{signal:controller.signal});const existing=response.data.imports.find(item=>item.id===registration.id&&item.status==='uploading');if(!existing)throw error;reserved=existing;}
                    if(controller.signal.aborted)return;
                    registration.reserved=true;if(mounted.current){onRegistryChange?.();if(reserved.import_session)setSessionInfo(reserved.import_session);setItems(old=>[reserved,...old.filter(item=>item.id!==reserved.id)]);setActiveImport(reserved.id);}
                }
            }
            const current=items.find(item=>item.id===id);
            const payload=['selection','mapping','preview'].includes(action)&&body&&typeof body==='object'&&!(body instanceof FormData)?{...body,selection_version:current?.selection_version}:body;
            if(action==='upload'&&conversationId)updateImportTransfer(conversationId,controller,{phase:'uploading'});
            const {data}=await axios.post<Import>(url,payload,{timeout:240000,signal:controller.signal,...(action==='upload'&&conversationId?{onUploadProgress:(event:{loaded:number;total?:number})=>{const percent=event.total?Math.min(100,Math.round(event.loaded/event.total*100)):null;updateImportTransfer(conversationId,controller,{percent,phase:percent===100?'waiting':'uploading'});}}:{})});
            if(!mounted.current||requestVersion!==mutationVersion.current)return;
            if(['cancelled','cancel_requested'].includes(data.status)){setItems(old=>old.filter(item=>item.id!==data.id));setFile(null);uploadRegistration.current=null;return;}
            setItems(old=>old.some(item=>item.id===data.id)?old.map(item=>item.id===data.id?data:item):[data,...old]);
            if(action==='upload'){onRegistryChange?.();uploadRegistration.current=null;setActiveImport(data.id);setFile(null);if(picker.current)picker.current.value='';}
        }catch(error){
            if(!mounted.current||axios.isCancel(error))return;
            if(axios.isAxiosError(error)&&error.response?.status===409){if(error.response.data?.import_session){setSessionInfo(error.response.data.import_session);setSessionUsed(error.response.data.import_session.occupied);setError(error.response.data.message);setAttempt(value=>value+1);return;}setAttempt(value=>value+1);setItems(old=>old.map(item=>item.id===id?{...item,preview:undefined,token:undefined}:item));setError('Состояние файла изменилось. Загружаю актуальные данные; проверьте выбор перед повторным действием.');return;}
            if(axios.isAxiosError(error)&&error.response?.data?.errors?.price_date)setNeedsDate(true);
            setError(axios.isAxiosError(error)?error.response?.data?.message??'Не удалось завершить запрос. Повторите попытку.':'Ошибка запроса.');
        }finally{if(action==='upload'&&conversationId)finishImportTransfer(conversationId,controller);requestLock.current=false;requestAction.current='';if(mounted.current){setBusy(false);setOperation('');setAttempt(value=>value+1);}}
    }

    function upload(next:File,override?:string) {if(!uploadRegistration.current)uploadRegistration.current={id:crypto.randomUUID(),reserved:false};const f=new FormData();f.append('async','1');f.append('import_id',uploadRegistration.current.id);f.append('reserved','1');f.append('file',next);f.append('last_modified',String(next.lastModified));if(override)f.append('price_date',override);void send(base,f);}
    function retryFile(next:File|null) {
        if(retryPicker.current)retryPicker.current.value='';
        if(!next||!sessionInfo?.can_retry_upload||!sessionInfo.import_id||requestLock.current)return;
        if(!/\.xlsx?$/i.test(next.name)||next.size>20*1024*1024){setError('Выберите исходный Excel-файл размером до 20 МБ.');return;}
        uploadRegistration.current={id:sessionInfo.import_id,reserved:true};setFile(next);setError('');setNeedsDate(false);upload(next);
    }
    function choose(next:File|null) {
        if(!next)return;
        if(sessionUsed||uploadRegistration.current||requestLock.current){setError('В этом диалоге уже есть прайс. Для другого файла начните новый диалог.');return;}
        setFile(null);setError('');setDate('');setNeedsDate(false);if(picker.current)picker.current.value='';
        if(next&&!/\.xlsx?$/i.test(next.name)){setError('Выберите файл Excel: XLSX или XLS.');return;}
        if(next&&next.size>20*1024*1024){setError('Максимальный размер файла — 20 МБ.');return;}
        setSessionUsed(true);uploadRegistration.current={id:crypto.randomUUID(),reserved:false};setFile(next);if(next)upload(next);
    }
    return <>
        {triggerTarget&&createPortal(<><input ref={retryPicker} type="file" accept=".xlsx,.xls" className="hidden" tabIndex={-1} aria-label="Повторно загрузить исходный прайс" disabled={busy||chatBusy||!sessionInfo?.can_retry_upload} onChange={event=>retryFile(event.target.files?.[0]??null)}/><input ref={picker} disabled={busy||chatBusy||!conversationId||sessionUsed} type="file" accept=".xlsx,.xls" className="hidden" tabIndex={-1} aria-label="Выбрать Excel-прайс" onChange={e=>choose(e.target.files?.[0]??null)}/>
        <Button type="button" variant="ghost" size="icon" className="shrink-0" disabled={busy||chatBusy||!conversationId||sessionUsed} aria-label="Прикрепить Excel-прайс" title="Прикрепить Excel-прайс · XLSX, XLS до 20 МБ" onClick={()=>picker.current?.click()}>{busy&&operation==='upload'?<LoaderCircle className="motion-safe:animate-spin" aria-hidden="true"/>:<Paperclip aria-hidden="true"/>}</Button></>,triggerTarget)}
        {contextTarget&&(activeItem||file||items.length>0||sessionUsed)&&createPortal(<section className="catalog-import-context" aria-label="Текущий прайс">
            <div className="catalog-import-context-main"><FileSpreadsheet aria-hidden="true"/><button type="button" className="catalog-import-context-copy text-left" disabled={!activeItem} aria-label={activeItem?.status==='completed'?'Открыть результат импорта':'Открыть настройки текущего прайса'} onClick={()=>{setPublicationPanel(false);setDatePanel(false);setChangesPanel(false);setChangesGroup(null);setCategoryPanel(null);onOpenPanel();}}><p>{activeItem?.name??file?.name??(items.length?'Выберите прайс из истории':'Работа с прайсом завершена')}</p><small role="status">{transfer?(transfer.phase==='registering'?'Регистрирую файл…':transfer.phase==='waiting'?'Файл отправлен. Ожидаю подтверждения сервера…':`Загружаю файл${transfer.percent===null?'…':` · ${transfer.percent}%`}`):activeItem?({uploading:'Загрузка не завершена',preparing:'Обработка файла',queued:'Ожидает обработки',mapping:'Уточнения по прайсу',uploaded:'Выбор товаров',ready:'Изменения готовы к проверке',applying:'Применение изменений',completed:'Импорт завершён',failed:'Ошибка обработки'} as Record<string,string>)[activeItem.status]??activeItem.status:file?'Регистрация файла…':items.length?'Сообщение не изменит выбор без указанного файла':'Для другого прайса начните новый диалог'}</small></button>
                {busy||activeItem&&['preparing','queued','applying'].includes(activeItem.status)?<LoaderCircle aria-label="Выполняется операция с прайсом" className="motion-safe:animate-spin"/>:(file||sessionInfo?.can_retry_upload)&&<Button type="button" size="icon" variant="ghost" disabled={chatBusy||(needsDate&&!date)} aria-label={file?'Повторить загрузку исходного прайса':'Выбрать тот же файл и продолжить загрузку'} title={file?'Повторить загрузку':'Выбрать тот же исходный файл'} onClick={()=>file?upload(file,needsDate?date:undefined):retryPicker.current?.click()}><RefreshCw aria-hidden="true"/></Button>}
                <DropdownMenu><DropdownMenuTrigger asChild><Button type="button" variant="ghost" size="icon" aria-label="Действия с прайсом"><Ellipsis aria-hidden="true"/></Button></DropdownMenuTrigger><DropdownMenuPortal><DropdownMenuContent align="end">
                    {items.length>1&&<>{items.map(item=><DropdownMenuItem key={item.id} disabled={chatBusy||item.id===activeImport} onSelect={()=>setActiveImport(item.id)}>{item.id===activeImport&&<Check aria-hidden="true"/>}{item.name}</DropdownMenuItem>)}<DropdownMenuSeparator/></>}
                    {activeItem?.price_date&&<DropdownMenuItem onSelect={()=>{setPublicationPanel(false);setDatePanel(true);setChangesPanel(false);setCategoryPanel(null);onOpenPanel();}}>Дата прайса: {activeItem.price_date.split('-').reverse().join('.')}</DropdownMenuItem>}
                    
                    {activeItem&&<DropdownMenuItem disabled={removing||activeItem.status==='applying'||chatBusy} onSelect={()=>setRemoveId(activeItem.id)}>{activeItem.status==='completed'?<Archive aria-hidden="true"/>:<Trash2 aria-hidden="true"/>}{activeItem.status==='completed'?'Архивировать файл':'Удалить файл'}</DropdownMenuItem>}
                </DropdownMenuContent></DropdownMenuPortal></DropdownMenu>
            </div>
            {file&&!busy&&needsDate&&<div className="catalog-import-context-retry"><Input type="date" aria-label="Дата прайса" value={date} onChange={event=>setDate(event.target.value)}/></div>}
            {error&&<p role="alert" className="catalog-chat-error">{error}</p>}
        </section>,contextTarget)}
        <Dialog open={Boolean(removalItem)} onOpenChange={open=>{if(!open&&!removing)setRemoveId(null);}}><DialogContent className="catalog-import-removal-dialog"><DialogHeader><DialogTitle>{removalItem?.status==='completed'?'Архивировать файл?':'Удалить файл?'}</DialogTitle><DialogDescription>{removalItem?.name}. {removalItem?.status==='completed'?'Файл будет скрыт из диалога. Применённые изменения и история сохранятся.':'Обработка будет отменена, файл удалён. Товары каталога не удаляются.'} Для нового прайса начните новый диалог.</DialogDescription></DialogHeader><DialogFooter><Button type="button" variant="outline" disabled={removing} onClick={()=>setRemoveId(null)}>Отмена</Button><Button type="button" variant="destructive" disabled={removing} onClick={()=>removalItem&&void remove(removalItem)}>{removing&&<LoaderCircle className="motion-safe:animate-spin"/>}{removalItem?.status==='completed'?'Архивировать':'Удалить файл'}</Button></DialogFooter></DialogContent></Dialog>
        <div className="catalog-import-messages">
            {listState==='loading'&&<div role="status" aria-label="Загрузка файлов диалога" className="catalog-import-history-loading"><Skeleton className="h-4 w-28"/><Skeleton className="h-14 w-full"/><Skeleton className="h-4 w-3/4"/><span className="sr-only">Загружаю файлы диалога…</span></div>}
            {listState==='error'&&<div className="catalog-chat-error" role="alert"><p>Не удалось загрузить файлы диалога.</p><Button type="button" variant="outline" size="sm" onClick={()=>{setListState('loading');onLoadState(conversationId,'loading');setAttempt(value=>value+1);}}>Повторить</Button></div>}
            {items.filter(item=>!contextInComposer||!['uploading','preparing','queued','failed','cancel_requested'].includes(item.status)).map(item=><ImportMessage onWebPhotos={onWebPhotos} publicationPanelTarget={panelTarget} publicationPanelActive={publicationPanel} onPublicationPanelActive={setPublicationPanel} onPublicationOpen={onOpenPanel} onPublicationClose={onClosePanel} publicationBase={`${base}/${item.id}`} hideAttachment={contextInComposer} key={item.id} item={item} busy={busy||chatBusy} submit={(action,body)=>{setActiveImport(item.id);void send(`${base}/${item.id}/${action}`,body);}} error={contextTarget?'':item.id===activeImport&&!file?error:''} progress={item.id===activeImport&&busy?operation:''} openDate={()=>{setPublicationPanel(false);setDatePanel(true);setChangesPanel(false);setCategoryPanel(null);setActiveImport(item.id);onOpenPanel();}} openChanges={group=>{setPublicationPanel(false);setChangesGroup(group??null);setDatePanel(false);setChangesPanel(true);setCategoryPanel(null);setActiveImport(item.id);onOpenPanel();}} openCategory={category=>{setPublicationPanel(false);setDatePanel(false);setChangesPanel(false);setCategoryPanel(category);setActiveImport(item.id);onOpenPanel();}} open={()=>{setPublicationPanel(false);setDatePanel(false);setChangesPanel(false);setCategoryPanel(null);setActiveImport(item.id);onOpenPanel();}}/>)}
        </div>
        {panelTarget&&activeItem&&!publicationPanel&&createPortal(<>{datePanel?<ImportDate key={activeItem.id} item={activeItem} busy={busy||chatBusy} submit={(action,body)=>void send(`${base}/${activeItem.id}/${action}`,body)}/>:changesPanel?<ImportChanges key={`${activeItem.id}/${changesGroup}`} item={activeItem} group={changesGroup}/>:categoryPanel?<CategoryProducts key={`${activeItem.id}/${categoryPanel}`} category={categoryPanel} url={`${base}/${activeItem.id}/products`}/>:activeItem.status==='completed'?<ImportChanges key={`${activeItem.id}/result`} item={activeItem} group={null}/>:<ImportBrands key={activeItem.id} item={activeItem} busy={busy||chatBusy} submit={(action,body)=>void send(`${base}/${activeItem.id}/${action}`,body)}/>}</>,panelTarget)}

    </>;
}
