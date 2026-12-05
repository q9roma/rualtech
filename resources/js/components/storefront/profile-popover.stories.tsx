import type { Meta, StoryObj } from '@storybook/react-vite';
import { App } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import axios from 'axios';
import { ProfileModal, type ProfilePreview } from './profile-modal';
import { emptyBuyerDetails } from './buyer-details-fields';

function Preview({ failHistoryOnce = false }: { failHistoryOnce?: boolean }) {
    const [ready, setReady] = useState(false);
    useEffect(() => {
        const originalFetch = window.fetch;
        const originalAdapter = axios.defaults.adapter;
        let historyFailed = false;
        let profile = { ...emptyBuyerDetails, first_name: 'Анна', last_name: 'Иванова', email: 'buyer@example.test' };
        const buyer = () => ({ name: [profile.first_name.trim(), profile.last_name.trim()].filter(Boolean).join(' ') || profile.email, email: profile.email });
        window.fetch = async input => {
            if (String(input) !== '/account/preview') throw new Error('Network disabled in profile preview');
            const preview: ProfilePreview = { buyer: buyer(), totalOrders: 4, orders: [1, 2, 3].map(id => ({ id, date: '25.11.2026 12:00', statusKey: 'prototype-pending-confirmation', reference: `TEST-${id}`, total: '5 000 ₽', itemCount: 2, lineCount: 1, status: 'Ожидает подтверждения', url: `/orders/${id}`, repeatUrl: `/account/orders/${id}/repeat`, product: { name: 'Тестовый монитор для рабочего места', image: null, brand: null } })) };
            return new Response(JSON.stringify(preview), { headers: { 'Content-Type': 'application/json' } });
        };
        axios.defaults.adapter = async config => {
            if (config.url === '/account/orders/history') {
                if (failHistoryOnce && !historyFailed) { historyFailed = true; throw new Error('Synthetic temporary connection failure'); }
                const data = [1, 2, 3].filter(id => !config.params?.order || config.params.order === id).map(id => ({ id, reference: `TEST-${id}`, status: 'Ожидает подтверждения', statusKey: 'prototype-pending-confirmation', total: '5 000 ₽', date: '25.11.2026 12:00', lines: [{ id, name: 'Тестовый монитор', sku: 'TEST-MONITOR', quantity: 2, total: '5 000 ₽' }] }));
                return { data: { orders: { data, total: data.length, current_page: 1, last_page: 1 }, orderFilter: 'all' }, status: 200, statusText: 'OK', headers: {}, config };
            }
            if (config.url !== '/account/profile') throw new Error('Network disabled in profile preview');
            if (config.method === 'put') profile = { ...profile, ...JSON.parse(config.data), email: 'buyer@example.test' };
            return { data: { profile, buyer: buyer() }, status: 200, statusText: 'OK', headers: {}, config };
        };
        const prevent = (event: Event) => event.preventDefault();
        document.addEventListener('inertia:before', prevent);
        setReady(true);
        return () => { window.fetch = originalFetch; axios.defaults.adapter = originalAdapter; document.removeEventListener('inertia:before', prevent); };
    }, [failHistoryOnce]);
    const Component = () => <><header style={{ display: 'flex', justifyContent: 'flex-end', padding: 16 }}><ProfileModal /></header><main style={{ padding: 16 }}><h1>Тестовая витрина</h1><button type="button">Действие вне профиля</button><p>Синтетические данные. Сохранение работает только в памяти превью. Серверные действия отключены.</p></main></>;
    return ready ? <App initialComponent={Component} resolveComponent={() => Component} initialPage={{ component: 'profile-preview', url: '/', version: null, props: { errors: {}, customerIdentity: { name: 'Анна Иванова', email: 'buyer@example.test' }, cartSummary: { count: 3 } }, clearHistory: false, encryptHistory: false, rescuedProps: [], flash: {}, rememberedState: {} }} /> : null;
}
const meta = { title: 'Storefront/Profile popover', component: Preview, parameters: { layout: 'fullscreen' } } satisfies Meta<typeof Preview>;
export default meta;
type Story = StoryObj<typeof meta>;
export const Interactive: Story = {};
export const HistoryRetry: Story = { args: { failHistoryOnce: true } };
