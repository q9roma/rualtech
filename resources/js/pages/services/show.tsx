import { Link } from '@inertiajs/react';
import { ArrowUpRight, Check } from 'lucide-react';
import { Page, Entries, RichContent, type Entry, type PageProps } from '@/components/storefront/content';
import { ContactDialog } from '@/components/storefront/contact-dialog';
import { EquipmentHelp } from '@/components/storefront/equipment-help';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';

export default function Service(props: PageProps & { service: Entry; category: Entry; features: string[]; related: Entry[] }) {
    return <Page {...props} headingInContent breadcrumbs={[{ name: 'Услуги', url: props.navigation.services }, { name: props.category.name, url: props.category.url }]}>
        <div className="service-detail service-detail-legacy service-body">
            <div className="service-detail-layout"><div className="service-detail-main">
                {props.service.image && <img className="service-detail-image" src={props.service.image} alt=""/>}
                {props.content && <section className="service-detail-description" aria-label="Описание услуги"><RichContent html={props.content}/></section>}
                {props.features.length > 0 && <section className="service-detail-features" aria-labelledby="service-features-title"><header className="service-detail-section-head"><h2 id="service-features-title">Особенности услуги</h2></header><ul>{props.features.map((feature, index) => <li key={index}><Check aria-hidden="true"/><span data-service-text="body">{feature}</span></li>)}</ul></section>}
            </div><Card className="service-detail-request"><CardContent><p data-service-text="meta">Стоимость и состав работ</p><h2 data-service-text="heading">{props.service.price || 'По запросу'}</h2><p data-service-text="prose">Обсудим вашу задачу, состав работ и сроки.</p><ContactDialog service={props.service.name} label="Обсудить услугу" icon={<ArrowUpRight aria-hidden="true"/>}/><Button asChild variant="ghost"><Link href={props.category.url}>Все услуги категории</Link></Button></CardContent></Card></div>
            {props.related.length > 0 && <section className="service-detail-related" aria-labelledby="service-related-title"><header className="service-detail-section-head"><h2 id="service-related-title">Другие услуги</h2></header><Entries items={props.related}/></section>}
            <EquipmentHelp service={props.service.name}/>
        </div>
    </Page>;
}
