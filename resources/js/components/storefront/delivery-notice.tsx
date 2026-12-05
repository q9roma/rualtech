import { Package } from 'lucide-react';
export type OrderNotice = { reference: string; status: string; url: string };

export function DeliveryNotice({ order }: { order?: OrderNotice | null }) {
    return order ? <a className="storefront-delivery storefront-order-notice" href={order.url}>
        <span><span className="storefront-delivery-lead"><Package className="storefront-order-notice-icon" aria-hidden="true" />Ваш заказ №{order.reference}</span> · {order.status}</span>
    </a> : <div className="storefront-delivery"><span><span className="storefront-delivery-lead"><img src="/images/figma-delivery-lightning.svg" alt="" />Доставка</span> по Москве и МО за сутки · Бесплатно при заказе от 150 000 ₽</span></div>;
}
