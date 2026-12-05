import { Link } from '@inertiajs/react';
import { InformationBanners } from '@/components/storefront/information-banners';
import { ContactDialog } from '@/components/storefront/contact-dialog';
import { Button } from '@/components/ui/button';
import { Empty, EmptyHeader, EmptyTitle, EmptyDescription, EmptyContent } from '@/components/ui/empty';
import { EquipmentHelp } from '@/components/storefront/equipment-help';
import { ServicePreparation } from '@/components/storefront/service-detail-sections';
import { Page, Pagination, type PageProps, type PaginationData } from '@/components/storefront/content';
import { ProductCard } from '@/components/storefront/product-card';
import type { Direction } from '@/components/storefront/services-overview';
import type { Product } from '@/types/catalog';
import { ServiceLandingHero } from '@/components/storefront/service-landing-hero';
import { DirectionFacts, DirectionConversation } from '@/components/storefront/direction-selection';
import { HomeCatalog } from '@/components/storefront/home-sections';


type Section = { key: string; title: string; text: string; total: number; products: Product[]; url: string; pagination: Omit<PaginationData<never>, 'data'> | null };
export type DirectionPageProps = PageProps & { brief: string; directionKey: string; directionUrl: string; selectedCollection: string; sections: Section[]; directions: Direction[] };

export default function DirectionPage(props: DirectionPageProps) {
    return <DirectionContent key={`${props.directionKey}:${props.selectedCollection}`} {...props}/>;
}
function DirectionContent(props: DirectionPageProps) {
    const selected = props.sections.find(section => section.key === props.selectedCollection);
    return <Page {...props} serviceHero={!selected} hideSubheader={!selected} headingInContent title={selected?.title ?? props.title} description={selected?.text ?? props.description}
        breadcrumbs={[{ name: 'Услуги', url: props.navigation.services }, ...(selected ? [{ name: props.title, url: props.directionUrl }] : [])]}>
        <div className="service-page service-detail">
            {!selected && <ServiceLandingHero title={props.title} description={props.description} directionKey={props.directionKey} homeUrl={props.navigation.home} servicesUrl={props.navigation.services} />}
            <div className="service-body">
                {!selected ? <>
                    <DirectionFacts directionKey={props.directionKey} />
                    <div className="direction-categories">{props.sections.filter(group => group.products.length > 0).map(group => <HomeCatalog key={group.key} title={group.title} showFilters={false} products={group.products} total={group.total} filters={[]} activeFilter="" homeUrl={props.navigation.home} catalogUrl={group.url} />)}</div>
                    <div className="direction-support-and-information">
                    <DirectionConversation service={props.title} directionKey={props.directionKey} />
                    <InformationBanners homeUrl={props.navigation.home} />
                    </div>
                </> : <>
                    <section id="service-equipment" className="service-catalog" aria-labelledby="service-catalog-title">
                        <header className="service-detail-section-head"><h2 id="service-catalog-title">{selected.title}</h2><Button asChild variant="outline"><Link href={props.directionUrl}>Об услуге</Link></Button></header>
                        <nav className="service-category-navigation" aria-label="Категории направления">{props.sections.map(group => <Button asChild variant={group.key === selected.key ? 'secondary' : 'outline'} key={group.key}><Link href={group.url} aria-current={group.key === selected.key ? 'page' : undefined}>{group.title}<span className="service-equipment-count">{group.total}</span></Link></Button>)}</nav>
                        {selected.products.length > 0 ? <div className="service-catalog-products" role="region" aria-label={selected.title}>{selected.products.map(product => <ProductCard key={product.id} product={product} variant="standard"/>)}</div> : <Empty className="service-catalog-empty"><EmptyHeader><EmptyTitle data-service-text="heading">Подбор по запросу</EmptyTitle><EmptyDescription data-service-text="prose">В этой подборке пока нет опубликованных товаров. Уточним варианты под ваши требования.</EmptyDescription></EmptyHeader><EmptyContent><ContactDialog service={props.title + ': ' + selected.title} label="Запросить варианты"/></EmptyContent></Empty>}
                        {selected.pagination && <Pagination data={selected.pagination}/>}
                    </section>
                    <ServicePreparation brief={props.brief} />
                    <EquipmentHelp service={props.title}/>
                </>}
            </div>
        </div>
    </Page>;
}
