import { ArrowUpRight } from 'lucide-react';
import { ContactDialog } from '@/components/storefront/contact-dialog';

export function EquipmentHelp({ service }: { service: string }) {
    return <section className="equipment-help" aria-label="Помощь с выбором оборудования">
        <div className="catalog-help-copy">
            <h2>Подберём оборудование под вашу задачу</h2>
            <p>Проверим совместимость, уточним комплектацию и поможем выбрать подходящее решение.</p>
        </div>
        <ContactDialog label="Поставить задачу" secondary service={service} className="catalog-help-action" icon={<ArrowUpRight size={16} />} />
    </section>;
}
