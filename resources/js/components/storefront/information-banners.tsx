import { Link } from '@inertiajs/react';
import { ArrowUpRight } from 'lucide-react';
import { AnimatedLogo } from './animated-logo';

function BannerAction() { return <span className="direction-info-action" aria-hidden="true"><ArrowUpRight size={24}/></span>; }

export function InformationBanners({ homeUrl, id = 'direction-information' }: { homeUrl: string; id?: string }) {
    return <nav id={id} className="direction-information" aria-label="Доставка и компания">
                        <Link href="/delivery" className="direction-info-banner direction-info-delivery">
                            <div className="direction-info-footer"><div className="direction-info-copy"><h2>Условия доставки</h2><p>Курьером или транспортной компанией. Сроки и стоимость согласуем при заказе.</p></div><BannerAction /></div>
                            <div className="direction-info-visual"><img className="direction-info-vehicle" src="/images/figma-delivery-van-full.png" alt="" /></div>

                        </Link>
                        <Link href={'/about'} className="direction-info-banner direction-info-company">
                            <AnimatedLogo className="direction-info-brand" bannerFrame />
                            <div className="direction-info-company-footer direction-info-footer"><div><h2>О компании</h2><p>Поставляем оборудование и подбираем ИТ-решения для бизнеса.</p></div><BannerAction /></div>
                        </Link>
                    </nav>;
}
