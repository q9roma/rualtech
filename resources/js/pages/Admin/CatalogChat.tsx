import { ExistingProductDescription } from '@/components/admin/existing-product-description';
import { DescriptionBacklogPanel } from '@/components/admin/description-backlog-panel';
import { SourceProvider, type SourceProvenance } from '@/components/admin/source-provider';
import { CatalogConversationApiUsage, type ConversationApiUsage } from '@/components/admin/catalog-conversation-api-usage';
import { providerProgressText } from '@/lib/catalog-provider-progress';
import { useCatalogExecutionClock } from '@/hooks/use-catalog-execution-clock';
import { acceptExecutionTiming, captureExecutionTiming, type ExecutionTiming } from '@/lib/catalog-execution-clock';
import { DescriptionConfidence, DescriptionReviewContent, descriptionNotice, type DescriptionReview, type ClaimAssessment } from '@/components/admin/description-confidence';
import { CHAT_PHOTOS_ENABLED } from '@/lib/catalog-chat-features';
import { CatalogApiUsage, type ApiUsage } from '@/components/admin/catalog-api-usage';
import { WebPhotoRequest } from '@/components/admin/web-photo-request';
import { CatalogConversationOutline } from '@/components/admin/catalog-conversation-outline';
import { requestConversationDeletion, conversationDeletionError } from '@/lib/catalog-conversation-delete';
import { readPending, writePending, submissionPersisted, type PendingSubmission } from '@/lib/catalog-pending';
import { sourceStatusLabel } from '@/lib/catalog-source-status';
import { CatalogFileImport, ImportContextPlaceholder, type Import, type ImportSession } from '@/components/admin/catalog-file-import';
import { SpecificationProposal, SpecificationSources, type SpecificationProposalData, type SpecificationRow } from '@/components/admin/specification-proposal';
import { productCardPresentation } from '@/lib/catalog-card-presentation';
import { acceptHistorySnapshot } from '@/lib/catalog-history';
import { CatalogExecutionClient } from '@/lib/catalog-execution';
import { ChatNavigation, readChatDraft, writeChatDraft } from '@/lib/catalog-chat-session';
import { useCallback, useEffect, useLayoutEffect, useRef, useState, lazy, Suspense, type FormEvent, type CSSProperties } from 'react';
import { Link } from '@inertiajs/react';
import axios from 'axios';
import { ArrowDown, ArrowUp, Bot, FilePenLine, Info, CircleAlert, LoaderCircle, MessageSquarePlus, MessagesSquare, Search, Trash2, MessageSquare, ArrowUpRight, MoreHorizontal, X, Plus, Check, Quote, Copy, Square } from 'lucide-react';
import AdminLayout from '@/layouts/admin-layout';
import { Button } from '@/components/ui/button';
import { ScrollArea } from '@/components/ui/scroll-area';
import { Badge } from '@/components/ui/badge';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription, SheetTrigger } from '@/components/ui/sheet';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog';
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput, InputGroupTextarea } from '@/components/ui/input-group';
import { DropdownMenu, DropdownMenuTrigger, DropdownMenuPortal, DropdownMenuContent, DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { ProductCard as CatalogProductCard } from '@/components/storefront/product-card';
import type { Product as CatalogProduct } from '@/types/catalog';
import { ProductPlaceholder } from '@/components/storefront/product-placeholder';
import { ProgressiveProductImage } from '@/components/storefront/progressive-product-image';
import { productImage } from '@/lib/product-image';
import type { AdminFormProps } from './Form';
const EmbeddedProductForm=lazy(()=>import('./Form'));

type Product = {existing_description?:string;draft_token?:string;description_origin?:string;id:number;name:string;url:string;brand:string|null;sku:string|null;price:string|null;currency:string|null;availability:string|null;stock_free:string|null;stock_transit:string|null;has_description:boolean;image?:string|null;images?:string[];imagePreviews?:Record<string,string>;imageBackgrounds?:Record<string,string>;category?:string|null;categoryTone?:CatalogProduct['categoryTone']};
type Source = SourceProvenance & {url:string;title:string;match?:string;quote?:string;identity_only?:boolean;read_status?:string;rejection?:string};
type Card = {product_id?:number;draft_token?:string;choices?:string[];total?:number;route?:string;limitations?:string[];applied_filters?:Record<string,unknown>;counts?:{read_pages:number;confirmed_sources:number;identity_only_sources:number};pagination?:{next_url:string|null};proposal_id?:string;version?:string;rows?:SpecificationRow[];kind:'draft_choice'|'web_photo_request'|'specification_proposal'|'products'|'product'|'draft'|'insufficient_data'|'sources'|'report';sources?:Source[];products?:Product[];product?:Product;limited?:boolean;note?:string;specifications?:{name:string;value:string}[];description?:string;draft?:string;notice?:string;assessment?:ClaimAssessment|null;confidence?:number|null;uncertain?:string[];url?:string;missing?:string[]};
type Conversation = {type?:'general'|'description_backlog';result_event?:"description"|"specifications"|null;execution?:{id:string;conversation_id:string;status:string;terminal:boolean;message:string}|null;activity?:{kind:string;status:string;message?:string|null}|null;id:string;title:string;created_at?:string;updated_at:string;message_version?:string|null};
type QuotedContext = {text:string;turn_index:number;role:'user'|'assistant';conversation_id:string};
type Turn = {user:string;answer:string;cards:Card[];attachments?:Product[];quoted_context?:QuotedContext;api_usage?:ApiUsage;execution_id?:string;answered_at?:string};
function replyClock(iso?:string):string|null {
    if(!iso)return null;
    const date=new Date(iso);if(Number.isNaN(date.getTime()))return null;
    return date.toLocaleTimeString('ru-RU',{hour:'2-digit',minute:'2-digit',hour12:false});
}
type ChatPayload = {conversation_api_usage?:ConversationApiUsage;imports?:Import[];import_session?:ImportSession;turns:Turn[];conversationId:string;conversations:Conversation[]};

// Adapt the chat contract to the existing catalog card; no second product renderer.
function ProductCard({product,index,onSelect,selected,onPreview,onWebPhotos,showDescription=true}:{showDescription?:boolean;onWebPhotos?:(ids:number[])=>void;product:Product;index?:number;onSelect:(product:Product)=>void;selected:boolean;onPreview?:(product:Product)=>void}) {
    const price=Number(product.price);
    const item:CatalogProduct={...product,category:product.category??null,formattedPrice:Number.isFinite(price)&&price>0?price.toLocaleString('ru-RU')+' '+(product.currency==='RUB'?'₽':product.currency||'валюта не указана'):'По запросу'};
    return <div className="catalog-chat-result space-y-3"><div className="catalog-chat-result-label"><span>{index!==undefined?'Товар '+(index+1)+' · ':''}№ {product.id}</span><span>{product.has_description?'Описание заполнено':product.description_origin==='supplier'?'Есть описание поставщика':'Без описания'}</span></div><CatalogProductCard product={item} variant="standard" onPreview={onPreview?()=>onPreview(product):undefined} action={<div className="catalog-result-actions"><Button type="button" variant={selected?'secondary':'default'} aria-pressed={selected} onClick={()=>onSelect(product)}>{selected?<Check aria-hidden="true"/>:<Plus aria-hidden="true"/>}{selected?'Прикреплён':product.has_description||product.description_origin==='supplier'?'В сообщение':'Подготовить описание'}</Button>{CHAT_PHOTOS_ENABLED&&<Button type="button" variant="outline" onClick={()=>onWebPhotos?.([product.id])}>Найти фотографии</Button>}<Button variant="outline" size="icon" asChild><Link href={product.url} aria-label={'Открыть карточку: '+product.name}><ArrowUpRight aria-hidden="true"/></Link></Button></div>}/>{showDescription&&<ExistingProductDescription text={product.existing_description} origin={product.description_origin}/>}</div>;
}
function AttachmentCover({product}:{product:Product}) {
    const [failed,setFailed]=useState(false);const source=product.image||product.images?.[0];
    return <span className="catalog-attachment-cover">{source&&!failed?<ProgressiveProductImage src={productImage(source,'thumb')} preview={product.imagePreviews?.[source]} background={product.imageBackgrounds?.[source]} alt="" onError={()=>setFailed(true)}/>:<ProductPlaceholder brand={product.brand} category={product.category??null}/>}</span>;
}
export function showAssistantAnswer(answer:string,cards:Card[]):boolean {
    return !!answer && !(cards.some(card=>card.kind==='specification_proposal'&&card.proposal_id) && /^Пригодных (?:характеристик|значений|кандидатов) не найдено\.(?: (?:Предоставьте дополнительные исходные материалы|Можно добавить своё поле вручную)\.)? Товар не изменён\.$/u.test(answer.trim()) && !cards.some(card=>!['specification_proposal','product','sources'].includes(card.kind)));
}
function ToolCard({card,products,showProduct,onSelect,selectedIds,onMore,busy,onApplied,onPreview,onSpecifications,onSources,onWebPhotos,onReview,specificationsBusy=false}:{specificationsBusy?:boolean;onReview:(review:DescriptionReview|null)=>void;onWebPhotos:(ids:number[])=>void;card:Card;onSources:(data:SpecificationProposalData,product?:Product)=>void;onSpecifications:(card:Card)=>void;products?:Product[];showProduct:boolean;onSelect:(product:Product)=>void;selectedIds:number[];onMore:(url:string)=>void;busy:boolean;onApplied:(id:number)=>void;onPreview:(product:Product)=>void}) {
    return <div className="space-y-3">
        {CHAT_PHOTOS_ENABLED&&card.kind==='web_photo_request'&&card.url&&<WebPhotoRequest key={card.url} url={card.url}/>}
        {CHAT_PHOTOS_ENABLED&&!!products?.length&&products.length>1&&<Button variant="outline" disabled={busy} onClick={()=>onWebPhotos(products.map(p=>p.id))}>Выбрать товары для поиска фотографий</Button>}
        {card.kind==='sources'&&card.counts&&<p className="text-xs text-muted-foreground">Прочитано уникальных страниц: {card.counts.read_pages}. Источников с подтверждёнными сведениями: {Math.max(0,card.counts.confirmed_sources-card.counts.identity_only_sources)}. Только идентификатор: {card.counts.identity_only_sources}.</p>}
        {card.sources?.map(source=><article key={source.url} className="rounded-xl border p-4 text-sm"><div className="flex items-start justify-between gap-3"><a href={source.url} target="_blank" rel="noreferrer" className="min-w-0 break-words font-medium underline underline-offset-4">{source.title||source.url}</a><SourceProvider source={source}/></div>{source.match&&<p className="mt-2 text-xs text-muted-foreground">{sourceStatusLabel(source)}</p>}{source.quote&&<blockquote className="mt-3 border-l-2 pl-3 text-sm text-muted-foreground">{source.quote}</blockquote>}</article>)}
        {!!products?.length&&<div className="catalog-chat-results-list">{products.map((product,index)=><ProductCard product={product} index={index} key={product.id} onSelect={onSelect} selected={selectedIds.includes(product.id)} onPreview={onPreview} onWebPhotos={onWebPhotos}/>)}</div>}
        {card.kind==='products'&&card.total!==undefined&&<p className="text-sm leading-5">Найдено доступных карточек: {card.total}.</p>}
        {card.limitations?.map((note,i)=><p key={i} className="text-xs leading-4 text-muted-foreground">{note}</p>)}
        {card.route&&<Button variant="outline" asChild><Link href={card.route}>Открыть раздел</Link></Button>}
        {card.kind==='products'&&!card.products?.length&&<div className="rounded-xl border border-dashed p-4 text-sm"><p className="font-medium">Подходящих товаров не найдено</p><p className="mt-1 text-muted-foreground">Уточните название, бренд или артикул.</p></div>}
        {showProduct&&card.product&&<ProductCard showDescription={!card.draft&&!card.description} product={card.product} onSelect={onSelect} selected={selectedIds.includes(card.product.id)} onPreview={onPreview} onWebPhotos={onWebPhotos}/>}
        {!!card.specifications?.length&&<dl className="catalog-chat-specs overflow-hidden rounded-lg text-sm">{card.specifications.map((row,index)=><div key={index}><dt className="text-muted-foreground">{row.name}</dt><dd>{row.value}</dd></div>)}</dl>}
        {card.description&&!card.draft&&(card.kind==='product'?<ExistingProductDescription text={card.product?.existing_description||card.description} origin={card.product?.description_origin||'own'}/>:<div className="whitespace-pre-wrap text-sm leading-6">{card.description}</div>)}
        {card.kind==='specification_proposal'&&card.proposal_id&&card.product&&<SpecificationProposal key={card.proposal_id} id={card.proposal_id} productId={card.product.id} initialRows={card.rows} busy={busy} regenerating={specificationsBusy} onSources={data=>onSources(data,card.product)} onRegenerate={data=>{if(data.origin)onSpecifications({...card,url:`?conversation_id=${encodeURIComponent(data.origin.conversation_id)}&description_draft=${encodeURIComponent(data.origin.draft_token)}`});}}/>} 
        {card.draft&&<DraftEditor onReview={onReview} card={card} onApplied={onApplied} busy={busy} specificationsBusy={specificationsBusy} onSpecifications={()=>onSpecifications(card)}/>}
        {!!card.missing?.length&&<div className="rounded-lg border border-dashed p-4 text-sm"><p className="font-medium">Недостаточно данных</p><ul className="mt-2 list-disc space-y-1 pl-4 text-muted-foreground">{card.missing.map((item,index)=><li key={index}>{item}</li>)}</ul></div>}
        {card.pagination?.next_url&&<Button type="button" variant="outline" disabled={busy} onClick={()=>onMore(card.pagination!.next_url!)}>Показать ещё</Button>}
        {card.limited&&!card.pagination&&<p className="text-xs text-muted-foreground">Показана часть результатов. Уточните запрос, чтобы сузить поиск.</p>}
        {card.note&&card.kind!=='web_photo_request'&&card.kind!=='specification_proposal'&&<p className="text-xs leading-5 text-muted-foreground">{card.note}</p>}
    </div>;
}
function ChatProductPreview({product,onClose,onSelect}:{product:Product;onClose:()=>void;onSelect:(product:Product)=>void}) {
    const [data,setData]=useState<{product:Product;form:AdminFormProps}|null>(null);
    const [loading,setLoading]=useState(true);
    const [error,setError]=useState('');
    const [attempt,setAttempt]=useState(0);
    const [historyQuery,setHistoryQuery]=useState({filter:'all',page:1});
    useEffect(()=>{
        const controller=new AbortController();setLoading(true);setError('');
        axios.get<{product:Product;form:AdminFormProps}>(`/admin/assistant/products/${product.id}/preview`,{signal:controller.signal,timeout:15000,params:historyQuery}).then(({data})=>{
            if(controller.signal.aborted)return;
            if(data.product.id!==product.id||!data.form.record)throw new Error('Invalid response');setData(data);
        }).catch(failure=>{if(!controller.signal.aborted&&!axios.isCancel(failure))setError(data?'Не удалось загрузить историю. Повторите попытку.':axios.isAxiosError(failure)&&failure.response?.status===404?'Товар не найден.':'Не удалось загрузить карточку. Повторите попытку.');}).finally(()=>{if(!controller.signal.aborted)setLoading(false);});
        return ()=>controller.abort();
    },[product.id,attempt,historyQuery]);
    return <aside className="catalog-product-panel" aria-label="Полная карточка товара"><header><div><h2>Карточка товара</h2><p>№{product.id} · {product.sku||'Без артикула'}</p></div><Button type="button" variant="ghost" size="icon" aria-label="Закрыть карточку и вернуться к переписке" onClick={onClose}><X/></Button></header><div className="catalog-product-panel-content" aria-busy={loading&&!data}><ScrollArea className="catalog-product-panel-body" viewportProps={{tabIndex:0, "aria-label":"Разделы карточки товара"}}>
        {data?.product.description_origin==='supplier'&&data.product.existing_description&&<div className="p-4"><ExistingProductDescription text={data.product.existing_description} origin={data.product.description_origin}/></div>}{data&&<Suspense fallback={<div role="status" className="catalog-panel-loading"><LoaderCircle aria-hidden="true" className="size-5 motion-safe:animate-spin"/><span>Открываю карточку…</span></div>}><EmbeddedProductForm {...data.form} embedded readOnly historyLoadState={{loading,error,filter:historyQuery.filter,onRetry:()=>setAttempt(value=>value+1)}} onHistoryNavigate={(filter,page)=>{setLoading(true);setError('');setHistoryQuery({filter,page});}}/></Suspense>}
    </ScrollArea>{loading&&!data&&<div role="status" className="catalog-panel-loading"><LoaderCircle aria-hidden="true" className="size-5 motion-safe:animate-spin"/><span>Обновляю карточку…</span></div>}{error&&!loading&&!data&&<div role="alert" className="catalog-panel-load-error"><p>{error}</p><Button variant="outline" onClick={()=>setAttempt(value=>value+1)}>Повторить загрузку</Button></div>}</div><footer><Button variant="outline" asChild><a href={product.url} target="_blank" rel="noopener noreferrer" title="Открыть в новой вкладке">Открыть страницу товара<ArrowUpRight/></a></Button><Button disabled={!data} onClick={()=>onSelect(data!.product)}><Plus/>В сообщение</Button></footer></aside>;
}
function DraftEditor({card,onApplied,busy,onSpecifications,onReview,specificationsBusy=false}:{specificationsBusy?:boolean;card:Card;onApplied:(id:number)=>void;busy:boolean;onSpecifications:()=>void;onReview:(review:DescriptionReview|null)=>void}) {
    const [open,setOpen]=useState(false);
    const [saved,setSaved]=useState(card.draft??'');
    const [text,setText]=useState(saved);
    const [saving,setSaving]=useState(false);
    const [error,setError]=useState('');
    const [status,setStatus]=useState('');
    const [discard,setDiscard]=useState(false);
    const savingRef=useRef(false);
    const [productVersion,setProductVersion]=useState('');
    const [loading,setLoading]=useState(false);
    const [applied,setApplied]=useState(false);
    function draftEndpoint() {
        if(!card.url)return '';
        const params=new URL(card.url,window.location.origin).searchParams;
        const conversation=params.get('conversation_id'),token=params.get('description_draft');
        return conversation&&token?`/admin/assistant/conversations/${conversation}/drafts/${token}`:'';
    }
    useEffect(()=>{
        if(!open)return;
        const controller=new AbortController();setLoading(true);setProductVersion('');
        const endpoint=draftEndpoint();
        if(!endpoint){setError('Черновик недоступен. Обновите диалог.');setLoading(false);return;}
        axios.get<{draft:string;product_id:number;product_version:string;applied:boolean}>(endpoint,{signal:controller.signal,timeout:10000}).then(({data})=>{
            if(data.product_id!==card.product?.id)throw new Error('Invalid product');
            setSaved(data.draft);setText(data.draft);setProductVersion(data.product_version);setApplied(data.applied);
        }).catch(failure=>{if(!axios.isCancel(failure))setError('Не удалось загрузить актуальный черновик. Закройте и откройте редактор снова.');}).finally(()=>{if(!controller.signal.aborted)setLoading(false);});
        return ()=>controller.abort();
    },[open]);
    useEffect(()=>{setSaved(card.draft??'');if(!open)setText(card.draft??'');},[card.draft]);
    const dirty=text!==saved;
    function close() {if(savingRef.current)return;if(dirty)setDiscard(true);else setOpen(false);}
    async function save(apply=false) {
        if(savingRef.current||loading||!productVersion||!card.url||!card.product||!text.trim())return;
        const params=new URL(card.url,window.location.origin).searchParams;
        const conversation=params.get('conversation_id'),token=params.get('description_draft');
        if(!conversation||!token){setError('Не удалось определить черновик. Обновите диалог.');return;}
        savingRef.current=true;setSaving(true);setError('');setStatus('');
        try {
            const {data}=await axios.request<{draft:string;product_id:number;product_version:string}>({method:apply?'post':'patch',url:`/admin/assistant/conversations/${conversation}/drafts/${token}${apply?'/apply':''}`,data:{product_id:card.product.id,draft:text,original:saved,product_version:productVersion},timeout:15000});
            if(data.product_id!==card.product.id||typeof data.draft!=='string')throw new Error('Invalid response');
            onReview(null);setSaved(data.draft);setText(data.draft);setProductVersion(data.product_version);setApplied(apply);if(apply)onApplied(card.product.id);setStatus(apply?'Описание сохранено в товар №'+card.product.id+'.':'Черновик сохранён в диалоге. Товар не изменён.');
        } catch(failure) {setError(axios.isAxiosError<{message?:string}>(failure)&&failure.response?.data?.message||'Не удалось сохранить черновик. Текст остался в редакторе.');}
        finally {savingRef.current=false;setSaving(false);}
    }
    return <>
        <ExistingProductDescription text={card.product?.existing_description||card.description} origin={card.product?.description_origin} draft={<><div className="p-4">{<DescriptionConfidence confidence={card.confidence} assessment={card.assessment} uncertain={card.uncertain} originalText={card.draft} draft={saved} onReview={onReview}/>}</div><div className="space-y-3 border-t p-4"><p className="text-xs text-muted-foreground">{descriptionNotice(card.notice||'Проверьте текст перед применением к товару.')}</p><div className="catalog-draft-actions"><Button type="button" variant="outline" onClick={()=>{setText(saved);setError('');setStatus('');setDiscard(false);setOpen(true);}}><FilePenLine aria-hidden="true"/>Открыть и редактировать черновик</Button><Button type="button" variant="outline" disabled={busy||!card.product} onClick={onSpecifications}>{specificationsBusy?<><LoaderCircle className="size-4 motion-safe:animate-spin" aria-hidden="true"/>Подготавливаем характеристики…</>:"Создать характеристики"}</Button></div></div></>}/>
        <Dialog open={open} onOpenChange={value=>{if(!value)close();}}><DialogContent className="catalog-draft-editor sm:max-w-2xl" onEscapeKeyDown={event=>{event.preventDefault();close();}} onPointerDownOutside={event=>{event.preventDefault();close();}}>
            <ScrollArea className="catalog-draft-scroll" viewportProps={{tabIndex:0,"aria-label":"Редактор описания"}}><div className="catalog-draft-content"><DialogHeader><DialogTitle>Описание товара</DialogTitle><DialogDescription>Редактируйте черновик и сохраните его в диалоге.</DialogDescription></DialogHeader>
            <div className="catalog-draft-product">{card.product&&<AttachmentCover product={card.product}/>}<div><p>{card.product?.name}</p><small>№{card.product?.id} · {card.product?.sku||'Без артикула'}</small></div><Badge variant="outline">Черновик</Badge></div>
            <div className="catalog-draft-field"><div><Label htmlFor="chat-draft-editor">Текст описания</Label><span>{text.length.toLocaleString('ru-RU')} / 20 000</span></div><Textarea id="chat-draft-editor" value={text} onChange={event=>{setText(event.target.value);setStatus('');setDiscard(false);}} maxLength={20000} disabled={saving||loading}/></div>
            <DescriptionConfidence confidence={card.confidence} assessment={card.assessment} uncertain={card.uncertain} originalText={card.draft} draft={text} showText={false}/><p className="text-xs text-muted-foreground">«Сохранить в товар» заменит его текущее описание. «Сохранить черновик» обновит только текст в диалоге.</p>
            {error&&<p role="alert" className="text-sm text-destructive">{error}</p>}{status&&<p role="status" className="text-sm">{status}</p>}
            {discard?<div className="catalog-draft-discard"><p>Закрыть без сохранения изменений?</p><div><Button variant="outline" onClick={()=>setDiscard(false)}>Продолжить</Button><Button variant="secondary" onClick={()=>{setText(saved);setDiscard(false);setOpen(false);}}>Не сохранять</Button></div></div>:<div className="catalog-draft-footer"><Button variant="ghost" disabled={saving} onClick={close}>Закрыть</Button><div><Button variant="outline" disabled={saving||loading||!productVersion||!dirty||!text.trim()} onClick={()=>save(false)}>Сохранить черновик</Button><Button disabled={saving||loading||!productVersion||!text.trim()||(applied&&!dirty)} onClick={()=>save(true)}>{saving?'Сохраняю…':loading?'Загружаю…':'Сохранить в товар'}</Button></div></div>}
        </div></ScrollArea></DialogContent></Dialog>
    </>;
}
function UserMessage({text,attachments=[],quote,turnIndex}:{text:string;attachments?:Product[];quote?:QuotedContext;turnIndex?:number}) {
    return <div className="ml-auto w-fit max-w-[90%] rounded-2xl rounded-br-sm bg-muted px-4 py-3"><p className="sr-only">Вы</p>{attachments.map(product=><div className="catalog-sent-attachment" key={product.id}><AttachmentCover product={product}/><span className="catalog-attachment-copy"><span title={product.name}>{product.name}</span><small>{product.sku||'№ '+product.id}{product.draft_token?' · Черновик из выбранного сообщения':''}</small></span></div>)}<p className="whitespace-pre-wrap text-sm leading-6" data-chat-message="user" data-turn-index={turnIndex}>{text}</p>{quote&&<blockquote className="catalog-sent-quote">{quote.text}</blockquote>}</div>;
}

export default function CatalogChat({turns:initialTurns,available,conversationId,conversations:initialConversations,webSearchAvailable,aiProvider,imports:initialImports,import_session:initialImportSession,conversation_api_usage:initialUsage}:ChatPayload & {available:boolean;webSearchAvailable:boolean;aiProvider?:{name:string;recipient:string|null;search_order:string[]}}) {
    const priceFileInput=useRef<HTMLInputElement>(null);
    const [filePanel,setFilePanel]=useState(false);
    const [filePanelTarget,setFilePanelTarget]=useState<HTMLDivElement|null>(null);
    const [attachmentTarget,setAttachmentTarget]=useState<HTMLDivElement|null>(null);
    const [importContext,setImportContext]=useState<HTMLDivElement|null>(null);
    const [importTrigger,setImportTrigger]=useState<HTMLDivElement|null>(null);
    const [importSnapshot,setImportSnapshot]=useState(initialImports);
    const [importSession,setImportSession]=useState(initialImportSession);
    const [hasImports,setHasImports]=useState(Boolean(initialImports?.length));
    const [importHistory,setImportHistory]=useState<{id:string|null;state:'loading'|'ready'|'error'}>({id:conversationId,state:initialImports?'ready':'loading'});
    const onImportLoad=useCallback((id:string|null,state:'loading'|'ready'|'error')=>setImportHistory({id,state}),[]);
    const [sidebarWidth,setSidebarWidth]=useState(320);
    const [rightPanelWidth,setRightPanelWidth]=useState(400);
    const [workspaceWidth,setWorkspaceWidth]=useState(1000);
    const workspaceRef=useRef<HTMLDivElement>(null);
    const rightResizeStart=useRef<{x:number;width:number}|null>(null);
    const maxRightWidth=Math.max(280,Math.min(720,workspaceWidth-300));
    const rightWidth=Math.min(rightPanelWidth,maxRightWidth);
    useEffect(()=>{try {const width=Number(localStorage.getItem('catalog-chat-right-panel-width'));if(width>=280&&width<=720)setRightPanelWidth(width);}catch{}},[]);
    useEffect(()=>{const element=workspaceRef.current;if(!element)return;const observer=new ResizeObserver(()=>setWorkspaceWidth(element.clientWidth));observer.observe(element);setWorkspaceWidth(element.clientWidth);return()=>observer.disconnect();},[]);
    function resizeRightPanel(width:number) {const next=Math.max(280,Math.min(maxRightWidth,width));setRightPanelWidth(next);try{localStorage.setItem('catalog-chat-right-panel-width',String(next));}catch{}}

    const resizeStart=useRef<{x:number;width:number}|null>(null);
    useEffect(()=>{try {const width=Number(localStorage.getItem('catalog-chat-sidebar-width'));if(width>=260&&width<=440)setSidebarWidth(width);} catch {}},[]);
    function resizeSidebar(width:number) {const next=Math.max(260,Math.min(440,width));setSidebarWidth(next);try {localStorage.setItem('catalog-chat-sidebar-width',String(next));} catch {}}
    const [preview,setPreview]=useState<Product|null>(null);
    const [descriptionReview,setDescriptionReview]=useState<DescriptionReview|null>(null);
    const descriptionReviewTrigger=useRef<HTMLElement|null>(null);
    function openDescriptionReview(review:DescriptionReview|null) {if(review){descriptionReviewTrigger.current=document.activeElement as HTMLElement;setPreview(null);setSourcePanel(null);setFilePanel(false);}setDescriptionReview(review);}
    function closeDescriptionReview() {setDescriptionReview(null);requestAnimationFrame(()=>descriptionReviewTrigger.current?.focus({preventScroll:true}));}
    const [sourcePanel,setSourcePanel]=useState<{data:SpecificationProposalData;product?:Product}|null>(null);
    useEffect(()=>{if(preview||sourcePanel||filePanel)setDescriptionReview(null);},[preview,sourcePanel,filePanel]);
    useEffect(()=>{setDescriptionReview(null);},[conversationId]);
    const sourceTrigger=useRef<HTMLElement|null>(null);
    const sourceClose=useRef<HTMLButtonElement|null>(null);
    useEffect(()=>{if(sourcePanel)sourceClose.current?.focus({preventScroll:true});},[sourcePanel]);
    function closeSources() {
        setSourcePanel(null);
        requestAnimationFrame(()=>{(sourceTrigger.current?.isConnected?sourceTrigger.current:input.current)?.focus({preventScroll:true});});
    }
    const [turns,setTurns]=useState(initialTurns);
    const historySequence=useRef(0);
    const historyCache=useRef(new Map([[conversationId,{sequence:0,turns:initialTurns}]]));
    const historyDetails=useRef(new Map<string,Pick<ChatPayload,'imports'|'import_session'>>([[conversationId,{imports:initialImports,import_session:initialImportSession}]]));
    const [totals,setTotals]=useState<Record<string,ConversationApiUsage|undefined>>(()=>initialUsage?.conversation_id===conversationId?{[conversationId]:initialUsage}:{});
    const historyRefreshing=useRef(new Map<string,object>());
    const historyVersions=useRef(new Map([[conversationId,initialConversations.find(item=>item.id===conversationId)?.message_version]]));
    function applyHistory(data:ChatPayload, expectedId:string, sequence:number) {
        if(data.conversationId!==expectedId||!Array.isArray(data.turns)||!Array.isArray(data.conversations))throw new Error('Invalid conversation response');
        const accepted=acceptHistorySnapshot(historyCache.current,expectedId,data.turns,sequence);
        if(accepted===data.turns){setTotals(previous=>({...previous,[expectedId]:data.conversation_api_usage?.conversation_id===expectedId?data.conversation_api_usage:undefined}));historyVersions.current.set(expectedId,data.conversations.find(item=>item.id===expectedId)?.message_version);historyDetails.current.set(expectedId,{imports:data.imports,import_session:data.import_session});}
        const remaining=readPending(expectedId).filter(item=>!submissionPersisted(accepted,item));writePending(expectedId,remaining);if(activeConversation.current!==expectedId)return accepted;setSubmissions(remaining);
        setTurns(accepted);if(accepted===data.turns){setImportSnapshot(data.imports);setImportSession(data.import_session);setHasImports(Boolean(data.imports?.length));setImportHistory({id:expectedId,state:data.imports?'ready':'loading'});}return accepted;
    }
    const [active,setActive]=useState(conversationId);
    const [backlogFocus,setBacklogFocus]=useState<string|null>(null);
    useEffect(()=>{setDescriptionReview(null);},[active]);
    const activeConversation=useRef(conversationId);
    useEffect(()=>{const cached=historyCache.current.get(active);if(cached)cached.turns=turns;},[active,turns]);
    const navigating=useRef(false);
    const navigation=useRef(new ChatNavigation());
    useEffect(()=>()=>navigation.current.dispose(),[]);
    const [activeFile,setActiveFile]=useState<{conversation:string;id:string|null}>({conversation:conversationId,id:null});
    const onActiveImportChange=useCallback((id:string|null)=>{if(activeConversation.current===active)setActiveFile({conversation:active,id});},[active]);
    useEffect(()=>setFilePanel(false),[active]);
    const [conversations,commitConversations]=useState(initialConversations);
    const deletedConversationIds=useRef(new Set<string>());
    const setConversations=useCallback((items:Conversation[])=>commitConversations(items.filter(item=>!deletedConversationIds.current.has(item.id))),[]);
    const backlogMode=conversations.find(item=>item.id===active)?.type==='description_backlog';
    const backlogVisible=backlogMode;
    useEffect(()=>{
        if(!backlogFocus)return;
        const index=turns.findIndex(turn=>turn.cards.some(card=>card.kind==='draft'&&card.url?.includes(backlogFocus)));
        if(index<0)return;
        requestAnimationFrame(()=>{const target=document.getElementById('chat-'+active+'-turn-'+index);target?.scrollIntoView({block:'start',behavior:'smooth'});target?.focus({preventScroll:true});});
        setBacklogFocus(null);
    },[backlogFocus,turns,active]);
    const conversationListVersion=useRef(0);
    const onImportRegistryChange=useCallback(()=>{const version=++conversationListVersion.current;const sequence=historySequence.current;void axios.get<{conversations:Conversation[]}>('/admin/assistant/conversations',{timeout:10000}).then(({data})=>{if(version===conversationListVersion.current&&sequence===historySequence.current&&Array.isArray(data.conversations))setConversations(data.conversations);}).catch(()=>{});},[]);
    const [seen,setSeen]=useState<Record<string,string|null>>({});
    const [seenReady,setSeenReady]=useState(false);
    useEffect(()=>{
        let stored:Record<string,string|null>={};
        try {const raw=localStorage.getItem('catalog-chat-seen');stored=raw?JSON.parse(raw):Object.fromEntries(initialConversations.map(item=>[item.id,item.message_version??null]));if(!stored||Array.isArray(stored)||typeof stored!=='object')stored={};} catch {}
        setSeen(stored);setSeenReady(true);
    },[]);
    function markViewed(id:string,items:Conversation[]) {
        const version=items.find(item=>item.id===id)?.message_version??null;
        if(activeConversation.current!==id||(historyVersions.current.get(id)??null)!==version)return;
        setSeen(previous=>{const next={...previous,[id]:version};try {localStorage.setItem('catalog-chat-seen',JSON.stringify(next));} catch {}return next;});
    }
    useEffect(()=>{if(seenReady)markViewed(conversationId,initialConversations);},[seenReady]);
    const unread=(item:Conversation)=>seenReady&&!!item.message_version&&seen[item.id]!==item.message_version;
    const [panelOpen,setPanelOpen]=useState(false);
    const [message,setMessage]=useState('');
    const [pending,setPending]=useState('');
    const [submissions,setSubmissions]=useState<PendingSubmission[]>([]);
    const activeSend=useRef<CatalogExecutionClient|null>(null);
    const executions=useRef(new Map<string,{client:CatalogExecutionClient;record:PendingSubmission;status:string}>());
    const [running,setRunning]=useState<Record<string,string>>({});
    const outcomes=useRef(new Map<string,string>());
    const discoveredExecutions=useRef(new Set<string>());
    const actions=useRef(new Map<string,{label:string}>());
    const actionMonitors=useRef(new Set<AbortController>());
    const [executionStatus,setExecutionStatus]=useState('');
    useEffect(()=>()=>{for(const run of executions.current.values())run.client.controller.abort();executions.current.clear();for(const controller of actionMonitors.current)controller.abort();},[]);
    const [operation,setOperation]=useState<'send'|'switch'|'delete'|'more'|null>(null);
    const [error,setError]=useState('');
    const [errorAction,setErrorAction]=useState<{kind:'open';id:string}|{kind:'refresh'}|{kind:'more';url:string}|null>(null);
    const [below,setBelow]=useState(false);
    const [filter,setFilter]=useState('');
    const [deleting,setDeleting]=useState<Conversation|null>(null);
    const [deleteError,setDeleteError]=useState('');
    const [deletionBusy,setDeletionBusy]=useState(false);
    const [deletionProgress,setDeletionProgress]=useState('');
    const [notice,setNotice]=useState('');
    const [copyIdStatus,setCopyIdStatus]=useState('');
    useEffect(()=>setCopyIdStatus(''),[active]);
    async function copyChatId(){const conversation=active;try{await navigator.clipboard.writeText(conversation);if(activeConversation.current===conversation)setCopyIdStatus('ID скопирован');}catch{if(activeConversation.current===conversation)setCopyIdStatus('Не удалось скопировать. Выделите ID вручную.');}}
    const [executionTiming,setExecutionTiming]=useState<Record<string,ExecutionTiming>>({});
    const executionClock=useCatalogExecutionClock(executionTiming[activeSend.current?.id??''],active,activeSend.current?.id??'');
    const providerProgress=providerProgressText(executionTiming[activeSend.current?.id??'']?.execution.provider_progress);
    const [selected,setSelected]=useState<Product[]>([]);
    const [quote,setQuote]=useState<QuotedContext|null>(null);
    const [selection,setSelection]=useState<QuotedContext|null>(null);
    const quoteDrafts=useRef<Record<string,QuotedContext|null>>({});
    const attachmentDrafts=useRef<Record<string,Product[]>>({});
    const [draftReady,setDraftReady]=useState(false);
    useEffect(()=>{const saved=readChatDraft<Product,QuotedContext>(conversationId);setMessage(saved.message);setSelected(saved.attachments);setQuote(saved.quote);setDraftReady(true);},[]);
    useEffect(()=>{if(draftReady)writeChatDraft(active,{message,attachments:selected,quote});},[active,message,selected,quote,draftReady]);
    function selectProduct(product:Product) {
        if(locked.current)return;
        if(!product.has_description){setMessage('Подготовь описание выбранного товара.');}
        setSelected(items=>items.some(item=>item.id===product.id&&item.draft_token===product.draft_token)?items.filter(item=>item.id!==product.id):[product]);
        input.current?.focus({preventScroll:true});
    }
    const busy=operation!==null;
    const unsent=useRef<Record<string,string>>({});
    const scroll=useRef<HTMLDivElement>(null);
    const thread=useRef<HTMLDivElement>(null);
    const input=useRef<HTMLTextAreaElement>(null);
    const follow=useRef(true);
    const userScrollIntent=useRef(false);
    const scrollPositions=useRef(new Map<string,{top:number;follow:boolean}>());
    const restoreScroll=useRef(false);
    const locked=useRef(false);
    useEffect(()=>{
        const controller=new AbortController();
        const refreshList=async()=>{if(document.hidden)return;const sequence=historySequence.current;const version=++conversationListVersion.current;try {const {data}=await axios.get<{conversations:Conversation[]}>('/admin/assistant/conversations',{signal:controller.signal,timeout:10000});if(!controller.signal.aborted&&version===conversationListVersion.current&&sequence===historySequence.current&&Array.isArray(data.conversations))setConversations(data.conversations);} catch {}};
        const timer=window.setInterval(refreshList,15000);
        document.addEventListener('visibilitychange',refreshList);window.addEventListener('online',refreshList);
        return ()=>{window.clearInterval(timer);document.removeEventListener('visibilitychange',refreshList);window.removeEventListener('online',refreshList);controller.abort();};
    },[]);
    function toLatest() {
        const area=scroll.current;
        if(area)area.scrollTop=area.scrollHeight;
        userScrollIntent.current=false;follow.current=true;setBelow(false);
    }
    // Only the message pane scrolls. Resizing cards or the composer must not move a reader up-thread.
    useLayoutEffect(()=>{
        if(restoreScroll.current){restoreScroll.current=false;const saved=scrollPositions.current.get(active);follow.current=saved?.follow??true;if(saved&&!saved.follow&&scroll.current){scroll.current.scrollTop=saved.top;setBelow(scroll.current.scrollHeight-saved.top-scroll.current.clientHeight>=80);return;}}
        if(follow.current)toLatest();else setBelow(true);
    },[turns,pending,active]);
    useEffect(()=>{
        const observer=new ResizeObserver(()=>{const area=scroll.current;if(area)area.closest<HTMLElement>('.catalog-chat-conversation-pane')?.style.setProperty('--chat-scrollbar',`${area.offsetWidth-area.clientWidth}px`);if(follow.current)toLatest();});
        if(thread.current)observer.observe(thread.current);
        if(scroll.current)observer.observe(scroll.current);
        return ()=>observer.disconnect();
    },[]);
    useEffect(()=>{
        // Mobile browsers may resize only the visual viewport when the keyboard opens.
        const viewport=window.visualViewport;
        const shell=scroll.current?.closest<HTMLElement>('.admin-contained-shell');
        if(!viewport||!shell)return;
        const resize=()=>{
            if(window.innerWidth<=640&&viewport.scale===1) shell.style.setProperty('--chat-viewport-height',`${viewport.height}px`);
            else shell.style.removeProperty('--chat-viewport-height');
        };
        resize();viewport.addEventListener('resize',resize);
        return ()=>{viewport.removeEventListener('resize',resize);shell.style.removeProperty('--chat-viewport-height');};
    },[]);
    useLayoutEffect(()=>{
        const field=input.current;if(!field)return;
        field.style.height='auto';field.style.height=`${Math.min(field.scrollHeight,160)}px`;
    },[message]);
    useEffect(()=>{
        const readSelection=()=>{
            const picked=window.getSelection();
            if(!picked||picked.isCollapsed||!picked.rangeCount){setSelection(null);return;}
            const element=(node:Node|null)=>node?.nodeType===Node.ELEMENT_NODE?node as Element:node?.parentElement;
            const range=picked.getRangeAt(0);
            const origin=range.startContainer.nodeType===Node.ELEMENT_NODE?range.startContainer.childNodes[range.startOffset]??range.startContainer:range.startContainer;
            const start=element(origin)?.closest<HTMLElement>('[data-chat-message]');
            const text=picked.toString().trim();
            // Paragraph selection may end at the next node's offset zero. Validate
            // the selected text against its source instead of comparing endpoints.
            if(!start||!thread.current?.contains(start)||!text||text.length>1500||!start.textContent?.includes(text)){setSelection(null);return;}
            const index=Number(start.dataset.turnIndex);const role=start.dataset.chatMessage;
            if(!Number.isInteger(index)||index<0||index>=turns.length||(role!=='user'&&role!=='assistant')){setSelection(null);return;}
            setSelection({text,turn_index:index,role,conversation_id:active});
        };
        document.addEventListener('selectionchange',readSelection);
        return ()=>document.removeEventListener('selectionchange',readSelection);
    },[active,turns]);
    function showExecution(conversation:string) {
        const run=executions.current.get(conversation),action=actions.current.get(conversation);activeSend.current=run?.client??null;
        locked.current=!!run||!!action;setOperation(run?'send':action?'more':null);setPending(run?.record.user??'');setExecutionStatus(run?.status??'');
        setSubmissions(readPending(conversation));setError(outcomes.current.get(conversation)??'');setErrorAction(outcomes.current.has(conversation)?{kind:'refresh'}:null);
    }
    function startAction(conversation:string,label:string) {
        const action={label};actions.current.set(conversation,action);outcomes.current.delete(conversation);
        setRunning(previous=>({...previous,[conversation]:label}));
        if(activeConversation.current===conversation&&!navigating.current)showExecution(conversation);
        return action;
    }
    function finishAction(conversation:string,action:{label:string}) {
        if(actions.current.get(conversation)!==action)return;
        actions.current.delete(conversation);setRunning(previous=>{const next={...previous};delete next[conversation];return next;});
        if(activeConversation.current===conversation&&!navigating.current)showExecution(conversation);
    }
    async function resumeSpecifications(conversation:string) {
        const action=startAction(conversation,'Проверяю подготовку характеристик…'),controller=new AbortController();actionMonitors.current.add(controller);
        try {
            while(!controller.signal.aborted){
                try {
                const sequence=++historySequence.current;
                const {data}=await axios.get<ChatPayload>('/admin/assistant',{params:{conversation_id:conversation,read_only:1},signal:controller.signal,headers:{Accept:'application/json'},timeout:15000});
                if(controller.signal.aborted)return;
                applyHistory(data,conversation,sequence);setConversations(data.conversations);
                const status=data.conversations.find(item=>item.id===conversation)?.activity?.status;
                if(status!=='running'){
                    if(status!=='completed')outcomes.current.set(conversation,data.conversations.find(item=>item.id===conversation)?.activity?.message||'Подготовка характеристик не подтверждена. Проверьте историю перед повторным запуском.');
                    return;
                }
                }catch(failure){
                    const status=axios.isAxiosError(failure)?failure.response?.status:undefined;
                    if(status&&[401,403,404,419].includes(status))throw failure;
                    if(!controller.signal.aborted){action.label='Нет связи. Проверяю подготовку характеристик…';setRunning(previous=>({...previous,[conversation]:action.label}));}
                }
                await new Promise(resolve=>setTimeout(resolve,1500));
            }
        }catch{if(!controller.signal.aborted)outcomes.current.set(conversation,'Не удалось проверить подготовку характеристик. Обновите историю перед повторным запуском.');}
        finally{actionMonitors.current.delete(controller);if(!controller.signal.aborted)finishAction(conversation,action);}
    }
    async function monitorSubmission(record:PendingSubmission,body?:Record<string,unknown>) {
        const conversation=record.conversation;if(executions.current.has(conversation))return;
        const client=new CatalogExecutionClient(record.id,conversation,async(method,url,payload)=>{
            const response=await axios.request({method,url,data:payload,signal:client.controller.signal,timeout:10000,headers:{Accept:'application/json'}});
            const execution=response.data?.execution;
            if(execution?.id===record.id && execution.conversation_id===conversation){
                const sample=captureExecutionTiming(execution,response.headers.date);
                setExecutionTiming(previous=>({...previous,[record.id]:acceptExecutionTiming(previous[record.id],sample)}));
            }
            return response.data;
        },text=>{const run=executions.current.get(conversation);if(run?.client!==client)return;run.status=text;setRunning(previous=>({...previous,[conversation]:text}));if(activeConversation.current===conversation)setExecutionStatus(text);});
        const run={client,record,status:body?'Подготавливаю запрос…':'Проверяю ранее отправленный запрос…'};
        executions.current.set(conversation,run);outcomes.current.delete(conversation);setRunning(previous=>({...previous,[conversation]:run.status}));
        if(activeConversation.current===conversation)showExecution(conversation);
        try {
            const result=body?await client.run(body):await client.resume();if(client.controller.signal.aborted)return;
            const sequence=++historySequence.current;
            const listVersion=++conversationListVersion.current;
            const {data}=await client.recover(()=>axios.get<ChatPayload>('/admin/assistant',{params:{conversation_id:conversation,read_only:1},signal:client.controller.signal,timeout:10000,headers:{Accept:'application/json'}}));
            if(client.controller.signal.aborted)return;
            applyHistory(data,conversation,sequence);if(listVersion===conversationListVersion.current)setConversations(data.conversations);
            if(activeConversation.current===conversation&&!navigating.current)markViewed(conversation,data.conversations);
            if(result.status==='completed') {
                if(activeConversation.current===conversation){setNotice('Ответ готов');}
            } else outcomes.current.set(conversation,result.status==='cancelled'?'Выполнение остановлено.':result.status==='expired'?'Срок выполнения истёк. Проверьте историю перед повторной отправкой.':'Сервер не смог завершить выполнение. Проверьте историю перед повторной отправкой.');
        } catch(failure) {
            if(client.controller.signal.aborted)return;
            const status=axios.isAxiosError(failure)?failure.response?.status:undefined;
            const serverMessage=axios.isAxiosError<{message?:string}>(failure)?failure.response?.data?.message:undefined;
            outcomes.current.set(conversation,status===401||status===419?'Сессия истекла. Войдите в админку снова. Текст сохранён.':status===403?'Доступ к диалогу отозван. Проверьте права доступа.':status===404?'Диалог или выполнение больше недоступны. Откройте другой диалог.':status===409&&serverMessage?serverMessage:status===429?'Слишком много запросов. Подождите минуту. Текст сохранён.':'Не удалось подтвердить состояние запроса. Проверьте ответ перед повторной отправкой. Текст сохранён.');
        } finally {
            if(!client.controller.signal.aborted&&executions.current.get(conversation)?.client===client){
                const remaining=readPending(conversation).map(item=>item.id===record.id?{...item,terminal:true}:item);writePending(conversation,remaining);
                executions.current.delete(conversation);setRunning(previous=>{const next={...previous};delete next[conversation];return next;});
                if(activeConversation.current===conversation&&!navigating.current&&activeSend.current===client){showExecution(conversation);}
            }
        }
    }
    useEffect(()=>{setSubmissions(readPending(active).filter(record=>!submissionPersisted(historyCache.current.get(active)?.turns??[],record)));},[active]);
    // Restore all known conversations, including work running while another chat is open.
    // resume() only GETs status: navigation and reload never enqueue paid work.
    useEffect(()=>{
        for(const conversation of conversations){
            const pendingRecords=readPending(conversation.id),knownHistory=historyCache.current.get(conversation.id)?.turns??[];
            const stored=pendingRecords.filter(item=>!submissionPersisted(knownHistory,item)),server=conversation.execution;
            if(stored.length!==pendingRecords.length)writePending(conversation.id,stored);
            let record=[...stored].reverse().find(item=>!item.terminal);
            if(!record&&server&&!server.terminal&&!discoveredExecutions.current.has(server.id)&&!stored.some(item=>item.id===server.id)&&!historyCache.current.get(conversation.id)?.turns.some(turn=>turn.execution_id===server.id)){
                discoveredExecutions.current.add(server.id);
                record={id:server.id,conversation:conversation.id,user:server.message,base:historyCache.current.get(conversation.id)?.turns.length??0,attachments:[],serverDiscovered:true};
                writePending(conversation.id,[...stored,record]);
            }
            if(record&&!executions.current.has(conversation.id))void monitorSubmission(record);
            else if(conversation.activity?.status==='running'&&!actions.current.has(conversation.id)&&!executions.current.has(conversation.id))void resumeSpecifications(conversation.id);
        }
    },[conversations]);
    // Another tab may finish work without any local pending submission.
    useEffect(()=>{
        const current=conversations.find(item=>item.id===active);
        if(current?.message_version&&current.message_version!==historyVersions.current.get(active)&&!navigating.current&&!historyRefreshing.current.has(active)&&!executions.current.has(active)&&!actions.current.has(active))void refreshConversation();
    },[conversations,active]);
    async function refreshConversation() {
        if(locked.current||historyRefreshing.current.has(active))return;
        const conversation=active,token={},sequence=++historySequence.current,listVersion=++conversationListVersion.current;
        historyRefreshing.current.set(conversation,token);
        try {
            const {data}=await axios.get<ChatPayload>('/admin/assistant',{params:{conversation_id:conversation,read_only:1},headers:{Accept:'application/json'},timeout:10000});
            applyHistory(data,conversation,sequence);if(listVersion===conversationListVersion.current)setConversations(data.conversations);
            if(activeConversation.current===conversation)markViewed(conversation,data.conversations);
        } catch {if(activeConversation.current===conversation){setError('Не удалось обновить диалог. Сохранённая история остаётся доступной.');setErrorAction({kind:'refresh'});}}
        finally {if(historyRefreshing.current.get(conversation)===token)historyRefreshing.current.delete(conversation);}
    }
    async function moreProducts(url:string) {
        if(locked.current||!url.startsWith('/admin/assistant/products/more?'))return;
        const conversation=active,action=startAction(active,'Загружаю товары…'),sequence=++historySequence.current;follow.current=false;
        try {
            const {data}=await axios.get<ChatPayload>(url,{timeout:15000,headers:{Accept:'application/json'}});
            applyHistory({...data,turns:data.turns.map(turn=>({...turn,cards:turn.cards.map(card=>({...card,products:card.products?.filter((product,index,items)=>items.findIndex(item=>item.id===product.id)===index)}))}))},conversation,sequence);
            setConversations(data.conversations);
        } catch {outcomes.current.set(conversation,'Не удалось загрузить следующие товары. Обновите диалог.');}
        finally {finishAction(conversation,action);}
    }
    async function openBacklog(text?:string) {
        if(locked.current)return;
        const conversation=active,action=startAction(active,'Открываю бэклог…');
        try {
            await axios.post('/admin/assistant/conversations/'+conversation+'/description-backlog',{message:text},{timeout:15000});
            const sequence=++historySequence.current;
            const {data}=await axios.get<ChatPayload>('/admin/assistant',{params:{conversation_id:conversation,read_only:1},headers:{Accept:'application/json'},timeout:15000});
            applyHistory(data,conversation,sequence);setConversations(data.conversations);
            if(activeConversation.current===conversation){setPreview(null);setSourcePanel(null);setDescriptionReview(null);setFilePanel(false);if(text)setMessage('');}
        } catch(failure){outcomes.current.set(conversation,axios.isAxiosError<{message?:string}>(failure)&&failure.response?.data?.message||'Не удалось открыть бэклог.');}
        finally{finishAction(conversation,action);}
    }
    async function send(event?:FormEvent,quickDescription=false,draftChoice?:{card:Card;label:string}) {
        event?.preventDefault();
        const outgoing=draftChoice?.label??(quickDescription?'Создай описание для этого товара':message);
        if(!quickDescription&&!draftChoice&&/(?:б[эе]клог|backlog).{0,40}описан|потоков.{0,30}описан|описан.{0,30}(?:поток|б[эе]клог)/iu.test(outgoing)){await openBacklog(outgoing);return;}
        if(locked.current||!available||outgoing.trim().length<2||(quickDescription&&!selected.length))return;
        const submission:PendingSubmission={id:crypto.randomUUID(),conversation:active,user:outgoing,base:turns.length,attachments:selected,quote:quickDescription?undefined:quote??undefined};
        const body={message:outgoing,...(draftChoice?{draft_choice:{product_id:draftChoice.card.product_id,draft_token:draftChoice.card.draft_token,version:draftChoice.card.version}}:{}),active_import_id:activeFile.conversation===active?activeFile.id:null,selected_product_ids:selected.map(item=>item.id),...(selected[0]?.draft_token?{selected_draft_token:selected[0].draft_token}:{}),...(!quickDescription&&quote?{quoted_context:quote}:{})};
        writePending(active,[...readPending(active),submission]);setSubmissions(readPending(active));
        follow.current=true;setMessage('');setSelected([]);setQuote(null);setSelection(null);
        delete unsent.current[active];delete attachmentDrafts.current[active];delete quoteDrafts.current[active];
        await monitorSubmission(submission,body);
    }
    async function prepareWebPhotos(ids:number[]) {
        if(locked.current||!ids.length)return;
        const conversation=active,action=startAction(active,'Подготавливаю выбор фотографий…'),sequence=++historySequence.current;
        try {
            await axios.post(`/admin/assistant/conversations/${conversation}/web-photos`,{product_ids:ids},{timeout:15000});
            const {data}=await axios.get<ChatPayload>('/admin/assistant',{params:{conversation_id:conversation,read_only:1},headers:{Accept:'application/json'},timeout:15000});
            applyHistory(data,conversation,sequence);if(activeConversation.current===conversation){setConversations(data.conversations);follow.current=true;}
        }catch(failure){outcomes.current.set(conversation,axios.isAxiosError<{message?:string}>(failure)&&failure.response?.data?.message||'Не удалось подготовить выбор. Обновите диалог.');}
        finally{finishAction(conversation,action);}
    }
    async function prepareSpecifications(card:Card) {
        if(locked.current||!card.url||!card.product)return;
        const params=new URL(card.url,window.location.origin).searchParams;
        const conversation=params.get('conversation_id'),draft=params.get('description_draft');
        if(conversation!==active||!draft){setError('Не удалось определить черновик. Обновите диалог.');return;}
        const action=startAction(conversation,'Подготавливаю характеристики…'),sequence=++historySequence.current;
        try {
            const response=await axios.post<{accepted?:boolean;conversation_id:string;card:Card}>(`/admin/assistant/conversations/${encodeURIComponent(conversation)}/drafts/${encodeURIComponent(draft)}/specifications`,{async:true}, {timeout:15000});
            if(response.data.conversation_id!==conversation)throw new Error('Invalid conversation');
            if(response.data.accepted){await resumeSpecifications(conversation);return;}
            const {data}=await axios.get<ChatPayload>('/admin/assistant',{params:{conversation_id:conversation,read_only:1},headers:{Accept:'application/json'},timeout:15000});
            applyHistory(data,conversation,sequence);setConversations(data.conversations);
            if(activeConversation.current===conversation){markViewed(conversation,data.conversations);follow.current=true;setNotice(response.data.card?.kind==='specification_proposal'?'Предложения характеристик готовы. Выберите строки для сохранения.':'Ответ о подготовке характеристик добавлен в диалог.');}
        } catch(failure) {
            outcomes.current.set(conversation,axios.isAxiosError<{message?:string}>(failure)&&failure.response?.data?.message||'Не удалось подтвердить подготовку характеристик. Обновите диалог перед повторной попыткой.');
        } finally {finishAction(conversation,action);}
    }
    function stopWaiting() {void activeSend.current?.cancel();}
    function rememberComposer() {
        const id=activeConversation.current;
        unsent.current[id]=message;attachmentDrafts.current[id]=selected;quoteDrafts.current[id]=quote;
        writeChatDraft(id,{message,attachments:selected,quote});
        if(scroll.current)scrollPositions.current.set(id,{top:scroll.current.scrollTop,follow:follow.current});
    }
    function restoreComposer(id:string) {
        const saved=readChatDraft<Product,QuotedContext>(id);
        setMessage(unsent.current[id]??saved.message);setSelected(attachmentDrafts.current[id]??saved.attachments);setQuote(quoteDrafts.current[id]??saved.quote);
        setDescriptionReview(null);restoreScroll.current=true;setSelection(null);setPreview(null);setSourcePanel(null);setFilePanel(false);
        const url=new URL(window.location.href);url.searchParams.set('conversation_id',id);url.searchParams.delete('read_only');window.history.replaceState(window.history.state,'',url);
    }
    async function changeConversation(id?:string) {
        if((!id&&navigating.current)||deletionBusy||(id===active&&!navigating.current&&!conversations.some(item=>item.id===id&&unread(item))))return;
        const request=navigation.current.begin();let navigationError='';
        const sequence=++historySequence.current,listVersion=++conversationListVersion.current;
        const cached=id?historyCache.current.get(id):undefined;
        if(id)historyRefreshing.current.set(id,request);
        navigating.current=!cached;locked.current=true;setOperation('switch');setError('');setErrorAction(null);rememberComposer();setSelection(null);
        if(id&&cached){
            restoreComposer(id);activeConversation.current=id;setActive(id);setTurns(cached.turns);
            const details=historyDetails.current.get(id);setImportSnapshot(details?.imports);setImportSession(details?.import_session);setHasImports(Boolean(details?.imports?.length));setImportHistory({id,state:details?.imports?'ready':'loading'});
            setNotice('');setBelow(false);setPanelOpen(false);showExecution(id);
        }
        try {
            const {data}=id?await axios.get<ChatPayload>('/admin/assistant',{params:{conversation_id:id,read_only:1},signal:request.signal,headers:{Accept:'application/json'},timeout:10000}):await axios.post<ChatPayload>('/admin/assistant/conversations',{}, {signal:request.signal,timeout:10000});
            if(!navigation.current.owns(request))return;
            if(!Array.isArray(data?.turns)||!Array.isArray(data?.conversations)||!data.conversationId||(id&&data.conversationId!==id))throw new Error('Invalid response');
            if(!cached){restoreComposer(data.conversationId);activeConversation.current=data.conversationId;setActive(data.conversationId);setBelow(false);setPanelOpen(false);}
            applyHistory(data,data.conversationId,sequence);setNotice('');if(listVersion===conversationListVersion.current)setConversations(data.conversations);markViewed(data.conversationId,data.conversations);
        } catch(failure) {
            if(!navigation.current.owns(request))return;
            const status=axios.isAxiosError(failure)?failure.response?.status:undefined;
            navigationError=status===401||status===419?'Сессия истекла. Войдите в админку снова. Черновик сохранён.':status===403?'Нет доступа к этому диалогу. Текущая переписка сохранена.':status===404?'Диалог удалён или больше недоступен. Выберите другой.':'Не удалось открыть диалог. Текущая переписка и текст сохранены.';
        } finally {
            if(id&&historyRefreshing.current.get(id)===request)historyRefreshing.current.delete(id);
            if(navigation.current.owns(request)){
                navigation.current.finish(request);navigating.current=false;showExecution(activeConversation.current);
                if(navigationError){setError(navigationError);setErrorAction(cached?{kind:'refresh'}:id?{kind:'open',id}:null);}
            }
        }
    }
    async function deleteConversation() {
        if(!deleting||deletionBusy||navigating.current||running[deleting.id])return;
        const sequence=++historySequence.current;conversationListVersion.current++;setDeletionBusy(true);setDeleteError('');setDeletionProgress('');
        const removed=deleting.id,action=startAction(deleting.id,'Удаляю диалог…');
        try {
            const data=await requestConversationDeletion<ChatPayload>(async(url,body)=>(await axios.delete<ChatPayload>(url,{data:body,headers:{Accept:'application/json'},timeout:10000})).data,removed,active,{onPending:setDeletionProgress});
            deletedConversationIds.current.add(removed);conversationListVersion.current++;writePending(removed,[]);
            try{localStorage.removeItem(`catalog-import-active:${removed}`);localStorage.removeItem(`catalog-import-used:${removed}`);}catch{}
            setSubmissions(records=>records.filter(record=>record.conversation!==removed));
            setSeen(previous=>{const next={...previous};delete next[removed];try{localStorage.setItem('catalog-chat-seen',JSON.stringify(next));}catch{}return next;});
            historyCache.current.delete(removed);historyDetails.current.delete(removed);historyVersions.current.delete(removed);scrollPositions.current.delete(removed);delete unsent.current[removed];delete attachmentDrafts.current[removed];delete quoteDrafts.current[removed];writeChatDraft(removed,{message:'',attachments:[],quote:null});setConversations(data.conversations);
            if(activeConversation.current===removed){restoreComposer(data.conversationId);activeConversation.current=data.conversationId;applyHistory(data,data.conversationId,sequence);setActive(data.conversationId);setBelow(false);}
            setDeleting(null);setNotice(!conversations.some(item=>item.id===data.conversationId)&&data.turns.length===0?'Диалог удалён. Открыт новый пустой диалог.':'Диалог удалён');setError('');
        } catch(failure) {
            setDeleteError(conversationDeletionError(failure));
        } finally {setDeletionBusy(false);setDeletionProgress('');finishAction(removed,action);showExecution(activeConversation.current);}
    }
    const filtered=conversations.filter(item=>item.title.toLocaleLowerCase('ru').includes(filter.trim().toLocaleLowerCase('ru')));
    const conversationList=<div className="catalog-conversations">
        <Button type="button" variant="default" className="catalog-new-conversation" disabled={navigating.current} onClick={()=>{setFilter('');changeConversation();}}><MessageSquarePlus aria-hidden="true"/>Новый диалог</Button>
        <InputGroup className="catalog-conversation-search"><InputGroupAddon><Search aria-hidden="true"/></InputGroupAddon><InputGroupInput value={filter} onChange={event=>setFilter(event.target.value)} placeholder="Найти диалог…" aria-label="Поиск диалога"/>{filter&&<InputGroupAddon align="inline-end"><InputGroupButton aria-label="Очистить поиск диалогов" size="icon-xs" onClick={()=>setFilter('')}><X/></InputGroupButton></InputGroupAddon>}</InputGroup>
        <ScrollArea type="auto" fadeEdges className="catalog-conversations-scroll" viewportProps={{tabIndex:0,"aria-label":"Список диалогов"}}><nav aria-label="Диалоги помощника">{filtered.map((item,index)=>{
            const date=new Date(item.created_at??item.updated_at).toLocaleDateString('ru-RU',{day:'numeric',month:'long'});
            const previous=index?new Date(filtered[index-1].created_at??filtered[index-1].updated_at).toLocaleDateString('ru-RU',{day:'numeric',month:'long'}):null;
            return <div key={item.id}>{date!==previous&&<p className="catalog-conversation-day">{date}</p>}<div className="catalog-conversation-row" data-active={item.id===active}>
                <Button type="button" variant="ghost" className="catalog-conversation" title={item.title} aria-current={item.id===active?'page':undefined} disabled={deletionBusy} onClick={()=>changeConversation(item.id)}>{running[item.id]?<LoaderCircle className="motion-safe:animate-spin" role="img" aria-label="Запрос выполняется"/>:outcomes.current.has(item.id)?<CircleAlert role="img" aria-label="Запрос требует внимания"/>:<MessageSquare aria-hidden="true"/>}<span>{item.title}</span>{item.type==='description_backlog'&&<Badge variant="secondary">Бэклог</Badge>}{unread(item)&&<i className="catalog-conversation-unread" role="img" aria-label="Новые сообщения"/>}</Button>
                {item.result_event&&unread(item)&&!running[item.id]&&!outcomes.current.has(item.id)&&!["running","failed","expired"].includes(item.activity?.status??"")&&(!item.execution||item.execution.status==="completed")&&<Badge variant="secondary" className="catalog-conversation-result" tabIndex={0} title={item.result_event==="description"?"Подготовлено описание":"Подготовлены характеристики"} aria-label={item.result_event==="description"?"Подготовлено описание":"Подготовлены характеристики"}>{item.result_event==="description"?"Подготовлено описание":"Подготовлены характеристики"}</Badge>}
                <DropdownMenu><DropdownMenuTrigger asChild><Button type="button" size="icon" variant="ghost" className="catalog-conversation-menu" disabled={deletionBusy||navigating.current||!!running[item.id]} aria-label={'Действия с диалогом «'+item.title+'»'}><MoreHorizontal aria-hidden="true"/></Button></DropdownMenuTrigger><DropdownMenuPortal><DropdownMenuContent align="start" side="bottom"><DropdownMenuItem onSelect={()=>{setDeleteError('');setDeleting(item);}}><Trash2 aria-hidden="true"/>Удалить диалог</DropdownMenuItem></DropdownMenuContent></DropdownMenuPortal></DropdownMenu>
            </div></div>;
        })}{!filtered.length&&<div className="catalog-conversation-empty"><Search aria-hidden="true"/><p>{filter?'Ничего не найдено':'Пока нет диалогов'}</p>{filter&&<Button variant="link" onClick={()=>setFilter('')}>Сбросить поиск</Button>}</div>}</nav></ScrollArea>
    </div>;
    const detailPanels=<>            {descriptionReview&&<aside className="catalog-product-panel" aria-label="Проверка описания" onKeyDown={event=>{if(event.key==='Escape'){event.stopPropagation();closeDescriptionReview();}}}><header><div><h2>Проверка описания</h2><p style={{fontSize:12,lineHeight:'16px'}}>Причина и источники</p></div><Button type="button" variant="ghost" size="icon" aria-label="Закрыть проверку описания" onClick={closeDescriptionReview}><X/></Button></header><div className="catalog-product-panel-content"><ScrollArea className="catalog-product-panel-body" viewportProps={{tabIndex:0,'aria-label':'Проверка выбранного фрагмента'}}><DescriptionReviewContent review={descriptionReview}/></ScrollArea></div><footer><Button type="button" variant="outline" onClick={closeDescriptionReview} style={{fontSize:14,lineHeight:'20px'}}>Вернуться к описанию</Button></footer></aside>}
            {filePanel&&<aside className="catalog-product-panel catalog-import-panel" aria-label="Товары и настройки импорта"><header><div><h2>Прайс поставщика</h2><p>Товары и дополнительные настройки</p></div><Button type="button" variant="ghost" size="icon" aria-label="Закрыть настройки прайса" onClick={()=>setFilePanel(false)}><X aria-hidden="true"/></Button></header><div className="catalog-product-panel-content"><ScrollArea className="catalog-product-panel-body" viewportProps={{tabIndex:0,"aria-label":"Параметры импорта"}}><div ref={setFilePanelTarget} className="catalog-import-panel-body"/></ScrollArea></div></aside>}
            {sourcePanel&&<aside className="catalog-product-panel specification-inline-panel admin-type" aria-label="Источники характеристик" onKeyDown={event=>{if(event.key==='Escape'){event.stopPropagation();closeSources();}}}><header><div className="admin-copy-group"><h2 data-admin-text="panel-title">Источники и пояснения</h2><p data-admin-text="meta">Характеристики · №{sourcePanel.data.product_id}</p></div><Button type="button" variant="ghost" size="icon" ref={sourceClose} aria-label="Закрыть источники и вернуться к переписке" onClick={closeSources}><X/></Button></header><div className="catalog-product-panel-content"><ScrollArea className="catalog-product-panel-body" viewportProps={{tabIndex:0,"aria-label":"Источники характеристик"}}><div className="specification-sources-panel admin-copy-stack">{sourcePanel.product&&<p data-admin-text="meta" className="specification-sources-product">{sourcePanel.product.name}</p>}<SpecificationSources data={sourcePanel.data}/></div></ScrollArea></div><footer><Button type="button" variant="outline" onClick={closeSources}>Вернуться к предложениям</Button>{sourcePanel.product&&<Button type="button" variant="ghost" onClick={()=>{setPreview(sourcePanel.product!);setSourcePanel(null);}}>Карточка товара</Button>}</footer></aside>}
            {preview&&<ChatProductPreview key={preview.id} product={preview} onClose={()=>setPreview(null)} onSelect={product=>{selectProduct(product);if(window.innerWidth<=900)setPreview(null);}}/>}</>;
    const hasDetail=!!preview||!!sourcePanel||filePanel||!!descriptionReview;
    const title=conversations.find(item=>item.id===active)?.title||'Новый диалог';
    return <AdminLayout containedWorkspace title="ИИ-помощник" back={{href:'/admin/products',label:'К товарам'}}>
        <Dialog open={!!deleting} onOpenChange={open=>{if(!open&&!deletionBusy)setDeleting(null);}}><DialogContent onCloseAutoFocus={event=>{event.preventDefault();if(!panelOpen)input.current?.focus();}}><DialogHeader><DialogTitle>Удалить диалог?</DialogTitle><DialogDescription>«{deleting?.title}». Переписка и несохранённые черновики будут удалены без возможности восстановления. Неприменённый прайс и его файлы будут удалены. Применённый прайс, описания, характеристики и другие данные товаров сохранятся. {conversations.length===1&&'После удаления откроется новый пустой диалог.'}</DialogDescription></DialogHeader>{deletionProgress&&<p role="status" className="text-sm text-muted-foreground">{deletionProgress}</p>}{deleteError&&<p role="alert" className="text-sm text-destructive">{deleteError}</p>}<DialogFooter><Button autoFocus variant="outline" disabled={deletionBusy} onClick={()=>setDeleting(null)}>Отмена</Button><Button variant="destructive" disabled={deletionBusy} onClick={deleteConversation}>{deletionBusy&&<LoaderCircle className="motion-safe:animate-spin"/>}{deletionBusy?'Удаляю…':'Удалить диалог'}</Button></DialogFooter></DialogContent></Dialog>
        <span role="status" className="sr-only">{notice}</span>
        <div className="catalog-chat" data-backlog={backlogMode} data-product-open={!!preview||!!sourcePanel||filePanel||!!descriptionReview||backlogVisible} style={{'--chat-sidebar-width':`${sidebarWidth}px`,'--chat-right-panel-width':`${rightWidth}px`} as CSSProperties}>
            <aside className="catalog-chat-sidebar"><div className="catalog-sidebar-heading"><h2>Диалоги</h2><span>{conversations.length}</span></div>{conversationList}<div role="separator" tabIndex={0} aria-label="Ширина списка диалогов" aria-orientation="vertical" aria-valuemin={260} aria-valuemax={440} aria-valuenow={sidebarWidth} className="catalog-sidebar-resizer" onPointerDown={event=>{if(event.button!==0)return;resizeStart.current={x:event.clientX,width:sidebarWidth};event.currentTarget.setPointerCapture(event.pointerId);event.preventDefault();}} onPointerMove={event=>{if(resizeStart.current)resizeSidebar(resizeStart.current.width+event.clientX-resizeStart.current.x);}} onPointerUp={event=>{resizeStart.current=null;if(event.currentTarget.hasPointerCapture(event.pointerId))event.currentTarget.releasePointerCapture(event.pointerId);}} onPointerCancel={()=>{resizeStart.current=null;}} onLostPointerCapture={()=>{resizeStart.current=null;}} onKeyDown={event=>{if(['ArrowLeft','ArrowRight','Home','End'].includes(event.key)){event.preventDefault();resizeSidebar(event.key==='Home'?260:event.key==='End'?440:sidebarWidth+(event.key==='ArrowLeft'?-10:10));}}}/></aside>
            <section className="catalog-chat-main" aria-label="Чат с помощником">
                <header className="catalog-chat-toolbar">
                    <div className="flex min-w-0 items-center gap-3">
                        <Sheet open={panelOpen} onOpenChange={setPanelOpen}><SheetTrigger asChild><Button type="button" variant="outline" size="icon" className="catalog-chat-mobile" aria-label="Открыть диалоги"><MessagesSquare aria-hidden="true"/></Button></SheetTrigger><SheetContent side="left" className="catalog-chat-sheet w-80 max-w-[90vw] p-4"><SheetHeader className="px-0"><SheetTitle>Ваши диалоги</SheetTitle><SheetDescription>Переписка сохраняется в вашем аккаунте.</SheetDescription></SheetHeader>{conversationList}</SheetContent></Sheet>
                        <div className="min-w-0"><h2 className="truncate text-sm font-semibold" title={title}>{title}</h2><p role="status" className="mt-0.5 flex items-center gap-2 text-xs text-muted-foreground">{operation==='switch'?<><LoaderCircle aria-hidden="true" className="size-3 motion-safe:animate-spin"/>Открываю диалог…</>:available?'Помощник по каталогу':'Помощник недоступен'}</p></div>
                    </div>
                    <CatalogConversationApiUsage conversationId={active} usage={totals[active]}/>
                    <Popover><PopoverTrigger asChild><Button type="button" variant="ghost" size="icon" aria-label="О помощнике"><Info aria-hidden="true"/></Button></PopoverTrigger><PopoverContent align="end" className="max-w-[calc(100vw-32px)] space-y-3 text-sm"><p className="font-semibold">О помощнике</p><div className="catalog-chat-session-id"><span>ID чата</span><div><code>{active}</code><Button type="button" variant="ghost" size="icon" aria-label="Скопировать ID чата" onClick={()=>void copyChatId()}>{copyIdStatus==='ID скопирован'?<Check aria-hidden="true"/>:<Copy aria-hidden="true"/>}</Button></div>{copyIdStatus&&<p role="status">{copyIdStatus}</p>}</div><Badge variant="outline">{available?(aiProvider?.name??'ИИ подключён'):'ИИ не подключён'}</Badge><p className="text-[color:var(--admin-text-prose-color)]">{available&&aiProvider?.recipient?`Сообщения и выбранные данные каталога передаются в ${aiProvider.recipient}.`:'Внешний ИИ не подключён.'} В контексте модели — 6 последних обменов. Цена и наличие берутся из каталога.</p><p className="text-[color:var(--admin-text-prose-color)]">{webSearchAvailable?`Поиск источников: ${aiProvider?.search_order.join(' → ')||'настроенный провайдер'}. Точное совпадение артикула проверяется отдельно.`:'Интернет-поиск пока недоступен. Можно подготовить черновик по данным карточки.'}</p></PopoverContent></Popover>
                </header>
                <div className="catalog-chat-workspace" ref={workspaceRef}>{(preview||sourcePanel||filePanel||descriptionReview||backlogVisible)&&<div role="separator" tabIndex={0} aria-label="Ширина правой панели" aria-orientation="vertical" aria-valuemin={280} aria-valuemax={maxRightWidth} aria-valuenow={rightWidth} className="catalog-right-panel-resizer" onPointerDown={event=>{if(event.button!==0)return;rightResizeStart.current={x:event.clientX,width:rightWidth};event.currentTarget.setPointerCapture(event.pointerId);event.preventDefault();}} onPointerMove={event=>{if(rightResizeStart.current)resizeRightPanel(rightResizeStart.current.width+rightResizeStart.current.x-event.clientX);}} onPointerUp={event=>{rightResizeStart.current=null;if(event.currentTarget.hasPointerCapture(event.pointerId))event.currentTarget.releasePointerCapture(event.pointerId);}} onPointerCancel={()=>{rightResizeStart.current=null;}} onLostPointerCapture={()=>{rightResizeStart.current=null;}} onKeyDown={event=>{if(['ArrowLeft','ArrowRight','Home','End'].includes(event.key)){event.preventDefault();resizeRightPanel(event.key==='Home'?280:event.key==='End'?maxRightWidth:rightWidth+(event.key==='ArrowLeft'?10:-10));}}}/>} <div className="catalog-chat-conversation-pane" onDragOver={event=>{if(event.dataTransfer.types.includes('Files'))event.preventDefault();}} onDrop={event=>{if(event.dataTransfer.files.length){event.preventDefault();setError(hasImports?'Для другого файла начните новый диалог.':'Прикрепите Excel-прайс кнопкой скрепки.');}}} onPaste={event=>{if(event.clipboardData.files.length){event.preventDefault();setError(hasImports?'Для другого файла начните новый диалог.':'Прикрепите Excel-прайс кнопкой скрепки.');}}}>
                <div className="catalog-chat-history-frame"><CatalogConversationOutline key={active} conversationId={active} revision={JSON.stringify(turns.map(turn=>[turn.user,turn.answer,turn.cards.map(card=>card.kind)]))} onNavigate={index=>{follow.current=false;userScrollIntent.current=true;const area=scroll.current;const target=area?.querySelector<HTMLElement>(`[data-outline-turn="${index}"]`);if(area&&target){area.scrollTo({top:area.scrollTop+target.getBoundingClientRect().top-area.getBoundingClientRect().top-24,behavior:'instant'});target.focus({preventScroll:true});}}}/><ScrollArea type="always" onPointerDownCapture={event=>{if((event.target as HTMLElement).closest('[data-slot="scroll-area-scrollbar"]'))userScrollIntent.current=true;}} viewportRef={scroll} className="catalog-chat-scroll" viewportProps={{tabIndex:0,style:{overflowY:'scroll'},"aria-label":"Сообщения диалога",onWheel:()=>{userScrollIntent.current=true;},onTouchStart:()=>{userScrollIntent.current=true;},onKeyDown:event=>{if(['ArrowUp','ArrowDown','PageUp','PageDown','Home','End',' '].includes(event.key))userScrollIntent.current=true;},onScroll:()=>{const area=scroll.current;if(!area)return;const atBottom=area.scrollHeight-area.scrollTop-area.clientHeight<80;if(atBottom){follow.current=true;userScrollIntent.current=false;}else if(userScrollIntent.current){follow.current=false;userScrollIntent.current=false;}setBelow(!atBottom);}}}>
                    <div ref={thread} className="catalog-chat-thread">
                        {!available&&<div role="status" className="mb-6 rounded-xl border p-4 text-sm"><p className="font-medium">Помощник пока недоступен</p><p className="mt-1 text-muted-foreground">Сохранённые диалоги доступны для чтения. Для новых запросов нужно подключить ИИ в настройках сервера.</p></div>}
                        {!turns.length&&!pending&&!hasImports&&operation!=='switch'&&importHistory.id===active&&importHistory.state==='ready'&&<div className="catalog-chat-empty catalog-chat-welcome"><div className="catalog-welcome-icon"><Bot aria-hidden="true"/></div><h2>Чем помочь с каталогом?</h2><p>Найдём товар, дополним карточку<br/>или разберём прайс поставщика.</p><div className="catalog-welcome-prompts">{[{label:'Найти товар по описанию',text:'Найди товар по описанию: '},{label:'Заполнить описание',text:'Помоги заполнить описание товара: '},{label:'Заполнить характеристики',text:'Помоги заполнить характеристики товара: '}].map(item=><button type="button" key={item.label} disabled={busy||!available} onClick={()=>{setMessage(item.text);input.current?.focus();}}>{item.label}<ArrowUpRight aria-hidden="true"/></button>)}<button type="button" disabled={busy||!active} onClick={()=>void openBacklog()}>Бэклог описаний<ArrowUpRight aria-hidden="true"/></button><button type="button" disabled={busy||!active} onClick={()=>priceFileInput.current?.click()}>Загрузить прайс<ArrowUpRight aria-hidden="true"/></button></div></div>}
                        <CatalogFileImport onWebPhotos={ids=>{setFilePanel(false);void prepareWebPhotos(ids);}} contextInComposer key={active} onRegistryChange={onImportRegistryChange} contextTarget={importContext} onNewConversation={()=>void changeConversation()} onActiveImportChange={onActiveImportChange} fileInputRef={priceFileInput} conversationId={active} revision={turns.length} chatBusy={busy} attachmentTarget={attachmentTarget} triggerTarget={importTrigger} initialImports={importSnapshot} initialSession={importSession} onHasImports={setHasImports} onLoadState={onImportLoad} onInteract={()=>{follow.current=false;}} panelTarget={filePanelTarget} onClosePanel={()=>setFilePanel(false)} onOpenPanel={()=>{follow.current=false;setPreview(null);setSourcePanel(null);setFilePanel(true);}}/>

                        <div role="log" aria-label="История диалога" aria-live="polite" aria-relevant="additions" className="space-y-9">
                            {turns.map((turn,index)=>{const clock=replyClock(turn.answered_at);return <div key={`${active}-${index}`} data-outline-turn={index} id={`chat-${active}-turn-${index}`} tabIndex={-1} className="space-y-6"><UserMessage text={turn.user} attachments={turn.attachments} quote={turn.quoted_context} turnIndex={index}/><div className="space-y-4"><p className="flex items-center gap-2 text-xs font-semibold text-muted-foreground"><Bot className="size-4 shrink-0" aria-hidden="true"/>Помощник{clock&&<time dateTime={turn.answered_at} className="font-normal tabular-nums">{clock}</time>}</p>{showAssistantAnswer(turn.answer,turn.cards)&&<p className="whitespace-pre-wrap text-sm leading-6" data-chat-message="assistant" data-turn-index={index}>{turn.answer}</p>}<div className="space-y-4">{turn.cards.filter(card=>card.kind==='draft_choice').map((card,choiceIndex)=><div key={`choice-${choiceIndex}`} className="flex flex-wrap gap-2" role="group" aria-label="Действие с готовым черновиком">{card.choices?.map(label=><Button key={label} type="button" variant="outline" disabled={busy||!available||index!==turns.length-1||(selected.length>0&&!selected.some(product=>product.id===card.product_id))} onClick={()=>void send(undefined,false,{card,label})}>{label}</Button>)}</div>)}{productCardPresentation(turn.cards.filter(card=>card.kind!=='draft_choice')).map(({card,products,showProduct},i)=><ToolCard onReview={openDescriptionReview} key={i} onWebPhotos={ids=>void prepareWebPhotos(ids)} card={card} products={products as Product[]|undefined} showProduct={showProduct} onSelect={product=>selectProduct({...product,...(card.kind==='draft'&&card.url?{draft_token:new URL(card.url,window.location.origin).searchParams.get('description_draft')??undefined}:{})})} selectedIds={selected.map(item=>item.id)} onMore={moreProducts} busy={busy||!available} specificationsBusy={!!running[active]?.includes("характеристик")||conversations.some(item=>item.id===active&&item.activity?.kind==='specifications'&&item.activity.status==='running')} onSpecifications={card=>void prepareSpecifications(card)} onSources={(data,product)=>{sourceTrigger.current=document.activeElement as HTMLElement;follow.current=false;setPreview(null);setFilePanel(false);setSourcePanel({data,product});}} onPreview={product=>{setFilePanel(false);setSourcePanel(null);setPreview(product);}} onApplied={id=>setTurns(items=>items.map(item=>({...item,cards:item.cards.map(result=>({...result,product:result.product?.id===id?{...result.product,has_description:true}:result.product,products:result.products?.map(product=>product.id===id?{...product,has_description:true}:product)}))})))}/>)}</div><CatalogApiUsage usage={turn.api_usage}/></div></div>;})}
                            {submissions.filter(record=>record.conversation===active&&!submissionPersisted(turns,record)).map(record=><div key={record.id} className="space-y-6"><UserMessage text={record.user} attachments={record.attachments as Product[]} quote={record.quote as QuotedContext|undefined}/>{operation==='send'&&activeSend.current?.id===record.id?<div role="status" className="catalog-assistant-progress"><LoaderCircle className="size-4 shrink-0 motion-safe:animate-spin" aria-hidden="true"/><div><p>{executionClock.phase==='terminal'?'Обновляю историю…':executionClock.phase==='queued'?'Ожидание очереди':executionClock.phase==='verifying'?'Проверяю состояние запроса…':executionStatus.toLowerCase().includes('остан')?executionStatus:providerProgress?.title??executionStatus}{executionClock.phase!=='terminal'&&executionClock.seconds!==null&&<span className="catalog-progress-time">{executionClock.seconds} с</span>}</p><p className="mt-1 text-xs text-muted-foreground">{executionClock.phase==='terminal'?(providerProgress?.title==='Ошибка обращения к REG.ru'?providerProgress.detail:'Выполнение завершено. Загружаю результат.'):executionClock.phase==='verifying'?'Жду подтверждения сервера.'+(providerProgress?' Последний этап: '+providerProgress.title:' Повторно отправлять сообщение не нужно.'):executionClock.phase==='queued'?'Запрос принят сервером и ожидает запуска.':providerProgress?providerProgress.detail:executionClock.seconds!==null&&executionClock.seconds>=25?'Запрос ещё выполняется. Повторно отправлять сообщение не нужно.':'Проверяю запрос и данные каталога…'}</p></div></div>:<p className="text-xs text-muted-foreground">Ответ ещё не подтверждён в истории. Текст отправленного сообщения сохранён в этой вкладке.</p>}</div>)}
                        </div>
                    </div>
                </ScrollArea></div>
                <div className="catalog-chat-composer relative"><div>
                    {selection&&!busy&&<div className="catalog-quote-selection"><Button type="button" variant="outline" onPointerDown={event=>event.preventDefault()} onMouseDown={event=>event.preventDefault()} onClick={()=>{setQuote(selection);setSelection(null);input.current?.focus({preventScroll:true});}}><Quote aria-hidden="true"/>Цитировать выделение</Button></div>}
                    {below&&!selection&&<div className="catalog-chat-latest"><Button type="button" variant="outline" onClick={toLatest}><ArrowDown aria-hidden="true"/>К последним сообщениям</Button></div>}
                    
                    {error&&<div id="chat-error" role="alert" className="catalog-chat-error"><p>{error}</p>{errorAction&&<Button type="button" variant="outline" disabled={busy} onClick={()=>{if(errorAction.kind==='open')changeConversation(errorAction.id);else if(errorAction.kind==='more')moreProducts(errorAction.url);else refreshConversation();}}>{errorAction.kind==='open'?'Повторить открытие':errorAction.kind==='more'?'Повторить загрузку':'Проверить ответ'}</Button>}</div>}
                    <div ref={setAttachmentTarget}/>
                    <form onSubmit={send} aria-busy={busy}>
                        <Label htmlFor="catalog-chat-message" className="sr-only">Сообщение помощнику</Label>
                        {quote&&<div className="catalog-quote-preview"><Quote aria-hidden="true"/><div><p>Цитата · {quote.role==='assistant'?'Помощник':'Вы'}</p><blockquote>{quote.text}</blockquote></div><Button type="button" variant="ghost" size="icon" disabled={busy} aria-label="Убрать цитату" onClick={()=>setQuote(null)}><X/></Button></div>}
                        {!!selected.length&&<div className="catalog-attachments" aria-label="Прикреплённые товары">{selected.map(product=><div className="catalog-attachment" key={product.id}><AttachmentCover product={product}/><span className="catalog-attachment-copy"><span title={product.name}>{product.name}</span><small>{product.sku||'№ '+product.id}</small></span><Button type="button" variant="ghost" size="icon" disabled={busy} aria-label={'Убрать товар: '+product.name} onClick={()=>setSelected(items=>items.filter(item=>item.id!==product.id))}><X aria-hidden="true"/></Button></div>)}<p>Один товар на сообщение. Выбор другого заменит прикреплённый.</p><Button type="button" variant="outline" className="catalog-attachment-suggestion" disabled={busy||!available} onClick={()=>void send(undefined,true)}><FilePenLine aria-hidden="true"/>Создай описание для этого товара</Button></div>}
                        <div ref={setImportContext} className="catalog-import-context-host">{!importContext&&<ImportContextPlaceholder item={importSnapshot?.[0]}/>}</div>
                        <InputGroup className="catalog-chat-input-wrap" data-disabled={!available}>
                            <InputGroupTextarea ref={input} id="catalog-chat-message" rows={2} maxLength={1000} minLength={2} required value={message} readOnly={busy} disabled={!available||operation==='send'} aria-describedby={error?'chat-error chat-hint':'chat-hint'} onChange={event=>setMessage(event.target.value)} onKeyDown={event=>{if(event.key==='Enter'&&!event.shiftKey&&!event.nativeEvent.isComposing&&event.keyCode!==229){event.preventDefault();event.currentTarget.form?.requestSubmit();}}} placeholder="Напишите задачу или прикрепите прайс…"/>
                            <InputGroupAddon align="block-end" className="catalog-composer-actions"><div ref={setImportTrigger} className="catalog-import-trigger"/><span id="chat-hint" className="catalog-composer-hint">{operation==='send'?'Можно остановить выполнение':busy?'Дождитесь завершения запроса':'Shift + Enter — новая строка'}</span><span className="catalog-composer-count">{message.length}/1000</span>{operation==='send'?<Button type="button" variant="outline" className="catalog-send" onClick={stopWaiting} aria-label="Остановить"><Square aria-hidden="true"/><span>Остановить</span></Button>:<Button type="submit" className="catalog-send" disabled={busy||!available||message.trim().length<2} aria-label={busy?'Дождитесь завершения запроса':'Отправить сообщение'}>{busy?<LoaderCircle className="motion-safe:animate-spin" aria-hidden="true"/>:<ArrowUp aria-hidden="true"/>}<span>Отправить</span></Button>}</InputGroupAddon>
                        </InputGroup>
                        <p className="catalog-chat-disclaimer">Изменения в каталоге — только после вашего подтверждения.</p>
                    </form>
                </div></div>
                </div>
            {backlogMode&&<DescriptionBacklogPanel key={active} conversationId={active} available={available} detail={hasDetail?detailPanels:null} onChanged={()=>{onImportRegistryChange();void refreshConversation();}} onOpenDraft={token=>{setBacklogFocus(token);follow.current=false;void refreshConversation();}}/>}
            {!backlogMode&&detailPanels}
                </div>
            </section>
        </div>
    </AdminLayout>;
}
