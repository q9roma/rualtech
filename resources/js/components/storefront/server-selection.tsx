import { useState } from 'react';
import { ContactDialog } from '@/components/storefront/contact-dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

export function ServerSelection({ service }: { service: string }) {
    const [message, setMessage] = useState('');
    return <section className="server-selection" aria-labelledby="server-selection-title">
        <div className="service-detail-copy">
            <h2 id="server-selection-title" data-service-text="heading">Подберём серверную конфигурацию</h2>
            <p data-service-text="prose">Подберём сервер, накопители и совместимые компоненты под вашу задачу.</p>
            <p data-service-text="prose">Вы получите состав оборудования, стоимость и сроки поставки.</p>
        </div>
        <div className="server-selection-request">
            <div className="server-selection-field">
                <Label htmlFor="server-task">Ваша задача</Label>
                <Textarea id="server-task" value={message} onChange={event => setMessage(event.target.value)} maxLength={1000} rows={4} />
                <p data-service-text="meta">Опишите задачу своими словами.</p>
            </div>
            <ContactDialog service={service} label="Запросить конфигурацию" initialMessage={message} onMessageChange={setMessage} />
        </div>
    </section>;
}
