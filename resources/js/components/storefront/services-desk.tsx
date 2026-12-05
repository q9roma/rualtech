import { Link } from '@inertiajs/react';
import { ArrowUpRight } from 'lucide-react';
import artwork from './services-desk-art.json';
import type { Direction } from './services-overview';

const homeImages: Record<string, string> = { workplaces: '01-workplace', 'servers-storage': '02-servers', networks: '03-network', software: '04-software', 'meeting-rooms': '05-meeting', printing: '06-print', power: '07-ups', 'pc-upgrade': '08-pc-build' };

export function ServicesDesk({ directions, title, compact = false, hideTitle = false, mobileCarousel = false }: { directions: Direction[]; title: string; compact?: boolean; hideTitle?: boolean; mobileCarousel?: boolean }) {
    return <section className={`storefront-services desk-services${compact ? ' service-directions' : ''} desk-home-illustrations${mobileCarousel ? " desk-mobile-carousel" : ""}`} aria-label={title}>
        {!hideTitle && <h2>{title}</h2>}
        <div className="desk-grid" onKeyDown={event => {
            if (!mobileCarousel || !window.matchMedia('(max-width: 700px)').matches || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            const links = Array.from(event.currentTarget.querySelectorAll<HTMLAnchorElement>('.desk-card__link'));
            const current = links.indexOf(document.activeElement as HTMLAnchorElement);
            if (current < 0) return;
            event.preventDefault();
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? links.length - 1 : Math.max(0, Math.min(links.length - 1, current + (event.key === 'ArrowRight' ? 1 : -1)));
            links[next]?.focus({ preventScroll: true });
            links[next]?.scrollIntoView({ block: 'nearest', inline: 'start' });
        }}>{artwork.cards.map(card => {
            const direction = directions.find(item => item.slug === card.slug);
            if (!direction) return null;
            const lastSpace = card.title.lastIndexOf(' ');
            return <article key={card.slug} className={card.classes} data-direction={card.slug}>
                <div className="desk-home-scene" aria-hidden="true"><img src={`/images/illustrations-20261125-v1/grid/img/${homeImages[card.slug]}@2x.png`} alt="" loading="lazy" decoding="async" /></div>
                <h3 className="desk-card__title"><Link className="desk-card__link" href={direction.url}>{card.title.slice(0, lastSpace + 1)}<span className="desk-nw">{card.title.slice(lastSpace + 1)}<ArrowUpRight className="desk-arr" aria-hidden="true" /></span></Link></h3>
                <p className="desk-card__text">{card.description}</p>
            </article>;
        })}</div>
    </section>;
}
