import { currentOrder } from './order-state';
import { OrderDetailsPanel } from './order-details';
import { useEffect, useRef, useState, type ReactNode, type Ref } from 'react';
import axios from 'axios';
import { router, usePage, useRemember } from '@inertiajs/react';
import { LoaderCircle, X } from 'lucide-react';
import { Calendar } from '@/components/ui/calendar';
import { Popover, PopoverContent, PopoverAnchor } from '@/components/ui/popover';
import { ru } from 'react-day-picker/locale';
import type { DateRange } from 'react-day-picker';
import { Button } from '@/components/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription, SheetTrigger, SheetClose } from '@/components/ui/sheet';
import { Empty, EmptyHeader, EmptyTitle, EmptyDescription } from '@/components/ui/empty';
import { ScrollArea } from '@/components/ui/scroll-area';
import { OrderSummary, type HistoryOrder, type DemoProduct, formatOrderDate } from './order-history-entry';
export { OrderHistoryEntry } from './order-history-entry';
import { openCustomerOrder } from './order-navigation';

type OrderDates = { from: string; to: string };
const noDates: OrderDates = { from: '', to: '' };
function dateValue(date: Date) { return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`; }
function parseDate(value: string) { const [year, month, day] = value.split('-').map(Number); return new Date(year, month - 1, day); }
type History = { orders: { data: HistoryOrder[]; total: number; current_page: number; last_page: number }; orderFilter: string };
const filters: Record<string, string> = { all: 'Все', 'prototype-pending-confirmation': 'Ожидает подтверждения', 'prototype-confirmed': 'Подтверждён', 'prototype-ready': 'Готов к выдаче', 'prototype-completed': 'Завершён', 'prototype-cancelled': 'Отменён' };
const demoOrders: HistoryOrder[] = Array.from({ length: 24 }, (_, index) => ({
    id: index + 1, reference: `DEMO-${1024 - index}`, status: ['Ожидает подтверждения', 'Завершён', 'Отменён'][index % 3], statusKey: ['prototype-pending-confirmation', 'prototype-completed', 'prototype-cancelled'][index % 3], total: '24 000 ₽', date: `${24 - index}.11.2026 12:30`,
    lines: [{ id: index * 2 + 1, name: 'Тестовый монитор 27 дюймов', sku: 'DEMO-MONITOR', quantity: 2, total: '20 000 ₽' }, { id: index * 2 + 2, name: 'Тестовая клавиатура', sku: 'DEMO-KEYBOARD', quantity: 2, total: '4 000 ₽' }],
}));
function demoHistory(filter: string, page: number, dates: OrderDates, product?: DemoProduct): History {
    const orders = demoOrders.filter(order => {
        const [day, month, year] = order.date.split(' ')[0].split('.');
        const date = `${year}-${month.padStart(2, '0')}-${day.padStart(2, '0')}`;
        return (!dates.from || date >= dates.from) && (!dates.to || date <= dates.to);
    }).filter(order => filter === 'all' || (filter === 'active' ? !['prototype-completed', 'prototype-cancelled'].includes(order.statusKey) : order.statusKey === (filter.startsWith('prototype-') ? filter : `prototype-${filter}`)));
    return { orders: { data: orders.slice((page - 1) * 5, page * 5).map(order => ({ ...order, lines: order.lines.map((line, index) => index === 0 && product ? { ...line, ...product, sku: null } : index === 1 ? { ...line, name: 'Товар без обложки (пример)' } : line) })), total: orders.length, current_page: page, last_page: Math.max(1, Math.ceil(orders.length / 5)) }, orderFilter: filter };
}
export function OrderFeed({ demo, filter, dates, selectedOrder, demoProduct, pageLayout = false }: { demo: boolean; filter: string; dates: OrderDates; selectedOrder?: number; demoProduct?: DemoProduct; pageLayout?: boolean }) {
    const { orderDetailsUrl, orderDetailsSource, accountHistory } = usePage<{ orderDetailsUrl?: string; orderDetailsSource?: string; accountHistory?: History }>().props;
    const initialHistory = pageLayout && !demo && !selectedOrder && !dates.from && accountHistory?.orderFilter === filter ? accountHistory : undefined;
    const openOrder = openCustomerOrder;
    const [demoSelection,setDemoSelection]=useState<HistoryOrder|null>(null);
    const feedKey = `order-feed:${usePage().component}:${pageLayout}:${demo}:${filter}:${dates.from}:${dates.to}`;
    const [orders, setOrders] = useRemember<HistoryOrder[]>(initialHistory?.orders.data.map(currentOrder) ?? [],feedKey);
    const [page, setPage] = useRemember(initialHistory?.orders.current_page ?? 1,feedKey+':page');
    const [meta, setMeta] = useState<History['orders'] | null>(initialHistory?.orders ?? null);
    const [loading, setLoading] = useState(!initialHistory);
    const [error, setError] = useState('');
    const [attempt, setAttempt] = useState(0);
    const viewport = useRef<HTMLDivElement>(null);
    const sentinel = useRef<HTMLDivElement>(null);
    const requested = useRef(false);
    useEffect(() => {
        if (initialHistory && page === initialHistory.orders.current_page && attempt === 0) return;
        const abort = new AbortController();
        setLoading(true); setError(''); requested.current = true;
        const request = demo ? new Promise<History>(resolve => {
            // Same asynchronous feed as the real API; synthetic data never reaches the server.
            const timer = window.setTimeout(() => resolve(demoHistory(filter, page, dates, demoProduct)), 250);
            abort.signal.addEventListener('abort', () => window.clearTimeout(timer), { once: true });
        }) : axios.get<History>('/account/orders/history', { params: { status: filter, page, ...(dates.from ? { date_from: dates.from, date_to: dates.to } : {}), ...(selectedOrder ? { order: selectedOrder } : {}) }, signal: abort.signal, headers: { Accept: 'application/json', 'Cache-Control': 'no-cache' } }).then(result => result.data);
        request.then(result => {
            if (abort.signal.aborted) return;
            setOrders(previous => [...new Map([...previous, ...result.orders.data.map(currentOrder)].map(order => [order.id, order])).values()]);
            setMeta(result.orders);
        }).catch(error => {
            if (!abort.signal.aborted) setError(error.response?.status === 401 ? 'Войдите в аккаунт, чтобы посмотреть заказы.' : 'Не удалось загрузить заказы. Попробуйте ещё раз.');
        }).finally(() => { if (!abort.signal.aborted) { requested.current = false; setLoading(false); } });
        return () => abort.abort();
    }, [demo, filter, dates, selectedOrder, page, attempt, demoProduct]);
    useEffect(() => { const update = (event: Event) => { const changed = (event as CustomEvent).detail; setOrders(previous => previous.map(order => order.id === changed.id ? {...order,...changed,status:changed.statusLabel} : order).filter(order => filter === 'all' || order.statusKey === filter || (filter === 'active' && !['prototype-completed','prototype-cancelled'].includes(order.statusKey)))); }; window.addEventListener('storefront:order-updated',update); return () => window.removeEventListener('storefront:order-updated',update); },[filter]);
    const hasMore = !!meta && meta.current_page < meta.last_page;
    useEffect(() => {
        if (loading || error || !hasMore || !sentinel.current) return;
        const observer = new IntersectionObserver(entries => {
            if (entries.some(entry => entry.isIntersecting) && !requested.current) {
                requested.current = true;
                setPage(value => value + 1);
            }
        }, { root: viewport.current, rootMargin: '240px 0px' });
        observer.observe(sentinel.current);
        return () => observer.disconnect();
    }, [hasMore, loading, error, meta]);
    const visibleOrders=orders.map(currentOrder).filter(order=>filter==='all' || order.statusKey===filter || order.statusKey==='prototype-'+filter || (filter==='active' && !['prototype-completed','prototype-cancelled'].includes(order.statusKey)));
    const feed = <div className="profile-history-feed">{demoSelection && <OrderDetailsPanel preview={{...demoSelection,statusLabel:demoSelection.status,isOwner:true,company:null,delivery:null}} onClose={()=>setDemoSelection(null)} />}
        
        <ul className="profile-history-list">{visibleOrders.map(order => <li className="profile-history-order" key={order.id}>
            <OrderSummary order={order} onOpen={openOrder} onDemo={demo?()=>setDemoSelection(order):undefined} />
        </li>)}</ul>
        {!loading && !error && meta && !visibleOrders.length && <Empty><EmptyHeader><EmptyTitle>{filter === 'all' && !dates.from ? 'Заказов пока нет' : 'Таких заказов нет'}</EmptyTitle><EmptyDescription>{dates.from ? 'Выберите другой период или сбросьте фильтр по дате.' : filter === 'all' ? 'Здесь появятся оформленные заказы.' : 'Выберите другой статус.'}</EmptyDescription></EmptyHeader></Empty>}
        <div ref={sentinel} className="profile-history-end" aria-live="polite">
            {loading ? <span role="status"><LoaderCircle className="profile-spinner" size={18} aria-hidden="true" />Загружаем заказы…</span> : error ? <div className="profile-error"><p role="alert">{error}</p><Button variant="outline" onClick={() => setAttempt(value => value + 1)}>Повторить загрузку</Button></div> : null}
        </div>
    </div>;
    return pageLayout ? feed : <ScrollArea className="profile-history-scroll" type="always" viewportRef={viewport} viewportProps={{ tabIndex: 0, 'aria-label': 'История заказов' }}>{feed}</ScrollArea>;
}
function OrderFilterSelect({ label, value, text, options, onChange, triggerRef, onCloseAutoFocus }: { label: string; value: string; text: string; options: Record<string, string>; onChange: (value: string) => void; triggerRef?: Ref<HTMLButtonElement>; onCloseAutoFocus?: (event: Event) => void }) {
    return <Select value={value} onValueChange={onChange}><SelectTrigger ref={triggerRef} className="profile-history-filter-trigger" data-active={value !== 'all'} title={text} aria-label={label}><SelectValue>{text}</SelectValue></SelectTrigger><SelectContent position="popper" onCloseAutoFocus={onCloseAutoFocus}>{Object.entries(options).map(([key, name]) => <SelectItem key={key} value={key} disabled={key === 'range'}>{name}</SelectItem>)}</SelectContent></Select>;
}
export function OrdersBrowser({ demo = false, initialOrderId, initialFilter = 'all', demoProduct, pageLayout = false }: { demo?: boolean; initialOrderId?: number; initialFilter?: string; demoProduct?: DemoProduct; pageLayout?: boolean }) {
    const component = usePage().component;
    const memoryKey = `orders:${component}:${pageLayout?'page':'sheet'}:${demo?'demo':'real'}`;
    const [filter, setFilter] = useRemember(initialFilter, memoryKey+':filter');
    const [selectedOrder, setSelectedOrder] = useState(initialOrderId);
    const [dates, setDates] = useRemember<OrderDates>(noDates, memoryKey+':dates');
    const [calendarOpen, setCalendarOpen] = useState(false);
    const [period, setPeriod] = useRemember('all', memoryKey+':period');
    const periodTrigger = useRef<HTMLButtonElement>(null);
    const openCalendarAfterSelect = useRef(false);
    const periodLabels: Record<string, string> = { all: 'Период', today: 'Сегодня', week: 'Последние 7 дней', month: 'Последние 30 дней', custom: 'Выбрать даты…' };
    const choosePeriod = (value: string) => {
        if (value === 'custom') { setDraftDates(dates.from ? { from: parseDate(dates.from), to: parseDate(dates.to) } : undefined); openCalendarAfterSelect.current = true; return; }
        setPeriod(value);
        if (value === 'all') { setDates(noDates); return; }
        const end = demo ? new Date(2026, 10, 24) : parseDate(new Intl.DateTimeFormat('en-CA',{timeZone:'Europe/Moscow',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date()));
        const start = new Date(end); start.setDate(start.getDate() - (value === 'week' ? 6 : value === 'month' ? 29 : 0));
        setDates({ from: dateValue(start), to: dateValue(end) });
    };
    const [draftDates, setDraftDates] = useState<DateRange>();
    const dateLabel = dates.from ? `${formatOrderDate(dates.from)} — ${formatOrderDate(dates.to)}` : 'Период';
    return <>            <div className="profile-history-toolbar">{selectedOrder ? <Button variant="outline" onClick={() => setSelectedOrder(undefined)}>Все заказы</Button> : <OrderFilterSelect label="Статус заказа" value={filter} text={filters[filter] ?? ({active:'В работе',completed:'Завершённые',cancelled:'Отменённые'} as Record<string,string>)[filter]} options={filters} onChange={setFilter} />}
                {!selectedOrder && <div className="profile-history-date-filter">
                    <Popover open={calendarOpen} onOpenChange={setCalendarOpen}>
                        <PopoverAnchor asChild><div className="profile-history-period-anchor"><OrderFilterSelect label="Период заказов" value={period} text={period === 'range' ? dateLabel : periodLabels[period]} options={{ ...periodLabels, ...(period === 'range' ? { range: dateLabel } : {}) }} onChange={choosePeriod} triggerRef={periodTrigger} onCloseAutoFocus={event => { if (openCalendarAfterSelect.current) { event.preventDefault(); openCalendarAfterSelect.current = false; setCalendarOpen(true); } }} /></div></PopoverAnchor>
                        <PopoverContent className="profile-history-calendar" align="end" aria-label="Период заказов" onCloseAutoFocus={event => { event.preventDefault(); periodTrigger.current?.focus(); }}>
                            <Calendar mode="range" locale={ru} weekStartsOn={1} selected={draftDates} onSelect={setDraftDates} defaultMonth={draftDates?.from ?? (demo ? new Date(2026, 10, 24) : undefined)} autoFocus />
                            <div className="profile-history-calendar-actions"><Button variant="ghost" disabled={!dates.from && !draftDates?.from} onClick={() => { setDraftDates(undefined); setPeriod('all'); setDates(noDates); setCalendarOpen(false); }}>Сбросить</Button><Button disabled={!draftDates?.from} onClick={() => { if (draftDates?.from) { setPeriod('range'); setDates({ from: dateValue(draftDates.from), to: dateValue(draftDates.to ?? draftDates.from) }); setCalendarOpen(false); } }}>Применить</Button></div>
                        </PopoverContent>
                    </Popover>

                </div>}
            </div>
            {<OrderFeed key={`${filter}:${selectedOrder ?? 'all'}:${dates.from}:${dates.to}`} demo={demo} filter={filter} dates={dates} selectedOrder={selectedOrder} demoProduct={demoProduct} pageLayout={pageLayout} />}</>;
}
export function OrdersDialog({ children, demo = false, initialOrderId, onOpenChange }: { children: ReactNode; demo?: boolean; initialOrderId?: number; onOpenChange?: (open: boolean) => void }) {
    const { profileDemoProduct } = usePage<{ profileDemoProduct?: DemoProduct }>().props;
    const [open, setOpen] = useState(false);

    return <Sheet open={open} onOpenChange={value => { setOpen(value); onOpenChange?.(value); }}>
        <SheetTrigger asChild>{children}</SheetTrigger>
        <SheetContent side="right" className="profile-orders-sheet" showCloseButton={false}>
            <SheetHeader className="profile-history-header"><div><SheetTitle>{initialOrderId ? 'Ваш заказ' : 'Все заказы'}</SheetTitle>{demo && <SheetDescription>Тестовые заказы · реальные данные не используются</SheetDescription>}</div><SheetClose asChild><Button variant="ghost" size="icon" aria-label="Закрыть заказы"><X aria-hidden="true" /></Button></SheetClose></SheetHeader>
            {open && <OrdersBrowser demo={demo} initialOrderId={initialOrderId} demoProduct={profileDemoProduct} />}
        </SheetContent>
    </Sheet>;
}
