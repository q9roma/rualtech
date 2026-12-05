import { Badge } from '@/components/ui/badge';
import { rememberOrder } from './order-state';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog';
import { useEffect, useState } from 'react';
import axios from 'axios';
import { ArrowLeft, LoaderCircle, X } from 'lucide-react';
import { Link, router, useForm } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Sheet, SheetContent, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { OrderComposition, formatOrderDate, type HistoryOrder } from './order-history-entry';
export type CustomerOrder = { id: number; date: string; dateIso?: string; cancelUrl?: string | null; repeatUrl?: string | null; paymentLabel?: string | null; notes?: string | null; statusKey: string; isOwner: boolean; accountRequested?: boolean; company: { name: string; inn: string; kpp: string | null } | null; delivery: { directions?: string|null; pickup_point?: {id:string}|null; method?: string | null; carrier?: string | null; city?: string | null; address?: string | null } | null; reference: string; statusLabel: string; total: string; lines: HistoryOrder['lines'] };
export function OrderDetails({ order: initialOrder, backHref }: { order: CustomerOrder; backHref?: string }) {
    const [order,setOrder]=useState(initialOrder);
    const [confirm,setConfirm]=useState(false);
    const [pending,setPending]=useState(false);
    const [actionError,setActionError]=useState('');
    const repeat=useForm({});
    useEffect(()=>setOrder(initialOrder),[initialOrder]);
    const cancel=async()=>{
        if(pending || !order.cancelUrl)return;
        setPending(true);setActionError('');
        try {
            const {data}=await axios.post(order.cancelUrl,{expected:order.statusKey,confirmed:true},{headers:{Accept:'application/json'}});
            setOrder(data.order);setConfirm(false);
            rememberOrder(data.order);
            router.replace({props:current=>({...current,orderNotice:data.orderNotice, ...(current.order ? {order:data.order} : {}), accountHistory:undefined}),preserveState:true,preserveScroll:true});
        } catch(error) {
            const message=axios.isAxiosError(error) ? error.response?.data?.errors?.cancel?.[0] : null;
            setActionError(message || 'Не удалось отменить заказ. Попробуйте ещё раз.');
            try { const {data}=await axios.get('/orders/'+order.id,{headers:{Accept:'application/json'}});setOrder(data.order);rememberOrder(data.order); } catch { /* Keep the last confirmed state if refresh is unavailable. */ }
            setConfirm(false);
        } finally {setPending(false);}
    };
    const deliveryLabels: Record<string, string> = { pickup: 'Самовывоз со склада', courier: 'Курьер', terminal: 'До терминала', address: 'До адреса', yandex_pvz: 'Яндекс ПВЗ' };
    const Heading = backHref ? 'h1' : 'h2';
    return <Card className="profile-order-detail" role="region" aria-label={'Заказ №'+order.reference}>
        <header className="profile-order-identity">
            <div className="profile-order-title-row"><Heading>Заказ №{order.reference}</Heading>{backHref && <Button variant="ghost" asChild><Link href={backHref}><ArrowLeft aria-hidden="true" />К моим заказам</Link></Button>}</div>
            <div className="profile-history-subheading profile-history-status"><time dateTime={order.dateIso}>{formatOrderDate(order.dateIso ?? order.date)}</time><Badge variant="secondary" data-order-status={order.statusKey}>{order.statusLabel}</Badge></div>
        </header>
        {(order.delivery || order.company || order.paymentLabel || order.notes) && <div className="profile-order-information">
            {order.delivery && <section><h2>Получение</h2>{order.delivery.method && <p>{deliveryLabels[order.delivery.method] || order.delivery.method}</p>}{order.delivery.carrier && <p>{order.delivery.carrier}</p>}{(order.delivery.city || order.delivery.address) && <p>{[order.delivery.city && !order.delivery.address?.includes(order.delivery.city) ? order.delivery.city : null,order.delivery.address].filter(Boolean).join(', ')}</p>}{order.delivery.directions && <p>{order.delivery.directions}</p>}{order.delivery.pickup_point?.id && <p>ПВЗ {order.delivery.pickup_point.id}</p>}</section>}
            {order.company && <section><h2>Организация</h2><p>{order.company.name}</p>{order.company.inn && <p>ИНН {order.company.inn}{order.company.kpp ? ' · КПП '+order.company.kpp : ''}</p>}</section>}
            {order.paymentLabel && <section><h2>Оплата</h2><p>{order.paymentLabel}</p></section>}
            {order.notes && <section><h2>Комментарий к заказу</h2><p>{order.notes}</p></section>}
        </div>}
        <section className="profile-order-composition"><h2>Состав заказа</h2><OrderComposition lines={order.lines} /><div className="profile-order-total"><span>Итого</span><strong>{order.total}</strong></div></section>
            <div className="profile-order-actions">
                {order.repeatUrl && <Button variant="outline" disabled={repeat.processing || pending} onClick={()=>repeat.post(order.repeatUrl!,{preserveScroll:true})}>Повторить</Button>}
                {order.cancelUrl && <Button variant="destructive" disabled={pending || repeat.processing} onClick={()=>setConfirm(true)}>Отменить заказ</Button>}
                {actionError && <p role="alert" className="profile-error">{actionError}</p>}
                {Object.values(repeat.errors).map((message,index)=><p key={index} role="alert" className="profile-error">{String(message)}</p>)}
            </div>
            <Dialog open={confirm} onOpenChange={open=>{if(!pending)setConfirm(open);}}><DialogContent showCloseButton={!pending} onEscapeKeyDown={event=>{if(pending)event.preventDefault();}} onPointerDownOutside={event=>{if(pending)event.preventDefault();}}><DialogHeader><DialogTitle>Отменить заказ №{order.reference}?</DialogTitle><DialogDescription>Заказ будет отменён. Это действие нельзя отменить.</DialogDescription></DialogHeader><DialogFooter><Button autoFocus variant="outline" disabled={pending} onClick={()=>setConfirm(false)}>Оставить заказ</Button><Button variant="destructive" disabled={pending} onClick={cancel}>{pending?'Отменяем…':'Подтвердить отмену'}</Button></DialogFooter></DialogContent></Dialog>
            {!order.isOwner && !order.accountRequested && <p>Чтобы сохранить заказ в аккаунте, войдите и привяжите его в разделе «Мои заказы».</p>}

    </Card>;
}
export function OrderDetailsPanel({ url, onClose, preview, onRestoreFocus }: { url?: string; onClose: () => void; preview?: CustomerOrder; onRestoreFocus?:()=>void }) {
    const [order, setOrder] = useState<CustomerOrder | null>(preview ?? null);
    const [error, setError] = useState('');
    const [attempt, setAttempt] = useState(0);
    useEffect(() => {
        if(preview || !url)return;
        const abort = new AbortController(); setError(''); setOrder(null);
        axios.get<{ order: CustomerOrder }>(url, { signal: abort.signal, headers: { Accept: 'application/json' } }).then(response => setOrder(response.data.order)).catch(error => { if (!abort.signal.aborted) setError(error.response?.status === 404 ? 'Заказ не найден или недоступен.' : 'Не удалось загрузить заказ. Попробуйте ещё раз.'); });
        return () => abort.abort();
    }, [url, attempt, preview]);
    const close = onClose;
    return <Sheet open onOpenChange={open => { if (!open) close(); }}><SheetContent className="profile-orders-sheet profile-order-sheet" onCloseAutoFocus={event=>{if(onRestoreFocus){event.preventDefault();onRestoreFocus();}}} showCloseButton={false} aria-describedby={undefined}>
        <SheetHeader className="profile-history-header"><SheetTitle>Детали заказа</SheetTitle><Button variant="ghost" size="icon" aria-label="Закрыть заказ" onClick={close}><X aria-hidden="true" /></Button></SheetHeader>
        <div className="profile-order-sheet-body">{order ? <OrderDetails order={order} /> : error ? <div className="profile-error"><p role="alert">{error}</p><Button variant="outline" onClick={() => setAttempt(value => value + 1)}>Повторить загрузку</Button></div> : <p role="status"><LoaderCircle className="profile-spinner" aria-hidden="true" />Загружаем заказ…</p>}{url && <Button asChild variant="ghost"><Link href={url}>Открыть страницу заказа</Link></Button>}</div>
    </SheetContent></Sheet>;
}
