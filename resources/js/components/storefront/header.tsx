import { CartPreviewTrigger } from './cart-drawer';
import { AccountButton } from '@/components/storefront/account-button';
import { useEffect, useRef, useState } from 'react';
import { ContactDialog } from '@/components/storefront/contact-dialog';
import { CatalogMenu } from '@/components/storefront/catalog-menu';
import { AnimatedLogo } from '@/components/storefront/animated-logo';
import { Link, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { LiveSearch } from '@/components/storefront/live-search';
import { MobileCatalog } from './mobile-catalog';
import type { CatalogProps } from '@/types/catalog';

export function StorefrontHeader({ navigation }: Pick<CatalogProps, 'navigation'>) {
    const { url, props } = usePage<{ commerceEnabled: boolean; cartUrl: string; cartSummary: { count: number } }>();
    const isHome = url.split('?')[0] === '/';
    const headerRef = useRef<HTMLElement>(null);
    const metrics = useRef({ height: 0, threshold: 180 });
    const [compact, setCompact] = useState(false);
    useEffect(() => {
        const bar = headerRef.current?.querySelector<HTMLElement>('.storefront-search-bar');
        if (!bar) return;
        const measure = () => document.documentElement.style.setProperty('--storefront-scroll-offset', `${Math.ceil(bar.getBoundingClientRect().height) + 28}px`);
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(bar);
        return () => {
            observer.disconnect();
            document.documentElement.style.removeProperty('--storefront-scroll-offset');
        };
    }, []);
    useEffect(() => {
        const header = headerRef.current;
        if (!header) return;
        const measure = () => {
            if (!compact) {
                metrics.current = { height: header.offsetHeight, threshold: header.offsetTop + header.offsetHeight - 90 };
            }
        };
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(header);
        const scroll = () => setCompact(window.scrollY > metrics.current.threshold);
        scroll();
        window.addEventListener('scroll', scroll, { passive: true });
        return () => { observer.disconnect(); window.removeEventListener('scroll', scroll); };
    }, [compact]);
    return <header ref={headerRef} style={compact ? { height: metrics.current.height } : undefined} className={`storefront-header${compact ? ' storefront-header-compact' : ''}`}>
        <div className="storefront-header-row">
            <div className="storefront-header-contacts"><ContactDialog label="Написать" className="storefront-write-button" icon={<img src="/images/figma-message.svg" width="16" height="16" alt="" />} /><a href="mailto:office@rualtech.ru">office@rualtech.ru</a><a href="tel:+74952753533">+7 (495) 275-35-33</a><Link href="/about" aria-current={url.split('?')[0] === '/about' ? 'page' : undefined}>О компании</Link></div>
            <div className="storefront-header-profile"><AccountButton enabled={props.commerceEnabled} home={navigation.home} showDemo={false} /></div>
        </div>
        <div className={`storefront-search-bar storefront-themed-hero${isHome ? ' storefront-themed-hero-home' : ' storefront-themed-hero-inner'}`}>
        <form action={navigation.catalog} method="get" role="search" aria-label="Поиск по каталогу" className="storefront-hero-search">
            <Link href={navigation.home} aria-label="Алтех — главная" className="storefront-logo"><AnimatedLogo /></Link>
            <MobileCatalog navigation={navigation} />
            <CatalogMenu />
            <LiveSearch catalogUrl={navigation.catalog} />
            <Button type="submit" variant="secondary" size="icon" className="storefront-hero-submit" aria-label="Найти"><img src="/images/figma-search-button.svg" width="16" height="16" alt="" /></Button>
        {props.commerceEnabled && <CartPreviewTrigger count={props.cartSummary?.count ?? 0} />}
        </form>
        </div>
    </header>;
}
