import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { ExternalLink, LoaderCircle } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { historyDate } from './product-price-sources';

type Source = {id:number;url:string;title:string;status:string;scope:string|null;discovered_at:string|null;fetched_at:string|null;verified_at:string|null;expires_at:string|null;verified_identifier:string|null;excerpt:string};
type Generation = {id:string;status:string;sent_at:string|null;source_ids:number[]};
type Payload = {enabled:boolean;product_id?:number;sources:Source[];next_page_url?:string|null;generations?:Generation[]};
const statusLabels:Record<string,string>={found:'Найдено помощником',read:'Прочитано',read_failed:'Не удалось прочитать',confirmed:'Подтверждён',stale:'Нужна повторная проверка',identity_changed:'Товар изменился'};
const generationLabels:Record<string,string>={prepared:'Подготовлено',local_only:'Подготовлено локально',pending:'Ожидает выполнения',started:'Выполняется',sent:'Передано',succeeded:'Завершено',failed:'Ошибка генерации',cancelled:'Отменено'};
function safeLink(value:string) {try {const url=new URL(value);return ['https:','http:'].includes(url.protocol)?url.href:null;}catch{return null;}}
export function ProductKnowledge({productId}:{productId:number}) {
    const [data,setData]=useState<Payload|null>(null),[loading,setLoading]=useState(true),[error,setError]=useState(''),[attempt,setAttempt]=useState(0),[visible,setVisible]=useState(3);
    const controller=useRef<AbortController|null>(null);
    const endpoint='/admin/products/'+productId+'/knowledge';
    async function load(next?:string) {
        controller.current?.abort();const request=new AbortController();controller.current=request;setLoading(true);setError('');
        try {const url=next?new URL(next,window.location.origin):new URL(endpoint,window.location.origin);if(url.origin!==window.location.origin||url.pathname!==endpoint)throw new Error('Invalid pagination');
            const response=await axios.get<Payload>(url.href,{signal:request.signal,timeout:15000});const result=response.data;
            if(request.signal.aborted)return;if((result.enabled&&result.product_id!==productId)||!Array.isArray(result.sources))throw new Error('Invalid response');
            setData(previous=>next&&previous?{...result,sources:[...previous.sources,...result.sources.filter(row=>!previous.sources.some(old=>old.id===row.id))]}:result);if(next)setVisible(count=>count+20);
        }catch(failure){if(!request.signal.aborted&&!axios.isCancel(failure))setError('Не удалось загрузить источники ИИ.');}finally{if(!request.signal.aborted)setLoading(false);}
    }
    useEffect(()=>{setData(null);setVisible(3);void load();return()=>controller.current?.abort();},[productId,attempt]);
    const sent=(data?.generations??[]).filter(row=>!!row.sent_at);
    return <section className="catalog-knowledge" aria-label="Источники ИИ"><h2>Внешние источники</h2>
        {!data&&loading&&<p role="status" className="catalog-knowledge-state"><LoaderCircle className="size-4 motion-safe:animate-spin" aria-hidden="true"/>Загружаю источники…</p>}
        {error&&<div role="alert" className="catalog-knowledge-state"><p>{error}</p><Button type="button" variant="outline" onClick={()=>data?.next_page_url?void load(data.next_page_url):setAttempt(value=>value+1)}>Повторить</Button></div>}
        {data&&!data.enabled&&<p className="catalog-knowledge-state">Реестр источников сейчас отключён.</p>}
        {data?.enabled&&!data.sources.length&&<div className="catalog-knowledge-empty"><p className="catalog-knowledge-state">Для этого товара внешние источники пока не сохранены.</p><p className="catalog-knowledge-note">Ссылки в переписке могут отсутствовать в реестре. Их наличие не подтверждает использование в генерации.</p></div>}
        {data?.enabled&&data.sources.slice(0,visible).map(source=>{const href=safeLink(source.url),generation=sent.find(row=>row.source_ids.includes(source.id));return <article className="catalog-knowledge-source" key={source.id}>
            {href?<a href={href} target="_blank" rel="noopener noreferrer"><span>{source.title||new URL(href).hostname}<ExternalLink aria-hidden="true" className="size-3"/></span><small className="catalog-knowledge-url">{href}</small></a>:<p>{source.title||'Источник'}</p>}
            <div className="catalog-knowledge-badges"><Badge variant="outline" data-catalog-status={source.status==='confirmed'?'recent':['stale','identity_changed','read_failed'].includes(source.status)?'stale':'unknown'}>{statusLabels[source.status]??'Статус не определён'}</Badge></div>
            <dl><div><dt>Найдено помощником</dt><dd>{source.discovered_at?historyDate(source.discovered_at):'Дата не указана'}</dd></div>{source.fetched_at&&<div><dt>Прочитано</dt><dd>{historyDate(source.fetched_at)}</dd></div>}{source.verified_at&&<div><dt>Проверен</dt><dd>{historyDate(source.verified_at)}</dd></div>}{source.expires_at&&<div><dt>Срок актуальности</dt><dd>{historyDate(source.expires_at)}</dd></div>}{source.verified_identifier&&<div><dt>Артикул проверки</dt><dd>{source.verified_identifier}</dd></div>}</dl>
            {!!source.excerpt&&<details><summary>Что помощник прочитал</summary><p>{source.excerpt}</p></details>}
            <div className="catalog-knowledge-use">{generation?<><p>Материал передан при создании описания · {historyDate(generation.sent_at!)}</p><p className="catalog-knowledge-note">Статус: {generationLabels[generation.status]??'не определён'}. Передача не означает, что каждое утверждение итогового текста взято с этой страницы.</p></>:<p className="catalog-knowledge-note">Передача этого источника в доступных записях генерации не зафиксирована.</p>}</div>
        </article>;})}
        {data&&visible<data.sources.length&&<Button type="button" variant="outline" onClick={()=>setVisible(data.sources.length)}>Показать остальные источники ({data.sources.length-visible})</Button>}
        {data?.next_page_url&&visible>=data.sources.length&&<Button type="button" variant="outline" disabled={loading} onClick={()=>void load(data.next_page_url!)}>{loading?'Загружаю…':'Показать ещё источники'}</Button>}
        {!!data?.generations?.length&&<details className="catalog-knowledge-generations"><summary>Генерации описания · {data.generations.length}</summary><ul>{data.generations.map(row=><li key={row.id} data-generation-id={row.id}><span>{row.sent_at?historyDate(row.sent_at):'Передача не зафиксирована'}</span><span>{generationLabels[row.status]??'Статус не определён'}</span><span>{row.sent_at?'Источников передано':'Источников подготовлено'}: {row.source_ids.length}</span></li>)}</ul></details>}
    </section>;
}
