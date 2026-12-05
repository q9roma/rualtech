import { Link } from '@inertiajs/react';
import { ArrowDown, ArrowUpRight, Server, Monitor, Network, Cpu, ShieldCheck } from 'lucide-react';
import { Page, type PageProps } from '@/components/storefront/content';
import { ContactDialog } from '@/components/storefront/contact-dialog';
import type { Direction } from '@/components/storefront/services-overview';
import { ServicesDesk } from '@/components/storefront/services-desk';
import { BrandLogo } from '@/components/storefront/brand-logo';
import { brandIdentity } from '@/components/storefront/brand-identity';

type Registry = { name: string; inn: string; ogrn: string; kpp: string; registeredOn: string; region: string | null; terminatedOn: string | null; checkedAt: string; source: string };
const preferredBrands = ['Supermicro', 'Lenovo', 'Huawei', 'MikroTik', 'Samsung', 'Asus', 'Microsoft', 'Apple', 'Acer', 'MSI', 'HP', 'Intel', 'AMD', 'Kingston', 'Logitech', 'Nvidia', 'Seagate', 'Synology', 'Ubiquiti', 'Canon'];
const brandKey = (name: string) => name.trim().toLocaleLowerCase().replace(/\s+/g, ' ');
const brandWord = (count: number) => count % 100 >= 11 && count % 100 <= 14 ? 'брендов' : count % 10 === 1 ? 'бренд' : count % 10 >= 2 && count % 10 <= 4 ? 'бренда' : 'брендов';
const catalogs = [
    { title: 'Серверы и хранение данных', category: 'Серверы и хранение данных', icon: Server, text: 'Платформы, накопители и серверные компоненты' },
    { title: 'Компьютеры и ноутбуки', category: 'Компьютеры и ноутбуки', icon: Monitor, text: 'Рабочие места для офиса и удалённой работы' },
    { title: 'Сетевое оборудование', category: 'Сетевое оборудование', icon: Network, text: 'Коммутаторы, маршрутизаторы и Wi-Fi' },
    { title: 'Комплектующие', category: 'Комплектующие', icon: Cpu, text: 'Компоненты для сборки и модернизации' },
];
export default function About(props: PageProps & { directions: Direction[]; catalogBrands: string[]; brandDestinations?: Record<string, string>; registry: Registry | null; companyAge: string | null }) {
    const { registry } = props;
    const availableBrands = [...new Map(props.catalogBrands.map(name => [brandKey(name), name])).values()];
    const brands = preferredBrands.filter(name => brandIdentity(name));
    const displayedKeys = new Set(brands.map(brandKey));
    const remainingBrands = availableBrands.filter(name => !displayedKeys.has(brandKey(name))).length;
    const checked = registry ? new Intl.DateTimeFormat('ru-RU', { timeZone: 'Europe/Moscow' }).format(new Date(registry.checkedAt)) : null;
    const registered = registry ? new Intl.DateTimeFormat('ru-RU', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'Europe/Moscow' }).format(new Date(registry.registeredOn.split('.').reverse().join('-') + 'T00:00:00+03:00')).replace(' г.', ' года') : null;
    return <Page {...props} hideSubheader><div className="about-page">
        <section className="about-hero" aria-labelledby="about-title">
            <div className="about-hero-layout"><div className="about-hero-copy"><h1 id="about-title">Оборудование для бизнеса.<br /><span>От рабочего места<br />до ИТ-инфраструктуры.</span></h1><p>Поставляем компьютеры, серверы, сетевое оборудование и программное обеспечение.</p><ContactDialog label="Обсудить задачу" service="Подбор ИТ-решения" className="about-cta" icon={<ArrowUpRight aria-hidden="true" />} /></div>
            <div className="about-hero-process" aria-label="Этапы подбора оборудования"><div className="about-selection-steps">{[['Задача', 'Уточняем программы, число пользователей, нагрузку и бюджет.'], ['Конфигурация', 'Подбираем платформу и компоненты, сверяем совместимость и возможности расширения.'], ['Комплектация', 'Уточняем состав выбранной модели, необходимые лицензии и условия поставки.']].map(([title, text], i) => <article key={title}><span className="about-step-number">{String(i + 1).padStart(2, '0')}</span><div><h3>{title}</h3><p>{text}</p></div></article>)}</div></div></div>
            {registry && props.companyAge && <a className="about-age" href="#company-details"><strong>{props.companyAge}</strong><span>Дата регистрации по ЕГРЮЛ — {registered}<span className="about-age-source">Источник даты регистрации: ФНС России</span></span><ArrowDown size={24} aria-hidden="true" /></a>}
        </section>
        <ServicesDesk directions={props.directions} title="направления работы" />
        <section className="about-brands" aria-labelledby="about-brands-title"><div className="about-brand-intro"><span className="about-label">производители</span><h2 id="about-brands-title">бренды,<br />с которыми работаем</h2>{remainingBrands > 0 && <Link href={`${props.navigation.catalog}?sort=brand`} className="about-text-link">Ещё {remainingBrands} {brandWord(remainingBrands)}<ArrowUpRight size={16} aria-hidden="true" /></Link>}</div><div className="about-brand-grid">{brands.map(name => {
            const href = props.brandDestinations?.[brandKey(name)]?.trim();
            const logo = <span className="about-brand-art"><BrandLogo identity={brandIdentity(name)!} label={name} /></span>;
            return href ? <Link key={name} href={href} aria-label={`${name} — каталог`} className="about-brand-cell">{logo}<ArrowUpRight size={14} aria-hidden="true" /></Link>
                : <div key={name} className="about-brand-cell">{logo}</div>;
        })}</div></section>
        <section className="about-catalog" aria-labelledby="about-catalog-title"><div className="about-section-heading"><div><span className="about-label">каталог</span><h2 id="about-catalog-title">к оборудованию — напрямую</h2></div><Link href={props.navigation.catalog} className="about-text-link">Весь каталог <ArrowUpRight size={18} /></Link></div><div className="about-catalog-grid">{catalogs.map(({ title, category, icon: Icon, text }) => <Link key={title} href={`${props.navigation.catalog}?category=${encodeURIComponent(category)}`} className="about-catalog-card"><div className="about-catalog-symbol"><Icon size={20} strokeWidth={1.5} aria-hidden="true" /></div><div><h3>{title}</h3><p>{text}</p></div><ArrowUpRight size={20} aria-hidden="true" /></Link>)}</div></section>
        <section id="company-details" tabIndex={-1} className="about-details" aria-labelledby="about-details-title"><div className="about-details-heading"><ShieldCheck size={24} aria-hidden="true" /><h2 id="about-details-title">открытые данные компании</h2><a href="https://egrul.nalog.ru/" target="_blank" rel="noopener noreferrer" className="about-text-link">ЕГРЮЛ ФНС <ArrowUpRight size={18} /></a></div>{registry ? <><h3>{registry.name}</h3><dl>{[['ИНН', registry.inn], ['ОГРН', registry.ogrn], ['КПП', registry.kpp], ['Дата регистрации', registry.registeredOn], ['Регион', registry.region], ...(registry.terminatedOn ? [['Дата прекращения', registry.terminatedOn]] : [])].filter(([, value]) => value).map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}</dl><p className="about-source">Источник: поиск ЕГРЮЛ ФНС России. Проверено {checked}. Сведения на дату проверки. Электронную выписку можно получить на сайте ФНС по ИНН.</p></> : <p>Сведения ЕГРЮЛ временно недоступны. Найти ООО «АЛТЕХ» на сайте ФНС можно по ИНН 5029287690.</p>}</section>
    </div></Page>;
}
