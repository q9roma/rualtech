import { useId, useState } from 'react';
import { ArrowUpRight } from 'lucide-react';
import { ContactDialog } from '@/components/storefront/contact-dialog';
import { Textarea } from '@/components/ui/textarea';
import { Label } from '@/components/ui/label';

export function ServiceRequestBanner({ service, brief }: { service: string; brief: string }) {
    const messageId = useId();
    const [message, setMessage] = useState('');
    return <section className="service-brief" aria-labelledby={`${messageId}-title`}>
        <div className="service-brief-copy"><div className="service-detail-section-head"><div><p data-service-text="meta">{service}</p><h2 id={`${messageId}-title`}>Подберём под вашу задачу</h2></div></div><p data-service-text="prose">{brief}</p></div>
        <div className="service-brief-form"><div className="service-brief-field"><Label htmlFor={messageId}>Что нужно подобрать?</Label><Textarea id={messageId} value={message} onChange={event => setMessage(event.target.value)} maxLength={1000} rows={5} placeholder="Задача, оборудование, количество…" aria-describedby={`${messageId}-help`}/></div><div className="service-brief-footer"><p id={`${messageId}-help`} data-service-text="meta">На следующем шаге добавьте контакты и отправьте заявку.</p><ContactDialog service={service} label="Добавить контакты" icon={<ArrowUpRight size={16} aria-hidden="true"/>} initialMessage={message} onMessageChange={setMessage}/></div></div>
    </section>;
}

