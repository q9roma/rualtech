import { OrderDetailsHost } from '@/components/storefront/order-navigation';
import { StorefrontAuthDialog } from '@/components/storefront/account-button';
import { type PropsWithChildren, type ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import type { CatalogProps } from '@/types/catalog';
import { StorefrontHeader } from '@/components/storefront/header';
import { Logo } from '@/components/storefront/logo';
import { ContactDialog } from '@/components/storefront/contact-dialog';
import { CartDrawer } from '@/components/storefront/cart-drawer';
import { MobileNavigation } from '@/components/storefront/mobile-navigation';
import { Hero } from '@/components/storefront/hero';
import { DeliveryNotice, type OrderNotice } from '@/components/storefront/delivery-notice';

export default function StorefrontLayout({ children, navigation, subheader, serviceHero = false }: PropsWithChildren<Pick<CatalogProps, 'navigation'> & { subheader?: ReactNode; serviceHero?: boolean }>) {
    const { url, props } = usePage<{ orderNotice?: OrderNotice | null; orderDetailsBackgroundUrl?: string }>();
    const content = <>
        <a href="#main" className="sr-only focus:not-sr-only focus:p-4">Перейти к содержимому</a>
        <StorefrontHeader navigation={navigation} />
        <StorefrontAuthDialog home={navigation.home} />
        <CartDrawer />
        <OrderDetailsHost />
        <MobileNavigation navigation={navigation} />
        <main id="main" tabIndex={-1} className={(props.orderDetailsBackgroundUrl ?? url).split('?')[0] === '/' ? 'storefront-home-main' : 'storefront-page-main'}>{(props.orderDetailsBackgroundUrl ?? url).split('?')[0] === '/' && <><Hero /><DeliveryNotice order={props.orderNotice} /></>}{subheader}{children}</main>
        <footer id="contact" className="storefront-footer">
            <div className="storefront-footer-top">
                <div className="storefront-footer-identity">
                    <Link href={navigation.home} className="storefront-footer-brand" aria-label="Алтех — главная"><Logo /></Link>
                </div>
                <nav className="storefront-footer-section" aria-label="Разделы сайта">
                    <div className="storefront-footer-links">{[{name: 'О компании', url: '/about'}, {name: 'Каталог', url: navigation.catalog}, {name: 'Услуги', url: navigation.services}, {name: 'Блог', url: navigation.blog}, {name: 'Доставка', url: '/delivery'}, ...(navigation.pages ?? [])].map(link => <Link key={link.url} href={link.url}>{link.name}</Link>)}</div>
                </nav>
                <div className="storefront-footer-section storefront-footer-contacts">
                    <div className="storefront-footer-links"><a href="tel:+74952753533"><span className="footer-contact-label">Телефон</span><span>+7 (495) 275-35-33</span></a><a href="mailto:office@rualtech.ru"><span className="footer-contact-label">Почта</span><span>office@rualtech.ru</span></a></div>
                    <ContactDialog label="Написать" className="storefront-footer-write" icon={<img src="/images/figma-message.svg" width="16" height="16" alt="" />} />
                </div>
            </div>
            {!!navigation.legal?.length && <div className="storefront-footer-legal-band"><nav className="storefront-footer-legal" aria-label="Юридическая информация">{navigation.legal.map(link => <a key={link.url} href={link.url}>{link.name}</a>)}<a href="/legal/privacy-policy#documents">Документы</a></nav></div>}
        </footer>
    </>;
    return serviceHero ? <div className="storefront-service-hero-layout">{content}</div> : content;
}
