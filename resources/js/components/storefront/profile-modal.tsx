import { OrderSummary } from './order-history-entry';
import { openCustomerOrder } from './order-navigation';
import { useEffect, useId, useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowRight, ShoppingCart, LoaderCircle, User } from 'lucide-react';
import { Avatar as AvatarPrimitive } from 'radix-ui';
import { Button } from '@/components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Empty, EmptyHeader, EmptyTitle, EmptyDescription } from '@/components/ui/empty';
import { ProductPlaceholder } from './product-placeholder';
import { pluralRu } from '@/lib/russian-plural';
import { ProfileDetails } from './profile-details';

import { PasswordSettings } from './password-settings';

type RecentOrder = { date: string; dateIso?: string; statusKey: string; id: number; reference: string; total: string; itemCount: number; lineCount: number; url: string; status: string; repeatUrl: string | null; product: { name: string; image: string | null; brand: string | null } | null };
export type ProfilePreview = { buyer: { name: string; email: string }; totalOrders: number; orders: RecentOrder[] };

export function ProfileModal({ embedded = false, compact = false, bottom = false }: { embedded?: boolean; compact?: boolean; bottom?: boolean }) {
    const { url, props } = usePage<{ cartSummary?: { count: number }; cartUrl?: string; customerIdentity?: ProfilePreview['buyer'] }>();
    const [open, setOpen] = useState(embedded);
    const [detailsOpen, setDetailsOpen] = useState(false);
    const [identity, setIdentity] = useState(props.customerIdentity);
    const titleId = useId();
    useEffect(() => { setIdentity(props.customerIdentity); }, [props.customerIdentity]);
    const [preview, setData] = useState<ProfilePreview | null>(null);
    // Embedded profile already has its identity in the server response. Only the
    // popover needs the separate recent-orders preview request.
    const data = preview ?? (embedded && identity ? { buyer: identity, totalOrders: 0, orders: [] } : null);
    const [error, setError] = useState('');
    const [attempt, setAttempt] = useState(0);
    const repeat = useForm({});
    const logout = useForm({ return_to: url });
    useEffect(() => { setOpen(embedded); setData(null); }, [url, embedded]);
    useEffect(() => {
        if (embedded) return;
        if (!open) { setData(null); return; }
        const controller = new AbortController();
        setError(''); setData(null);
        fetch('/account/preview', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' }, signal: controller.signal })
            .then(async response => {
                if (response.status === 401) {
                    setOpen(false);
                    router.visit(url, { onSuccess: () => window.dispatchEvent(new Event('storefront:auth')) });
                    return null;
                }
                if (!response.ok) throw new Error('preview');
                return response.json() as Promise<ProfilePreview>;
            }).then(value => { if (!controller.signal.aborted) { setData(value); if (value) setIdentity(value.buyer); } })
            .catch(() => { if (!controller.signal.aborted) setError('Не удалось загрузить профиль. Попробуйте ещё раз.'); });
        return () => controller.abort();
    }, [open, attempt, embedded]);
    const close = () => setOpen(false);
    const count = props.cartSummary?.count ?? 0;
    const displayName = identity?.name?.trim() || identity?.email?.trim() || 'Мой профиль';
    const content = <>
            <div className="profile-info">
                <AvatarPrimitive.Root className="profile-avatar" data-slot="avatar"><AvatarPrimitive.Fallback data-slot="avatar-fallback">{data ? displayName.split(/\s+/).slice(0, 2).map(part => Array.from(part)[0]).join('').toLocaleUpperCase() : error ? '?' : <LoaderCircle className="profile-spinner" size={20} aria-hidden="true" />}</AvatarPrimitive.Fallback></AvatarPrimitive.Root>
                <h2 id={titleId} className="profile-title">{data ? `Здравствуйте, ${displayName}!` : 'Ваш профиль'}</h2>
            </div>
            {!data && !error && <span role="status" className="sr-only">Загружаем профиль…</span>}
            {error && <div className="profile-error"><p role="alert">{error}</p><Button variant="outline" onClick={() => setAttempt(value => value + 1)}>Повторить</Button>{!embedded && <Button asChild variant="ghost"><Link href="/account/orders">Мои заказы</Link></Button>}</div>}
            {data && <>
                <div className="profile-tiles">
                    <ProfileDetails email={data.buyer.email} onOpenChange={setDetailsOpen} onSaved={buyer => { setIdentity(buyer); setData(value => value ? { ...value, buyer } : value); }} />
                    <Link href={props.cartUrl ?? '/cart'} onClick={close} className="profile-tile"><span className="profile-media"><ShoppingCart size={16} aria-hidden="true" /></span><span className="profile-copy"><span className="profile-label">Корзина</span><span className="profile-muted">{count ? `${count} ${pluralRu(count, ['товар', 'товара', 'товаров'])}` : 'Пока пусто'}</span></span></Link>
                </div>
                {!embedded && <section className="profile-orders" aria-label="Последние заказы"><h2>Последние заказы</h2>
                    {data.orders.length ? <ul>{data.orders.map(order => <li key={order.id} className="profile-order">
                        <OrderSummary order={order} onOpen={(url,trigger)=>{close();openCustomerOrder(url,trigger);}} />

                    </li>)}</ul> : <Empty className="profile-empty"><EmptyHeader><EmptyTitle>Заказов пока нет</EmptyTitle><EmptyDescription>Здесь появятся оформленные заказы.</EmptyDescription></EmptyHeader></Empty>}
                    <Link href="/account/orders" onClick={close} className="profile-all"><span className="profile-check"><img src="/images/profile/check.svg" alt="" /></span><span className="profile-copy"><span className="profile-label">Мои заказы</span></span><ArrowRight size={16} aria-hidden="true" /></Link>
                </section>}
                <div className="profile-footer"><Button variant="secondary" disabled={logout.processing} onClick={()=>{ logout.transform(()=>({return_to:url})); logout.post('/logout',{preserveState:false,onSuccess:close}); }}>{logout.processing?'Выходим…':'Выйти'}</Button><PasswordSettings compact onOpenChange={setDetailsOpen} /></div>
            </>}
        </>;
    if (embedded) return <section className="storefront-profile-modal profile-account-page" aria-labelledby={titleId}>{content}</section>;
    return <Popover modal={false} open={open} onOpenChange={value=>{if(!value && detailsOpen)return;setOpen(value);repeat.clearErrors();}}><PopoverTrigger asChild><Button type="button" variant="outline" className={`storefront-account-button profile-trigger${bottom?' storefront-bottom-account':''}`} aria-label="Личный кабинет" title={displayName || 'Личный кабинет'}>{bottom?<><User aria-hidden="true" /><span>Профиль</span></>:<><span className="storefront-account-icon"><img src="/images/figma-account.svg" alt="" /></span>{!compact && <span className="profile-trigger-label">Кабинет</span>}</>}</Button></PopoverTrigger><PopoverContent className="storefront-profile-modal" align="end" side={bottom?'top':'bottom'} sideOffset={8} collisionPadding={16} aria-labelledby={titleId} onInteractOutside={event=>{if(detailsOpen)event.preventDefault();}} onEscapeKeyDown={event=>{if(detailsOpen)event.preventDefault();}}>{content}</PopoverContent></Popover>;
}
