import { useEffect, useId, useRef, useState } from 'react';
import axios from 'axios';
import { Info, ChevronDown, LoaderCircle, ArrowUpRight } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Collapsible, CollapsibleTrigger, CollapsibleContent } from '@/components/ui/collapsible';
import { SourceProvider, type SourceProvenance } from '@/components/admin/source-provider';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription, SheetFooter } from '@/components/ui/sheet';
import './specification-candidates.css';

export type SpecificationRow = {
    id: string; key?: string; name: string; value: string; unit?: string | null; condition?:string|null; doubt?:string; value_status?:string;
    verification?: 'confirmed' | 'unverified'; requires_manual_acceptance?: boolean; method?:string;
    status: 'add' | 'conflict' | 'source_conflict' | 'unchanged';
    display_status?: 'add' | 'conflict' | 'source_conflict' | 'unchanged';
    current_values: string[];
    evidence: (SourceProvenance & { source_id: number | string; url: string; title: string; quote: string; fetched_at: string | null; verification?:string; source_kind?:string })[];
};
export type SpecificationProposalData = { id: string; product_id: number; version: string; revision?:number; stale?:boolean; outcome?:string; summary?:string; origin?:{conversation_id:string;draft_token:string}|null; rows: SpecificationRow[]; rejected?:{name:string;reason:string}[]; applied_at: string | null; expires_at: string | null };
type Action = 'add' | 'replace' | 'resolve';
// Display-only separation: the original value and evidence remain unchanged.
export function specificationPresentation(row: Pick<SpecificationRow, 'value' | 'condition'>) {
    const condition = row.condition?.trim();
    if (!condition) return { value: row.value, condition: null };
    const suffix = ' (' + condition + ')';
    if (row.value.endsWith(suffix) && row.value.length > suffix.length) return { value: row.value.slice(0, -suffix.length), condition };
    const normalize = (text: string) => text.toLocaleLowerCase('ru-RU').replace(/\s+/g, ' ').trim();
    const valueText=normalize(row.value), conditionText=normalize(condition);
    const included=valueText===conditionText||valueText.includes(' ('+conditionText+')')||valueText.endsWith(' '+conditionText);
    return { value: row.value, condition: included ? null : condition };
}

function sourceUrl(value: string) {
    try { const url = new URL(value); return ['http:', 'https:'].includes(url.protocol) ? url.href : undefined; } catch { return undefined; }
}

function RowEvidence({row}:{row:SpecificationRow}) {
    if(!row.evidence.length)return null;
    const content = <>
        {row.condition&&<p>Условие: {row.condition}</p>}
        <p>{row.verification==='unverified'?'Значение найдено в материале, который не проверен независимо. Сверьте цитату перед выбором.':'Сверьте характеристику и значение с цитатой.'}</p>
        {row.evidence.map((proof,index)=><div key={String(proof.source_id)+'-'+index}>
            <header className="specification-proof-heading">{sourceUrl(proof.url)?<a href={sourceUrl(proof.url)} target="_blank" rel="noopener noreferrer">{proof.title||proof.url}<ArrowUpRight aria-hidden="true"/><span className="sr-only">Открывается в новой вкладке</span></a>:<span>{proof.title||'Ручной источник'}</span>}<SourceProvider source={proof}/></header>
            <blockquote>{proof.quote}</blockquote>
        </div>)}
    </>;
    return <details className="specification-row-evidence"><summary>Источники · {row.evidence.length}</summary>{content}</details>;
}

export function SpecificationProposal({ id, productId, onSources, onRegenerate, busy=false, regenerating=false }: { id: string; productId: number; initialRows?:SpecificationRow[]; onSources:(data:SpecificationProposalData)=>void; onRegenerate?:(data:SpecificationProposalData)=>void; busy?:boolean; regenerating?:boolean }) {
    const instanceId = useId();
    const [data, setData] = useState<SpecificationProposalData | null>(null);
    const [selected, setSelected] = useState<Record<string, Action>>({});
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [blocked, setBlocked] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [attempt, setAttempt] = useState(0);
    const [review,setReview]=useState<SpecificationRow[]|null>(null);
    const [reviewChoice,setReviewChoice]=useState('');
    const lock = useRef(false);
    const endpoint = `/admin/assistant/specification-proposals/${encodeURIComponent(id)}`;
    useEffect(() => {
        const controller = new AbortController();
        setLoading(true); setError(''); setBlocked(true); setNotice('');
        axios.get<SpecificationProposalData>(endpoint, { signal: controller.signal, timeout: 15000 }).then(({ data: next }) => {
            if (next.id !== id || next.product_id !== productId || !next.version || !Array.isArray(next.rows)) throw new Error('Invalid proposal');
            if (!controller.signal.aborted) { setData(next); setBlocked(false); }
        }).catch(failure => {
            if (!controller.signal.aborted && !axios.isCancel(failure)) setError('Не удалось загрузить предложение. Проверьте доступ и повторите загрузку.');
        }).finally(() => { if (!controller.signal.aborted) setLoading(false); });
        return () => controller.abort();
    }, [endpoint, id, productId, attempt]);
    const expired = !!data?.expires_at && Date.parse(data.expires_at) <= Date.now();
    const disabled = loading || saving || busy || regenerating || blocked || !!data?.applied_at || !!data?.stale || expired;
    const selections = data?.rows.flatMap(row => {
        const action = selected[row.id];
        if((row.display_status??row.status)==='unchanged')return [];
        return (row.status === 'add' && action === 'add') || (row.status === 'conflict' && action === 'replace') || (row.status === 'source_conflict' && action === 'resolve') ? [{ id: row.id, action, manual_acceptance: !!row.requires_manual_acceptance || action === 'resolve' }] : [];
    }) ?? [];
    // Historical chat payloads are not an admission boundary. Wait for server filtering.
    const displayRows=data?.rows??[];
    const existingRows=displayRows.filter(row=>(row.display_status??row.status)==='unchanged');
    const pendingRows=displayRows.filter(row=>(row.display_status??row.status)!=='unchanged').sort((a,b)=>Number(['conflict','source_conflict'].includes(a.display_status??a.status))-Number(['conflict','source_conflict'].includes(b.display_status??b.status)));
    const existingCaption = existingRows.length
        ? pendingRows.length ? 'Некоторые характеристики уже есть в товаре' : 'Все характеристики уже есть в товаре'
        : null;
    const needsRenewal = !data?.applied_at && (!!data?.stale || expired);
    const remainingMessage = data?.applied_at && pendingRows.length ? 'Остальные строки не добавлены; для них подготовьте новое предложение.' : '';
    const statusMessage = error || (notice ? [notice, remainingMessage].filter(Boolean).join(' ') : '') || (needsRenewal
        ? expired ? 'Срок предложения истёк. Подготовьте новое предложение и выберите характеристики заново.'
            : 'Предложение устарело: изменились данные товара или правила обработки характеристик. Подготовьте новое предложение перед сохранением.'
        : remainingMessage ? `Предложение применено. ${remainingMessage}` : '');
    // Empty is a result of a successful GET, never a synonym for "not loaded yet".
    const progressMessage = regenerating
        ? data?.rows.length ? 'Подготавливаем новое предложение. Доступные характеристики остаются ниже.' : 'Подготавливаем характеристики…'
        : loading ? 'Загружаю предложение характеристик…' : null;
    const compactEmpty=!!data&&!displayRows.length&&!data.applied_at&&!loading&&!regenerating&&!statusMessage;
    const emptyMessage = data?.summary?.replace('Добавьте своё поле ниже или предоставьте исходные материалы.', 'Предоставьте дополнительные исходные материалы и подготовьте предложение заново.').replace('Можно добавить своё поле ниже.', 'Предоставьте дополнительные исходные материалы и подготовьте предложение заново.');
    const caption = compactEmpty ? null : progressMessage ?? (statusMessage ? existingCaption : existingCaption ?? (data
        ? pendingRows.length ? 'Выберите строки, которые хотите сохранить в товар.'
            : emptyMessage || 'Пригодных кандидатов нет. Предоставьте дополнительные исходные материалы и подготовьте предложение заново.'
        : null));
    async function apply() {
        if (lock.current || disabled || !data || !selections.length) return;
        lock.current = true; setSaving(true); setError('');
        try {
            const { data: result } = await axios.post<{ applied: boolean; product_id: number; applied_count: number }>(endpoint + '/apply', { version: data.version, revision:data.revision??0, selections }, { timeout: 15000 });
            if (!result.applied || result.product_id !== productId) throw new Error('Invalid response');
            setBlocked(true); setData(previous=>previous?{...previous,applied_at:new Date().toISOString(),rows:previous.rows.map(row=>selections.some(item=>item.id===row.id)?{...row,display_status:'unchanged',current_values:[row.value]}:row)}:previous); setSelected({}); setNotice(`В товар №${productId} сохранено характеристик: ${result.applied_count}.`);
        } catch (failure) {
            const status = axios.isAxiosError(failure) ? failure.response?.status : undefined;
            const serverMessage = axios.isAxiosError<{message?:string}>(failure) ? failure.response?.data?.message : undefined;
            setBlocked(true);
            setError((status === 409 || status === 422) && typeof serverMessage === 'string' && serverMessage.trim() ? serverMessage : status === 409 ? 'Товар, версия предложения или источник изменились. Подготовьте новое предложение.' : status === 422 ? 'Выбор не принят. Обновите предложение и проверьте выбранные строки.' : status === 403 || status === 404 ? 'Предложение недоступно или недостаточно прав.' : 'Не удалось подтвердить сохранение. Проверьте состояние предложения перед новой попыткой.');
        } finally { lock.current = false; setSaving(false); }
    }
    function toggle(row: SpecificationRow) {
        if (disabled || !['add', 'conflict', 'source_conflict'].includes(row.status)) return;
        setSelected(previous => {
            const next = { ...previous };
            if (next[row.id]) delete next[row.id];
            else {
                for (const other of data?.rows ?? []) if ((row.key && other.key === row.key) || other.name === row.name) delete next[other.id];
                next[row.id] = row.status === 'source_conflict' ? 'resolve' : row.status === 'conflict' ? 'replace' : 'add';
            }
            return next;
        });
    }
    return <section className="catalog-chat-draft specification-proposal admin-type" data-empty={compactEmpty} data-specification-proposal={id} aria-label={`Предложения характеристик товара №${productId}`} aria-busy={loading || saving || regenerating}>
        <header className="specification-proposal-heading"><h3>{compactEmpty?'Новых характеристик не найдено':'Характеристики'}{(loading||regenerating)&&<LoaderCircle className="size-4 motion-safe:animate-spin" aria-hidden="true"/>}</h3>{caption&&<p role={progressMessage?'status':undefined}>{caption}</p>}{statusMessage&&<p role={error?'alert':'status'}>{statusMessage}</p>}</header>
        {pendingRows.length>0&&<div className="specification-proposal-list">{pendingRows.map(row => {
            const status=row.display_status??row.status;
            const included = !!selected[row.id];
            const presentation = specificationPresentation(row);
            if (status === 'add') {
                const checkboxId = `specification-${instanceId}-${row.id}`;
                return <div key={row.id} className="specification-proposal-row specification-candidate-row specification-selectable-row" data-selected={included} data-disabled={disabled}>
                    <label className="specification-row-select" htmlFor={checkboxId}>
                        <span className="specification-candidate-body">
                            <span className="specification-proposal-copy"><span data-admin-text="heading" className="specification-proposal-name">{row.name}</span><span data-admin-text="body" className="specification-proposal-value">{presentation.value}</span></span>
                            {row.verification==='unverified'&&row.method!=='manual'&&<span className="specification-candidate-provenance">Не проверено</span>}
                            {presentation.condition&&<span data-admin-text="meta" className="specification-candidate-provenance">{presentation.condition}</span>}
                        </span>
                        <Checkbox id={checkboxId} checked={included} disabled={disabled} onCheckedChange={()=>toggle(row)} aria-label={`${row.name}: ${row.value}`}/>
                    </label>
                    <Button type="button" variant="ghost" size="icon" className="specification-details-trigger" aria-label={'Подробнее: '+row.name} title="Подробнее" onClick={()=>{if(data)onSources({...data,rows:[row],rejected:[]});}}><Info aria-hidden="true"/></Button>
                </div>;
            }
            const alternatives=status==='source_conflict'?pendingRows.filter(other=>(other.display_status??other.status)==='source_conflict' && (row.key ? other.key===row.key : other.name===row.name)):[row];
            if(alternatives[0].id!==row.id)return null;
            const chosen=alternatives.find(option=>selected[option.id]);
            return <div key={row.id} className="specification-proposal-row specification-candidate-row" data-selected={!!chosen}>
                <div className="specification-candidate-body"><div className="specification-proposal-copy"><span className="specification-proposal-name">{row.name}</span><span className="specification-proposal-value">{chosen?.value??(status==='conflict'?row.value:alternatives.length+' значения')}</span></div></div>
                <Button type="button" variant="outline" disabled={disabled} onClick={()=>{setReview(alternatives);setReviewChoice(chosen?.id??'');}}>{chosen?'Изменить выбор':status==='conflict'?'Сравнить и выбрать':'Выбрать значение'}</Button>
            </div>;
        })}</div>}
        {!!existingRows.length&&<section className="specification-existing"><dl>{existingRows.map(row=><div key={row.id}><dt>{row.name}</dt><dd>{row.current_values.length?row.current_values.join('; '):row.value}</dd></div>)}</dl></section>}
        {!data?.applied_at&&pendingRows.some(row=>row.requires_manual_acceptance||row.status==='source_conflict')&&<p className="specification-candidate-notice">Сохранятся только выбранные значения. Непроверенные значения вы принимаете вручную.</p>}
        {((data&&(!data.applied_at||pendingRows.length>0))||!!error)&&<footer className="specification-proposal-footer">{!data?.applied_at&&!needsRenewal&&pendingRows.length>0&&<Button type="button" disabled={disabled || !selections.length} onClick={apply}>{saving ? 'Сохраняю…' : `Сохранить в товар · ${selections.length}`}</Button>}{data && (!data.applied_at || pendingRows.length>0) && (onRegenerate && data.origin ? <Button type="button" variant="outline" disabled={busy||saving||loading||regenerating} onClick={()=>onRegenerate(data)}>{regenerating?<><LoaderCircle className="size-4 motion-safe:animate-spin" aria-hidden="true"/>Подготавливаем…</>:"Подготовить заново"}</Button> : <span className="specification-proposal-hint">Запросите новые характеристики у помощника.</span>)}{error && <Button type="button" variant="ghost" disabled={saving || loading} onClick={() => setAttempt(value => value + 1)}>Проверить состояние</Button>}</footer>}
        <Sheet open={!!review} onOpenChange={open=>{if(!open)setReview(null);}}>
            <SheetContent side="right" className="specification-proposal specification-choice-panel w-full sm:max-w-lg">
                <SheetHeader><SheetTitle>{review?.[0]?.name??'Выбор значения'}</SheetTitle><SheetDescription>Выберите значение. В товар оно попадёт после сохранения выбранных строк.</SheetDescription></SheetHeader>
                <div className="specification-choice-options">
                    {review?.map(option=><div key={option.id} className="specification-alternative">
                        <label><input type="radio" name={id+'-review'} checked={reviewChoice===option.id} disabled={disabled} onChange={()=>setReviewChoice(option.id)} aria-label={option.name+': '+option.value}/><span>{option.value}</span></label>
                        <p className="specification-candidate-provenance">{option.evidence.map(proof=>proof.title||proof.url||'Материал поставщика').filter((title,index,list)=>list.indexOf(title)===index).join(' · ')}</p>
                        <RowEvidence row={option}/>
                    </div>)}
                    <label className="specification-skip"><input type="radio" name={id+'-review'} checked={!reviewChoice} disabled={disabled} onChange={()=>setReviewChoice('')}/>{review?.[0]?.current_values.length?'Оставить в товаре: '+review[0].current_values.join('; '):'Пропустить поле'}</label>
                </div>
                <SheetFooter><Button type="button" disabled={disabled} onClick={()=>{setSelected(previous=>{const next={...previous};for(const option of review??[])delete next[option.id];const choice=review?.find(option=>option.id===reviewChoice);if(choice)next[choice.id]=choice.status==='source_conflict'?'resolve':'replace';return next;});setReview(null);}}>Применить выбор</Button><Button type="button" variant="outline" onClick={()=>setReview(null)}>Отмена</Button></SheetFooter>
            </SheetContent>
        </Sheet>
    </section>;
}

export function SpecificationSources({data}:{data:SpecificationProposalData}) {
    return <div className="specification-proposal-evidence admin-type">
        {data.rows.map(row=>{
            const presentation=specificationPresentation(row);
            return <section key={row.id} className="specification-evidence-group admin-copy-stack">
                <div className="specification-source-heading admin-copy-group">
                    <h3 data-admin-text="heading">{row.name}</h3>
                    <p data-admin-text="body">{presentation.value}</p>
                    {presentation.condition&&<p data-admin-text="prose">{presentation.condition}</p>}
                    {row.doubt&&<p data-admin-text="prose">{row.doubt}</p>}
                    {row.method==='manual'?<p data-admin-text="meta">Без внешнего источника</p>:row.verification==='unverified'&&<p data-admin-text="prose">Значение не проверено независимо. Сверьте его с цитатами перед выбором.</p>}
                </div>
                {row.evidence.map((source,index)=>{
                    const href=sourceUrl(source.url);
                    const url=href?new URL(href):null;
                    const urlTitle=!source.title||source.title===source.url||source.title.startsWith('http')||!!url&&source.title.startsWith(url.hostname+'/');
                    const label=url&&urlTitle?url.hostname+(/\.pdf$/i.test(url.pathname)?' · PDF':''):source.title||'Исходный материал';
                    const fetched=source.fetched_at?new Date(source.fetched_at):null;
                    const validDate=fetched&&!Number.isNaN(fetched.getTime());
                    return <article key={source.source_id+'-'+index} className="specification-source-card admin-copy-stack" aria-label={'Источник '+(index+1)}>
                        {source.quote?<blockquote data-admin-text="prose" className="specification-source-excerpt">{source.quote}</blockquote>:<p data-admin-text="meta">Цитата не сохранена.</p>}
                        <div className="admin-copy-group">
                            <div className="specification-proof-heading">
                                {href?<a data-admin-text="action" className="specification-source-link" href={href} target="_blank" rel="noopener noreferrer">{label}<ArrowUpRight aria-hidden="true"/><span className="sr-only">Открывается в новой вкладке</span></a>:<span data-admin-text="meta">{label}</span>}
                                <SourceProvider source={source}/>
                            </div>
                            <p data-admin-text="meta">{source.verification==='confirmed'?'Материал подтверждён':source.verification==='unverified'?'Материал не проверен независимо':'Проверка материала не указана'}{validDate&&<> · Получен <time dateTime={source.fetched_at!}>{fetched.toLocaleDateString('ru-RU')}</time></>}</p>
                            {source.url&&<Collapsible className="specification-source-address"><CollapsibleTrigger asChild><Button type="button" variant="ghost" className="specification-address-trigger"><span>Адрес источника</span><ChevronDown aria-hidden="true"/></Button></CollapsibleTrigger><CollapsibleContent className="specification-address-content"><div className="admin-copy-group">{source.title&&source.title!==label&&source.title!==source.url&&<p data-admin-text="meta">{source.title}</p>}<p data-admin-text="meta" className="specification-source-url">{source.url}</p>{validDate&&<p data-admin-text="meta">Получен: <time dateTime={source.fetched_at!}>{fetched.toLocaleString('ru-RU')}</time></p>}</div></CollapsibleContent></Collapsible>}
                        </div>
                    </article>;
                })}
            </section>;
        })}
        {!!data.rejected?.length&&<details className="specification-source-quotes"><summary data-admin-text="action">Почему часть сведений не включена</summary><ul>{data.rejected.map((row,index)=><li data-admin-text="prose" key={index}>{row.name} — {row.reason==='unsupported_attribute'?'пока не поддерживается':'значение требует уточнения'}</li>)}</ul></details>}
    </div>;
}
