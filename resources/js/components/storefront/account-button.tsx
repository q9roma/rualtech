import { User } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { AuthForm } from '@/components/storefront/auth-form';
import { OrdersDialog } from '@/components/storefront/orders-dialog';

export function AccountButton({ enabled, home, compact = false, bottom = false, showDemo = true }: { enabled: boolean; home: string; compact?: boolean; bottom?: boolean; showDemo?: boolean }) {
    const { authenticated, profileDemoEnabled } = usePage<{ authenticated: boolean; profileDemoEnabled?: boolean }>().props;
    const label = bottom ? <><User aria-hidden="true" /><span>Войти</span></> : <><span className="storefront-account-icon"><img src="/images/figma-account.svg" alt="" /></span>{!compact && 'Войти'}</>;
    const demo = showDemo && profileDemoEnabled && !compact ? <OrdersDialog demo><Button variant="outline" className="storefront-account-button">Тест: все заказы</Button></OrdersDialog> : null;
    if (authenticated && enabled) return <Button asChild variant="outline" className={`storefront-account-button${bottom ? ' storefront-bottom-account' : ''}`}><Link href="/account" aria-label="Личный кабинет"><User aria-hidden="true" />{!compact && <span>{bottom ? 'Профиль' : 'Кабинет'}</span>}</Link></Button>;
    return <>{demo}<Button type="button" disabled={!enabled} variant="outline" className={`storefront-account-button${bottom ? " storefront-bottom-account" : ""}`} aria-label="Войти в личный кабинет" title="Личный кабинет" onClick={event => window.dispatchEvent(new CustomEvent('storefront:auth', { detail: event.currentTarget }))}>{label}</Button></>;
}

/** One shared dialog for header, mobile navigation and auth-required redirects. */
export function StorefrontAuthDialog({ home }: { home: string }) {
    const { url, props } = usePage<{ authenticated: boolean }>();
    const [open, setOpen] = useState(false);
    const [register, setRegister] = useState(false);
    const trigger = useRef<HTMLElement | null>(null);
    useEffect(() => {
        const mode = new URL(url, window.location.origin).searchParams.get('auth');
        if (props.authenticated) { setOpen(false); return; }
        if (mode === 'login' || mode === 'register') { setRegister(mode === 'register'); setOpen(true); }
    }, [url, props.authenticated]);
    useEffect(() => {
        const show = (event: Event) => { trigger.current = (event as CustomEvent<HTMLElement>).detail ?? null; setRegister(false); setOpen(true); };
        const restore = (event: PageTransitionEvent) => { if (event.persisted) window.location.reload(); };
        window.addEventListener('storefront:auth', show);
        window.addEventListener('pageshow', restore);
        return () => { window.removeEventListener('storefront:auth', show); window.removeEventListener('pageshow', restore); };
    }, []);
    const close = () => {
        setOpen(false); setRegister(false);
        const current = new URL(window.location.href);
        if (current.searchParams.has('auth')) {
            current.searchParams.delete('auth');
            router.replace({ url: current.pathname + current.search + current.hash, preserveState: true, preserveScroll: true });
        }
    };
    return <Dialog open={open && !props.authenticated} onOpenChange={value => value ? setOpen(true) : close()}>
        <DialogContent className="storefront-auth-modal" aria-describedby={undefined} onCloseAutoFocus={event => { if (trigger.current?.isConnected) { event.preventDefault(); trigger.current.focus(); } }}>
            <DialogTitle className="sr-only">{register ? 'Регистрация' : 'Вход в кабинет'}</DialogTitle>
            <AuthForm key={register ? 'register' : 'login'} register={register} home={home} onSwitch={() => setRegister(value => !value)} onSuccess={close} />
        </DialogContent>
    </Dialog>;
}
