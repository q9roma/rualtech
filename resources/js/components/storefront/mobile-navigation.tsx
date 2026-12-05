import { useEffect, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { Home, ShoppingCart } from 'lucide-react';
import { AccountButton } from './account-button';
import { MobileCatalog } from './mobile-catalog';
import type { CatalogProps } from '@/types/catalog';

export function MobileNavigation({ navigation }: Pick<CatalogProps, 'navigation'>) {
    const { url, props } = usePage<{ commerceEnabled: boolean; cartUrl: string; cartSummary?: { count: number } }>();
    const [editing, setEditing] = useState(false);
    useEffect(() => {
        let frame = 0;
        const update = () => { cancelAnimationFrame(frame); frame = requestAnimationFrame(() => setEditing(!!document.activeElement?.matches('input:not([type="checkbox"]):not([type="radio"]), textarea, [contenteditable="true"]'))); };
        document.addEventListener('focusin', update);
        document.addEventListener('focusout', update);
        update();
        return () => { cancelAnimationFrame(frame); document.removeEventListener('focusin', update); document.removeEventListener('focusout', update); };
    }, []);
    const path = url.split(/[?#]/)[0];
    const links = [{ name: 'Главная', href: navigation.home, icon: Home }];
    return <nav className="storefront-bottom-nav" aria-label="Основная навигация" data-editing={editing}>
        {links.map(({ name, href, icon: Icon }) => {
            const target = new URL(href, 'http://localhost').pathname;
            const active = target === '/' ? path === '/' : path === target || path.startsWith(`${target}/`);
            return <Link key={href} href={href} aria-current={active ? 'page' : undefined}><Icon aria-hidden="true" /><span>{name}</span></Link>;
        })}
        <MobileCatalog navigation={navigation} bottom activeRoute={path === new URL(navigation.catalog, 'http://localhost').pathname || path.startsWith('/product/')} />
        <Link href={props.cartUrl} aria-current={path === new URL(props.cartUrl, 'http://localhost').pathname ? 'page' : undefined} aria-label={`Корзина, товаров: ${props.cartSummary?.count ?? 0}`}><span className="storefront-bottom-icon"><ShoppingCart aria-hidden="true" />{!!props.cartSummary?.count && <span className="storefront-bottom-count" aria-hidden="true">{props.cartSummary.count > 99 ? '99+' : props.cartSummary.count}</span>}</span><span>Корзина</span></Link>
        <AccountButton enabled={props.commerceEnabled} home={navigation.home} compact bottom />
    </nav>;
}
