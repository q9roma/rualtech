import { ArrowUpRight, Monitor, Laptop, RefreshCw, Server, Database, HardDrive, Network, Wifi, Cable, Video, Presentation, Camera, Printer, Droplets, Wrench, Zap, Battery, ShieldCheck, Cpu, MemoryStick, Layers, KeyRound, Users, ClipboardList, CircleHelp } from 'lucide-react';
import { Card, CardContent } from '@/components/ui/card';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/components/ui/accordion';
import { ContactDialog } from '@/components/storefront/contact-dialog';
import type { ServiceContent } from '@/components/storefront/service-content';

const scenarioIcons = {
    workplaces: [Monitor, Laptop, RefreshCw], 'servers-storage': [Server, Database, HardDrive],
    networks: [Network, Wifi, Cable], 'meeting-rooms': [Video, Presentation, Camera],
    printing: [Printer, Droplets, Wrench], power: [Zap, Battery, ShieldCheck],
    'pc-upgrade': [Cpu, MemoryStick, Wrench], software: [Layers, KeyRound, Users],
};

export function ServiceScenarios({ scenarios, service, directionKey }: { scenarios: ServiceContent['scenarios']; service: string; directionKey?: string }) {
    return <section aria-labelledby="service-scenarios-title" className="service-detail-scenarios">
        <header className="service-detail-section-head"><h2 id="service-scenarios-title">С чем поможем</h2></header>
        <div className="service-detail-scenario-grid">{scenarios.map((scenario, index) => {
            const Icon = scenarioIcons[directionKey as keyof typeof scenarioIcons]?.[index] ?? Wrench;
            return <Card key={scenario.title} className="service-detail-scenario"><CardContent>
            <div className="service-scenario-heading"><span className="service-content-icon"><Icon size={20} aria-hidden="true"/></span><h3 data-service-text="heading">{scenario.title}</h3></div>
            <p data-service-text="prose">{scenario.text}</p>
            <ContactDialog service={service} label="Обсудить задачу" secondary icon={<ArrowUpRight aria-hidden="true"/>} initialMessage={scenario.title}/>
        </CardContent></Card>;
        })}</div>
    </section>;
}

export function ServiceQuestions({ questions }: { questions: ServiceContent['questions'] }) {
    return <section className="service-detail-faq" aria-labelledby="service-questions-title"><header className="service-detail-section-head"><div className="service-faq-heading"><span className="service-content-icon"><CircleHelp size={20} aria-hidden="true"/></span><h2 id="service-questions-title">Что важно учесть</h2></div></header>
        <Accordion type="single" collapsible className="service-detail-questions">{questions.map((question, index) => <AccordionItem key={question.title} value={`question-${index}`}><AccordionTrigger data-service-text="heading"><span>{question.title}</span></AccordionTrigger><AccordionContent><p data-service-text="prose">{question.text}</p></AccordionContent></AccordionItem>)}</Accordion>
    </section>;
}

export function ServicePreparation({ brief, outcome }: { brief: string; outcome?: string }) {
    return <section className="service-preparation" aria-labelledby="service-preparation-title">
        <header className="service-detail-section-head"><h2 id="service-preparation-title">Подбор под вашу задачу</h2></header>
        <div className="service-preparation-grid">
            {outcome && <div className="service-preparation-item"><span className="service-content-icon"><ShieldCheck size={20} aria-hidden="true"/></span><div className="service-detail-copy"><h3 data-service-text="heading">Состав и совместимость</h3><p data-service-text="prose">{outcome}</p></div></div>}
            <div className="service-preparation-item"><span className="service-content-icon"><ClipboardList size={20} aria-hidden="true"/></span><div className="service-detail-copy"><h3 data-service-text="heading">Что указать в запросе</h3><p data-service-text="prose">{brief}</p></div></div>
        </div>
    </section>;
}

