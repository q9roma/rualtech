import type { Meta, StoryObj } from '@storybook/react-vite';
import { DeliveryNotice } from './delivery-notice';

const meta = {
    title: 'Storefront/Delivery notice',
    component: DeliveryNotice,
    parameters: { layout: 'fullscreen' },
    decorators: [Story => <div style={{ paddingTop: 40 }}><Story /></div>],
} satisfies Meta<typeof DeliveryNotice>;
export default meta;
type Story = StoryObj<typeof meta>;
export const NoOrder: Story = { args: { order: null } };
export const ActiveOrder: Story = { args: { order: { reference: 'ALT-00001234', status: 'Ожидает подтверждения', url: '/orders/1234' } } };
export const ReadyOrder: Story = { args: { order: { reference: 'ALT-00001234', status: 'Готов к выдаче', url: '/orders/1234' } } };
export const LongReference: Story = { args: { order: { reference: 'ALT-1234567890123456789012345678901234567890', status: 'Ожидает подтверждения', url: '/orders/1234' } } };
