import type { ReactElement, ReactNode } from 'react';
import { X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { ScrollArea } from '@/components/ui/scroll-area';
import { Sheet, SheetTrigger, SheetContent, SheetHeader, SheetTitle, SheetDescription, SheetClose } from '@/components/ui/sheet';

type Props = { open: boolean; onOpenChange: (open: boolean) => void; trigger: ReactElement; title: string; description?: string; closeLabel: string; children: ReactNode; footer?: ReactElement };

export function StorefrontSheet({ open, onOpenChange, trigger, title, description, closeLabel, children, footer }: Props) {
    return <Sheet open={open} onOpenChange={onOpenChange}>
        <SheetTrigger asChild>{trigger}</SheetTrigger>
        <SheetContent side="left" className="catalog-directory-sheet catalog-filter-sheet storefront-navigation-sheet" showCloseButton={false} {...(!description ? { 'aria-describedby': undefined } : {})}>
            <SheetHeader><SheetTitle>{title}</SheetTitle>{description && <SheetDescription>{description}</SheetDescription>}
                <SheetClose asChild><Button type="button" variant="ghost" size="icon" className="catalog-sheet-close" aria-label={closeLabel}><X aria-hidden="true" /></Button></SheetClose>
            </SheetHeader>
            <ScrollArea fadeEdges className="catalog-mobile-scroll" type="auto">{children}</ScrollArea>
            {footer && <div className="catalog-filter-footer"><SheetClose asChild>{footer}</SheetClose></div>}
        </SheetContent>
    </Sheet>;
}
