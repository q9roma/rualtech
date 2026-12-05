import { Link } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { useEffect, useRef } from 'react';
export type PriceSection = 'upload' | 'compare' | 'apply' | 'photos' | 'result';
export type PriceNavigation = {section:PriceSection;notice:string;steps:Record<PriceSection,{enabled:boolean;completed:boolean;reason:string}>};
const steps: {key: PriceSection; title: string; description: string}[] = [
    {key:'upload',title:'Загрузка',description:'Файл и параметры'},
    {key:'compare',title:'Сравнение',description:'Позиции и изменения'},
    {key:'apply',title:'Применение',description:'Обновление каталога'},
    {key:'photos',title:'Фотографии',description:'Прогресс и кандидаты'},
    {key:'result',title:'Результат',description:'Итоги и отчёт'},
];
// Compact workflow navigation; keep the current step visible at every width.
export function CatalogPriceStepper({navigation:state,id}: {navigation:PriceNavigation;id?:string}) {
    const section=state.section;
    const navigation = useRef<HTMLElement>(null);
    useEffect(() => {
        const nav = navigation.current;
        const active = nav?.querySelector<HTMLElement>('[data-active="true"]');
        if (!nav || !active) return;
        const reveal = () => {
            if (nav.scrollWidth > nav.clientWidth) {
                nav.scrollLeft += active.getBoundingClientRect().left - nav.getBoundingClientRect().left - (nav.clientWidth - active.offsetWidth) / 2;
            }
        };
        reveal();
        const observer = new ResizeObserver(reveal);
        observer.observe(nav);
        return () => observer.disconnect();
    }, [section]);
    return <nav ref={navigation} className="price-stage-nav" aria-label="Разделы обновления прайса"><ol>{steps.map((step,index)=>{
        const {enabled,reason,completed:done}=state.steps[step.key];
        const active = section === step.key;
        // Only persisted workflow results count as completed, not merely visited tabs.
        const completed = !active && done;
        const content = <>
            <span className="price-stage-header"><span className="price-stage-number" aria-hidden="true">{completed ? <Check className="size-3"/> : index+1}</span>{index < steps.length-1 && <span className="price-stage-connector" aria-hidden="true"/>}</span>
            <span className="price-stage-content"><span className="price-stage-title">{step.title}</span><span className="price-stage-description">{step.description}</span></span>
            {completed && <span className="sr-only">Завершено</span>}
        </>;
        return <li key={step.key} data-active={active} data-completed={completed} data-disabled={!enabled && !active}>{enabled && id ? <Link aria-current={active ? 'step' : undefined} href={`/admin/catalog-prices/${id}?section=${step.key}`}>{content}</Link> : <span className="price-stage-label" title={reason || undefined} aria-current={active ? 'step' : undefined} aria-disabled={!enabled || undefined} aria-label={!enabled ? `${step.title}. ${reason}` : undefined}>{content}</span>}</li>;
    })}</ol></nav>;
}
