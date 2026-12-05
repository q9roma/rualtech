import { CHAT_PHOTOS_ENABLED } from '@/lib/catalog-chat-features';
import { ImportPhotoResults } from '@/components/admin/import-photo-results';
import { pluralRu } from '@/lib/russian-plural';
import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/components/ui/accordion';
import { ScrollArea } from '@/components/ui/scroll-area';
import { LoaderCircle, ArrowUpRight } from 'lucide-react';
import { createPortal } from 'react-dom';
type Operation={id:string;status:'running'|'completed'|'failed';action:'photos'|'publish';result?:{url?:string;unpublished?:number;published_count?:number};error?:string};
type Selection={all:boolean;ids:number[]};
type Row={id:number;name:string;sku:string;brand:string;category:string;selected:boolean};
type Page={rows:Row[];page:number;pages:number;total:number;eligible:number;unpublished:number;blocked:number;selected:number;matched:number;matched_selected:number;selection:Selection;token:string;categories:{id:number;name:string;section:string|null;total:number;selected:number}[]};
export function ImportPublication({base,panelTarget,panelActive,onPanelActive,onOpenPanel,onClosePanel,onWebPhotos}:{onWebPhotos?:(ids:number[])=>void;base:string;panelTarget?:HTMLElement|null;panelActive?:boolean;onPanelActive?:(active:boolean)=>void;onOpenPanel?:()=>void;onClosePanel?:()=>void}) {
    const [count,setCount]=useState<number|null>(null),[mode,setMode]=useState<'photos'|'publish'|null>(null);
    const [selection,setSelection]=useState<Selection>({all:true,ids:[]}),[data,setData]=useState<Page|null>(null);
    const [search,setSearch]=useState(''),[searchInput,setSearchInput]=useState(''),[category,setCategory]=useState(''),[view,setView]=useState('all'),[page,setPage]=useState(1);
    const [confirm,setConfirm]=useState(false),[loading,setLoading]=useState(false),[busy,setBusy]=useState(false),[error,setError]=useState(''),[notice,setNotice]=useState(''),[refresh,setRefresh]=useState(0),[photoUrl,setPhotoUrl]=useState('');
    const locked=useRef(false),request=useRef<AbortController|null>(null),sequence=useRef(0),monitor=useRef<AbortController|null>(null);
    useEffect(()=>{const c=new AbortController();axios.get<{unpublished:number;operation?:Operation}>(`${base}/publication`,{params:{compact:1},signal:c.signal,timeout:15000}).then(r=>{setCount(r.data.unpublished);if(r.data.operation?.status==='running'&&(CHAT_PHOTOS_ENABLED||r.data.operation.action==='publish'))void watch(r.data.operation);else if(CHAT_PHOTOS_ENABLED&&r.data.operation?.action==='photos'&&r.data.operation.result?.url)setPhotoUrl(r.data.operation.result.url);}).catch(e=>{if(!axios.isCancel(e))setError('Не удалось проверить новые карточки.');});return()=>{c.abort();request.current?.abort();monitor.current?.abort();};},[base,refresh]);
    useEffect(()=>{const timer=setTimeout(()=>{setSearch(searchInput);setPage(1);},300);return()=>clearTimeout(timer);},[searchInput]);
    async function load(operation?:'select_matching'|'deselect_matching',categoryOverride?:string) {
        if(!mode)return null;request.current?.abort();const controller=new AbortController();request.current=controller;const version=++sequence.current;setLoading(true);setError('');
        try{const {data:next}=await axios.post<Page>(`${base}/publication/selection`,{mode,selection,search:categoryOverride!==undefined?'':search,category:categoryOverride??category,page,view,operation},{signal:controller.signal,timeout:30000});
            if(version!==sequence.current||controller.signal.aborted)return null;setData(next);setCount(next.unpublished);if(operation)setSelection(next.selection);return next;
        }catch(e){if(!axios.isCancel(e)&&version===sequence.current)setError(axios.isAxiosError(e)?e.response?.data?.message??'Не удалось загрузить товары. Попробуйте ещё раз.':'Не удалось загрузить товары. Попробуйте ещё раз.');return null;}
        finally{if(version===sequence.current)setLoading(false);}
    }
    useEffect(()=>{if(mode)void load();return()=>request.current?.abort();},[base,mode,search,category,view,page,JSON.stringify(selection)]);
    function open(next:'photos'|'publish') {if(busy||(!CHAT_PHOTOS_ENABLED&&next==='photos'))return;setMode(next);setSelection({all:true,ids:[]});setData(null);setSearch('');setSearchInput('');setCategory('');setView('all');setPage(1);setConfirm(true);setNotice('');setError('');onPanelActive?.(false);}
    function toggle(id:number,checked:boolean){setSelection(old=>({all:old.all,ids:old.all?(checked?old.ids.filter(value=>value!==id):[...old.ids,id]):checked?[...old.ids,id]:old.ids.filter(value=>value!==id)}));}
    function completed(result:Operation['result'],action:'photos'|'publish') {
        if(action==='photos'){setPhotoUrl(result?.url??'');setNotice('');}
        else{if(result?.unpublished!==undefined)setCount(result.unpublished);setNotice(`Опубликовано ${result?.published_count??0} ${pluralRu(result?.published_count??0,['товар','товара','товаров'])}.`);}
        setMode(null);setConfirm(false);onPanelActive?.(false);
    }
    async function watch(operation:Operation) {
        monitor.current?.abort();const controller=new AbortController();monitor.current=controller;setBusy(true);
        try{let state=operation;while(state.status==='running'&&!controller.signal.aborted){
            const response=await axios.get<Operation>(`${base}/publication/operations/${state.id}`,{signal:controller.signal,timeout:15000});state=response.data;
            if(state.status==='running')await new Promise(resolve=>setTimeout(resolve,1500));
        }if(controller.signal.aborted)return;if(state.status==='failed')throw new Error(state.error??'Действие не завершено.');completed(state.result,state.action);}
        catch(e){if(!controller.signal.aborted){setError(e instanceof Error?e.message:'Не удалось проверить результат. Обновите список.');setConfirm(false);}}
        finally{if(!controller.signal.aborted)setBusy(false);}
    }
    async function execute(){
        if(locked.current||!data||!mode||!confirm||!data.selected||loading||error)return;locked.current=true;setBusy(true);setError('');
        try{const response=await axios.post(`${base}/${mode==='photos'?'photos':'publication'}`,{confirmed:true,token:data.token,selection,async:true},{timeout:15000});
            if(response.data.operation)await watch(response.data.operation);else completed(response.data,mode);
        }catch(e){setError(axios.isAxiosError(e)?e.response?.data?.message??'Результат пока не подтверждён. Обновите список перед повтором.':'Не удалось выполнить действие.');setConfirm(false);}
        finally{locked.current=false;setBusy(false);}
    }
    const disabled=busy||loading;
    return <section className="mt-4 space-y-3 text-sm" aria-label="Новые карточки после импорта">
        {!CHAT_PHOTOS_ENABLED&&<div className="space-y-2"><p>Добавьте фотографии в разделе работы с прайсами.</p><Button asChild><a href={`/admin/catalog-prices/${base.split('/').pop()}?section=photos`} target="_blank" rel="noopener noreferrer">Добавить фотографии</a></Button></div>}
        {!!count&&!mode&&!busy&&!photoUrl&&<>{CHAT_PHOTOS_ENABLED&&<p>Добавим фотографии?</p>}<div className="flex flex-wrap gap-2">{CHAT_PHOTOS_ENABLED&&!photoUrl&&<Button type="button" onClick={()=>open('photos')}>Найти фотографии</Button>}<Button type="button" variant={photoUrl?'outline':'ghost'} onClick={()=>open('publish')}>Опубликовать без фото</Button></div></>}
        {count===null&&!error&&<p className="text-muted-foreground">Проверяю новые карточки…</p>}
        {mode&&!busy&&<div className="catalog-import-chat-decision space-y-3"><div className="flex flex-wrap items-start justify-between gap-3"><div><h3 className="font-semibold">{mode==='photos'?'Найти фотографии':`Опубликовать ${data?.selected??0} ${pluralRu(data?.selected??0,['товар','товара','товаров'])}?`}</h3><p>{loading?'Проверяю выбор…':`Выбрано ${data?.selected.toLocaleString('ru-RU')??0} из ${data?.eligible.toLocaleString('ru-RU')??0} доступных товаров.`}</p></div><Button type="button" variant="outline" disabled={disabled||!data} onClick={()=>{onPanelActive?.(true);onOpenPanel?.();}}>Уточнить выбор</Button></div>
        {data&&<><div className="flex flex-wrap gap-x-5 gap-y-2">{data.categories.filter(group=>group.selected>0).slice(0,6).map(group=><p key={group.id}><span>{group.name}</span><span className="ml-2 text-muted-foreground">{group.selected.toLocaleString('ru-RU')}</span></p>)}</div>{data.categories.filter(group=>group.selected>0).length>6&&<p className="text-xs text-muted-foreground">И ещё {data.categories.filter(group=>group.selected>0).length-6} категорий — в подробном выборе.</p>}{mode==='publish'&&data.blocked>0&&<p className="text-muted-foreground">Не готовы к публикации: {data.blocked}. Они не включены в выбор.</p>}</>}
        <p className="text-[var(--admin-text-prose-color)]">{mode==='photos'?'После подтверждения начнётся поиск для выбранных товаров. Найденные фото появятся здесь для проверки.':'После подтверждения выбранные карточки станут видны на сайте. Фотографии добавлять необязательно.'}</p>
        <div className="flex flex-wrap gap-2"><Button type="button" disabled={disabled||!data?.selected||!!error} onClick={()=>void execute()}>{mode==='photos'?'Подтвердить поиск':'Опубликовать'}</Button><Button type="button" variant="ghost" disabled={disabled} onClick={()=>{setMode(null);onPanelActive?.(false);}}>Отмена</Button></div></div>}
        {busy&&<p role="status" className="flex items-center gap-2"><LoaderCircle className="size-4 motion-safe:animate-spin"/>{mode==='publish'?'Публикую выбранные карточки…':'Подготавливаю поиск фотографий…'} Можно продолжать переписку.</p>}
        {notice&&<p role="status">{notice}</p>}
        {CHAT_PHOTOS_ENABLED&&photoUrl&&<ImportPhotoResults base={base} panelTarget={panelTarget} panelActive={panelActive&&!mode} onOpenPanel={()=>{setMode(null);onPanelActive?.(true);onOpenPanel?.();}} onClosePanel={()=>{onPanelActive?.(false);onClosePanel?.();}} onWebPhotos={onWebPhotos}/>}
        {photoUrl&&!!count&&!mode&&!busy&&<Button type="button" variant="outline" onClick={()=>open('publish')}>Перейти к публикации</Button>}
        {error&&<div role="alert"><p className="text-destructive">{error}</p><Button type="button" variant="outline" disabled={busy} onClick={()=>{if(mode){setConfirm(true);void load();}else{setError('');setRefresh(value=>value+1);}}}>Обновить список</Button></div>}
        {panelTarget&&panelActive&&mode&&createPortal(<section className="catalog-import-release" aria-label={mode==='photos'?'Поиск фотографий':'Публикация без фото'}>
            <div className="catalog-import-release-heading"><h3>Уточнить выбор товаров</h3><p>Выбор сохраняется при поиске и смене страницы. Подтверждение действия — в переписке.</p></div>
            <ScrollArea className="catalog-import-release-scroll" viewportProps={{tabIndex:0,'aria-label':'Выбор товаров после импорта'}}><div className="catalog-import-release-content">
            {<><Input aria-label="Поиск товаров для обработки" placeholder="Название, артикул или бренд" value={searchInput} disabled={busy} onChange={event=>setSearchInput(event.target.value)}/>
            <Select value={view} disabled={busy} onValueChange={value=>{setView(value);setPage(1);}}><SelectTrigger className="w-full" aria-label="Показать товары"><SelectValue/></SelectTrigger><SelectContent><SelectItem value="all">Все доступные</SelectItem><SelectItem value="selected">Только выбранные</SelectItem><SelectItem value="unselected">Не выбраны</SelectItem></SelectContent></Select>
            <Accordion type="single" collapsible><AccordionItem value="categories"><AccordionTrigger>Категории · {data?.categories.length??0}</AccordionTrigger><AccordionContent><div className="space-y-2"><Button type="button" variant="ghost" disabled={busy} onClick={()=>{setCategory('');setPage(1);}}>Все категории · {data?.eligible??0}</Button>{data?.categories.map(group=><div key={group.id} className="flex items-center gap-3"><Checkbox disabled={disabled} aria-label={`Выбрать категорию ${group.name}`} checked={group.selected===group.total?true:group.selected?'indeterminate':false} onCheckedChange={value=>void load(value?'select_matching':'deselect_matching',String(group.id))}/><Button type="button" variant="ghost" className="h-auto min-w-0 flex-1 justify-between whitespace-normal text-left" disabled={busy} onClick={()=>{setCategory(String(group.id));setPage(1);}}><span>{group.name}<span className="block text-xs text-muted-foreground">{group.section}</span></span><span className="shrink-0">{group.selected}/{group.total}</span></Button></div>)}</div></AccordionContent></AccordionItem></Accordion>
            {category&&<Button type="button" variant="outline" disabled={busy} onClick={()=>{setCategory('');setPage(1);}}>{data?.categories.find(group=>String(group.id)===category)?.name??'Категория'} · Сбросить</Button>}
            <label className="flex items-start gap-3"><Checkbox disabled={disabled} checked={data?.selected===data?.eligible&&!!data?.eligible?true:data?.selected?'indeterminate':false} onCheckedChange={value=>setSelection({all:!!value,ids:[]})}/><span>Все доступные товары файла · {data?.eligible??0}</span></label>
            {(search||category)&&<div className="space-y-2"><p className="text-xs text-muted-foreground">По поиску и категории: {data?.matched??0}. Действие охватывает все страницы.</p><div className="flex flex-wrap gap-2"><Button type="button" size="sm" variant="outline" disabled={disabled||!data?.matched} onClick={()=>void load('select_matching')}>Выбрать найденные</Button><Button type="button" size="sm" variant="outline" disabled={disabled||!data?.matched} onClick={()=>void load('deselect_matching')}>Снять выбор с найденных</Button></div></div>}
            {mode==='publish'&&!!data?.blocked&&<p className="text-sm text-muted-foreground">Требуют заполнения или проверки: {data.blocked}. Они не включены в публикацию.</p>}</>}
            {loading&&<p role="status" className="flex items-center gap-2"><LoaderCircle className="size-4 motion-safe:animate-spin"/>Загружаю товары…</p>}
            {error&&<div role="alert"><p className="text-destructive">{error}</p><Button type="button" variant="outline" disabled={busy} onClick={()=>void load()}>Обновить список</Button></div>}
            {data&&!loading&&<><p className="text-xs text-muted-foreground">Показано {data.rows.length} из {data.total.toLocaleString('ru-RU')}</p>{!data.rows.length&&<p>По этим условиям товаров нет.</p>}<div className="divide-y">{data.rows.map(row=><div key={row.id} className="flex items-start gap-3 py-3"><Checkbox aria-label={`Выбрать ${row.name}`} disabled={disabled} checked={row.selected} onCheckedChange={value=>toggle(row.id,!!value)}/><div className="min-w-0 flex-1"><p className="break-words">{row.name}</p><p className="text-xs text-muted-foreground">{row.sku} · {row.category}</p></div><Button type="button" variant="ghost" size="icon" asChild><a href={`/admin/products/${row.id}/edit`} target="_blank" rel="noopener noreferrer" aria-label={`Открыть карточку ${row.name}`}><ArrowUpRight className="size-4"/></a></Button></div>)}</div><div className="flex items-center justify-between gap-2"><Button type="button" variant="outline" size="sm" disabled={disabled||data.page<=1} onClick={()=>setPage(data.page-1)}>Назад</Button><span className="text-xs text-muted-foreground">{data.page} / {data.pages}</span><Button type="button" variant="outline" size="sm" disabled={disabled||data.page>=data.pages} onClick={()=>setPage(data.page+1)}>Далее</Button></div></>}
            </div></ScrollArea>
            <footer className="catalog-import-release-footer"><p role="status">Выбрано: {data?.selected.toLocaleString('ru-RU')??'…'} из {data?.eligible.toLocaleString('ru-RU')??'…'}</p><Button type="button" variant="outline" disabled={disabled} onClick={()=>{onPanelActive?.(false);onClosePanel?.();}}>Вернуться к подтверждению в чате</Button></footer>
        </section>,panelTarget)}
    </section>;
}
