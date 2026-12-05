import type { ReactNode } from 'react';
import { FilePenLine, FileText } from 'lucide-react';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/components/ui/accordion';

export function ExistingProductDescription({text,origin,draft}:{text?:string|null;origin?:string;draft?:ReactNode}) {
    if(!text?.trim()&&!draft)return null;
    const trigger='min-h-11 items-center rounded-none px-4 py-3 hover:bg-accent/50 hover:no-underline [&>svg]:translate-y-0';
    return <Accordion type="single" collapsible defaultValue={draft?'draft':undefined} className="catalog-chat-draft admin-type min-w-0">
        {!!text?.trim()&&<AccordionItem value="description">
            <AccordionTrigger className={trigger}><span className="flex min-w-0 items-center gap-2" data-admin-text="heading"><FileText className="size-4 shrink-0" aria-hidden="true"/>{origin==='supplier'?'Описание поставщика':'Текущее описание'}</span></AccordionTrigger>
            <AccordionContent className="px-4 pt-2 pb-4"><p data-admin-text="prose" className="whitespace-pre-wrap">{text}</p></AccordionContent>
        </AccordionItem>}
        {draft&&<AccordionItem value="draft" className="border-0">
            <AccordionTrigger className={trigger}><span className="flex min-w-0 items-center gap-2" data-admin-text="heading"><FilePenLine className="size-4 shrink-0" aria-hidden="true"/>Черновик</span></AccordionTrigger>
            <AccordionContent className="pb-0">{draft}</AccordionContent>
        </AccordionItem>}
    </Accordion>;
}
