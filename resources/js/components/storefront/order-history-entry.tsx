import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { Badge } from '@/components/ui/badge';
import { ProductPlaceholder } from './product-placeholder';
import { ProgressiveProductImage } from './progressive-product-image';
import { productImage } from '@/lib/product-image';
type ProductCover = { image?: string | null; imagePreview?: string | null; imageBackground?: string | null; brand?: string | null; category?: string | null };
type OrderLine = ProductCover & { id: number; name: string; sku: string | null; quantity: number; total?: string; unitPrice?: string | null; url?: string | null };
export type DemoProduct = ProductCover & { name: string; url: string };
function OrderCover({ line }: { line: OrderLine }) {
    const [failed, setFailed] = useState<string | null>(null);
    return <span className="profile-history-cover">{line.image && failed !== line.image ? <ProgressiveProductImage src={productImage(line.image, 'thumb')} preview={line.imagePreview ?? undefined} background={line.imageBackground ?? undefined} alt="" loading="lazy" onError={() => setFailed(line.image ?? null)} /> : <ProductPlaceholder brand={line.brand ?? null} category={line.category ?? null} />}</span>;
}
export type HistoryOrder = { id: number; url?: string; reference: string; status: string; statusKey: string; total: string; date: string; dateIso?: string; lines: OrderLine[] };
export function OrderHistoryEntry({ order, onOpen, headingLevel = 3 }: { order: HistoryOrder; onOpen?: (url: string, trigger: HTMLElement) => void; headingLevel?: 2 | 3 }) {
    const Heading = headingLevel === 2 ? 'h2' : 'h3';
    return <>            <div className="profile-history-heading"><Heading>{order.url ? <Link href={order.url} onClick={event => { if (onOpen && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && event.button === 0) { event.preventDefault(); onOpen(order.url!, event.currentTarget as HTMLElement); } }}>Заказ №{order.reference}</Link> : <>Заказ №{order.reference}</>}</Heading><strong>{order.total}</strong></div>
            <div className="profile-history-subheading profile-history-status"><p>{formatOrderDate(order.dateIso ?? order.date)}</p><Badge variant="secondary" data-order-status={order.statusKey}>{order.status}</Badge></div>
            <OrderComposition lines={order.lines} /></>;
}
export function OrderComposition({lines}: {lines: HistoryOrder['lines']}) {
    return <ul className="profile-history-lines">{lines.map(line=>{
        const content=<><OrderCover line={line} /><div className="profile-history-product-copy"><span>{line.name}</span>{line.sku && <small>{line.sku}</small>}<span className="profile-history-quantity">{line.quantity} шт.{line.unitPrice ? ' × '+line.unitPrice : ''}</span></div>{line.total && <span className="profile-history-line-total">{line.total}</span>}</>;
        return <li key={line.id}>{line.url ? <a href={line.url} className="profile-history-product">{content}</a> : <div className="profile-history-product">{content}</div>}</li>;
    })}</ul>;

}


export function formatOrderDate(value: string) {
 const match = value?.match(/^(\d{1,2})\.(\d{1,2})\.(\d{4})/);
 const date = new Date(match ? match[3]+'-'+match[2].padStart(2,'0')+'-'+match[1].padStart(2,'0')+'T12:00:00+03:00' : value);
 return Number.isNaN(date.getTime()) ? value : new Intl.DateTimeFormat('ru-RU', {day:'numeric',month:'long',year:'numeric',timeZone:'Europe/Moscow'}).format(date);
}
export function OrderSummary({order,onOpen,onDemo}: {order: Omit<HistoryOrder,'lines'>;onOpen?: (url:string,trigger:HTMLElement)=>void;onDemo?:()=>void}) {
 const content=<><span className="profile-history-heading"><span>Заказ №{order.reference}</span><strong>{order.total}</strong></span><span className="profile-history-subheading profile-history-status"><span>{formatOrderDate(order.dateIso ?? order.date)}</span><Badge variant="secondary" data-order-status={order.statusKey}>{order.status}</Badge></span></>;
 return order.url ? <Link className="profile-order-summary" href={order.url} onClick={event=>{if(onOpen && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && event.button===0){event.preventDefault();onOpen(order.url!,event.currentTarget as HTMLElement);}}}>{content}</Link> : onDemo ? <button type="button" className="profile-order-summary" onClick={onDemo}>{content}</button> : <div className="profile-order-summary">{content}</div>;
}
