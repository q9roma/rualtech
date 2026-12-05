
import { useEffect, useRef } from 'react';
import { usePage } from '@inertiajs/react';
import { Check, LayoutGrid } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { categoryIcon } from './category-icon';
import type { CatalogProps } from '@/types/catalog';

export function SubcategoryCards({ categories, selected, loading, onSelect }: Pick<CatalogProps, 'categories'> & { selected: string; loading: boolean; onSelect: (category: string) => void }) {
    const { url } = usePage();
    const strip = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (!window.matchMedia('(max-width: 800px)').matches) return;
        const container = strip.current;
        const active = container?.querySelector<HTMLElement>('[aria-current="page"]');
        if (!container || !active) return;
        const bounds = container.getBoundingClientRect();
        const card = active.getBoundingClientRect();
        if (card.left < bounds.left || card.right > bounds.right) container.scrollLeft += card.left - bounds.left - (parseFloat(getComputedStyle(container).scrollPaddingLeft) || 0);
    }, [selected]);
    const root = categories.find(item => item.category === selected || item.children?.some(child => child.name === selected));
    if (!root?.children?.length) return null;
    const rows = [{ name: root.category, label: 'Все товары раздела', count: root.products_count, url: root.url || `/catalog?category=${encodeURIComponent(root.category)}` }, ...root.children.map(child => ({ name: child.name, label: child.name, count: child.count, url: child.url }))];
    return <nav className="catalog-subcategories" aria-label="Подкатегории">
        <div ref={strip} className="catalog-subcategory-grid" onKeyDown={event => {
            if (!window.matchMedia('(max-width: 800px)').matches) return;
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            const links = Array.from(event.currentTarget.querySelectorAll<HTMLAnchorElement>('a'));
            const current = links.indexOf(document.activeElement as HTMLAnchorElement);
            if (current < 0) return;
            event.preventDefault();
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? links.length - 1 : Math.max(0, Math.min(links.length - 1, current + (event.key === 'ArrowRight' ? 1 : -1)));
            links[next]?.focus({ preventScroll: true });
            links[next]?.scrollIntoView({ block: 'nearest', inline: 'start' });
        }}>{rows.map(row => {
            const Icon = row.name === root.category ? LayoutGrid : categoryIcon(row.name);
            const active = selected === row.name;
            const target = new URL(row.url, 'http://localhost');
            const query = new URL(url, 'http://localhost').searchParams;
            query.forEach((value, key) => { if (!['category', 'collection', 'collection_categories', 'page'].includes(key) && !key.startsWith('collection_categories[')) target.searchParams.append(key, value); });
            const href = target.pathname + target.search;
            return <Button asChild key={row.name} variant="outline" className="catalog-subcategory-card" aria-current={active ? 'page' : undefined} aria-disabled={loading}><a href={href} onClick={event => { if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return; event.preventDefault(); if (!loading && !active) onSelect(row.name); }}>
                <Icon className="catalog-subcategory-icon" aria-hidden="true" />
                <span className="catalog-subcategory-text"><span>{row.label}</span></span>
                {active && <Check className="catalog-subcategory-check" aria-hidden="true" />}
            </a></Button>;
        })}</div>
    </nav>;
}
