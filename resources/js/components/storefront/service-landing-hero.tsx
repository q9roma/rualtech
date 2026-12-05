import { Fragment } from 'react';
import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
const illustrations: Record<string, string> = { workplaces: '01-workplace', 'servers-storage': '02-servers', networks: '03-network', software: '04-software', 'meeting-rooms': '05-meeting', printing: '06-print', power: '07-ups', 'pc-upgrade': '08-pc-build-cooler' };
// Visible alpha bounds (alpha > 8/255), measured from the supplied PNGs.
// A square viewBox normalizes the larger side without distorting the artwork.
// Overflow and the surrounding padding preserve the faint outer shadow.
const artworkBounds: Record<string, [number, number, number, number]> = {
    workplaces: [46, 71, 914, 889], 'servers-storage': [72, 83, 888, 878],
    networks: [148, 198, 812, 888], software: [179, 194, 858, 858],
    'meeting-rooms': [149, 42, 906, 840], printing: [92, 55, 868, 907],
    power: [123, 76, 837, 785], 'pc-upgrade': [48, 128, 912, 832],
};

export function ServiceLandingHero({title, description, directionKey, homeUrl, servicesUrl}: {title:string; description?:string|null; directionKey?:string; homeUrl:string; servicesUrl:string}) {
    const illustration = directionKey ? illustrations[directionKey] : undefined;
    const animated = !!directionKey && ['workplaces', 'networks', 'meeting-rooms', 'pc-upgrade'].includes(directionKey);
    const bounds = directionKey ? artworkBounds[directionKey] : undefined;
    const side = bounds ? Math.max(bounds[2] - bounds[0], bounds[3] - bounds[1]) : 960;
    const viewBox = bounds ? `${(bounds[0] + bounds[2] - side) / 2} ${(bounds[1] + bounds[3] - side) / 2} ${side} ${side}` : '0 0 960 960';
    return <header className="service-intro" data-direction={directionKey} data-neutral={!directionKey || undefined}>
        <nav className="storefront-breadcrumbs" aria-label="Хлебные крошки"><ol>
            {[{name:'Главная',url:homeUrl},...(directionKey ? [{name:'Услуги',url:servicesUrl}] : [])].map((crumb,index)=><Fragment key={crumb.url}>{index>0&&<li aria-hidden="true"><ChevronRight size={12}/></li>}<li><Link href={crumb.url}>{crumb.name}</Link></li></Fragment>)}
            <li aria-hidden="true"><ChevronRight size={12}/></li><li aria-current="page">{title}</li>
        </ol></nav>
        <div className="service-intro-stage">
            {illustration && <div className="service-hero-visual" aria-hidden="true"><svg viewBox={viewBox} focusable="false">
                <image href={`/images/illustrations-20261125-v1/services/${animated ? 'svg-loop' : 'svg'}/${illustration}.svg`} width="960" height="960" />
            </svg></div>}
            <div className="service-intro-copy"><h1>{title}</h1>{description&&<p>{description}</p>}</div>
        </div>
    </header>;
}


