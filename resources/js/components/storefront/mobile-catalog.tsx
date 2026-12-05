import { useEffect, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowLeft, ChevronRight, LayoutGrid } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { StorefrontSheet } from './storefront-sheet';
import { categoryLabel } from './category-label';
import { categoryIcon } from './category-icon';
import { taskCollections } from './task-collections';
import type { CatalogProps } from '@/types/catalog';

export function MobileCatalog({ navigation, bottom = false, activeRoute = false }: Pick<CatalogProps, 'navigation'> & { bottom?: boolean; activeRoute?: boolean }) {
    const [open, setOpen] = useState(false);
    const [activeName, setActiveName] = useState('');
    const back = useRef<HTMLButtonElement>(null);
    const previous = useRef('');
    const sections = useRef<HTMLElement>(null);
    const categories = [...(navigation.catalogCategories ?? []), { name: 'Подборки', url: navigation.catalog, children: [] }];
    const active = categories.find(item => item.name === activeName);
    useEffect(() => { if (activeName) back.current?.focus(); else sections.current?.querySelector<HTMLButtonElement>(`button[data-category="${previous.current}"]`)?.focus(); }, [activeName]);
    const close = () => { previous.current = ''; setActiveName(''); setOpen(false); };
    return <StorefrontSheet title="Каталог товаров" closeLabel="Закрыть каталог" open={open} onOpenChange={value => { setOpen(value); if (!value) { setActiveName(''); previous.current = ''; } }} trigger={<Button type="button" className={bottom ? "storefront-bottom-catalog" : "storefront-mobile-catalog storefront-hero-catalog"} aria-current={activeRoute ? "page" : undefined} aria-label="Каталог товаров" title="Каталог товаров">{bottom ? <LayoutGrid aria-hidden="true" /> : <span className="catalog-trigger-icon" aria-hidden="true"><span /><span /><span /></span>}<span>Каталог</span></Button>}>
        <div className="storefront-mobile-sheet-body">
            {active ? <div className="mobile-catalog-detail" onKeyDown={event => { if (event.key === 'ArrowLeft') { event.preventDefault(); setActiveName(''); } }}>
                <Button ref={back} variant="ghost" className="mobile-catalog-back" onClick={() => setActiveName('')}><ArrowLeft />Все разделы</Button>
                <h3>{categoryLabel(active.name)}</h3>
                <nav aria-label={categoryLabel(active.name)}>
                    {active.name === 'Подборки' ? taskCollections.map(item => item.ready ? <Link key={item.title} href={`${navigation.catalog}?collection=workplace`} onClick={close}>{item.title}<ChevronRight /></Link> : <span className="mobile-catalog-pending" key={item.title}>{item.title}<small>Скоро</small></span>) : <>
                        <Link href={active.url} onClick={close}>Все товары раздела<ChevronRight /></Link>
                        {active.children?.map(child => <Link key={child.name} href={child.url} onClick={close}>{child.name}<ChevronRight /></Link>)}
                    </>}
                </nav>
            </div> : <nav ref={sections} aria-label="Разделы каталога">
                <Link href={navigation.catalog} onClick={close}>Весь каталог<ChevronRight /></Link>
                <Link href="/about" onClick={close}>О компании<ChevronRight /></Link>
                {categories.map((category, index) => { const Icon = categoryIcon(category.name); return <button type="button" key={category.name} data-category={index} onClick={() => { previous.current = String(index); setActiveName(category.name); }} onKeyDown={event => { if (event.key === 'ArrowRight') { event.preventDefault(); previous.current = String(index); setActiveName(category.name); } }}><Icon aria-hidden="true" /><span>{categoryLabel(category.name)}</span><ChevronRight aria-hidden="true" /></button>; })}
            </nav>}
        </div>
    </StorefrontSheet>;
}
