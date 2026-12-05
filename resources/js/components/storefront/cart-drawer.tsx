import { useEffect, useRef, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { ShoppingCart, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Popover, PopoverAnchor, PopoverContent } from '@/components/ui/popover';
import { ProductCoverMedia } from './product-cover-media';
import type { Cart, CartLine } from '@/types/commerce';

const cartAdded = 'storefront:cart-added';
const cartToggle = 'storefront:cart-toggle';
const cartOpenChanged = 'storefront:cart-open-changed';
export function openCartDrawer() {
    window.dispatchEvent(new Event(cartAdded));
}

export function CartPreviewTrigger({ count }: { count: number }) {
    const [expanded, setExpanded] = useState(false);
    useEffect(() => {
        const changed = (event: Event) => setExpanded((event as CustomEvent<boolean>).detail);
        window.addEventListener(cartOpenChanged, changed);
        return () => window.removeEventListener(cartOpenChanged, changed);
    }, []);
    return <Button type="button" variant="outline" className="storefront-header-cart" aria-label={`Корзина, товаров: ${count}`} aria-haspopup="dialog" aria-expanded={expanded} aria-controls={expanded ? 'cart-preview-panel' : undefined} onClick={() => window.dispatchEvent(new Event(cartToggle))}>
        <ShoppingCart size={18} aria-hidden="true" /><span className="storefront-cart-label">Корзина</span><span className="storefront-cart-count" aria-live="polite">{count}</span>
    </Button>;
}

function PreviewLine({ line }: { line: CartLine }) {
    const [failedSource, setFailedSource] = useState<string | null>(null);
    return <article className="cart-drawer-line" aria-label={line.name}>
        <div className="cart-drawer-cover"><ProductCoverMedia key={line.image} image={failedSource === line.image ? null : line.image} preview={line.imagePreview} background={line.imageBackground} brand={line.brand} category={line.category} alt="" size="thumb" onError={() => setFailedSource(line.image)} /></div>
        <div className="cart-drawer-copy"><h3>{line.url ? <Link href={line.url}>{line.name}</Link> : line.name}</h3>
            {line.sku && <p className="cart-drawer-meta">Артикул: {line.sku}</p>}
            <div className="cart-drawer-line-amount"><span>{line.quantity} шт.</span><strong>{line.total}</strong></div>
            {line.available === false && <p className="cart-drawer-error">Недоступен для заказа</p>}
        </div>
    </article>;
}

export function CartDrawer() {
    const { cartPreview: cart, cartUrl, checkoutUrl } = usePage<{ cartPreview?: Cart | null; cartUrl: string; checkoutUrl: string }>().props;
    const [open, setOpen] = useState(false);
    const [anchor, setAnchor] = useState<HTMLElement | null>(null);
    const [mobile, setMobile] = useState(false);
    const virtualAnchor = useRef({ getBoundingClientRect: () => new DOMRect() });
    useEffect(() => {
        const locate = () => {
            const bottom = document.querySelector<HTMLElement>('.storefront-bottom-nav a[aria-label^="Корзина,"]');
            const desktop = document.querySelector<HTMLElement>('.storefront-header-cart');
            const visible = (element: HTMLElement | null) => !!element && element.getClientRects().length > 0 && getComputedStyle(element).visibility !== 'hidden';
            const target = visible(desktop) ? desktop : visible(bottom) ? bottom : null;
            setAnchor(target);
            setMobile(target === bottom && !!bottom);
            virtualAnchor.current = { getBoundingClientRect: () => target?.getBoundingClientRect() ?? new DOMRect() };
        };
        const show = () => { locate(); setOpen(true); };
        const toggle = () => { locate(); setOpen(value => !value); };
        locate();
        window.addEventListener('resize', locate);
        window.addEventListener('scroll', locate, { passive: true });
        window.addEventListener(cartAdded, show);
        window.addEventListener(cartToggle, toggle);
        return () => { window.removeEventListener(cartAdded, show); window.removeEventListener(cartToggle, toggle); window.removeEventListener('resize', locate); window.removeEventListener('scroll', locate); };
    }, []);
    useEffect(() => {
        window.dispatchEvent(new CustomEvent(cartOpenChanged, { detail: open && !!anchor && !!cart }));
        return () => { window.dispatchEvent(new CustomEvent(cartOpenChanged, { detail: false })); };
    }, [open, anchor, !!cart]);
    if (!cart) return null;
    const checkoutBlocked = !cart.lines.length || cart.issues.length > 0 || cart.lines.some(line => line.available === false);
    return <Popover open={open && !!anchor} onOpenChange={setOpen} modal={false}>
        <PopoverAnchor virtualRef={virtualAnchor} />
        <PopoverContent id="cart-preview-panel" className="cart-drawer" side={mobile ? 'top' : 'bottom'} align="end" sideOffset={8} collisionPadding={8} avoidCollisions={true} updatePositionStrategy="always"
            aria-labelledby="cart-preview-title"
            onOpenAutoFocus={event => event.preventDefault()} onCloseAutoFocus={event => event.preventDefault()}
            // Radix also loops Tab in non-modal popovers. Keep native page tab order.
            onKeyDownCapture={event => { if (event.key === 'Tab') event.stopPropagation(); }}
            onInteractOutside={event => event.preventDefault()}
            onEscapeKeyDown={() => { if (document.activeElement?.closest('.cart-drawer')) anchor?.focus({ preventScroll: true }); }}>
            <div className="cart-drawer-header"><h2 id="cart-preview-title">Корзина</h2><Button className="cart-drawer-close" variant="ghost" size="icon-sm" aria-label="Закрыть корзину" onClick={() => { setOpen(false); anchor?.focus({ preventScroll: true }); }}><X className="size-3" aria-hidden="true" /></Button></div>
            <div className="cart-drawer-list" tabIndex={0} aria-label="Товары в корзине">
                {cart.lines.map(line => <PreviewLine key={line.id} line={line} />)}
                {!cart.lines.length && <div className="cart-drawer-empty"><p>Корзина пуста</p><p className="cart-drawer-meta">Добавьте товары из каталога — они появятся здесь.</p></div>}
                {cart.issues.map(issue => <p role="alert" className="cart-drawer-error" key={issue}>{issue}</p>)}
            </div>
            {!!cart.lines.length && <div className="cart-drawer-footer"><div className="cart-drawer-total"><span>Итого</span><strong aria-live="polite">{cart.total}</strong></div>
                <div className="cart-drawer-actions"><Button asChild variant="outline"><Link href={cartUrl} onClick={() => setOpen(false)}>В корзину</Link></Button>
                {checkoutBlocked ? <Button disabled>Оформить</Button> : <Button asChild><Link href={checkoutUrl} onClick={() => setOpen(false)}>Оформить</Link></Button>}</div>
            </div>}
        </PopoverContent>
    </Popover>;
}


