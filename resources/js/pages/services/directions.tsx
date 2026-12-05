import { Page, type PageProps } from '@/components/storefront/content';
import { ServicesOverview, type Direction } from '@/components/storefront/services-overview';
import { EquipmentHelp } from '@/components/storefront/equipment-help';
import { ServiceLandingHero } from '@/components/storefront/service-landing-hero';

export default function Directions(props: PageProps & { directions: Direction[] }) {
    return <Page {...props} serviceHero hideSubheader>
        <div className="service-page service-detail service-directions-page">
            <ServiceLandingHero title={props.title} description={props.description} homeUrl={props.navigation.home} servicesUrl={props.navigation.services} />
            <ServicesOverview directions={props.directions} title="Направления услуг" hideTitle />
            <EquipmentHelp service="Подбор оборудования и ПО" />
        </div>
    </Page>;
}
