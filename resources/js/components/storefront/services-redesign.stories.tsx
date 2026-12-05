import type { Meta, StoryObj } from '@storybook/react-vite';
import { App, router } from '@inertiajs/react';
import { useEffect } from 'react';
import DirectionPage, { type DirectionPageProps } from '@/pages/services/direction';
import { serviceContent } from './service-content';
import type { Product } from '@/types/catalog';

// Local demo products follow product-card.stories.tsx; no stock, cart or catalogue API calls.
const demoProduct: Product = {
    id: 26, name: 'Сервер для корпоративной инфраструктуры', sku: 'ALT-SRV-026',
    brand: 'Алтех', category: 'Серверы', categoryTone: 'sky', availability: 'В наличии',
    formattedPrice: '185 000 ₽', url: '/product/26', inStock: true, hasPrice: true, canAddToCart: false,
};
const equipmentSections: DirectionPageProps['sections'] = [
    { key: 'platforms', title: 'Серверные платформы', text: 'Демонстрационная подборка: платформы для корпоративных приложений, баз данных и виртуальных машин. Комплектацию каждой модели уточняем отдельно.', total: 4, url: '/services/servers-storage?collection=platforms', pagination: null,
        products: [demoProduct,
            { ...demoProduct, id: 27, name: 'Серверная платформа для виртуализации и корпоративных баз данных', brand: 'Supermicro', sku: 'DEMO-SRV-002', formattedPrice: '240 000 ₽' },
            { ...demoProduct, id: 28, name: 'Стоечный сервер', brand: 'HP', sku: 'DEMO-SRV-003', formattedPrice: '198 500 ₽' },
            { ...demoProduct, id: 29, name: 'Башенный сервер для офиса', brand: 'Dell', sku: 'DEMO-SRV-004', formattedPrice: '175 900 ₽' }],
    },
    { key: 'storage', title: 'Системы хранения и NAS', text: 'Локальный пример второго набора товаров для проверки переключения вкладок. Все значения демонстрационные.', total: 2, url: '/services/servers-storage?collection=storage', pagination: null,
        products: [{ ...demoProduct, id: 30, name: 'Сетевое хранилище для рабочих файлов', category: 'Системы хранения данных', brand: 'Synology', sku: 'DEMO-NAS-001', formattedPrice: '65 000 ₽' },
            { ...demoProduct, id: 31, name: 'Система резервного хранения', category: 'Системы хранения данных', brand: 'QNAP', sku: 'DEMO-NAS-002', formattedPrice: '78 000 ₽' }],
    },
    { key: 'parts', title: 'Серверные компоненты', text: 'Демонстрация категории без опубликованных товаров.', total: 0, products: [], url: '/services/servers-storage?collection=parts', pagination: null },
];

const labels: Record<string, string> = { workplaces: 'Оснащение рабочих мест', 'servers-storage': 'Серверы и хранение данных', networks: 'Сети и Wi-Fi', 'meeting-rooms': 'Переговорные и видеосвязь', printing: 'Печать и расходные материалы', power: 'Бесперебойное питание', 'pc-upgrade': 'Сборка и модернизация ПК', software: 'Программное обеспечение' };
function Preview({ direction = 'servers-storage', width = 1200, filled = false, collection = false }: { direction?: string; width?: number; filled?: boolean; collection?: boolean }) {
    useEffect(() => router.on('before', event => event.preventDefault()), []);
    const title = labels[direction];
    const props: DirectionPageProps = {
        title, description: serviceContent[direction].scenarios[0].text,
        brief: serviceContent[direction].questions[2].text,
        directionKey: direction, directionUrl: `/services/${direction}`, selectedCollection: collection ? 'platforms' : '',
        canonicalUrl: `/services/${direction}`,
        navigation: { home: '/', catalog: '/catalog', services: '/services', blog: '/blog', logo: '/images/figma-logo.svg' },
        sections: collection ? equipmentSections.map(section => section.key === 'platforms' ? {
            ...section, total: 52, pagination: { current_page: 2, last_page: 3, prev_page_url: '/services/servers-storage?collection=platforms', next_page_url: '/services/servers-storage?collection=platforms&page=3' },
        } : { ...section, products: [] }) : filled ? equipmentSections : [{ key: 'example', title: direction === 'software' ? 'Программные компоненты' : 'Оборудование направления', text: 'Локальный пример пустой подборки. Данные каталога в этом превью не запрашиваются.', total: 0, products: [], url: `/services/${direction}?collection=example`, pagination: null }],
        directions: Object.entries(labels).filter(([slug]) => slug !== direction).map(([slug, name]) => ({ slug, title: name, description: serviceContent[slug].scenarios[0].text, icon: 'server', url: `/services/${slug}` })),
    };
    const Component = () => <DirectionPage {...props}/>;
    return <div style={{ width, maxWidth: '100%', marginInline: 'auto' }} onSubmitCapture={event => { event.preventDefault(); event.stopPropagation(); }}>
        <App key={direction} initialComponent={Component} resolveComponent={() => Component} initialPage={{ component: 'ServicePreview', url: props.directionUrl, version: null, rescuedProps: [], rememberedState: {}, flash: {}, props: { ...props, errors: {}, contactUrl: '/preview-no-submit', commerceEnabled: false, authenticated: false, cartSummary: { count: 0 }, cartUrl: '/cart' } }}/>
        <output data-service-audit aria-live="polite" style={{ display: 'block', whiteSpace: 'pre-wrap', padding: 16 }}>Проверка стилей…</output>
    </div>;
}

const meta = { title: 'Витрина/Редизайн услуг', component: Preview, parameters: { layout: 'fullscreen' }, args: { direction: 'servers-storage', width: 1200 }, argTypes: { direction: { control: 'select', options: Object.keys(labels) } } } satisfies Meta<typeof Preview>;
export default meta;
type Story = StoryObj<typeof meta>;
async function audit({ canvasElement }: { canvasElement: HTMLElement }) {
    const root = canvasElement.querySelector<HTMLElement>('.service-detail');
    if (!root) throw new Error('Service detail did not render');
    const trigger = root.querySelector<HTMLButtonElement>('[data-slot="accordion-trigger"]');
    trigger?.click();
    await new Promise(resolve => setTimeout(resolve, 350));
    const errors: string[] = [];
    const measured = new Set<string>();
    root.querySelectorAll<HTMLElement>('[data-service-text]').forEach(element => {
        if (!element.getClientRects().length) return;
        const role = element.dataset.serviceText!;
        const style = getComputedStyle(element);
        const expected = role === 'heading' ? ['16px', '24px', '500'] : role === 'meta' ? ['12px', '18px', '400'] : ['14px', '22px', '400'];
        measured.add(`${role}: ${style.fontSize}/${style.lineHeight} ${style.fontWeight} ${style.color}`);
        if ([style.fontSize, style.lineHeight, style.fontWeight].some((value, index) => value !== expected[index])) errors.push(`${role}: ${style.fontSize}/${style.lineHeight}/${style.fontWeight}`);
    });
    if (root.scrollWidth > root.clientWidth + 1) errors.push(`overflow ${root.scrollWidth}/${root.clientWidth}`);
    const output = canvasElement.querySelector<HTMLOutputElement>('[data-service-audit]');
    if (output) output.textContent = `${errors.length ? 'FAIL' : 'PASS'} — computed typography, detail overflow\n${[...measured].join('\n')}${errors.length ? '\n' + errors.join('\n') : ''}`;
    if (errors.length) throw new Error(errors.join('; '));
}
export const Desktop: Story = { play: audit };
export const Narrow: Story = { args: { width: 320 }, play: audit };
export const Workplaces: Story = { args: { direction: 'workplaces' }, play: audit };
export const Networks: Story = { args: { direction: 'networks' }, play: audit };
export const MeetingRooms: Story = { args: { direction: 'meeting-rooms' }, play: audit };
export const Printing: Story = { args: { direction: 'printing' }, play: audit };
export const Power: Story = { args: { direction: 'power' }, play: audit };
export const Upgrade: Story = { args: { direction: 'pc-upgrade' }, play: audit };
export const Software: Story = { args: { direction: 'software' }, play: audit };


export const FilledEquipment: Story = { args: { filled: true }, play: audit };
export const FilledEquipmentNarrow: Story = { args: { filled: true, width: 320 }, play: audit };


export const SelectedCollection: Story = { args: { collection: true }, play: audit };
export const SelectedCollectionNarrow: Story = { args: { collection: true, width: 320 }, play: audit };


