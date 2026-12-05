import { useEffect, useRef, useState, type ReactNode } from 'react';
import axios from 'axios';
import { ArrowUpRight, Check, LoaderCircle, RefreshCw, Search } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { ScrollArea } from '@/components/ui/scroll-area';
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { ExistingProductDescription } from '@/components/admin/existing-product-description';

type Filter = 'missing' | 'supplier' | 'ready' | 'processing';
type Item = { id:number; name:string; sku:string|null; origin:'none'|'supplier'|'own'; existing_description:string; status:string; draft_token:string|null; error:string|null; url:string };
type Page = { conversation_id:string; items:Item[]; cursor:number|null; has_more:boolean; queue:{pending:number;ready:number;failed:number} };
const labels:Record<Filter,string> = {missing:'Без описания',supplier:'Описание поставщика',ready:'С описанием',processing:'Очередь и ошибки'};
export function DescriptionBacklogPanel({conversationId,available,detail,onChanged,onOpenDraft}:{conversationId:string;available:boolean;detail?:ReactNode;onChanged:()=>void;onOpenDraft:(token:string)=>void}) {
    const [filter,setFilter]=useState<Filter>('missing');
    const [search,setSearch]=useState('');
    const [query,setQuery]=useState('');
    const [data,setData]=useState<Page|null>(null);
    const [error,setError]=useState('');
    const [loading,setLoading]=useState(false);
    const [preparing,setPreparing]=useState<number[]>([]);
    const [revision,setRevision]=useState(0);
    const [cursor,setCursor]=useState<number|null>(null);
    const change=useRef(onChanged);change.current=onChanged;
    const previous=useRef('');
    useEffect(()=>{const timer=setTimeout(()=>{setQuery(search.trim());setCursor(null);},250);return()=>clearTimeout(timer);},[search]);
    useEffect(()=>{
        const controller=new AbortController();setLoading(true);setError('');
        axios.post(`/admin/assistant/conversations/${conversationId}/description-backlog/resume`,{}, {signal:controller.signal,timeout:15000}).then(()=>axios.get<Page>(`/admin/assistant/conversations/${conversationId}/description-backlog`,{params:{filter,search:query,cursor},signal:controller.signal,timeout:15000})).then(({data:page})=>{
            if(page.conversation_id!==conversationId)return;
            const fingerprint=JSON.stringify(page.queue);
            if(previous.current && previous.current!==fingerprint)change.current();
            previous.current=fingerprint;
            setData(old=>cursor&&old?{...page,items:[...old.items,...page.items.filter(item=>!old.items.some(existing=>existing.id===item.id))]}:page);
        }).catch(failure=>{if(!axios.isCancel(failure))setError('Не удалось загрузить бэклог. Повторите загрузку.');}).finally(()=>{if(!controller.signal.aborted)setLoading(false);});
        return()=>controller.abort();
    },[conversationId,filter,query,cursor,revision]);
    useEffect(()=>{
        if(!data?.queue.pending)return;
        const timer=setInterval(()=>{setCursor(null);setRevision(value=>value+1);},5000);
        return()=>clearInterval(timer);
    },[data?.queue.pending]);
    async function prepare(item:Item) {
        if(preparing.includes(item.id))return;
        setPreparing(ids=>[...ids,item.id]);setError('');
        try {
            await axios.post(`/admin/assistant/conversations/${conversationId}/description-backlog/${item.id}`,{}, {timeout:15000});
            setCursor(null);setRevision(value=>value+1);change.current();
        } catch(failure) {setError(axios.isAxiosError<{message?:string}>(failure)?failure.response?.data?.message||'Не удалось поставить товар в очередь.':'Не удалось поставить товар в очередь.');}
        finally{setPreparing(ids=>ids.filter(id=>id!==item.id));}
    }
    return <aside className="catalog-product-panel description-backlog-panel admin-type" aria-label="Бэклог описаний">
        <header style={{padding:16}}><div className="admin-copy-group"><h2 data-admin-text="panel-title">Бэклог описаний</h2><p data-admin-text="meta">Подготовка карточек в этом чате</p></div></header>
        {detail&&<div className="description-backlog-detail">{detail}</div>}
        <div className="description-backlog-list" hidden={!!detail}>
        <div className="border-b p-4 space-y-3">
            <Select value={filter} onValueChange={(value:Filter)=>{setFilter(value);setCursor(null);setData(null);}}><SelectTrigger className="w-full" aria-label="Статус описания"><SelectValue/></SelectTrigger><SelectContent>{Object.entries(labels).map(([value,label])=><SelectItem key={value} value={value}>{label}</SelectItem>)}</SelectContent></Select>
            <InputGroup><InputGroupAddon><Search/></InputGroupAddon><InputGroupInput aria-label="Поиск товаров в бэклоге" placeholder="Название или артикул" value={search} onChange={event=>setSearch(event.target.value)}/></InputGroup>
            {data&&<p data-admin-text="meta" aria-live="polite">В очереди: {data.queue.pending} · Готово в чате: {data.queue.ready}{data.queue.failed>0&&` · Ошибки: ${data.queue.failed}`}</p>}
        </div>
        <div className="catalog-product-panel-content"><ScrollArea className="catalog-product-panel-body" viewportProps={{tabIndex:0,'aria-label':'Карточки бэклога'}}><div aria-busy={loading}>
            {error&&<div className="p-4 space-y-2" role="alert"><p data-admin-text="body">{error}</p><Button variant="outline" onClick={()=>setRevision(value=>value+1)}>Повторить загрузку</Button></div>}
            {!error&&!data&&loading&&<p className="p-4" data-admin-text="body" role="status">Загружаем товары…</p>}
            {!error&&data&&!data.items.length&&<p className="p-4" data-admin-text="body">В этой группе пока нет товаров.</p>}
            {data?.items.map(item=>{
                const pending=preparing.includes(item.id)||['queued','running'].includes(item.status);
                return <article key={item.id} className="border-b p-4 space-y-3 last:border-b-0">
                    <div className="admin-copy-group"><h3 data-admin-text="heading" className="break-words">{item.name}</h3><p data-admin-text="meta">{item.sku||`№ ${item.id}`}</p></div>
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <span data-admin-text="meta">{item.draft_token?'Черновик готов':item.status==='running'?'Готовится':pending?'В очереди':item.status==='failed'?'Ошибка подготовки':item.origin==='own'?'Сохранено в товаре':item.origin==='supplier'?'Текст поставщика':'Без описания'}</span>
                        {item.draft_token?<Button variant="outline" onClick={()=>onOpenDraft(item.draft_token!)}><Check/>К черновику</Button>:<Button variant="outline" disabled={!available||pending} onClick={()=>void prepare(item)}>{pending?<LoaderCircle className="motion-safe:animate-spin"/>:item.status==='failed'?<RefreshCw/>:null}{pending?'В очереди':item.status==='failed'?'Повторить':item.origin==='none'?'Подготовить':'Переработать'}</Button>}
                    </div>
                    {item.error&&<p data-admin-text="prose">{item.error}</p>}
                    <ExistingProductDescription text={item.existing_description} origin={item.origin}/>
                    <a href={item.url} className="inline-flex min-h-11 items-center gap-1" data-admin-text="action" target="_blank" rel="noreferrer">Карточка товара<ArrowUpRight className="size-4"/></a>
                </article>;
            })}
            {data?.has_more&&<div className="p-4"><Button variant="outline" disabled={loading} onClick={()=>setCursor(data.cursor)}>Показать ещё</Button></div>}
        </div></ScrollArea></div>
        </div>
    </aside>;
}
