import type { Meta, StoryObj } from '@storybook/react-vite';
import { ScrollArea } from './scroll-area';
import '../../../css/admin.css';

const meta = { title: 'shadcn/ScrollArea', component: ScrollArea, args: { type: 'always' } } satisfies Meta<typeof ScrollArea>;
export default meta;
type Story = StoryObj<typeof meta>;
const rows = Array.from({ length: 24 }, (_, index) => <div key={index} className="border-b p-3 text-sm">Товар {index + 1} — оборудование и программное обеспечение</div>);

export const Vertical: Story = { render: args => <ScrollArea {...args} className="h-64 w-80 rounded-xl border" viewportProps={{ 'aria-label': 'Список товаров', tabIndex: 0 }}>{rows}</ScrollArea> };
export const BothAxes: Story = { args: { orientation: 'both' }, render: args => <ScrollArea {...args} className="h-64 w-80 rounded-xl border" viewportProps={{ 'aria-label': 'Широкий список товаров', tabIndex: 0 }}><div style={{ width: 720 }}>{rows}</div></ScrollArea> };
export const Narrow: Story = { render: args => <div style={{ width: 280 }}><ScrollArea {...args} className="h-64 rounded-xl border" viewportProps={{ 'aria-label': 'Узкий список товаров', tabIndex: 0 }}><div className="min-w-0">{rows}</div></ScrollArea></div> };
export const Dark: Story = { render: args => <div className="dark bg-background p-4 text-foreground"><ScrollArea {...args} className="h-64 w-80 rounded-xl border" viewportProps={{ 'aria-label': 'Список в тёмной теме', tabIndex: 0 }}>{rows}</ScrollArea></div> };
