import type { Meta, StoryObj } from '@storybook/react-vite';
import { SpecificationSources, type SpecificationProposalData } from './specification-proposal';
import { auditAdminTypography } from '@/lib/admin-typography-audit';
import '../../../css/admin.css';

const fixture: SpecificationProposalData = {
    id: 'local-typography-fixture', product_id: 1245, version: 'fixture', applied_at: null, expires_at: null,
    rows: [{ id: 'bays', name: 'Максимальное число отсеков с расширением', value: '40 (с использованием двух RX1217RP/RX1217)', condition: 'с использованием двух RX1217RP/RX1217', status: 'add', current_values: [], verification: 'confirmed', evidence: [
        { source_id: 1, title: 'https://global.download.synology.com/download/Document/Hardware/DataSheet/RackStation/21-year/RS4021xs+/rus/Synology_RS4021xs+_Data_Sheet_rus.pdf', url: 'https://global.download.synology.com/download/Document/Hardware/DataSheet/RackStation/21-year/RS4021xs+/rus/Synology_RS4021xs+_Data_Sheet_rus.pdf', quote: 'Поддерживает до 40 отсеков для дисков\nс использованием двух\nRX1217RP/RX1217', fetched_at: '2026-11-16T13:13:54Z', verification: 'confirmed', search_provider: 'yandex' },
        { source_id: 2, title: 'Дополнительный материал с длинным названием для проверки переноса', url: 'https://example.org/specifications', quote: 'Отдельный источник не отменяет условия совместимости.', fetched_at: null, verification: 'unverified', search_provider: 'deepseek' },
    ] }],
};

const meta = {
    title: 'Admin/Specification sources',
    parameters: { layout: 'fullscreen' },
    play: async ({ canvasElement }) => {
        await document.fonts.ready;
        const report = auditAdminTypography(canvasElement);
        if (!report.passed) throw new Error(JSON.stringify(report, null, 2));
    },
} satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;
const panel = (width: number, dark = false) => <div className={dark ? 'dark' : ''}>
    <aside className="catalog-product-panel specification-inline-panel admin-type" style={{ width, maxWidth: '100%' }}>
        <header><div className="admin-copy-group"><h2 data-admin-text="panel-title">Источники и пояснения</h2><p data-admin-text="meta">Характеристики · №1245</p></div></header>
        <div className="specification-sources-panel admin-copy-stack"><p data-admin-text="meta">СХД стоечное исполнение 16BAY 3U NO HDD USB3 RS4021XS+ SYNOLOGY</p><SpecificationSources data={fixture}/></div>
    </aside>
</div>;
export const Desktop: Story = { render: () => panel(520) };
export const Narrow: Story = { render: () => panel(320) };
export const Dark: Story = { render: () => panel(320, true) };
